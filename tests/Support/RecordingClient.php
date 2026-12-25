<?php

declare(strict_types=1);

namespace DashaMail\SymfonyMailer\Tests\Support;

use DashaMail\SymfonyMailer\Api\Response;
use DashaMail\SymfonyMailer\DashaMailClientInterface;

/**
 * @internal
 */
final class RecordingClient implements DashaMailClientInterface
{
    /** @var list<array<string, mixed>> */
    public array $messages = [];

    public ?\Throwable $error = null;

    public ?Response $response = null;

    public function send(array $message): Response
    {
        $this->messages[] = $message;
        if (null !== $this->error) {
            throw $this->error;
        }

        return $this->response ?? new Response(['transaction_id' => 'tx-1'], 201);
    }

    public function getBaseUri(): string
    {
        return 'https://api.dashamail.com/v2';
    }
}
