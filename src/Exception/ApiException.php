<?php

declare(strict_types=1);

namespace DashaMail\SymfonyMailer\Exception;

use RuntimeException;

/**
 * A structured error returned by the DashaMail API.
 *
 * The HTTP status is often less precise than the DashaMail code, so both are
 * exposed. Details may contain user data and should not be logged blindly.
 */
final class ApiException extends RuntimeException
{
    /**
     * @param array<string, mixed> $details
     */
    public function __construct(
        public readonly int $status,
        public readonly int $apiCode,
        public readonly string $apiMessage = '',
        public readonly ?int $retryAfter = null,
        public readonly ?string $requiredScope = null,
        #[\SensitiveParameter]
        public readonly array $details = [],
    ) {
        $message = "DashaMail REST API v2: HTTP {$status}, API code {$apiCode}";

        parent::__construct($message, $apiCode);
    }

    public function getApiMessage(): string
    {
        return $this->apiMessage;
    }

    /**
     * Whether the server status is transient. This does not make a write safe
     * to repeat: a timed-out or failed request may already have been accepted.
     */
    public function isRetryable(): bool
    {
        return \in_array($this->status, [408, 429], true) || $this->status >= 500;
    }
}
