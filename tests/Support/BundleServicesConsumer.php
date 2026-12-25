<?php

declare(strict_types=1);

namespace DashaMail\SymfonyMailer\Tests\Support;

use DashaMail\SymfonyMailer\DashaMailClient;
use DashaMail\SymfonyMailer\DashaMailClientInterface;
use DashaMail\SymfonyMailer\RemoteEvent\DashaMailPayloadConverter;
use DashaMail\SymfonyMailer\Transport\DashaMailTransportFactory;
use DashaMail\SymfonyMailer\Webhook\DashaMailRequestParser;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Transport;

/**
 * A regular application service whose dependencies keep private bundle
 * services alive and prove that constructor autowiring works.
 *
 * @internal
 */
final class BundleServicesConsumer
{
    public function __construct(
        public readonly DashaMailClient $client,
        public readonly DashaMailClientInterface $clientInterface,
        public readonly MailerInterface $mailer,
        public readonly DashaMailTransportFactory $transportFactory,
        public readonly Transport $mailerTransportFactory,
        public readonly DashaMailRequestParser $requestParser,
        public readonly DashaMailPayloadConverter $payloadConverter,
    ) {
    }
}
