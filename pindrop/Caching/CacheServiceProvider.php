<?php

declare(strict_types=1);

namespace Simp\Pindrop\Caching;

use DI\Container;
use DI\ContainerBuilder;
use Simp\Pindrop\Services\EnvServiceProvider;

class CacheServiceProvider
{
     private EnvServiceProvider $envProvider;
    private ?\DI\Container $container = null;
    
    public function __construct(EnvServiceProvider $envProvider)
    {
        $this->envProvider = $envProvider;
    }
    
    /**
     * Configure DI container with plugin services
     */
    public function configureContainer(ContainerBuilder $builder): void
    {
        $definitions = [
            // Plugin configuration
            'cache' => \DI\factory([self::class, 'buildCache']),
        ];

        $builder->addDefinitions($definitions);

    }

    public function buildCache(Container $c) {
        $cacheProvider = new Cache($c->get('database'));
        return $cacheProvider;
    }
    
}