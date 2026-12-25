<?php

declare(strict_types=1);

namespace DashaMail\SymfonyMailer\DependencyInjection;

use DashaMail\SymfonyMailer\DashaMailClient;
use DashaMail\SymfonyMailer\DashaMailClientInterface;
use DashaMail\SymfonyMailer\RemoteEvent\DashaMailPayloadConverter;
use DashaMail\SymfonyMailer\Transport\DashaMailTransportFactory;
use DashaMail\SymfonyMailer\Webhook\DashaMailRequestParser;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\RemoteEvent\PayloadConverterInterface;
use Symfony\Component\Webhook\Client\AbstractRequestParser;

final class DashaMailExtension extends Extension
{
    /**
     * @param array<mixed> $configs
     */
    public function load(array $configs, ContainerBuilder $container): void
    {
        $config = $this->processConfiguration(new Configuration(), $configs);
        $container->setParameter('dashamail.empty_api_key', '');
        $apiKey = \is_string($config['api_key']) && '' !== $config['api_key']
            ? $config['api_key']
            : '%env(default:dashamail.empty_api_key:DASHAMAIL_API_KEY)%';

        $container->register('dashamail.client', DashaMailClient::class)
            ->setArguments([
                $apiKey,
                new Reference('http_client', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                $config['base_uri'],
                $config['timeout'],
                $config['connect_timeout'],
                $config['read_retries'],
            ])
            ->setPublic(false);
        $container->setAlias(DashaMailClient::class, 'dashamail.client');
        $container->setAlias(DashaMailClientInterface::class, 'dashamail.client');

        $container->register('dashamail.transport_factory', DashaMailTransportFactory::class)
            ->setArguments([
                new Reference('event_dispatcher', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                new Reference('http_client', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ])
            ->addTag('mailer.transport_factory')
            ->addTag('monolog.logger', ['channel' => 'mailer'])
            ->setPublic(false);
        $container->setAlias(DashaMailTransportFactory::class, 'dashamail.transport_factory');

        if (! class_exists(AbstractRequestParser::class) || ! interface_exists(PayloadConverterInterface::class)) {
            return;
        }

        $container->register('dashamail.webhook.payload_converter', DashaMailPayloadConverter::class)
            ->setPublic(false);
        $container->setAlias(DashaMailPayloadConverter::class, 'dashamail.webhook.payload_converter');

        $container->register('dashamail.webhook.request_parser', DashaMailRequestParser::class)
            ->setArguments([new Reference('dashamail.webhook.payload_converter')])
            ->setPublic(false);
        $container->setAlias(DashaMailRequestParser::class, 'dashamail.webhook.request_parser');
    }

    public function getAlias(): string
    {
        return 'dashamail';
    }
}
