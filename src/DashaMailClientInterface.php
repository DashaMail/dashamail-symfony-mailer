<?php

declare(strict_types=1);

namespace DashaMail\SymfonyMailer;

use DashaMail\SymfonyMailer\Api\Response;

/**
 * The part of the client used by the Symfony Mailer transport.
 *
 * DashaMailClient implements the complete REST API v2 surface.
 */
interface DashaMailClientInterface
{
    /**
     * @param array<string, mixed> $message
     */
    public function send(array $message): Response;

    public function getBaseUri(): string;
}
