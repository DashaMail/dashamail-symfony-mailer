<?php

declare(strict_types=1);

namespace DashaMail\SymfonyMailer\RemoteEvent;

use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\RemoteEvent\Event\Mailer\AbstractMailerEvent;
use Symfony\Component\RemoteEvent\Event\Mailer\MailerDeliveryEvent;
use Symfony\Component\RemoteEvent\Event\Mailer\MailerEngagementEvent;
use Symfony\Component\RemoteEvent\Exception\ParseException;
use Symfony\Component\RemoteEvent\PayloadConverterInterface;
use Symfony\Component\RemoteEvent\RemoteEvent;

/**
 * Converts a DashaMail transactional webhook into Symfony RemoteEvent objects.
 *
 * Known events use the standard mailer event names. An authentic event with a
 * new type is preserved as a generic `dashamail.<type>` RemoteEvent.
 */
final class DashaMailPayloadConverter implements PayloadConverterInterface
{
    private const EVENT_DATE_FORMAT = '!Y-m-d H:i:s';

    public function __construct(
        private readonly string $timezone = 'Europe/Moscow',
    ) {
        try {
            new DateTimeZone($this->timezone);
        } catch (\Exception $error) {
            throw new \InvalidArgumentException('Invalid DashaMail webhook timezone.', 0, $error);
        }
    }

    /**
     * @param array<mixed> $payload
     */
    public function convert(array $payload): RemoteEvent
    {
        $type = strtolower(self::requireString($payload, 'event'));
        $recipient = trim(self::requireString($payload, 'email'));
        $messageId = self::requireString($payload, 'message_id');
        $eventTime = self::requireString($payload, 'event_time');
        $date = $this->date($eventTime);
        $id = self::eventId($type, $messageId, $recipient, $eventTime, $payload);

        $event = match ($type) {
            'sent' => new MailerDeliveryEvent(MailerDeliveryEvent::RECEIVED, $id, $payload),
            'delivered' => new MailerDeliveryEvent(MailerDeliveryEvent::DELIVERED, $id, $payload),
            'dropped' => new MailerDeliveryEvent(MailerDeliveryEvent::DROPPED, $id, $payload),
            'bounced' => new MailerDeliveryEvent(self::bounceName($payload), $id, $payload),
            'opened' => new MailerEngagementEvent(MailerEngagementEvent::OPEN, $id, $payload),
            'clicked' => new MailerEngagementEvent(MailerEngagementEvent::CLICK, $id, $payload),
            'complained' => new MailerEngagementEvent(MailerEngagementEvent::SPAM, $id, $payload),
            'unsubscribed' => new MailerEngagementEvent(MailerEngagementEvent::UNSUBSCRIBE, $id, $payload),
            default => new RemoteEvent(self::genericName($type), $id, $payload),
        };

        if (! $event instanceof AbstractMailerEvent) {
            return $event;
        }

        $event->setRecipientEmail($recipient);
        $event->setDate($date);
        $event->setMetadata(self::metadata($payload));

        $tag = $payload['campaign_id'] ?? null;
        if (\is_string($tag) && '' !== trim($tag)) {
            $event->setTags([trim($tag)]);
        } elseif (\is_int($tag)) {
            $event->setTags([(string) $tag]);
        }

        if ($event instanceof MailerDeliveryEvent) {
            $event->setReason(self::deliveryReason($payload));
        }

        return $event;
    }

    /**
     * @param array<mixed> $payload
     */
    private static function bounceName(array $payload): string
    {
        $category = $payload['bounce_category'] ?? null;

        return \is_string($category) && 'sft' === strtolower(trim($category))
            ? MailerDeliveryEvent::DEFERRED
            : MailerDeliveryEvent::BOUNCE;
    }

    /**
     * @param array<mixed> $payload
     */
    private static function deliveryReason(array $payload): string
    {
        $parts = [];
        foreach (['description', 'error', 'reason', 'bounce_reason', 'code', 'bounce_code'] as $field) {
            $value = $payload[$field] ?? null;
            if (\is_scalar($value) && '' !== trim((string) $value)) {
                $parts[] = trim((string) $value);
            }
        }

        return implode(' | ', array_values(array_unique($parts)));
    }

    /**
     * DashaMail webhook timestamps have no offset and use Moscow time.
     */
    private function date(string $value): DateTimeImmutable
    {
        try {
            $date = DateTimeImmutable::createFromFormat(
                self::EVENT_DATE_FORMAT,
                $value,
                new DateTimeZone($this->timezone),
            );
        } catch (\ValueError $error) {
            throw new ParseException('Invalid DashaMail event date.', 0, $error);
        }

        if (false === $date || $date->format('Y-m-d H:i:s') !== $value) {
            throw new ParseException('Invalid DashaMail event date.');
        }

        return $date;
    }

    /**
     * @param array<mixed> $payload
     *
     * @return array<mixed>
     */
    private static function metadata(array $payload): array
    {
        $variables = $payload['custom_vars'] ?? null;
        if (null === $variables || '' === $variables) {
            return [];
        }
        if (\is_array($variables)) {
            return $variables;
        }
        if (! \is_string($variables)) {
            throw new ParseException('The DashaMail "custom_vars" field must be a JSON object or array.');
        }

        try {
            $decoded = json_decode($variables, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new ParseException('The DashaMail "custom_vars" field contains invalid JSON.', 0, $error);
        }
        if (! \is_array($decoded)) {
            throw new ParseException('The DashaMail "custom_vars" field must decode to an object or array.');
        }

        return $decoded;
    }

    /**
     * @param array<mixed> $payload
     */
    private static function eventId(
        string $type,
        string $messageId,
        string $recipient,
        string $eventTime,
        array $payload,
    ): string {
        $parts = [
            $type,
            $messageId,
            $recipient,
            $eventTime,
            \is_scalar($payload['url'] ?? null) ? (string) $payload['url'] : '',
            \is_scalar($payload['code'] ?? null) ? (string) $payload['code'] : '',
        ];

        return 'dashamail-'.hash('sha256', implode("\0", $parts));
    }

    private static function genericName(string $type): string
    {
        if ('' === $type || 1 !== preg_match('/^[a-z0-9_]+$/D', $type)) {
            throw new ParseException('Invalid DashaMail event type.');
        }

        return 'dashamail.'.$type;
    }

    /**
     * @param array<mixed> $payload
     */
    private static function requireString(array $payload, string $field): string
    {
        $value = $payload[$field] ?? null;
        if (! \is_string($value) || '' === trim($value)) {
            throw new ParseException("The DashaMail webhook field \"{$field}\" is missing or invalid.");
        }

        return $value;
    }
}
