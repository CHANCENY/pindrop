<?php

declare(strict_types=1);

namespace Simp\Pindrop\Config;

use DI\ContainerBuilder;
use DI\Container;
use Simp\Pindrop\Services\EnvServiceProvider;

/**
 * Config Service Provider
 *
 * Registers the YAML ConfigManager for the CONFIG directory.
 */
class ConfigManagerServiceProvider
{
    public function __construct(private readonly EnvServiceProvider $envProvider)
    {
    }

    /**
     * Configure container with config services.
     */
    public function configureContainer(ContainerBuilder $builder): void
    {
        $builder->addDefinitions([
            'config.manager' => fn() => new ConfigManager(
                $this->envProvider->get('CONFIG')
            ),
            ConfigManager::class => fn(Container $container) => $container->get('config.manager'),
            ConfigInterface::class => fn(Container $container) => $container->get('config.manager'),
            'yaml.config' => fn(Container $container) => $container->get('config.manager'),
        ]);
    }
}
