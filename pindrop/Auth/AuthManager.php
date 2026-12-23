<?php

namespace Simp\Pindrop\Auth;

use Simp\Pindrop\Caching\Cache;
use Simp\Pindrop\Plugin\PluginManager;
use Simp\Pindrop\Services\EnvServiceProvider;

class AuthManager
{
    /**
     * providers of auth_providers
     * @var AuthProviderInterface[]
     */
    protected array $auth_providers = [];

    public function __construct(
        protected PluginManager $plugin_manager,
        protected EnvServiceProvider $env_service_provider,
        protected Cache $cache
    ) {
        $this->init();
    }

    private function init(): void
    {
        if ($this->env_service_provider->get('APP_ENV') === 'development') {
            $this->lookup();
            return;
        }

        if (!$this->cache->has('system.auth.providers')) {
            $this->lookup();

            $this->cache->set('system.auth.providers', ...$this->auth_providers);
            return;
        }

        $this->auth_providers = $this->cache->getContexts('system.auth.providers');
    }

    private function lookup()
    {
        $auth_configs = $this->plugin_manager->getPluginsYamlContent('auth.provider');
        foreach ($auth_configs as $plugin => $auth_list) {
            foreach ($auth_list as $auth_settings) {
                if (array_key_exists('status', $auth_settings) && $auth_settings['status'] === true) {
                    if (empty($auth_settings['provider_class'])) {
                        throw new AuthProviderClassException("auth settings " .
                            json_encode($auth_settings) . " does not provide provider_class");
                    } else {
                        $provider_object = getAppContainer()->get($auth_settings['provider_class']);
                        $this->auth_providers[$provider_object->id()] = $provider_object;
                    }
                }
            }
        }
    }

    public function getAuthProviders(): array
    {
        return $this->auth_providers ?? [];
    }

    public function getAuthProvider(string $id): ?AuthProviderInterface
    {
        return $this->auth_providers[$id] ?? null;
    }

    public function getActiveAuthProvider(): AuthProviderInterface
    {
        foreach($this->auth_providers as $provider) {
            if ($this->configProvider($provider->id())->isActive()) {
                return $provider;
            }
        }
        return array_first($this->auth_providers);
    }

    public function configProvider(string $id) {
        $provider = $this->getAuthProvider($id);
        if (is_null($provider)) {
            return null;
        }
        return new AuthConfigProvider($this->env_service_provider, $provider);
    }
}
