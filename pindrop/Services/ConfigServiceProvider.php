<?php

declare(strict_types=1);

namespace Simp\Pindrop\Services;

use DI\ContainerBuilder;
use Simp\Pindrop\Settings\Settings;

class ConfigServiceProvider
{
    public function __construct(private readonly EnvServiceProvider $envProvider)
    {
    }
    
    /**
     * Configure DI container with config services
     */
    public function configureContainer(ContainerBuilder $builder): void
    {
        $definitions = [
            // Config service that provides access to resolved env vars
            'config' => \DI\create(ConfigService::class)->constructor(\DI\get(EnvServiceProvider::class)),
            
            // Individual config entries
            'config.root' => static fn() => getenv('ROOT') ?: '',
            'config.plugin_root' => static fn() => getenv('PLUGIN_ROOT') ?: '',
            
            // Path helpers
            'paths.root' => static fn() => getenv('ROOT') ?: '',
            'paths.plugins' => static fn() => getenv('PLUGIN_ROOT') ?: '',
            'paths.storage' => static fn() => (getenv('ROOT') ?: '') . '/storage',
            'paths.cache' => static fn() => (getenv('ROOT') ?: '') . '/cache',
            'site.settings' => static fn() => new Settings(\getAppContainer()->get('database')),
        ];
        
        $builder->addDefinitions($definitions);
    }
}

class ConfigService
{
    public function __construct(private readonly EnvServiceProvider $envProvider)
    {
    }
    
    public function get(string $key, mixed $default = null): mixed
    {
        return $this->envProvider->get($key, $default);
    }
    
    public function all(): array
    {
        return $this->envProvider->all();
    }
    
    public function getPath(string $name): ?string
    {
        $paths = [
            'root' => $this->get('ROOT'),
            'plugins' => $this->get('PLUGIN_ROOT'),
            'storage' => $this->get('ROOT') . '/storage',
            'cache' => $this->get('ROOT') . '/cache',
        ];
        
        return $paths[$name] ?? null;
    }
}
