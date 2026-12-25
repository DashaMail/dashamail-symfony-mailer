<?php

declare(strict_types=1);

namespace DashaMail\SymfonyMailer\Tests\Unit;

use DashaMail\SymfonyMailer\DashaMailClient;
use DashaMail\SymfonyMailer\Transport\DashaMailTransport;
use DashaMail\SymfonyMailer\Transport\DashaMailTransportFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Exception\IncompleteDsnException;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\Exception\UnsupportedSchemeException;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mime\Email;

final class TransportFactoryTest extends TestCase
{
    public function test_default_dsn_creates_the_api_transport_without_leaking_the_key(): void
    {
        $factory = new DashaMailTransportFactory(null, new MockHttpClient(), null);
        $transport = $factory->create(Dsn::fromString('dashamail+api://test-key@default'));

        $this->assertInstanceOf(DashaMailTransport::class, $transport);
        $this->assertSame(DashaMailClient::BASE_URI, $transport->client()->getBaseUri());
        $this->assertSame('dashamail+api://api.dashamail.com/v2', (string) $transport);
        $this->assertStringNotContainsString('test-key', (string) $transport);
    }

    public function test_dashamail_scheme_is_an_alias_and_encoded_keys_are_decoded(): void
    {
        $factory = new DashaMailTransportFactory(null, new MockHttpClient(), null);

        $this->assertTrue($factory->supports(Dsn::fromString('dashamail://abc%2Bkey@default')));
        $this->assertTrue($factory->supports(Dsn::fromString('dashamail+api://key@default')));
        $this->assertFalse($factory->supports(Dsn::fromString('smtp://key@default')));

        $dsn = Dsn::fromString('dashamail://abc%2Bkey@default');
        $transport = $factory->create($dsn);
        $this->assertSame(DashaMailClient::BASE_URI, $transport->client()->getBaseUri());
        $this->assertStringNotContainsString('abc+key', (string) $transport);
    }

    public function test_custom_host_and_port_build_an_https_v2_endpoint(): void
    {
        $transport = (new DashaMailTransportFactory(null, new MockHttpClient(), null))
            ->create(Dsn::fromString('dashamail+api://key@mail.example.test:8443'));

        $this->assertSame('https://mail.example.test:8443/v2', $transport->client()->getBaseUri());
    }

    public function test_a_port_on_the_default_host_is_not_silently_ignored(): void
    {
        $transport = (new DashaMailTransportFactory(null, new MockHttpClient(), null))
            ->create(Dsn::fromString('dashamail+api://key@default:8443'));

        $this->assertSame('https://api.dashamail.com:8443/v2', $transport->client()->getBaseUri());
    }

    public function test_base_uri_option_overrides_the_host_and_allows_loopback_http(): void
    {
        $transport = (new DashaMailTransportFactory(null, new MockHttpClient(), null))
            ->create(new Dsn(
                'dashamail+api',
                'default',
                'key',
                null,
                null,
                ['base_uri' => 'http://127.0.0.1:9999/v2'],
            ));

        $this->assertSame('http://127.0.0.1:9999/v2', $transport->client()->getBaseUri());
    }

    public function test_client_timeout_limit_and_read_retry_options_are_applied(): void
    {
        $calls = 0;
        $http = new MockHttpClient(function () use (&$calls): MockResponse {
            ++$calls;
            if (1 === $calls) {
                return new MockResponse(
                    '{"error":{"code":32,"message":"busy"}}',
                    [
                        'http_code' => 503,
                        'response_headers' => ['Content-Type: application/json', 'Retry-After: 0'],
                    ],
                );
            }

            return new MockResponse(
                '{"response":{"data":[]}}',
                ['http_code' => 200, 'response_headers' => ['Content-Type: application/json']],
            );
        });

        $transport = (new DashaMailTransportFactory(null, $http, null))->create(new Dsn(
            'dashamail+api',
            'default',
            'key',
            null,
            null,
            ['timeout' => '45', 'connect_timeout' => '3', 'read_retries' => '1'],
        ));

        $this->assertSame([], $transport->client()->getLists()->data);
        $this->assertSame(2, $calls);
    }

    public function test_writes_are_not_retried_at_the_configured_level(): void
    {
        $calls = 0;
        $http = new MockHttpClient(function () use (&$calls): MockResponse {
            ++$calls;

            return new MockResponse(
                '{"error":{"code":32,"message":"busy"}}',
                ['http_code' => 503, 'response_headers' => ['Content-Type: application/json']],
            );
        });
        $transport = (new DashaMailTransportFactory(null, $http, null))->create(new Dsn(
            'dashamail+api',
            'default',
            'key',
            null,
            null,
            ['read_retries' => '3'],
        ));

        try {
            $transport->send(
                (new Email())->from('sender@example.org')->to('reader@example.org')->text('body'),
            );
            $this->fail('A failed send was retried.');
        } catch (\Symfony\Component\Mailer\Exception\TransportExceptionInterface) {
            $this->assertSame(1, $calls);
        }
    }

    public function test_missing_credentials_are_rejected(): void
    {
        $this->expectException(IncompleteDsnException::class);
        (new DashaMailTransportFactory(null, new MockHttpClient(), null))
            ->create(Dsn::fromString('dashamail+api://default'));
    }

    public function test_a_dsn_password_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new DashaMailTransportFactory(null, new MockHttpClient(), null))
            ->create(Dsn::fromString('dashamail+api://key:unused@default'));
    }

    public function test_invalid_numeric_options_are_rejected(): void
    {
        foreach ([
            new Dsn('dashamail+api', 'default', 'key', null, null, ['timeout' => '0']),
            new Dsn('dashamail+api', 'default', 'key', null, null, ['connect_timeout' => 'two']),
            new Dsn('dashamail+api', 'default', 'key', null, null, ['read_retries' => '4']),
            new Dsn('dashamail+api', 'default', 'key', null, null, ['read_retries' => '-1']),
            new Dsn('dashamail+api', 'default', 'key', null, null, ['timeout' => ['1']]),
        ] as $dsn) {
            try {
                (new DashaMailTransportFactory(null, new MockHttpClient(), null))->create($dsn);
                $this->fail('Invalid DSN option accepted.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_invalid_base_uri_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new DashaMailTransportFactory(null, new MockHttpClient(), null))->create(new Dsn(
            'dashamail+api',
            'default',
            'key',
            null,
            null,
            ['base_uri' => 'http://api.dashamail.com/v2'],
        ));
    }

    public function test_unsupported_scheme_gets_symfony_unsupported_scheme_exception(): void
    {
        $this->expectException(UnsupportedSchemeException::class);
        (new DashaMailTransportFactory(null, new MockHttpClient(), null))
            ->create(Dsn::fromString('smtp://user:pass@default'));
    }
}
