<?php

declare(strict_types=1);

namespace DashaMail\SymfonyMailer\Transport;

use DashaMail\SymfonyMailer\DashaMailClientInterface;
use DashaMail\SymfonyMailer\Exception\ApiException;
use DashaMail\SymfonyMailer\Exception\ConnectionException;
use DashaMail\SymfonyMailer\Exception\DashaMailTransportException;
use DashaMail\SymfonyMailer\Exception\InvalidResponse;
use DashaMail\SymfonyMailer\Mime\PayloadFactory;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\MessageConverter;

/**
 * Sends Symfony Email messages through DashaMail's transactional REST API v2.
 */
final class DashaMailTransport extends AbstractTransport
{
    public function __construct(
        private readonly DashaMailClientInterface $client,
        ?EventDispatcherInterface $dispatcher = null,
        ?LoggerInterface $logger = null,
    ) {
        parent::__construct($dispatcher, $logger);
    }

    public function client(): DashaMailClientInterface
    {
        return $this->client;
    }

    public function __toString(): string
    {
        return 'dashamail+api://'.preg_replace(
            '~^https?://~i',
            '',
            $this->client->getBaseUri(),
        );
    }

    protected function doSend(SentMessage $message): void
    {
        $original = $message->getOriginalMessage();
        if (! $original instanceof Message) {
            throw new TransportException('DashaMail requires a structured MIME message.');
        }

        try {
            $email = MessageConverter::toEmail($original);
        } catch (\Throwable $error) {
            throw new TransportException(
                'Unable to convert the Symfony email into a structured MIME message.',
                0,
                $error,
            );
        }

        try {
            $payload = (new PayloadFactory())->make($email, $message->getEnvelope());
            $result = $this->client->send($payload);
            $message->setMessageId($result->transactionId());
        } catch (ApiException $error) {
            throw new DashaMailTransportException(
                "DashaMail rejected the message (HTTP {$error->status}, API code {$error->apiCode}).",
                $error,
            );
        } catch (ConnectionException $error) {
            throw new DashaMailTransportException(
                'DashaMail could not be reached. Check the original message ID before retrying a send.',
                $error,
            );
        } catch (InvalidResponse $error) {
            throw new DashaMailTransportException(
                'DashaMail returned an invalid response. Check the original message ID before retrying a send.',
                $error,
            );
        } catch (\InvalidArgumentException|\JsonException $error) {
            throw new DashaMailTransportException(
                'DashaMail cannot send this message: '.$error->getMessage(),
                $error,
            );
        }
    }
}
