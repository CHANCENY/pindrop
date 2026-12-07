<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withPaths([
        __DIR__ . '/bootstrap.inc',
        __DIR__ . '/cli',
        __DIR__ . '/core',
        __DIR__ . '/docs/index.php',
        __DIR__ . '/index.php',
        __DIR__ . '/modules',
        __DIR__ . '/pindrop',
    ])
    ->withFileExtensions(['php', 'inc'])
    ->withPhpSets(php85: true);
