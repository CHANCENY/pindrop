<?php

declare(strict_types=1);

namespace Simp\Pindrop\Templating;

use DI\Container;
use Simp\Pindrop\Message\Message;
use Simp\Pindrop\Routing\Url;
use Simp\Pindrop\Services\EnvServiceProvider;
use Simp\Pindrop\Theme\ThemeManager;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Yaml\Yaml;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

class CoreTwigExtension extends AbstractExtension
{
    private const ORDER_AUTOCOMPLETE_CLASS = 'Simp\\Pindrop\\Modules\\commerce_store\\src\\Autocomplete\\AutocompleteOrderNumber';

    public function __construct(
        private readonly ThemeManager $themeManager,
        private readonly EnvServiceProvider $envProvider,
        private readonly ?Container $container = null
    ) {
    }

    public function getFunctions(): array
    {
        $functions = [
            new TwigFunction('theme_asset', $this->getThemeAsset(...)),
            new TwigFunction('theme_url', $this->getThemeUrl(...)),
            new TwigFunction('theme_config', $this->getThemeConfig(...)),
            new TwigFunction('current_theme', $this->getCurrentTheme(...)),
            new TwigFunction('env', $this->envProvider->get(...)),
            new TwigFunction('base_path', $this->getBasePath(...)),
            new TwigFunction('supportLanguages', $this->supportLanguage(...)),
            new TwigFunction('language', $this->defaultLanguage(...)),
            new TwigFunction('url', static function (?string $id, array $options = []) {
                return empty($id) ? '' : Url::routeByName($id, $options);
            }),
            new TwigFunction('base64encode', static fn($value) => base64_encode($value)),
            new TwigFunction('base64decode', static fn($value) => base64_decode($value)),
            new TwigFunction('json_decode', static function (?string $value) {
                return empty($value) ? [] : json_decode($value, true);
            }),
            new TwigFunction('_get_session', static fn($key) => $_SESSION[$key] ?? null),
            new TwigFunction('get_messages', static fn() => Message::send()),
            new TwigFunction('is_route', static function (string $routeName): bool {
                $currentRouteName = $GLOBALS['_SERVER']['ROUTE_ATTRIBUTES']['route_name'] ?? null;
                return $routeName === $currentRouteName;
            }),
            new TwigFunction('backtrace', static fn() => debug_backtrace()),
        ];

        if (function_exists('dump')) {
            $functions[] = new TwigFunction('dump', static function (...$value): void {
                dump(...$value);
            });
        }

        if ($this->container?->has('filesystem')) {
            $functions[] = new TwigFunction('create_url', function (?string $uri): ?string {
                if (empty($uri)) {
                    return $uri;
                }

                return $this->container->get('filesystem')->getPublicUrl($uri);
            });
        }

        if ($this->container?->has('library')) {
            $functions[] = new TwigFunction(
                'plugin_asset',
                function (
                    string $pluginName,
                    string $assetType,
                    string $assetName,
                    string $returnType = LibraryAssets::FILE_PATH
                ): string {
                    return $this->container->get('library')->getPluginAsset(
                        $pluginName,
                        $assetType,
                        $assetName,
                        $returnType
                    );
                }
            );
        }

        if ($this->container?->has('plugin.manager')) {
            $functions[] = new TwigFunction('_config', function ($plugin, $yamlFilename) {
                if (empty($plugin) || empty($yamlFilename) || \is_array($plugin) || \is_array($yamlFilename)) {
                    return '';
                }

                return $this->container->get('plugin.manager')->getPluginYamlContent($plugin, $yamlFilename);
            });
        }

        if ($this->container?->has('menu.renderer')) {
            $functions[] = new TwigFunction('menu_group', function (string $group): string {
                return $this->container->get('menu.renderer')->renderGroup($group);
            });
            $functions[] = new TwigFunction('menu_data', function (?string $userRole = null): array {
                return $this->container->get('menu.renderer')->getMenuData($userRole);
            });
            $functions[] = new TwigFunction('menu_url', function (array $menu): string {
                $menuRenderer = $this->container->get('menu.renderer');
                $method = (new \ReflectionClass($menuRenderer))->getMethod('generateUrl');
                return $method->invoke($menuRenderer, $menu);
            });
        }

        return $functions;
    }

    public function getFilters(): array
    {
        $filters = [
            new TwigFilter('json_decode', static function (?string $value) {
                return empty($value) ? [] : json_decode($value, true);
            }),
            new TwigFilter('min', static fn($value) => min($value)),
            new TwigFilter('max', static fn($value) => max($value)),
        ];

        if ($this->container !== null && \class_exists(self::ORDER_AUTOCOMPLETE_CLASS)) {
            $filters[] = new TwigFilter('auto_complete_order_item', function (array $item) {
                $orderAutoComplete = $this->container->get(self::ORDER_AUTOCOMPLETE_CLASS);
                return $orderAutoComplete->generateAutoCompleteString($item, $this->container);
            });
        }

        return $filters;
    }

    public function getThemeAsset(string $asset, ?string $theme = null): string
    {
        $themeName = $theme ?: $this->getDefaultTheme();
        $themeData = $this->themeManager->getTheme($themeName);
        if (!$themeData) {
            return $asset;
        }

        $assetPath = $themeData['assets_path'] . '/' . ltrim($asset, '/');
        if (file_exists($assetPath)) {
            return '/themes/' . $themeName . '/assets/' . ltrim($asset, '/');
        }

        return $asset;
    }

    public function getThemeUrl(?string $theme = null): string
    {
        return '/themes/' . ($theme ?: $this->getDefaultTheme());
    }

    public function getThemeConfig(?string $key = null, ?string $theme = null)
    {
        $themeName = $theme ?: $this->getDefaultTheme();
        $themeData = $this->themeManager->getTheme($themeName);
        if (!$themeData) {
            return null;
        }

        $configFile = $themeData['path'] . '/config/theme.yml';
        if (!file_exists($configFile)) {
            return null;
        }

        try {
            $config = Yaml::parseFile($configFile);
            return $key ? ($config[$key] ?? null) : $config;
        } catch (\Exception) {
            return null;
        }
    }

    public function getCurrentTheme(): ?array
    {
        return $this->themeManager->getTheme($this->getDefaultTheme());
    }

    public function getBasePath(): string
    {
        return $this->envProvider->get('BASE_PATH', '');
    }

    public function supportLanguage()
    {
        if ($this->container?->has('language.support.service')) {
            return $this->container->get('language.support.service')->languages;
        }

        return [];
    }

    public function defaultLanguage(): ?string
    {
        $request = $this->container?->has(Request::class)
            ? $this->container->get(Request::class)
            : Request::createFromGlobals();
        $language = $request->query->get('lang');

        if (empty($language) && $this->container?->has('language.support.service')) {
            $language = $this->container->get('language.support.service')->getDefaultLanguage();
        }

        return $language ?: null;
    }

    private function getDefaultTheme(): string
    {
        return $this->envProvider->get('DEFAULT_THEME', 'admin');
    }
}
