<?php

declare(strict_types=1);

namespace DashaMail\SymfonyMailer\Api;

use DashaMail\SymfonyMailer\Exception\InvalidResponse;

/**
 * A decoded REST v2 envelope.
 *
 * The raw envelope and data may contain subscriber addresses or message
 * contents. Do not log them as a whole.
 */
final class Response
{
    /**
     * @param array<string, mixed>              $meta
     * @param array<string, mixed>              $raw
     * @param array<string, list<string>|string> $headers
     */
    public function __construct(
        public readonly mixed $data,
        public readonly int $status = 200,
        public readonly array $meta = [],
        public readonly array $raw = [],
        public readonly ?string $contentType = null,
        public readonly array $headers = [],
    ) {
    }

    public function transactionId(): string
    {
        $id = \is_array($this->data) ? ($this->data['transaction_id'] ?? null) : null;

        if (
            (! \is_string($id) && ! \is_int($id))
            || '' === trim((string) $id)
            || 1 === preg_match('/[\r\n]/', (string) $id)
        ) {
            throw new InvalidResponse(
                'Missing transaction_id. Check the original message_id before submitting the message again.',
            );
        }

        return (string) $id;
    }

    /**
     * Accepted and rejected rows can coexist in one successful batch response.
     *
     * @return list<mixed>
     */
    public function acceptedMembers(): array
    {
        $members = \is_array($this->data) ? ($this->data['members'] ?? []) : [];
        if (\is_string($members)) {
            if ('' === $members) {
                $members = [];
            } else {
                try {
                    $members = json_decode($members, true, 512, \JSON_THROW_ON_ERROR | \JSON_BIGINT_AS_STRING);
                } catch (\JsonException $error) {
                    throw new InvalidResponse('Invalid batch members JSON.', 0, $error);
                }
            }
        }
        if (! \is_array($members) || ! array_is_list($members)) {
            throw new InvalidResponse('Invalid batch members.');
        }

        return $members;
    }

    /**
     * Counters returned alongside accepted rows, for example `fake_count`.
     *
     * @return array<string, int>
     */
    public function rejectionCounts(): array
    {
        $result = [];
        $data = \is_array($this->data) ? $this->data : [];
        foreach ($data as $field => $value) {
            if (\is_string($field) && str_ends_with($field, '_count') && is_numeric($value)) {
                $result[$field] = (int) $value;
            }
        }

        return $result;
    }
}
