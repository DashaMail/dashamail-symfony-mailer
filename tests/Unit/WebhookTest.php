<?php

declare(strict_types=1);

namespace DashaMail\SymfonyMailer\Tests\Unit;

use DashaMail\SymfonyMailer\RemoteEvent\DashaMailPayloadConverter;
use DashaMail\SymfonyMailer\Webhook\DashaMailRequestParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RemoteEvent\Event\Mailer\MailerDeliveryEvent;
use Symfony\Component\RemoteEvent\Event\Mailer\MailerEngagementEvent;
use Symfony\Component\RemoteEvent\Exception\ParseException;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Webhook\Exception\RejectWebhookException;

final class WebhookTest extends TestCase
{
    private const SECRET = 'fixture-webhook-key';

    private function parser(): DashaMailRequestParser
    {
        return new DashaMailRequestParser(new DashaMailPayloadConverter());
    }

    /**
     * @param array<string, string> $overrides
     *
     * @return array<string, string>
     */
    private function fields(array $overrides = [], string $signingKey = self::SECRET): array
    {
        return $overrides + [
            'event' => 'delivered',
            'email' => 'client@example.org',
            'message_id' => 'receipt-1',
            'event_time' => '2026-03-01 11:15:00',
            'secret' => md5('client@example.org'.'receipt-1'.$signingKey),
            'custom_vars' => '{"order_id":42}',
            'campaign_id' => 'order-paid',
        ];
    }

    public function test_a_valid_json_webhook_becomes_a_symfony_delivery_event(): void
    {
        $request = Request::create(
            '/webhook',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode($this->fields(), \JSON_THROW_ON_ERROR),
        );

        $event = $this->parser()->parse($request, self::SECRET);

        $this->assertInstanceOf(MailerDeliveryEvent::class, $event);
        $this->assertSame(MailerDeliveryEvent::DELIVERED, $event->getName());
        $this->assertSame('client@example.org', $event->getRecipientEmail());
        $this->assertSame('2026-03-01 11:15:00 +03:00', $event->getDate()->format('Y-m-d H:i:s P'));
        $this->assertSame(['order-paid'], $event->getTags());
        $this->assertSame(['order_id' => 42], $event->getMetadata());
        $this->assertArrayNotHasKey('secret', $event->getPayload());
        $this->assertSame('receipt-1', $event->getPayload()['message_id']);
        $this->assertStringStartsWith('dashamail-', $event->getId());
    }

    public function test_a_valid_form_encoded_webhook_is_supported(): void
    {
        $request = Request::create('/webhook', 'POST', $this->fields());

        $event = $this->parser()->parse($request, self::SECRET);

        $this->assertInstanceOf(MailerDeliveryEvent::class, $event);
        $this->assertSame(MailerDeliveryEvent::DELIVERED, $event->getName());
    }

    public function test_the_signature_is_case_insensitive_and_checked_constant_time(): void
    {
        $fields = $this->fields();
        $fields['secret'] = strtoupper($fields['secret']);
        $request = Request::create('/webhook', 'POST', $fields);

        $this->assertInstanceOf(RemoteEvent::class, $this->parser()->parse($request, self::SECRET));
    }

    public function test_an_invalid_signature_is_rejected_with_403(): void
    {
        $request = Request::create('/webhook', 'POST', $this->fields([], 'another-key'));

        try {
            $this->parser()->parse($request, self::SECRET);
            $this->fail('The invalid signature was accepted.');
        } catch (RejectWebhookException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
    }

    public function test_malformed_signature_fields_are_rejected_with_403(): void
    {
        foreach ([
            ['secret' => ['array']],
            ['secret' => null],
            ['email' => ['a@example.org']],
            ['message_id' => 123],
        ] as $override) {
            $request = Request::create('/webhook', 'POST', array_replace($this->fields(), $override));
            try {
                $this->parser()->parse($request, self::SECRET);
                $this->fail('Malformed signature fields accepted.');
            } catch (RejectWebhookException $error) {
                $this->assertSame(403, $error->getStatusCode());
            }
        }
    }

    public function test_an_empty_configured_secret_fails_loudly_instead_of_accepting_requests(): void
    {
        $request = Request::create('/webhook', 'POST', $this->fields());

        $this->expectException(\LogicException::class);
        $this->parser()->parse($request, '');
    }

    public function test_a_malformed_payload_is_rejected_without_throwing_an_unhandled_error(): void
    {
        $request = Request::create(
            '/webhook',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            '{"event":',
        );

        $this->expectException(RejectWebhookException::class);
        $this->parser()->parse($request, self::SECRET);
    }

    public function test_a_get_request_does_not_match_the_parser(): void
    {
        $this->expectException(RejectWebhookException::class);
        $this->parser()->parse(Request::create('/webhook', 'GET'), self::SECRET);
    }

    public function test_successful_response_is_200(): void
    {
        $this->assertSame(200, $this->parser()->createSuccessfulResponse()->getStatusCode());
    }

    /**
     * @return iterable<string, array{string, class-string, string, array<string, string>}>
     */
    public static function eventTypes(): iterable
    {
        yield 'sent' => ['sent', MailerDeliveryEvent::class, MailerDeliveryEvent::RECEIVED, []];
        yield 'delivered' => ['delivered', MailerDeliveryEvent::class, MailerDeliveryEvent::DELIVERED, []];
        yield 'dropped' => ['dropped', MailerDeliveryEvent::class, MailerDeliveryEvent::DROPPED, []];
        yield 'hard bounce' => ['bounced', MailerDeliveryEvent::class, MailerDeliveryEvent::BOUNCE, ['bounce_category' => 'hrd']];
        yield 'soft bounce' => ['bounced', MailerDeliveryEvent::class, MailerDeliveryEvent::DEFERRED, ['bounce_category' => 'sft']];
        yield 'opened' => ['opened', MailerEngagementEvent::class, MailerEngagementEvent::OPEN, []];
        yield 'clicked' => ['clicked', MailerEngagementEvent::class, MailerEngagementEvent::CLICK, []];
        yield 'complained' => ['complained', MailerEngagementEvent::class, MailerEngagementEvent::SPAM, []];
        yield 'unsubscribed' => ['unsubscribed', MailerEngagementEvent::class, MailerEngagementEvent::UNSUBSCRIBE, []];
    }

    /**
     * @param class-string<RemoteEvent> $class
     * @param array<string, string>     $extra
     */
    #[DataProvider('eventTypes')]
    public function test_known_events_map_to_symfony_mailer_events(
        string $type,
        string $class,
        string $expectedName,
        array $extra,
    ): void {
        $event = (new DashaMailPayloadConverter())->convert(
            $this->withoutSecret(['event' => $type] + $extra),
        );

        $this->assertInstanceOf($class, $event);
        $this->assertSame($expectedName, $event->getName());
    }

    public function test_bounce_reason_is_preserved(): void
    {
        $event = (new DashaMailPayloadConverter())->convert($this->withoutSecret([
            'event' => 'bounced',
            'description' => 'Mailbox unavailable',
            'bounce_code' => '5.1.1',
        ]));

        $this->assertInstanceOf(MailerDeliveryEvent::class, $event);
        $this->assertStringContainsString('Mailbox unavailable', $event->getReason());
        $this->assertStringContainsString('5.1.1', $event->getReason());
    }

    public function test_an_unknown_authentic_event_is_preserved_as_a_generic_remote_event(): void
    {
        $event = $this->parser()->parse(
            Request::create('/webhook', 'POST', $this->fields(['event' => 'future_event'])),
            self::SECRET,
        );

        $this->assertInstanceOf(RemoteEvent::class, $event);
        $this->assertSame('dashamail.future_event', $event->getName());
        $this->assertSame('future_event', $event->getPayload()['event']);
    }

    public function test_custom_vars_accept_an_object_or_array_and_reject_scalar_json(): void
    {
        $converter = new DashaMailPayloadConverter();
        $event = $converter->convert($this->withoutSecret(['custom_vars' => '[1,2,3]']));
        $this->assertSame([1, 2, 3], $event->getMetadata());

        $event = $converter->convert($this->withoutSecret(['custom_vars' => ['a' => 'b']]));
        $this->assertSame(['a' => 'b'], $event->getMetadata());

        $this->expectException(ParseException::class);
        $converter->convert($this->withoutSecret(['custom_vars' => '"scalar"']));
    }

    public function test_invalid_custom_vars_json_and_dates_are_rejected(): void
    {
        $converter = new DashaMailPayloadConverter();

        foreach ([
            ['custom_vars' => '{'],
            ['event_time' => '2026-02-30 10:00:00'],
            ['event_time' => 'not-a-date'],
            ['event' => ''],
            ['email' => ''],
            ['message_id' => ''],
        ] as $override) {
            try {
                $converter->convert($this->withoutSecret($override));
                $this->fail('Invalid webhook payload accepted.');
            } catch (ParseException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_event_id_is_stable_and_distinguishes_events_clicks_and_recipients(): void
    {
        $converter = new DashaMailPayloadConverter();
        $base = $this->withoutSecret([]);
        $a = $converter->convert($base)->getId();
        $b = $converter->convert($base)->getId();
        $this->assertSame($a, $b);
        $this->assertNotSame($a, $converter->convert(['event' => 'opened'] + $base)->getId());
        $this->assertNotSame($a, $converter->convert(['url' => 'https://one.example'] + $base)->getId());
        $this->assertNotSame($a, $converter->convert(['email' => 'other@example.org'] + $base)->getId());
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function withoutSecret(array $overrides = []): array
    {
        $fields = $this->fields();
        unset($fields['secret']);

        return $overrides + $fields;
    }
}
