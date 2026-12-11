<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Simp\Pindrop\Events\EventEmitter;
use Simp\Pindrop\Events\EventsManager;
use Simp\Pindrop\Plugin\PluginManager;

final class EventsManagerTest extends TestCase
{
    public function testListenersCanMutateAndReplacePayloadsAndRegistryIsCached(): void
    {
        $pluginManager = $this->createStub(PluginManager::class);
        $enabledPlugins = [];
        $pluginManager->method('getEnabledPlugins')->willReturnCallback(
            static function () use (&$enabledPlugins): array {
                return $enabledPlugins;
            }
        );

        $manager = new class($pluginManager) extends EventsManager {
            public int $registryBuilds = 0;

            protected function loadEvents(array $enabledPlugins): array
            {
                $this->registryBuilds++;
                return [];
            }

            protected function loadSubscribers(array $enabledPlugins, array $events): array
            {
                $this->registryBuilds++;

                return [
                    'test.payload.changed' => [
                        static function (EventEmitter $event): void {
                            $event->count++;
                        },
                        static fn(EventEmitter $event): array => ['count' => $event->count * 2],
                    ],
                ];
            }
        };

        self::assertSame(
            ['count' => 4],
            $manager->invokeEvents('test.payload.changed', ['count' => 1])
        );
        self::assertSame(
            ['count' => 6],
            $manager->invokeEvents('test.payload.changed', ['count' => 2])
        );
        self::assertSame(2, $manager->registryBuilds);

        $enabledPlugins['test_plugin'] = ['path' => '/test/plugin'];
        $manager->invokeEvents('test.payload.changed', ['count' => 3]);
        self::assertSame(4, $manager->registryBuilds);

        $manager->invokeEvents('test.payload.changed', ['count' => 4]);
        self::assertSame(4, $manager->registryBuilds);
    }

    public function testEventWithoutListenersReturnsItsPayload(): void
    {
        $pluginManager = $this->createStub(PluginManager::class);
        $pluginManager->method('getEnabledPlugins')->willReturn([]);
        $manager = new EventsManager($pluginManager);

        self::assertSame(
            ['request_id' => 'abc'],
            $manager->invokeEvents('test.no_listeners', ['request_id' => 'abc'])
        );
    }
}
