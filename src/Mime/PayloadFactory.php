<?php

declare(strict_types=1);

namespace DashaMail\SymfonyMailer\Mime;

use InvalidArgumentException;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Header\HeaderInterface;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\MessageConverter;

/**
 * Converts a Symfony Email into the transactional message payload of
 * DashaMail REST API v2.
 */
final class PayloadFactory
{
    private const MAX_ATTACHMENT_BYTES = 5 * 1024 * 1024;

    /**
     * DashaMail-specific headers that map to top-level send-message fields.
     *
     * @var array<string, array{string, 'string'|'positive-int'|'nonnegative-int'|'datetime'|'flag'}>
     */
    private const OPTION_HEADERS = [
        'x-dashamail-campaign-id' => ['campaign_id', 'string'],
        'x-dashamail-delivery-time' => ['delivery_time', 'positive-int'],
        'x-dashamail-domain' => ['domain', 'string'],
        'x-dashamail-stat-domain' => ['stat_domain', 'string'],
        'x-dashamail-max-delivery-time' => ['maxdelivertime', 'datetime'],
        'x-dashamail-max-attempts' => ['maxattempts', 'positive-int'],
        'x-dashamail-ignore-delivery-policy' => ['ignore_delivery_policy', 'flag'],
        'x-dashamail-smart-host' => ['smarthost', 'string'],
        'x-dashamail-debug' => ['debug', 'nonnegative-int'],
    ];

    /**
     * Headers that are represented by dedicated API fields or are generated
     * again by the receiving mail system.
     *
     * @var list<string>
     */
    private const SKIPPED_HEADERS = [
        'from',
        'sender',
        'to',
        'cc',
        'bcc',
        'subject',
        'date',
        'reply-to',
        'return-path',
        'mime-version',
        'content-type',
        'content-disposition',
        'content-transfer-encoding',
        'dkim-signature',
        'received',
    ];

    /**
     * @return array<string, mixed>
     */
    public function make(Email $email, Envelope $envelope): array
    {
        $hasExplicitBody = null !== $email->getTextBody() || null !== $email->getHtmlBody();
        $streamPositions = self::streamPositions($email);
        try {
            if (! $hasExplicitBody && [] !== $email->getAttachments()) {
                // MessageConverter would otherwise mistake a text/plain
                // attachment for the email body.
                throw new InvalidArgumentException('Set an HTML or text body.');
            }
            $email = self::prepareMessage($email);
        } finally {
            self::restoreStreamPositions($streamPositions);
        }
        $from = self::sender($email, $envelope);

        $payload = [
            'from_email' => $from->getAddress(),
            'subject' => $email->getSubject() ?? '',
        ];
        if ('' !== $from->getName()) {
            $payload['from_name'] = $from->getName();
        }

        [$to, $cc, $bcc] = self::recipients($email, $envelope);
        $payload['to'] = implode(', ', array_map(self::formatAddress(...), $to));
        if ([] !== $cc) {
            $payload['cc'] = implode(', ', array_map(self::formatAddress(...), $cc));
        }
        if ([] !== $bcc) {
            $payload['bcc'] = implode(', ', array_map(self::formatAddress(...), $bcc));
        }

        $html = self::normalizeBody($email->getHtmlBody(), $email->getHtmlCharset());
        $text = self::normalizeBody($email->getTextBody(), $email->getTextCharset());
        if ('' === trim($html) && '' === trim($text)) {
            throw new InvalidArgumentException('Set an HTML or text body.');
        }
        if ('' !== $html) {
            $payload['message'] = $html;
        }
        if ('' !== $text) {
            $payload['plain_text'] = $text;
        }

        [$optionHeaders, $customHeaders] = self::headers($email, $payload);
        foreach ($optionHeaders as $name => $value) {
            $payload[$name] = $value;
        }
        if ([] !== $customHeaders) {
            $payload['headers'] = $customHeaders;
        }

        self::attachments($email, $payload);

        return $payload;
    }

    /**
     * Preparing the MIME body replaces named `cid:logo` references with the
     * generated Content-IDs stored on the inline parts.
     */
    private static function prepareMessage(Email $email): Email
    {
        try {
            // Preparing the MIME body resolves named `cid:logo` references to
            // the generated Content-IDs and exposes bodies set via setBody().
            return MessageConverter::toEmail(new Message($email->getHeaders(), $email->getBody()));
        } catch (\Throwable $error) {
            throw new InvalidArgumentException('Set an HTML or text body.', 0, $error);
        }
    }

    /**
     * Message preparation and body reading consume seekable streams. Capture
     * their positions first so the caller's streams end up where they started.
     *
     * @return list<array{resource, int}>
     */
    private static function streamPositions(Email $email): array
    {
        $positions = [];
        foreach ([$email->getTextBody(), $email->getHtmlBody()] as $body) {
            if (! \is_resource($body)) {
                continue;
            }
            $meta = stream_get_meta_data($body);
            $position = $meta['seekable'] ? ftell($body) : false;
            if (false !== $position) {
                $positions[] = [$body, $position];
            }
        }

        return $positions;
    }

    /**
     * @param list<array{resource, int}> $positions
     */
    private static function restoreStreamPositions(array $positions): void
    {
        foreach ($positions as [$stream, $position]) {
            fseek($stream, $position);
        }
    }

    private static function sender(Email $email, Envelope $envelope): Address
    {
        $from = $email->getFrom();
        if (\count($from) > 1) {
            throw new InvalidArgumentException('DashaMail requires exactly one From address.');
        }
        if (1 === \count($from)) {
            return $from[0];
        }
        if (null !== $email->getSender()) {
            return $email->getSender();
        }

        return $envelope->getSender();
    }

    /**
     * The envelope is authoritative. Cc and Bcc headers are used only when
     * their addresses are also in the envelope; other envelope recipients form
     * the To list. No recipient is submitted twice.
     *
     * @return array{list<Address>, list<Address>, list<Address>}
     */
    private static function recipients(Email $email, Envelope $envelope): array
    {
        $allowed = [];
        foreach ($envelope->getRecipients() as $address) {
            $allowed[strtolower($address->getAddress())] = $address;
        }
        if ([] === $allowed) {
            throw new InvalidArgumentException('DashaMail requires at least one envelope recipient.');
        }

        $used = [];
        $cc = [];
        foreach ($email->getCc() as $address) {
            $key = strtolower($address->getAddress());
            if (isset($allowed[$key]) && ! isset($used[$key])) {
                $cc[$key] = $address;
                $used[$key] = true;
            }
        }

        $bcc = [];
        foreach ($email->getBcc() as $address) {
            $key = strtolower($address->getAddress());
            if (isset($allowed[$key]) && ! isset($used[$key])) {
                $bcc[$key] = $address;
                $used[$key] = true;
            }
        }

        $to = [];
        foreach ($allowed as $key => $address) {
            if (! isset($used[$key])) {
                $to[] = $address;
            }
        }
        if ([] === $to) {
            throw new InvalidArgumentException(
                'DashaMail requires at least one To recipient; a Bcc-only envelope cannot be sent without revealing it.',
            );
        }

        return [$to, array_values($cc), array_values($bcc)];
    }

    private static function formatAddress(Address $address): string
    {
        $name = $address->getName();
        if ('' === $name) {
            return $address->getAddress();
        }
        if (strpbrk($name, "\r\n\x00") !== false) {
            throw new InvalidArgumentException('Invalid display name.');
        }
        if (strpbrk($name, ',;"<>\\()[]:@') !== false) {
            $name = '"'.addcslashes($name, '"\\').'"';
        }

        return $name.' <'.$address->getAddress().'>';
    }

    private static function normalizeBody(mixed $body, ?string $charset): string
    {
        if (null === $body) {
            return '';
        }
        if (\is_resource($body)) {
            $resource = $body;
            $meta = stream_get_meta_data($resource);
            $position = $meta['seekable'] ? ftell($resource) : false;
            if (false !== $position) {
                rewind($resource);
            }
            try {
                $body = stream_get_contents($resource);
            } finally {
                if (false !== $position) {
                    fseek($resource, $position);
                }
            }
            if (! \is_string($body)) {
                throw new InvalidArgumentException('Unable to read the email body.');
            }
        }
        if (! \is_string($body)) {
            throw new InvalidArgumentException('Unsupported email body.');
        }

        if (null === $charset || '' === $charset || 0 === strcasecmp($charset, 'utf-8')) {
            return $body;
        }

        try {
            $converted = mb_convert_encoding($body, 'UTF-8', $charset);
        } catch (\ValueError $error) {
            throw new InvalidArgumentException('Unsupported email body charset.', 0, $error);
        }
        if (! \is_string($converted)) {
            throw new InvalidArgumentException('Unable to convert the email body to UTF-8.');
        }

        return $converted;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array{array<string, mixed>, array<string, string>}
     */
    private static function headers(Email $email, array &$payload): array
    {
        $replyTo = $email->getReplyTo();
        $custom = [];
        if ([] !== $replyTo) {
            $custom['Reply-To'] = implode(', ', array_map(self::formatAddress(...), $replyTo));
        }

        $seen = ['reply-to' => true];
        $options = [];
        foreach ($email->getHeaders()->all() as $header) {
            \assert($header instanceof HeaderInterface);
            $name = $header->getName();
            $lower = strtolower($name);

            if ('message-id' === $lower) {
                $messageId = trim($header->getBodyAsString());
                $messageId = trim($messageId, '<>');
                if ('' === $messageId || 1 === preg_match('/[\r\n\x00]/', $messageId)) {
                    throw new InvalidArgumentException('Invalid Message-ID header.');
                }
                $payload['message_id'] = $messageId;
                continue;
            }
            if (\in_array($lower, self::SKIPPED_HEADERS, true)) {
                continue;
            }
            if (isset(self::OPTION_HEADERS[$lower])) {
                [$field, $type] = self::OPTION_HEADERS[$lower];
                $value = self::optionValue($header->getBodyAsString(), $name, $type);
                if (null !== $value) {
                    if (isset($options[$field])) {
                        throw new InvalidArgumentException("Duplicate option for {$field}.");
                    }
                    $options[$field] = $value;
                }
                continue;
            }

            if (1 !== preg_match('/^[a-zA-Z0-9-]+$/D', $name)) {
                throw new InvalidArgumentException('Invalid mail header name.');
            }
            $body = $header->getBodyAsString();
            if (1 === preg_match('/[\r\n\x00]/', $body)) {
                throw new InvalidArgumentException('Invalid mail header value.');
            }
            if (isset($seen[$lower])) {
                throw new InvalidArgumentException("The API cannot preserve duplicate header {$name}.");
            }
            $seen[$lower] = true;
            $custom[$name] = $body;
        }

        return [$options, $custom];
    }

    /**
     * @param 'string'|'positive-int'|'nonnegative-int'|'datetime'|'flag' $type
     */
    private static function optionValue(string $raw, string $header, string $type): int|string|null
    {
        $value = trim($raw);

        if ('flag' === $type) {
            $flag = filter_var($value, \FILTER_VALIDATE_BOOLEAN, \FILTER_NULL_ON_FAILURE);
            if (null === $flag) {
                throw new InvalidArgumentException("Invalid {$header} header value.");
            }

            return $flag ? 1 : null;
        }
        if ('positive-int' === $type || 'nonnegative-int' === $type) {
            $minimum = 'positive-int' === $type ? 1 : 0;
            $integer = filter_var(
                $value,
                \FILTER_VALIDATE_INT,
                ['options' => ['min_range' => $minimum]],
            );
            if (false === $integer) {
                throw new InvalidArgumentException("Invalid {$header} header value.");
            }

            return $integer;
        }
        if ('datetime' === $type) {
            $date = \DateTimeImmutable::createFromFormat(
                '!Y-m-d H:i:s',
                $value,
                new \DateTimeZone('UTC'),
            );
            if (false === $date || $date->format('Y-m-d H:i:s') !== $value) {
                throw new InvalidArgumentException("Invalid {$header} header value.");
            }

            return $value;
        }

        if ('' === $value || 1 === preg_match('/[\r\n\x00]/', $value)) {
            throw new InvalidArgumentException("Invalid {$header} header value.");
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function attachments(Email $email, array &$payload): void
    {
        $total = 0;
        $usedContentIds = [];
        foreach ($email->getAttachments() as $part) {
            $filename = $part->getFilename() ?? $part->getName() ?? 'attachment.bin';
            if (
                '' === $filename
                || 1 === preg_match('/[\r\n\x00\/\\\\]|\.(?:php|exe)[. ]*$/i', $filename)
            ) {
                throw new InvalidArgumentException('Invalid or prohibited attachment filename.');
            }

            $body = $part->getBody();
            $total += \strlen($body);
            if ($total > self::MAX_ATTACHMENT_BYTES) {
                throw new InvalidArgumentException('Combined decoded attachments exceed 5 MiB.');
            }

            if ('inline' === strtolower((string) $part->getDisposition())) {
                $mimeType = strtolower($part->getMediaType().'/'.$part->getMediaSubtype());
                if (! \in_array($mimeType, ['image/jpeg', 'image/png', 'image/gif'], true)) {
                    throw new InvalidArgumentException('Inline images must be PNG, GIF or JPEG.');
                }
                $contentId = $part->hasContentId() ? $part->getContentId() : $filename;
                if (isset($usedContentIds[$contentId])) {
                    throw new InvalidArgumentException('Duplicate inline Content-ID.');
                }
                $usedContentIds[$contentId] = true;
                $payload['inline'][] = [
                    'cid' => $contentId,
                    'mime_type' => $mimeType,
                    'filename' => $filename,
                    'body' => base64_encode($body),
                ];
                continue;
            }

            $payload['attachments'][] = [
                'name' => $filename,
                'filebody' => base64_encode($body),
            ];
        }
    }
}
