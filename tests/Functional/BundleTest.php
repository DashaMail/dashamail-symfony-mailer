<?php

declare(strict_types=1);

namespace DashaMail\SymfonyMailer\Tests\Functional;

use DashaMail\SymfonyMailer\DashaMailBundle;
use DashaMail\SymfonyMailer\DashaMailClient;
use DashaMail\SymfonyMailer\RemoteEvent\DashaMailPayloadConverter;
use DashaMail\SymfonyMailer\Tests\Support\BundleServicesConsumer;
use DashaMail\SymfonyMailer\Tests\Support\TestHttpClientFactory;
use DashaMail\SymfonyMailer\Transport\DashaMailTransport;
use DashaMail\SymfonyMailer\Transport\DashaMailTransportFactory;
use DashaMail\SymfonyMailer\Webhook\DashaMailRequestParser;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mime\Email;

final class BundleTest extends TestCase
{
    private ?TestKernel $kernel = null;

    protected function setUp(): void
    {
        TestHttpClientFactory::reset();
        parent::setUp();
    }

    protected function tearDown(): void
    {
        if (null !== $this->kernel) {
            $this->kernel->shutdown();
            $this->removeDirectory(dirname($this->kernel->getCacheDir()));
            $this->kernel = null;
        }
        parent::tearDown();
    }

    public function test_bundle_registers_the_client_transport_factory_and_webhook_services(): void
    {
        $consumer = $this->services();

        $client = $consumer->client;
        $this->assertInstanceOf(DashaMailClient::class, $client);
        $this->assertSame($client, $consumer->clientInterface);
        $this->assertSame(DashaMailClient::BASE_URI, $client->getBaseUri());

        $factory = $consumer->transportFactory;
        $this->assertInstanceOf(DashaMailTransportFactory::class, $factory);
        $this->assertTrue($factory->supports(Dsn::fromString('dashamail+api://test-key@default')));
        $this->assertInstanceOf(
            DashaMailTransport::class,
            $factory->create(Dsn::fromString('dashamail+api://test-key@default')),
        );

        $this->assertInstanceOf(DashaMailRequestParser::class, $consumer->requestParser);
        $this->assertInstanceOf(DashaMailPayloadConverter::class, $consumer->payloadConverter);
    }

    public function test_framework_mailer_recognises_the_dashamail_transport_scheme(): void
    {
        $consumer = $this->services();
        $transport = $consumer->mailerTransportFactory->fromString('dashamail+api://test-key@default');

        $this->assertInstanceOf(DashaMailTransport::class, $transport);
        $this->assertStringNotContainsString('test-key', (string) $transport);
    }

    public function test_dashamail_configuration_overrides_the_client_construction(): void
    {
        $consumer = $this->services([
            'api_key' => 'configured-key',
            'base_uri' => 'https://mail.example.test/v2',
            'timeout' => 12,
            'connect_timeout' => 3,
            'read_retries' => 2,
        ]);

        $client = $consumer->client;
        $this->assertInstanceOf(DashaMailClient::class, $client);
        $this->assertSame('https://mail.example.test/v2', $client->getBaseUri());
    }

    public function test_client_reads_its_api_key_from_the_environment_when_config_is_omitted(): void
    {
        $env = $_ENV['DASHAMAIL_API_KEY'] ?? null;
        $server = $_SERVER['DASHAMAIL_API_KEY'] ?? null;
        $value = getenv('DASHAMAIL_API_KEY');
        $_ENV['DASHAMAIL_API_KEY'] = $_SERVER['DASHAMAIL_API_KEY'] = 'environment-key';
        putenv('DASHAMAIL_API_KEY=environment-key');
        try {
            $consumer = $this->services([], false);
            $consumer->client->getBalance();

            $this->assertCount(1, TestHttpClientFactory::$requests);
            $this->assertContains(
                'Authorization: Bearer environment-key',
                TestHttpClientFactory::$requests[0]['options']['headers'],
            );
        } finally {
            if (null === $env) {
                unset($_ENV['DASHAMAIL_API_KEY']);
            } else {
                $_ENV['DASHAMAIL_API_KEY'] = $env;
            }
            if (null === $server) {
                unset($_SERVER['DASHAMAIL_API_KEY']);
            } else {
                $_SERVER['DASHAMAIL_API_KEY'] = $server;
            }
            putenv(false === $value ? 'DASHAMAIL_API_KEY' : 'DASHAMAIL_API_KEY='.$value);
        }
    }

    public function test_framework_mailer_sends_through_the_configured_dashamail_transport(): void
    {
        $consumer = $this->services();
        $mailer = $consumer->mailer;

        $email = (new Email())
            ->from('sender@example.org')
            ->to('reader@example.org')
            ->subject('Bundle check')
            ->text('body');

        $mailer->send($email);

        $this->assertCount(1, TestHttpClientFactory::$requests);
        $request = TestHttpClientFactory::$requests[0];
        $this->assertSame('POST', $request['method']);
        $this->assertSame('https://api.dashamail.com/v2/transactional/messages', $request['url']);
        $this->assertContains('Authorization: Bearer test-key', $request['options']['headers']);
        $payload = json_decode($request['options']['body'], true, 512, \JSON_THROW_ON_ERROR);
        $this->assertSame('reader@example.org', $payload['to']);
        $this->assertSame('body', $payload['plain_text']);
    }

    public function test_bundle_exposes_the_dashamail_extension_alias(): void
    {
        $this->assertSame('dashamail', (new DashaMailBundle())->getContainerExtension()?->getAlias());
    }

    /**
     * @param array<string, mixed> $config
     */
    private function services(array $config = [], bool $useDefaultKey = true): BundleServicesConsumer
    {
        if ($useDefaultKey) {
            $config += ['api_key' => 'bundle-key'];
        }
        $this->kernel = new TestKernel($config);
        $this->kernel->boot();

        $services = $this->kernel->getContainer()->get('test.service_container');
        $consumer = $services->get(BundleServicesConsumer::class);
        $this->assertInstanceOf(BundleServicesConsumer::class, $consumer);

        return $consumer;
    }

    private function removeDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $file) {
            if ($file->isDir()) {
                rmdir($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }
        rmdir($directory);
    }
}
