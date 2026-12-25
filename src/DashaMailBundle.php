<?php

declare(strict_types=1);

namespace DashaMail\SymfonyMailer;

use DashaMail\SymfonyMailer\DependencyInjection\DashaMailExtension;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;
use Symfony\Component\HttpKernel\Bundle\Bundle;

/**
 * Registers the DashaMail transport factory, REST client and optional webhook
 * parser with a Symfony application.
 */
final class DashaMailBundle extends Bundle
{
    private ?ExtensionInterface $dashamailExtension = null;

    public function getContainerExtension(): ExtensionInterface
    {
        return $this->dashamailExtension ??= new DashaMailExtension();
    }
}
