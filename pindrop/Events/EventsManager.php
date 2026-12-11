<?php

namespace Simp\Pindrop\Events;

use Simp\Pindrop\Events\SystemEvents\Events;
use Simp\Pindrop\Plugin\PluginManager;

class EventsManager
{
    protected array $events = [];
    protected array $eventListeners = [];
    private ?string $registrySignature = null;

    public function __construct(protected PluginManager $pluginManager)
    {
        $this->refreshRegistry();
    }

    private function refreshRegistry(): void
    {
        $enabledPlugins = $this->pluginManager->getEnabledPlugins();
        $pluginState = array_map(
            static fn($pluginId, $plugin): array => [$pluginId, $plugin['path'] ?? null],
            array_keys($enabledPlugins),
            array_values($enabledPlugins)
        );
        $signature = hash('sha256', serialize($pluginState));

        if ($signature === $this->registrySignature) {
            return;
        }

        $events = $this->loadEvents($enabledPlugins);
        $this->events = $events;
        $this->eventListeners = $this->loadSubscribers($enabledPlugins, $events);
        $this->registrySignature = $signature;
    }

    protected function loadEvents(array $enabledPlugins): array
    {
        // load all defaults events
        $defaultEvents = new \ReflectionClass(Events::class);

        // get all constants
        $events = $defaultEvents->getConstants();

        // load events defined in plugins
        $pluginEventsFiles = array_map(function ($plugin): ?string {
            $path = $plugin['path'] . DIRECTORY_SEPARATOR . "src" . DIRECTORY_SEPARATOR . "Plugin" . DIRECTORY_SEPARATOR . "Events" . DIRECTORY_SEPARATOR . "Events.php";
            if (file_exists($path)) {
                $namespace = null;
                $className = null;
                $lines = file($path); // read file into lines
                foreach ($lines as $line) {
                    $line = trim($line);

                    // match namespace
                    if (preg_match('/^namespace\s+(.+);$/', $line, $matches)) {
                        $namespace = $matches[1];
                    }

                    // match class
                    if (preg_match('/^class\s+([a-zA-Z0-9_]+)/', $line, $matches)) {
                        $className = $matches[1];
                        break; // found class, no need to continue
                    }
                }
                if ($namespace && $className) {
                    // fully qualified class name
                    return $namespace . '\\' . $className;
                }
            }
            return null;
        }, $enabledPlugins);

        foreach (array_filter($pluginEventsFiles) as $file) {

            if (!empty($file) && class_exists($file)) {
                $reflection = new \ReflectionClass($file);
                $eventTemp = $reflection->getConstants();
                foreach ($eventTemp as $key => $event) {
                    if (!array_key_exists($key, $events) && !in_array($event, $events)) {
                        $events[$key] = $event;
                    }
                }
            }
        }

        return $events;
    }

    protected function loadSubscribers(array $enabledPlugins, array $events): array
    {
        $pluginEventsSubscriberFiles = array_map(function ($plugin): ?string {
            $path = $plugin['path'] . DIRECTORY_SEPARATOR . "src" . DIRECTORY_SEPARATOR . "Plugin" . DIRECTORY_SEPARATOR . "Events" . DIRECTORY_SEPARATOR . "EventsSubscriber.php";
            if (file_exists($path)) {
                $namespace = null;
                $className = null;
                $lines = file($path); // read file into lines
                foreach ($lines as $line) {
                    $line = trim($line);

                    // match namespace
                    if (preg_match('/^namespace\s+(.+);$/', $line, $matches)) {
                        $namespace = $matches[1];
                    }

                    // match class
                    if (preg_match('/^class\s+([a-zA-Z0-9_]+)/', $line, $matches)) {
                        $className = $matches[1];
                        break; // found class, no need to continue
                    }
                }
                if ($namespace && $className) {
                    // fully qualified class name
                    return $namespace . '\\' . $className;
                }
            }
            return null;
        }, $enabledPlugins);

        $subscribers = [];
        foreach (array_filter($pluginEventsSubscriberFiles) as $file) {
            if (!empty($file) && class_exists($file)) {
                $reflection = new \ReflectionClass($file);
                $object = $reflection->newInstance();
                if ($object instanceof EventsSubscriberInterface) {
                    $subs = $object->getSubscribedEvents();
                    foreach ($events as $event) {
                        if (!empty($subs[$event])) {
                            $subscribers[$event][] = $subs[$event];
                        }
                    }
                }
            }
        }

        return $subscribers;
    }

    private function buildEventEmitter(array|EventEmitter|null $eventArguments): EventEmitter
    {
        $eventEmitter = new EventEmitter();
        $eventEmitter->options = [];
        $eventEmitter->raw = $eventArguments;
        return $eventEmitter;
    }

    public function invokeEvents(string $eventName, array $eventArguments = []): array|null|EventEmitter
    {
        $this->refreshRegistry();
        $resultsStore = $eventArguments;
        $eventSubscribers = $this->eventListeners[$eventName] ?? [];

        foreach ($eventSubscribers as $eventSubscriber) {
            $eventEmitter = $this->buildEventEmitter($resultsStore);
            try {
                $listenerResult = call_user_func($eventSubscriber, $eventEmitter);
            } catch (\Throwable $e) {
                error_log(sprintf(
                    '[Pindrop] Listener failed for event "%s": %s',
                    $eventName,
                    $e->getMessage()
                ));
                throw $e;
            }

            if ($listenerResult === null) {
                $resultsStore = $eventEmitter->raw;
            } elseif ($listenerResult instanceof EventEmitter) {
                $resultsStore = $listenerResult->raw;
            } elseif (is_array($listenerResult)) {
                $resultsStore = $listenerResult;
            } else {
                throw new \UnexpectedValueException(
                    sprintf('Listeners for event "%s" must return an array, EventEmitter, or null.', $eventName)
                );
            }
        }

        return $resultsStore;
    }

}