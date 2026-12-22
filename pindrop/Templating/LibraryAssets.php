<?php

namespace Simp\Pindrop\Templating;

use Simp\Pindrop\Caching\Cache;
use Simp\Pindrop\Database\DatabaseService;
use Simp\Pindrop\Plugin\PluginManager;
use Simp\Pindrop\Services\EnvServiceProvider;
use Twig\Markup;
use InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

class LibraryAssets
{
    public const FILE_PATH = 'FILE_PATH';
    public const FILE_BASE64 = 'FILE_BASE64';
    public const FILE_CONTENT = 'FILE_CONTENT';

    private const ASSET_DIRECTORIES = [
        'js' => ['js'],
        'css' => ['css'],
        'font' => ['fonts', 'font'],
        'image' => ['images', 'image', 'img'],
    ];

    protected array $cssAssets = [];
    protected array $jsAssets = [];
    protected Cache $cache;
    private readonly PluginManager $pluginManager;
    private readonly string $pluginRoot;
    private array $pluginAssetIndexes = [];

    public function __construct(
        protected DatabaseService $databaseService,
        ?Cache $cache = null,
        ?PluginManager $pluginManager = null,
        ?EnvServiceProvider $envProvider = null
    ) {
        $container = null;
        if ($cache === null || $pluginManager === null || $envProvider === null) {
            $container = \getAppContainer();
        }

        $this->cache = $cache ?? $container->get('cache');
        $this->pluginManager = $pluginManager ?? $container->get('plugin.manager');
        $envProvider ??= $container->get(EnvServiceProvider::class);
        $this->pluginRoot = $envProvider->get('PLUGIN_ROOT', dirname(__DIR__, 2) . '/modules');

        $assetsCollections = [];

        if ($envProvider->get('APP_ENV') === 'production' && $this->bootAssets()) {
            $assetsCollections = $this->loadDatabaseAssets();
        }
        else {
            $assetsCollections = $this->loadFromPlugins();
        }
        
        foreach ($assetsCollections as $assetsCollection) {
            if ($assetsCollection['section_type'] === 'css') {
                $this->cssAssets[] = $assetsCollection;
            }
            elseif ($assetsCollection['section_type'] === 'js') {
                $this->jsAssets[] = $assetsCollection;
            }
        }
    }

  
    private function loadDatabaseAssets(): array
    {
        return $this->cache->getContexts('system.libraries.assets') ?? [];
    }

    private function bootAssets()
    {
        if ($this->cache->isValid('system.libraries.assets')) {
            return true;
        }

        $assetsLibraries = $this->pluginManager->getPluginsYamlContent('libraries.assets');

        $collectionCss = [];
        $collectionJs = [];

        foreach ($assetsLibraries as $library){
            foreach ($library as $file){
                $css = $file['theme']['css'] ?? [];
                $js = $file['theme']['js'] ?? [];
                foreach ($css as $file=>$dependencies){
                    if (\is_array($dependencies)){
                        $collectionCss[] = [
                            'filename' => $file,
                            'dependencies' => json_encode($dependencies),
                            'section_type' => 'css'
                        ];
                    }
                }
                foreach ($js as $file=>$dependencies){
                    if (\is_array($dependencies)){
                        $collectionJs[] = [
                            'filename' => $file,
                            'dependencies' => json_encode($dependencies),
                            'section_type' => 'js'
                        ];
                    }
                }
            }
        }

        return $this->cache->set('system.libraries.assets', -1, ...[
            ...$collectionCss,
            ...$collectionJs
        ]);
    }

    private function loadFromPlugins()
    {
        
        $assetsLibraries = $this->pluginManager->getPluginsYamlContent('libraries.assets');

        $collectionCss = [];
        $collectionJs = [];

        foreach ($assetsLibraries as $library){
            foreach ($library as $file){
                $css = $file['theme']['css'] ?? [];
                $js = $file['theme']['js'] ?? [];
                foreach ($css as $file=>$dependencies){
                    if (\is_array($dependencies)){
                        $collectionCss[] = [
                            'filename' => $file,
                            'dependencies' => json_encode($dependencies),
                            'section_type' => 'css'
                        ];
                    }
                }
                foreach ($js as $file=>$dependencies){
                    if (\is_array($dependencies)){
                        $collectionJs[] = [
                            'filename' => $file,
                            'dependencies' => json_encode($dependencies),
                            'section_type' => 'js'
                        ];
                    }
                }
            }
        }

        return [...$collectionCss, ...$collectionJs];
    }

    public function attach(string $library_name): void
    {
        $assetsLibraries = $this->pluginManager->getPluginsYamlContent('libraries.assets');

        foreach ($assetsLibraries as $library){
            $flag=false;
            foreach ($library as $lib_name=>$file){
               if ($lib_name === $library_name){
                   $css = $file['css'] ?? [];
                   $js = $file['js'] ?? [];
                   foreach ($css as $file=>$dependencies){
                       if (\is_array($dependencies)){
                           $collectionCss = [
                               'filename' => $file,
                               'dependencies' => json_encode($dependencies),
                               'section_type' => 'css'
                           ];
                           $this->cssAssets[] = $collectionCss;
                       }
                   }
                   foreach ($js as $file=>$dependencies){
                       if (\is_array($dependencies)){
                           $collectionCss = [
                               'filename' => $file,
                               'dependencies' => json_encode($dependencies),
                               'section_type' => 'js'
                           ];
                           $this->jsAssets[] = $collectionCss;
                       }
                   }
                   $flag=true;
                   break;
               }
            }
            if ($flag){
                break;
            }
        }
    }

    public function renderCss(): Markup
    {
        if (\is_string($this->cssAssets)) {
            return new Markup("","utf-8");
        }

        $cssMarkupLine = "";
        foreach ($this->cssAssets as $cssAsset){
            $dependenciesLine = "";
            $cssAsset['dependencies'] = json_decode($cssAsset['dependencies'], true);
            foreach ($cssAsset['dependencies'] as $key=>$value){
                $dependenciesLine .= "{$key}=\"{$value}\"";
            }

            $line = "<link rel='stylesheet' type='text/css' href='{$cssAsset['filename']}' $dependenciesLine />";
            $cssMarkupLine .= $line;
        }
        
        return new Markup($cssMarkupLine, 'utf-8');
    }

    public function renderJs(): Markup
    {
        $jsMarkupLine = "";
        $nonceHash = bin2hex(random_bytes(16));
        foreach ($this->jsAssets as $jsAsset){
            $dependenciesLine = "";
            $jsAsset['dependencies'] = json_decode($jsAsset['dependencies'], true);
            $jsAsset['dependencies']['nonce'] = $nonceHash;
            foreach ($jsAsset['dependencies'] as $key=>$value){
                $dependenciesLine .= "{$key}=\"{$value}\"";
            }
            $line = "<script src='{$jsAsset['filename']}' $dependenciesLine ></script>";
            $jsMarkupLine .= $line;
        }
        return new Markup($jsMarkupLine, 'utf-8');
    }

    /**
     * Resolve an asset from a plugin's assets directory.
     *
     * Asset files may be stored in a type-specific subdirectory or directly
     * under assets/. The per-plugin file index is cached by plugin ID.
     */
    public function getPluginAsset(
        string $pluginName,
        string $assetType,
        string $assetName,
        string $returnType = self::FILE_PATH
    ): string {
        $plugin = $this->pluginManager->getPlugin($pluginName);
        if ($plugin === null || empty($plugin['path'])) {
            throw new InvalidArgumentException("Unknown plugin '{$pluginName}'.");
        }

        $assetType = strtolower($assetType);
        if (!isset(self::ASSET_DIRECTORIES[$assetType])) {
            throw new InvalidArgumentException("Unsupported plugin asset type '{$assetType}'.");
        }

        $returnType = strtoupper($returnType);
        if (!\in_array($returnType, [self::FILE_PATH, self::FILE_BASE64, self::FILE_CONTENT], true)) {
            throw new InvalidArgumentException("Unsupported plugin asset return type '{$returnType}'.");
        }

        $assetName = $this->normalizeAssetName($assetName);
        $assetIndex = $this->getPluginAssetIndex($pluginName, $plugin['path']);
        $relativeAssetPath = null;

        foreach (self::ASSET_DIRECTORIES[$assetType] as $directory) {
            $candidate = $directory . '/' . $assetName;
            if (isset($assetIndex[$candidate])) {
                $relativeAssetPath = $assetIndex[$candidate];
                break;
            }
        }

        if ($relativeAssetPath === null && isset($assetIndex[$assetName])) {
            $relativeAssetPath = $assetIndex[$assetName];
        }

        if ($relativeAssetPath === null) {
            throw new RuntimeException(
                "Asset '{$assetName}' of type '{$assetType}' was not found for plugin '{$pluginName}'."
            );
        }

        $assetsRoot = realpath($plugin['path'] . '/assets');
        $filePath = $assetsRoot === false ? false : realpath($assetsRoot . '/' . $relativeAssetPath);
        if ($assetsRoot === false || $filePath === false || !$this->isPathWithin($filePath, $assetsRoot)) {
            throw new RuntimeException("Plugin asset '{$assetName}' is no longer available.");
        }

        return match ($returnType) {
            self::FILE_PATH => $this->getPublicAssetPath($filePath),
            self::FILE_BASE64 => $this->readAsset($filePath, true),
            self::FILE_CONTENT => $this->readAsset($filePath),
        };
    }

    private function normalizeAssetName(string $assetName): string
    {
        $assetName = str_replace('\\', '/', $assetName);
        $segments = explode('/', $assetName);

        if (
            $assetName === ''
            || str_starts_with($assetName, '/')
            || str_contains($assetName, "\0")
            || \in_array('.', $segments, true)
            || \in_array('..', $segments, true)
        ) {
            throw new InvalidArgumentException('Plugin asset names must be relative paths without traversal segments.');
        }

        return implode('/', $segments);
    }

    /**
     * @return array<string, string> Asset-relative paths indexed by relative path.
     */
    private function getPluginAssetIndex(string $pluginName, string $pluginPath): array
    {
        if (isset($this->pluginAssetIndexes[$pluginName])) {
            return $this->pluginAssetIndexes[$pluginName];
        }

        $cacheTag = $this->getPluginAssetCacheTag($pluginName);
        $cached = $this->cache->getContexts($cacheTag);
        if (isset($cached[0]) && \is_array($cached[0])) {
            return $this->pluginAssetIndexes[$pluginName] = $cached[0];
        }

        $assetsRoot = realpath($pluginPath . '/assets');
        $index = [];
        if ($assetsRoot !== false) {
            $rootPrefix = rtrim($assetsRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($assetsRoot, RecursiveDirectoryIterator::SKIP_DOTS)
            );

            foreach ($iterator as $file) {
                if (!$file->isFile()) {
                    continue;
                }

                $realPath = $file->getRealPath();
                if ($realPath === false || !$this->isPathWithin($realPath, $assetsRoot)) {
                    continue;
                }

                $relativePath = str_replace(DIRECTORY_SEPARATOR, '/', substr($realPath, \strlen($rootPrefix)));
                $index[$relativePath] = $relativePath;
            }
        }
      
        $this->cache->set($cacheTag, -1, ...$index);
       
        return $this->pluginAssetIndexes[$pluginName] = $index;
    }

    private function getPluginAssetCacheTag(string $pluginName): string
    {
        return 'plugin.assets.' . hash('sha256', $pluginName);
    }

    private function isPathWithin(string $path, string $directory): bool
    {
        $directoryPrefix = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        return str_starts_with($path, $directoryPrefix);
    }

    private function getPublicAssetPath(string $filePath): string
    {
        $pluginRoot = realpath($this->pluginRoot);
        if ($pluginRoot === false || !$this->isPathWithin($filePath, $pluginRoot)) {
            throw new RuntimeException('Plugin asset is outside the configured modules directory.');
        }

        $relativePath = substr($filePath, \strlen(rtrim($pluginRoot, DIRECTORY_SEPARATOR)) + 1);
        return '/modules/' . str_replace(DIRECTORY_SEPARATOR, '/', $relativePath);
    }

    private function readAsset(string $filePath, bool $base64 = false): string
    {
        $contents = file_get_contents($filePath);
        if ($contents === false) {
            throw new RuntimeException("Unable to read plugin asset '{$filePath}'.");
        }

        return $base64 ? base64_encode($contents) : $contents;
    }

    public function clearCache(): bool
    {
        $pluginAssetTags = array_map(
            fn(string $pluginName): string => $this->getPluginAssetCacheTag($pluginName),
            array_keys($this->pluginManager->getPlugins())
        );
        $cacheDeleted = $this->cache->delete(['system.libraries.assets', ...$pluginAssetTags]);
        $this->pluginAssetIndexes = [];

        return $cacheDeleted > 0;
    }
}