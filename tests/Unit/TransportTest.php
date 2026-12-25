<?php

declare(strict_types=1);

namespace DashaMail\SymfonyMailer\Tests\Unit;

use DashaMail\SymfonyMailer\Api\Response;
use DashaMail\SymfonyMailer\DashaMailClientInterface;
use DashaMail\SymfonyMailer\Exception\ApiException;
use DashaMail\SymfonyMailer\Exception\ConnectionException;
use DashaMail\SymfonyMailer\Exception\DashaMailTransportException;
use DashaMail\SymfonyMailer\Exception\InvalidResponse;
use DashaMail\SymfonyMailer\Transport\DashaMailTransport;
use DashaMail\SymfonyMailer\Tests\Support\RecordingClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

final class TransportTest extends TestCase
{
    public function test_symfony_mailer_sends_and_exposes_the_transaction_id(): void
    {
        $client = new RecordingClient();
        $transport = new DashaMailTransport($client);
        $email = (new Email())
            ->from('sender@example.org')
            ->to('reader@example.org')
            ->subject('Hello')
            ->text('Plain body');

        (new Mailer($transport))->send($email);
        $sent = $transport->send($email);

        $this->assertNotNull($sent);
        $this->assertSame('tx-1', $sent->getMessageId());
        $this->assertCount(2, $client->messages);
        $this->assertSame('reader@example.org', $client->messages[0]['to']);
        $this->assertSame('Plain body', $client->messages[0]['plain_text']);
        $this->assertStringNotContainsString('test-key', (string) $transport);
        $this->assertStringNotContainsString('test-key', $sent->getDebug());
    }

    public function test_api_error_is_a_symfony_transport_exception_with_the_api_error_as_previous(): void
    {
        $client = new RecordingClient();
        $client->error = new ApiException(422, 30, 'invalid recipient');
        $transport = new DashaMailTransport($client);

        try {
            $transport->send(self::email());
            $this->fail('The API error was lost.');
        } catch (TransportExceptionInterface $error) {
            $this->assertInstanceOf(DashaMailTransportException::class, $error);
            $this->assertSame(30, $error->getCode());
            $this->assertInstanceOf(ApiException::class, $error->getPrevious());
            $this->assertStringContainsString('422', $error->getMessage());
            $this->assertStringNotContainsString('invalid recipient', $error->getMessage());
        }
    }

    public function test_connection_failure_and_invalid_response_are_transport_failures(): void
    {
        $client = new RecordingClient();
        $client->error = new ConnectionException('network down');
        $transport = new DashaMailTransport($client);

        try {
            $transport->send(self::email());
            $this->fail('The connection failure was lost.');
        } catch (DashaMailTransportException $error) {
            $this->assertInstanceOf(ConnectionException::class, $error->getPrevious());
        }

        $client = new RecordingClient();
        $client->response = new Response([]);
        $transport = new DashaMailTransport($client);

        try {
            $transport->send(self::email());
            $this->fail('The missing transaction ID was accepted.');
        } catch (DashaMailTransportException $error) {
            $this->assertInstanceOf(InvalidResponse::class, $error->getPrevious());
        }
    }

    public function test_transport_failure_can_trigger_symfony_failover(): void
    {
        $client = new RecordingClient();
        $client->error = new ApiException(503, 32, 'temporary');
        $primary = new DashaMailTransport($client);
        $fallback = new RecordingTransport();

        $sent = (new \Symfony\Component\Mailer\Transport\FailoverTransport([$primary, $fallback]))
            ->send(self::email());

        $this->assertNotNull($sent);
        $this->assertSame(1, $fallback->sent);
    }

    public function test_payload_validation_failure_is_a_transport_failure_and_can_failover(): void
    {
        $client = new RecordingClient();
        $primary = new DashaMailTransport($client);
        $email = (new Email())
            ->from('one@example.org')
            ->addFrom('two@example.org')
            ->to('reader@example.org')
            ->text('body');

        try {
            $primary->send($email);
            $this->fail('The invalid payload was accepted.');
        } catch (DashaMailTransportException $error) {
            $this->assertInstanceOf(\InvalidArgumentException::class, $error->getPrevious());
        }

        $fallback = new RecordingTransport();
        $sent = (new \Symfony\Component\Mailer\Transport\FailoverTransport([$primary, $fallback]))->send($email);

        $this->assertNotNull($sent);
        $this->assertSame(1, $fallback->sent);
        $this->assertSame([], $client->messages);
    }

    public function test_non_message_raw_message_is_rejected(): void
    {
        $transport = new DashaMailTransport(new RecordingClient());
        $envelope = new Envelope(
            new Address('sender@example.org'),
            [new Address('reader@example.org')],
        );

        $this->expectException(\Symfony\Component\Mailer\Exception\TransportException::class);
        $transport->send(new RawMessage('Subject: raw'), $envelope);
    }

    private static function email(): Email
    {
        return (new Email())
            ->from('sender@example.org')
            ->to('reader@example.org')
            ->text('body');
    }
}

/**
 * @internal
 */
final class RecordingTransport implements \Symfony\Component\Mailer\Transport\TransportInterface
{
    public int $sent = 0;

    public function send(RawMessage $message, ?Envelope $envelope = null): ?\Symfony\Component\Mailer\SentMessage
    {
        ++$this->sent;

        return new \Symfony\Component\Mailer\SentMessage(
            $message,
            $envelope ?? Envelope::create($message),
        );
    }

    public function __toString(): string
    {
        return 'recording://';
    }
}
