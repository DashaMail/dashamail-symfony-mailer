<?php

declare(strict_types=1);

namespace DashaMail\SymfonyMailer\Tests\Functional;

use DashaMail\SymfonyMailer\DashaMailBundle;
use DashaMail\SymfonyMailer\DashaMailClient;
use DashaMail\SymfonyMailer\DashaMailClientInterface;
use DashaMail\SymfonyMailer\RemoteEvent\DashaMailPayloadConverter;
use DashaMail\SymfonyMailer\Tests\Support\BundleServicesConsumer;
use DashaMail\SymfonyMailer\Tests\Support\TestHttpClientFactory;
use DashaMail\SymfonyMailer\Transport\DashaMailTransportFactory;
use DashaMail\SymfonyMailer\Webhook\DashaMailRequestParser;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Transport;

/**
 * A deliberately small Symfony application used to verify bundle wiring.
 *
 * @internal
 */
final class TestKernel extends Kernel
{
    /**
     * @param array<string, mixed> $dashaConfig
     */
    public function __construct(
        private readonly array $dashaConfig = [],
        private readonly string $mailerDsn = 'dashamail+api://test-key@default',
    ) {
        parent::__construct('test', true);
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new DashaMailBundle();
    }

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        $loader->load(function (ContainerBuilder $container): void {
            $container->register(TestHttpClientFactory::class, TestHttpClientFactory::class);
            $container->register(BundleServicesConsumer::class, BundleServicesConsumer::class)
                ->setArguments([
                    new Reference(DashaMailClient::class),
                    new Reference(DashaMailClientInterface::class),
                    new Reference(MailerInterface::class),
                    new Reference(DashaMailTransportFactory::class),
                    new Reference('mailer.transport_factory'),
                    new Reference(DashaMailRequestParser::class),
                    new Reference(DashaMailPayloadConverter::class),
                ])
                ->setPublic(true);
            $container->loadFromExtension('framework', [
                'secret' => 'test-secret',
                'test' => true,
                'http_method_override' => false,
                'handle_all_throwables' => true,
                'mailer' => ['dsn' => $this->mailerDsn, 'message_bus' => false],
                'http_client' => ['mock_response_factory' => TestHttpClientFactory::class],
            ]);
            if ([] !== $this->dashaConfig) {
                $container->loadFromExtension('dashamail', $this->dashaConfig);
            }
        });
    }

    public function getProjectDir(): string
    {
        return $this->getCacheDir().'/project';
    }

    public function getCacheDir(): string
    {
        return sys_get_temp_dir().'/dashamail-symfony-mailer-tests/'.$this->configurationId().'/cache';
    }

    public function getLogDir(): string
    {
        return sys_get_temp_dir().'/dashamail-symfony-mailer-tests/'.$this->configurationId().'/logs';
    }

    private function configurationId(): string
    {
        return substr(hash('sha256', serialize([$this->dashaConfig, $this->mailerDsn])), 0, 16);
    }
}
