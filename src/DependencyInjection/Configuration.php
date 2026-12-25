<?php

declare(strict_types=1);

namespace DashaMail\SymfonyMailer\DependencyInjection;

use DashaMail\SymfonyMailer\DashaMailClient;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

final class Configuration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $tree = new TreeBuilder('dashamail');

        $tree->getRootNode()
            ->children()
                ->scalarNode('api_key')
                    ->defaultNull()
                    ->info('DashaMail API key for DashaMailClient. When omitted, DASHAMAIL_API_KEY is read from the environment.')
                ->end()
                ->scalarNode('base_uri')
                    ->defaultValue(DashaMailClient::BASE_URI)
                    ->cannotBeEmpty()
                    ->info('REST API v2 base URI. Keep the /v2 suffix.')
                ->end()
                ->integerNode('timeout')
                    ->defaultValue(30)
                    ->min(1)
                    ->info('Total request timeout in seconds.')
                ->end()
                ->integerNode('connect_timeout')
                    ->defaultValue(8)
                    ->min(1)
                    ->info('Connection timeout in seconds for symfony/http-client 8.1+; ignored on older versions.')
                ->end()
                ->integerNode('read_retries')
                    ->defaultValue(0)
                    ->min(0)
                    ->max(3)
                    ->info('Extra attempts for safe GET requests only. Writes and sends are never retried.')
                ->end()
            ->end();

        return $tree;
    }
}
