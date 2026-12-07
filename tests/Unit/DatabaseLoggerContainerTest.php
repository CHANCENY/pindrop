<?php

declare(strict_types=1);

namespace Tests\Unit;

use DI\Container;
use DI\ContainerBuilder;
use PHPUnit\Framework\TestCase;
use Simp\Pindrop\Logger\DatabaseLogger;
use Simp\Pindrop\Logger\LoggerInterface;
use Simp\Pindrop\Logger\LoggerServiceProvider;
use Simp\Pindrop\Services\DatabaseServiceProvider;
use Simp\Pindrop\Services\EnvServiceProvider;

final class DatabaseLoggerContainerTest extends TestCase
{
    private Container $container;
    private array $originalEnvironment = [];

    protected function setUp(): void
    {
        parent::setUp();

        $environment = [
            'LOG_DRIVER' => 'database',
            'LOG_ENABLED' => 'true',
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => '3306',
            'DB_DATABASE' => 'pindrop_test',
            'DB_USERNAME' => 'test',
            'DB_PASSWORD' => 'test',
        ];

        foreach (array_keys($environment) as $key) {
            $this->originalEnvironment[$key] = getenv($key);
        }

        $envProvider = $this->createStub(EnvServiceProvider::class);
        foreach ($environment as $key => $value) {
            putenv("$key=$value");
        }

        $builder = new ContainerBuilder();
        (new LoggerServiceProvider($envProvider))->configureContainer($builder);
        (new DatabaseServiceProvider($envProvider))->configureContainer($builder);

        $this->container = $builder->build();
    }

    protected function tearDown(): void
    {
        foreach ($this->originalEnvironment as $key => $value) {
            if ($value === false) {
                putenv($key);
            } else {
                putenv("$key=$value");
            }
        }

        parent::tearDown();
    }

    public function testDatabaseLoggerCanBeResolvedWithoutResolvingDatabaseServiceRecursively(): void
    {
        self::assertInstanceOf(DatabaseLogger::class, $this->container->get(LoggerInterface::class));
    }
}
