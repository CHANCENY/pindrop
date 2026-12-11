<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use DI\Container;
use Simp\Pindrop\Services\EnvServiceProvider;
use Simp\Pindrop\Templating\CoreTwigExtension;
use Simp\Pindrop\Theme\ThemeManager;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class CoreTwigExtensionTest extends TestCase
{
    public function testGeneralHelpersAreAvailableWithoutMenuServices(): void
    {
        $extension = new CoreTwigExtension(
            $this->createStub(ThemeManager::class),
            $this->createStub(EnvServiceProvider::class)
        );

        $functionNames = array_map(
            static fn($function): string => $function->getName(),
            $extension->getFunctions()
        );
        $filterNames = array_map(
            static fn($filter): string => $filter->getName(),
            $extension->getFilters()
        );

        self::assertContains('base64encode', $functionNames);
        self::assertContains('json_decode', $functionNames);
        self::assertNotContains('menu_group', $functionNames);
        self::assertContains('json_decode', $filterNames);
    }

    public function testExtractedFunctionsAndFiltersRenderThroughTwig(): void
    {
        $extension = new CoreTwigExtension(
            $this->createStub(ThemeManager::class),
            $this->createStub(EnvServiceProvider::class)
        );
        $twig = new Environment(new ArrayLoader([
            'test' => "{{ json_decode('{\"enabled\":true}').enabled ? 'yes' : 'no' }}|"
                . "{{ '{\"name\":\"Ada\"}'|json_decode|json_encode }}|"
                . "{{ base64encode('ok') }}",
        ]), ['autoescape' => false]);
        $twig->addExtension($extension);

        self::assertSame('yes|{"name":"Ada"}|b2s=', $twig->render('test'));
    }

    public function testPluginAssetFunctionDelegatesToLibraryAssets(): void
    {
        $library = new class {
            public function getPluginAsset(
                string $pluginName,
                string $assetType,
                string $assetName,
                string $returnType
            ): string {
                return "/modules/contrib/{$pluginName}/assets/{$assetType}/{$assetName}:{$returnType}";
            }
        };
        $container = $this->createMock(Container::class);
        $container->method('has')->willReturnCallback(static fn(string $id): bool => $id === 'library');
        $container->expects(self::once())->method('get')->with('library')->willReturn($library);

        $extension = new CoreTwigExtension(
            $this->createStub(ThemeManager::class),
            $this->createStub(EnvServiceProvider::class),
            $container
        );
        $twig = new Environment(new ArrayLoader([
            'test' => "{{ plugin_asset('admin', 'css', 'admin.css', 'FILE_CONTENT') }}",
        ]));
        $twig->addExtension($extension);

        self::assertSame(
            '/modules/contrib/admin/assets/css/admin.css:FILE_CONTENT',
            $twig->render('test')
        );
    }
}
