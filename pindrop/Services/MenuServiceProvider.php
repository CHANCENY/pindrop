<?php

declare(strict_types=1);

namespace Simp\Pindrop\Services;

use DI\Container;
use DI\ContainerBuilder;
use Simp\Pindrop\Menu\MenuManager;
use Simp\Pindrop\Menu\MenuRenderer;
use Simp\Pindrop\Plugin\PluginManager;

/**
 * Menu Service Provider
 * 
 * Provides menu services for handling plugin menus and menu rendering.
 */
class MenuServiceProvider
{
    public function __construct(private readonly EnvServiceProvider $envProvider)
    {
    }

    public function configureContainer(ContainerBuilder $containerBuilder): void
    {
        $containerBuilder->addDefinitions([
            'menu.manager' => static fn(Container $container) => new MenuManager($container->get('plugin.manager'), $container),
            'menu.renderer' => static fn(Container $container) => new MenuRenderer($container->get('menu.manager')),
        ]);
    }
}
