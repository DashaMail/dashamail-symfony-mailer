<?php

declare(strict_types=1);

namespace DashaMail\SymfonyMailer\Api;

use DashaMail\SymfonyMailer\Exception\ApiException;
use DashaMail\SymfonyMailer\Exception\InvalidResponse;

/**
 * Decodes DashaMail REST v2 envelopes without exposing response bodies in
 * exceptions.
 *
 * @internal
 */
final class Decoder
{
    /**
     * @param array<string, list<string>|string> $headers
     */
    public static function decode(
        int $status,
        string $body,
        array $headers,
        bool $empty,
        bool $binary,
    ): Response {
        $contentType = self::contentType($headers);
        $successful = $status >= 200 && $status < 300;

        if (204 === $status && $empty) {
            return new Response(null, 204, headers: $headers, contentType: $contentType);
        }

        if ($binary && $successful && null !== $contentType && str_starts_with($contentType, 'image/')) {
            if ('' === $body) {
                throw new InvalidResponse('Empty image response.');
            }

            return new Response($body, $status, headers: $headers, contentType: $contentType);
        }

        if ($binary && $successful) {
            throw new InvalidResponse('Expected an image response.');
        }

        if ($successful && 'text/csv' === $contentType) {
            // DashaMail's CSV exports (site-leads and site-visitors with
            // format=csv) are returned verbatim instead of using the JSON
            // envelope.
            return new Response($body, $status, headers: $headers, contentType: $contentType);
        }

        $envelope = json_decode($body, true, 512, \JSON_BIGINT_AS_STRING);
        $isObject = \is_array($envelope) && ! array_is_list($envelope);
        if (! $isObject) {
            if (! $successful) {
                throw new ApiException($status, 0, '', self::retryAfter($headers));
            }

            throw new InvalidResponse('Invalid DashaMail JSON response.');
        }

        $response = $envelope['response'] ?? null;
        $error = $envelope['error'] ?? null;
        $message = \is_array($response) && \is_array($response['msg'] ?? null) ? $response['msg'] : [];

        $code = 0;
        $apiMessage = '';
        $details = [];
        $requiredScope = null;

        if (\is_array($error)) {
            $code = self::intCode($error['code'] ?? 0);
            $apiMessage = \is_string($error['message'] ?? null) ? $error['message'] : '';
            $details = \is_array($error['details'] ?? null) ? $error['details'] : [];
            $requiredScope = self::scope($error);
        } elseif ([] !== $message) {
            $code = self::intCode($message['err_code'] ?? $message['code'] ?? 0);
            $apiMessage = \is_string($message['text'] ?? null)
                ? $message['text']
                : (\is_string($message['message'] ?? null) ? $message['message'] : '');
            $details = \is_array($message['details'] ?? null) ? $message['details'] : [];
            $requiredScope = self::scope($message);
        }

        if ($requiredScope === null && isset($details['required_scope']) && \is_string($details['required_scope'])) {
            $requiredScope = $details['required_scope'];
        }

        if (! $successful || \is_array($error) || 0 !== $code) {
            throw new ApiException(
                $status,
                $code,
                $apiMessage,
                self::retryAfter($headers),
                $requiredScope,
                $details,
            );
        }

        if (! \is_array($response) || ! \array_key_exists('data', $response)) {
            throw new InvalidResponse('Missing DashaMail response payload.');
        }

        $data = $response['data'];
        if ($empty && true !== $data) {
            if (! \is_array($data) || array_is_list($data)) {
                throw new InvalidResponse('The deletion was not confirmed.');
            }
            foreach (['deleted', 'success', 'ok', 'removed'] as $key) {
                if (
                    \array_key_exists($key, $data)
                    && ! \in_array($data[$key], [true, 1, '1', 'true'], true)
                ) {
                    throw new InvalidResponse('The API returned a negative delete acknowledgement.');
                }
            }
        }

        $meta = $response['meta'] ?? $envelope['meta'] ?? [];

        return new Response(
            $data,
            $status,
            \is_array($meta) ? $meta : [],
            $envelope,
            $contentType,
            $headers,
        );
    }

    /**
     * @param array<string, list<string>|string> $headers
     */
    private static function contentType(array $headers): ?string
    {
        $value = self::firstHeader($headers, 'content-type');
        if (null === $value) {
            return null;
        }

        return strtolower(trim(explode(';', $value, 2)[0]));
    }

    /**
     * @param array<string, mixed> $message
     */
    private static function scope(array $message): ?string
    {
        $scope = $message['required_scope'] ?? null;
        if (\is_string($scope) && '' !== $scope) {
            return $scope;
        }

        $details = $message['details'] ?? null;

        return \is_array($details)
            && \is_string($details['required_scope'] ?? null)
            && '' !== $details['required_scope']
            ? $details['required_scope']
            : null;
    }

    private static function intCode(mixed $code): int
    {
        if (\is_int($code)) {
            return $code;
        }
        if (\is_string($code) && ctype_digit($code)) {
            return (int) $code;
        }

        return 0;
    }

    /**
     * @param array<string, list<string>|string> $headers
     */
    private static function retryAfter(array $headers): ?int
    {
        $value = self::firstHeader($headers, 'retry-after');
        if (null === $value || '' === trim($value)) {
            return null;
        }
        $value = trim($value);
        if (ctype_digit($value)) {
            return (int) $value;
        }

        $timestamp = strtotime($value);

        return false === $timestamp ? null : max(0, $timestamp - time());
    }

    /**
     * @param array<string, list<string>|string> $headers
     */
    private static function firstHeader(array $headers, string $name): ?string
    {
        foreach ($headers as $key => $value) {
            if (strtolower((string) $key) !== $name) {
                continue;
            }
            if (\is_array($value)) {
                $value = $value[0] ?? null;
            }

            return \is_string($value) ? $value : null;
        }

        return null;
    }
}
