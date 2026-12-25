<?php

declare(strict_types=1);

namespace DashaMail\SymfonyMailer\Api;

use InvalidArgumentException;

/**
 * A validated REST v2 request, independent of the HTTP client in use.
 *
 * @internal
 */
final class Request
{
    /**
     * Body fields whose OpenAPI type is an array or object but whose wire
     * representation is a JSON-encoded string.
     */
    private const JSON_TEXT_FIELDS = [
        'headers',
        'attachments',
        'inline',
        'batch',
        'fields',
        'esegment',
        'choices',
        'actions',
        'filter',
        'order',
        'lists',
        'campaigns',
        'periods',
        'metrics',
    ];

    /**
     * Fields whose type is a string but which accept an array on the wire for
     * the listed operations. The array is encoded as a JSON string.
     *
     * @var array<string, list<string>>
     */
    private const JSON_TEXT_FIELDS_BY_OPERATION = [
        'create-ab' => ['subject', 'from', 'html', 'time'],
        'update-ab' => ['subject', 'from', 'html', 'time'],
        'create-campaign' => ['list_id'],
        'update-campaign' => ['list_id'],
        'create-automation' => ['list_id'],
    ];

    /**
     * @param array<string, mixed>      $query
     * @param array<string, mixed>|null $body
     */
    private function __construct(
        public readonly string $operation,
        public readonly string $method,
        public readonly string $path,
        public readonly array $query,
        public readonly ?array $body,
        public readonly bool $empty,
    ) {
    }

    /**
     * @param array<string, int|string> $ids
     * @param array<array-key, mixed>   $params
     */
    public static function make(string $operation, array $ids, array $params): self
    {
        $route = Routes::ALL[$operation] ?? throw new InvalidArgumentException('Unknown DashaMail operation.');

        $path = preg_replace_callback(
            '/\{(\w+)\}/',
            static function (array $match) use (&$ids, &$params, $route): string {
                $field = $match[1];
                $id = $ids[$field] ?? null;
                unset($ids[$field]);

                if ((! \is_string($id) && ! \is_int($id)) || \in_array((string) $id, ['', '.', '..'], true)) {
                    throw new InvalidArgumentException("Invalid path parameter {$field}.");
                }

                if (\array_key_exists($field, $params) && (string) $params[$field] !== (string) $id) {
                    throw new InvalidArgumentException("Conflicting path parameter {$field}.");
                }

                if (\in_array($field, $route['query'], true) || \in_array($field, $route['body'], true)) {
                    $params[$field] = $id;
                }

                return rawurlencode((string) $id);
            },
            $route['path'],
        ) ?? throw new InvalidArgumentException('Invalid route path.');

        if ([] !== $ids) {
            throw new InvalidArgumentException('Unexpected path parameter.');
        }

        $query = [];
        $body = [];
        foreach ($params as $key => $value) {
            if (null === $value) {
                continue;
            }
            if (! \is_string($key) || \in_array(strtolower($key), ['api_key', 'authorization'], true)) {
                throw new InvalidArgumentException('Invalid parameter or credential override.');
            }

            $isQuery = \in_array($key, $route['query'], true)
                || ('check-message' === $operation && 'transaction_id' === $key);
            $isMerge = 1 === preg_match('/^merge_[1-9][0-9]*$/D', $key)
                && str_contains(implode(' ', $route['body']), 'merge_1');

            if (! $isQuery && ! $isMerge && ! \in_array($key, $route['body'], true)) {
                throw new InvalidArgumentException("Unknown parameter {$key} for {$operation}.");
            }

            if (
                \in_array($key, $route['required'], true)
                && ! \in_array($key, ['message', 'from_email'], true)
                && \in_array($value, ['', []], true)
            ) {
                throw new InvalidArgumentException("Missing parameter {$key}.");
            }
            if (\in_array($key, $route['flags'], true) && ! \in_array($value, [1, '1', true], true)) {
                throw new InvalidArgumentException("Omit {$key} or supply 1.");
            }
            if (\is_bool($value)) {
                $value = (int) $value;
            }

            if ($isQuery) {
                if (! \is_scalar($value)) {
                    throw new InvalidArgumentException("Expected a scalar query value for {$key}.");
                }
                $query[$key] = $value;
                continue;
            }

            if (\is_array($value)) {
                if (
                    \in_array($key, self::JSON_TEXT_FIELDS, true)
                    || \in_array($key, self::JSON_TEXT_FIELDS_BY_OPERATION[$operation] ?? [], true)
                ) {
                    $value = json_encode(
                        $value,
                        \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES,
                    );
                } elseif ('test-campaign' === $operation && 'email' === $key) {
                    $value = self::emailList($value);
                }
            }
            $body[$key] = $value;
        }

        foreach ($route['required'] as $field) {
            if (! \in_array($field, ['message', 'from_email'], true) || 'send-message' !== $operation) {
                if (\in_array($body[$field] ?? $query[$field] ?? null, [null, '', []], true)) {
                    throw new InvalidArgumentException("Missing parameter {$field}.");
                }
            }
        }

        if ('send-message' === $operation) {
            if ('' === trim((string) ($body['message'] ?? '')) && '' === trim((string) ($body['plain_text'] ?? ''))) {
                throw new InvalidArgumentException('Missing HTML or text body.');
            }
            if (empty($body['from_email'])) {
                $custom = json_decode(
                    \is_string($body['headers'] ?? null) ? $body['headers'] : '{}',
                    true,
                    512,
                    \JSON_THROW_ON_ERROR,
                );
                if (! \is_array($custom) || empty(array_change_key_case($custom)['from'])) {
                    throw new InvalidArgumentException('Missing sender.');
                }
            }
        }

        return new self(
            $operation,
            $route['verb'],
            $path,
            $query,
            'GET' === $route['verb'] || [] === $route['body'] ? null : $body,
            204 === $route['status'],
        );
    }

    /**
     * DashaMail accepts multiple test-campaign recipients either as a
     * comma-separated string or as a list of up to six addresses.
     *
     * @param array<array-key, mixed> $addresses
     */
    private static function emailList(array $addresses): string
    {
        if (! array_is_list($addresses) || [] === $addresses || \count($addresses) > 6) {
            throw new InvalidArgumentException('test-campaign accepts a list of one to six email addresses.');
        }

        $result = [];
        foreach ($addresses as $address) {
            if (
                ! \is_string($address)
                || '' === trim($address)
                || 1 === preg_match('/[\r\n\x00]/', $address)
            ) {
                throw new InvalidArgumentException('Invalid test-campaign email address.');
            }
            $result[] = trim($address);
        }

        return implode(', ', $result);
    }
}
