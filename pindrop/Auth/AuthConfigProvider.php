<?php

namespace Simp\Pindrop\Auth;

use Simp\Pindrop\Services\EnvServiceProvider;
use Symfony\Component\Yaml\Yaml;

class AuthConfigProvider
{
    private string $provider_config_file;
    private array $provider_config = [];

    public function __construct(
        protected readonly EnvServiceProvider $env_service_provider,
        protected readonly AuthProviderInterface $auth_provider_interface
    ) {
        $this->provider_config_file = $this->env_service_provider->get('CONFIG') . DIRECTORY_SEPARATOR . 'auth.providers.yml';
        if (!file_exists($this->provider_config_file)) {
            touch($this->provider_config_file);
        }

        $t = Yaml::parseFile($this->provider_config_file) ?? [];
        if (is_array($t) && !empty($t['name']) && $t['name'] === $auth_provider_interface->id()){
            $this->provider_config = $t;
        }
        $this->provider_config['name'] = $auth_provider_interface->id();
    }

    public function setActiveStatus(bool $status): AuthConfigProvider
    {
        $this->provider_config['status'] = $status;
        return $this;
    }

    public function save() 
    {
        return file_put_contents($this->provider_config_file,Yaml::dump($this->provider_config, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK));
    }

    public function getName() {
        return $this->provider_config['name'] ?? null;
    }

    public function isActive(): bool {
        return  $this->provider_config['status'] ?? false;
    }


}
