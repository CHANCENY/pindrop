<?php

declare(strict_types=1);

namespace Simp\Pindrop\Templating;

use Simp\Pindrop\Events\SystemEvents\Events;
use Simp\Pindrop\Plugin\PluginManager;
use Simp\Pindrop\Routing\Url;
use Simp\Pindrop\Theme\ThemeManager;
use Simp\Pindrop\Services\EnvServiceProvider;
use DI\Container;
use Symfony\Component\HttpFoundation\Request;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\Extension\DebugExtension;
use Twig\Extension\StringLoaderExtension;

/**
 * Twig Engine
 * 
 * Provides Twig templating with theme integration.
 */
class TwigEngine
{
    private Environment $twig;
    private FilesystemLoader $loader;
    private readonly CoreTwigExtension $coreTwigExtension;
    
    public function __construct(
        private readonly ThemeManager $themeManager,
        private readonly EnvServiceProvider $envProvider,
        private readonly ?Container $container = null
    ) {
        $this->coreTwigExtension = new CoreTwigExtension($this->themeManager, $this->envProvider, $this->container);
        $this->initializeTwig();
    }
    
    /**
     * Initialize Twig environment
     */
    private function initializeTwig(): void
    {
        // Create filesystem loader
        $this->loader = new FilesystemLoader();
        
        // Add theme paths
        $this->addThemePaths();
        
        // Create Twig environment
        $twigConfig = $this->getTwigConfig();
        $this->twig = new Environment($this->loader, $twigConfig);
        
        // Add extensions
        $this->addExtensions();
        
        $this->addGlobalVariables();
    }
    
    /**
     * Add theme paths to Twig loader
     */
    private function addThemePaths(): void
    {
        $themes = $this->themeManager->getThemes();

        foreach ($themes as $themeName => $theme) {
            $templatesPath = $theme['path'];
            
            if (is_dir($templatesPath)) {
                // Add theme namespace
                $this->loader->addPath($templatesPath, $themeName);
                
                // Also add to the main namespace for fallback
                $this->loader->addPath($templatesPath);
            }
        }

        if ($this->container?->has('plugin.manager')) {
            $otherSources = $this->container->get('plugin.manager')->getPluginTemplateSources();
            foreach ($otherSources as $source) {
                if (str_ends_with($source, '/templates')) {
                    $source = substr($source, 0, -10);
                    $namespace = substr($source, strripos($source, '/') + 1);
                    $this->loader->addPath($source . DIRECTORY_SEPARATOR . 'templates', $namespace);
                }
           }
        }
    }
    
    /**
     * Get Twig configuration
     */
    private function getTwigConfig(): array
    {
        $env   = getenv('APP_ENV')   ?: 'development';
        $debug = (bool) (getenv('APP_DEBUG') ?: $env !== 'production');

        // Template cache is enabled automatically in production unless
        // explicitly disabled via TWIG_CACHE=false.
        // In development it is disabled so template changes are visible
        // immediately without clearing any cache.
        $cacheEnv = getenv('TWIG_CACHE');
        if ($cacheEnv === false || $cacheEnv === '') {
            $cacheEnabled = $env === 'production';
        } else {
            $cacheEnabled = filter_var($cacheEnv, FILTER_VALIDATE_BOOLEAN);
        }

        $config = [
            'debug'            => $debug,
            'auto_reload'      => true,   // safe: Twig checks mtime before recompiling
            'strict_variables' => false,
            'autoescape'       => 'html',
        ];

        if ($cacheEnabled) {
            $cacheBase = rtrim(getenv('CACHE_DIR') ?: (dirname(__DIR__, 2) . '/var/cache'), '/');
            $cachePath = getenv('TWIG_CACHE_PATH') ?: ($cacheBase . '/twig');
            if (!is_dir($cachePath)) {
                mkdir($cachePath, 0755, true);
            }
            $config['cache']       = $cachePath;
            $config['auto_reload'] = true; // recompile if template mtime changes
        }

        return $config;
    }
    
    /**
     * Add Twig extensions
     */
    private function addExtensions(): void
    {
        // Debug extension
        if ($this->twig->isDebug()) {
            $this->twig->addExtension(new DebugExtension());
        }
        
        // String loader extension
        $this->twig->addExtension(new StringLoaderExtension());
        $this->twig->addExtension($this->coreTwigExtension);
        $this->addPluginExtensions();
    }
    
    /**
     * Add configured plugin extensions
     */
    private function addPluginExtensions(): void
    {
        if (!$this->container?->has('plugin.manager')) {
            return;
        }

        /** @var PluginManager $pluginManager */
        $pluginManager = $this->container->get('plugin.manager');
        $extensions = $pluginManager->getPluginsYamlContent('twig.extensions');
        foreach ($extensions as $extension) {
            foreach ($extension as $ext) {
                $extensionClass = trim($ext['class'] ?? '');
                if ($extensionClass !== '') {
                    $this->twig->addExtension(new $extensionClass());
                }
            }
        }
    }

    /**
     * Add global variables
     */
    private function addGlobalVariables(): void
    {
        $this->twig->addGlobal('app_name', $this->envProvider->get('APP_NAME', 'Pindrop CMS'));
        $this->twig->addGlobal('app_version', $this->envProvider->get('APP_VERSION', '1.0.0'));
        $this->twig->addGlobal('app_env', $this->envProvider->get('APP_ENV', 'development'));
        $request = Request::createFromGlobals();
        $this->twig->addGlobal('request', $request);
        $this->twig->addGlobal(
            'is_login',
            $this->container?->has('current_user')
                ? $this->container->get('current_user')?->isLoggedIn()
                : false
        );
        $this->twig->addGlobal('sidebar_off', (bool) $this->envProvider->get('SIDEBAR_OFF', false));
        $csrfSecret = $_ENV['CSRF_TOKEN_SECRET'] ?? null;
        $this->twig->addGlobal(
            '__csrf_token',
            \is_string($csrfSecret) && $csrfSecret !== '' ? Url::generateToken($request, $csrfSecret) : null
        );

        // Add menus if container is available
        if ($this->container?->has('menu.renderer')) {
            $menus = $this->container->get('menu.renderer')->getMenuData();
            $eventMenus = \appEvents()->invokeEvents(Events::MENUS_ITEMS_RENDERER_READY, [$menus]);
            if (!empty($eventMenus[0])) {
                $menus = $eventMenus[0];
            }
            $this->twig->addGlobal('menus', $menus);
        }

        if ($this->container?->has('library')) {
            $this->twig->addGlobal('asset_handler', $this->container->get('library'));
        }

        if ($this->container?->has('plugin.manager')) {
            /** @var PluginManager $pluginManager */
            $pluginManager = $this->container->get('plugin.manager');
            $customGlobals = $pluginManager->getPluginsYamlContent('twig.globals');
            foreach ($customGlobals as $global) {
                foreach ($global as $item) {
                    $classGlobal = $item['class'] ?? null;
                    if (!empty($classGlobal)) {
                        $instance = new $classGlobal();
                        if (method_exists($instance, 'getGlobals')) {
                            foreach ($instance->getGlobals() as $name => $value) {
                                $this->twig->addGlobal($name, $value);
                            }
                        }
                    }
                }
            }
        }
    }

    private function resolveThemeName(string $templateName): string
    {
        if (str_starts_with($templateName, '@')) {
            return $templateName;
        }

        $list = explode('/', $templateName);
        $first = array_shift($list);
        
        $theme = $this->themeManager->getTheme($first);

        if (empty($theme)) {
            return $templateName;
        }

        $templatePath = $theme['templates_path'] ?? null;
        if (empty($templatePath)) {
            return $templateName;
        }

        $templatePathRoot = substr($templatePath, \strlen($theme['path']));
        $newTemplatePath = array_filter([trim($templatePathRoot, '/'), ...$list]);

        return empty($newTemplatePath) ? $templateName : implode('/', $newTemplatePath);
    }


    /**
     * Render template
     */
    public function render(string $template, array $data = []): string
    {
        try {
            $template = $this->resolveThemeName($template);
            return $this->twig->render($template, $data);
        } catch (\Exception $e) {
            throw new \RuntimeException("Failed to render template '{$template}': " . $e->getMessage(), 0, $e);
        }
    }
    
    /**
     * Render string template
     */
    public function renderString(string $template, array $data = []): string
    {
        try {
            return $this->twig->createTemplate($template)->render($data);
        } catch (\Exception $e) {
            throw new \RuntimeException("Failed to render string template: " . $e->getMessage(), 0, $e);
        }
    }
    
    /**
     * Check if template exists
     */
    public function exists(string $template): bool
    {
        return $this->loader->exists($template);
    }
    
    /**
     * Get theme asset URL
     */
    public function getThemeAsset(string $asset, ?string $theme = null): string
    {
        return $this->coreTwigExtension->getThemeAsset($asset, $theme);
    }
    
    /**
     * Get theme URL
     */
    public function getThemeUrl(?string $theme = null): string
    {
        return $this->coreTwigExtension->getThemeUrl($theme);
    }
    
    /**
     * Get theme configuration
     */
    public function getThemeConfig(?string $key = null, ?string $theme = null)
    {
        return $this->coreTwigExtension->getThemeConfig($key, $theme);
    }
    
    /**
     * Get current theme
     */
    public function getCurrentTheme(): ?array
    {
        return $this->coreTwigExtension->getCurrentTheme();
    }
    
    /**
     * Get base path
     */
    public function getBasePath(): string
    {
        return $this->coreTwigExtension->getBasePath();
    }
    
    /**
     * Get Twig environment
     */
    public function getTwig(): Environment
    {
        return $this->twig;
    }
    
    /**
     * Add template path
     */
    public function addPath(string $path, string $namespace = '__main__'): void
    {
        $this->loader->addPath($path, $namespace);
    }
    
    /**
     * Add global variable
     */
    public function addGlobal(string $name, $value): void
    {
        $this->twig->addGlobal($name, $value);
    }
    
    /**
     * Add function
     */
    public function addFunction(\Twig\TwigFunction $function): void
    {
        $this->twig->addFunction($function);
    }
    
    /**
     * Add extension
     */
    public function addExtension(\Twig\Extension\ExtensionInterface $extension): void
    {
        $this->twig->addExtension($extension);
    }

    public function supportLanguage()
    {
        return $this->coreTwigExtension->supportLanguage();
    }

    public function defaultLanguage(): ?string
    {
        return $this->coreTwigExtension->defaultLanguage();
    }
}
