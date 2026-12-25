<?php

declare(strict_types=1);

namespace DashaMail\SymfonyMailer\Exception;

use Symfony\Component\Mailer\Exception\TransportException;

/**
 * A transport failure that can participate in Symfony Mailer failover.
 *
 * The original ApiException, ConnectionException, InvalidResponse or a
 * payload-validation exception is available through getPrevious(). No API key
 * or message content is included in the exception text.
 */
final class DashaMailTransportException extends TransportException
{
    public function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(
            $message,
            $previous instanceof ApiException ? $previous->apiCode : 0,
            $previous,
        );
    }
}
