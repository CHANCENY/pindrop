<?php

declare(strict_types=1);

namespace Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Simp\Pindrop\Caching\Cache;
use Simp\Pindrop\Database\DatabaseService;
use Simp\Pindrop\Plugin\PluginManager;
use Simp\Pindrop\Services\EnvServiceProvider;
use Simp\Pindrop\Templating\LibraryAssets;

final class LibraryAssetsTest extends TestCase
{
    private string $pluginRoot;
    private array $plugins = [];
    private LibraryAssets $assets;

    protected function setUp(): void
    {
        $this->pluginRoot = sys_get_temp_dir() . '/pindrop-plugin-assets-' . bin2hex(random_bytes(6));
        $this->createPlugin('alpha', [
            'assets/css/admin.css' => '.admin { color: red; }',
            'assets/cron.js' => 'window.plugin = "alpha";',
        ]);
        $this->createPlugin('beta', [
            'assets/css/admin.css' => '.admin { color: blue; }',
        ]);

        $pluginManager = $this->createStub(PluginManager::class);
        $pluginManager->method('getPlugin')->willReturnCallback(
            fn(string $pluginName): ?array => $this->plugins[$pluginName] ?? null
        );
        $pluginManager->method('getPluginsYamlContent')->willReturn([]);

        $envProvider = $this->createStub(EnvServiceProvider::class);
        $envProvider->method('get')->willReturnCallback(
            fn(string $key, mixed $default = null): mixed => match ($key) {
                'APP_ENV' => 'development',
                'PLUGIN_ROOT' => $this->pluginRoot,
                default => $default,
            }
        );

        $this->assets = new LibraryAssets(
            $this->createStub(DatabaseService::class),
            $this->createStub(Cache::class),
            $pluginManager,
            $envProvider
        );
    }

    protected function tearDown(): void
    {
        if (!isset($this->pluginRoot) || !is_dir($this->pluginRoot)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->pluginRoot, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->pluginRoot);
    }

    public function testPluginAssetsSupportPathContentAndBase64Returns(): void
    {
        self::assertSame(
            '/modules/custom/alpha/assets/css/admin.css',
            $this->assets->getPluginAsset('alpha', 'css', 'admin.css')
        );
        self::assertSame(
            '.admin { color: red; }',
            $this->assets->getPluginAsset('alpha', 'css', 'admin.css', LibraryAssets::FILE_CONTENT)
        );
        self::assertSame(
            base64_encode('window.plugin = "alpha";'),
            $this->assets->getPluginAsset('alpha', 'js', 'cron.js', LibraryAssets::FILE_BASE64)
        );
        self::assertSame(
            '.admin { color: blue; }',
            $this->assets->getPluginAsset('beta', 'css', 'admin.css', LibraryAssets::FILE_CONTENT)
        );
    }

    public function testPluginAssetPathsCannotTraverseOutsideAssets(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->assets->getPluginAsset('alpha', 'css', '../admin.css');
    }

    public function testUnsupportedAssetTypesAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->assets->getPluginAsset('alpha', 'video', 'intro.mp4');
    }

    private function createPlugin(string $pluginName, array $files): void
    {
        $pluginPath = $this->pluginRoot . '/custom/' . $pluginName;
        foreach ($files as $relativePath => $contents) {
            $filePath = $pluginPath . '/' . $relativePath;
            $directory = dirname($filePath);
            if (!is_dir($directory)) {
                mkdir($directory, 0755, true);
            }
            file_put_contents($filePath, $contents);
        }

        $this->plugins[$pluginName] = [
            'id' => $pluginName,
            'path' => $pluginPath,
            'category' => 'custom',
        ];
    }
}
