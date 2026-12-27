<?php

declare(strict_types=1);

namespace Simp\Pindrop\Config;

use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Read, write and delete YAML files in the CONFIG directory.
 *
 * The config directory comes from $_ENV['CONFIG'].
 */
class ConfigManager implements ConfigInterface
{
    private const NAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_.-]*$/';

    private string $root;

    public function __construct(?string $root = null)
    {
        $configured = $root ?? ($_ENV['CONFIG'] ?? null) ?? (getenv('CONFIG') ?: null);

        if (!is_string($configured) || trim($configured) === '') {
            throw new ConfigException('The CONFIG environment variable is not set.');
        }

        $this->root = rtrim($configured, '/\\');
    }

    public function getRoot(): string
    {
        return $this->root;
    }

    public function path(string $name): string
    {
        $name = trim($name);

        if (str_ends_with($name, '.yml')) {
            $name = substr($name, 0, -4);
        }

        if ($name === '' || !preg_match(self::NAME_PATTERN, $name) || str_contains($name, '..')) {
            throw new ConfigException("Invalid config name: '{$name}'.");
        }

        return $this->root . DIRECTORY_SEPARATOR . $name . '.yml';
    }

    public function exists(string $name): bool
    {
        return is_file($this->path($name));
    }

    public function list(): array
    {
        if (!is_dir($this->root)) {
            return [];
        }

        $items = scandir($this->root);
        if ($items === false) {
            return [];
        }

        $names = [];
        foreach ($items as $item) {
            if (!str_ends_with($item, '.yml')) {
                continue;
            }
            if (!is_file($this->root . DIRECTORY_SEPARATOR . $item)) {
                continue;
            }
            $names[] = substr($item, 0, -4);
        }

        sort($names);

        return $names;
    }

    public function get(string $name, ?string $key = null, mixed $default = null): mixed
    {
        $data = $this->all($name);

        if ($key === null || $key === '') {
            return $data;
        }

        $found = false;
        $value = $this->find($data, $key, $found);

        return $found ? $value : $default;
    }

    public function all(string $name): array
    {
        $file = $this->path($name);

        if (!is_file($file)) {
            return [];
        }

        try {
            $data = Yaml::parseFile($file);
        } catch (ParseException $e) {
            throw new ConfigException("Failed to parse config '{$name}': " . $e->getMessage(), 0, $e);
        }

        return is_array($data) ? $data : [];
    }

    public function has(string $name, ?string $key = null): bool
    {
        $file = $this->path($name);

        if (!is_file($file)) {
            return false;
        }

        if ($key === null || $key === '') {
            return true;
        }

        $found = false;
        $this->find($this->all($name), $key, $found);

        return $found;
    }

    public function write(string $name, array $data): bool
    {
        $file = $this->path($name);

        $this->ensureDirectory();

        $yaml = Yaml::dump($data, 4, 2);

        return file_put_contents($file, $yaml, LOCK_EX) !== false;
    }

    public function set(string $name, string $key, mixed $value): bool
    {
        $data = $this->all($name);
        $segments = $this->segments($key);

        $target = &$data;
        foreach ($segments as $segment) {
            if (!is_array($target)) {
                $target = [];
            }
            if (!array_key_exists($segment, $target)) {
                $target[$segment] = [];
            }
            $target = &$target[$segment];
        }
        $target = $value;
        unset($target);

        return $this->write($name, $data);
    }

    public function merge(string $name, array $data): bool
    {
        $current = $this->all($name);

        return $this->write($name, array_replace_recursive($current, $data));
    }

    public function delete(string $name, ?string $key = null): bool
    {
        $file = $this->path($name);

        if ($key === null || $key === '') {
            if (!is_file($file)) {
                return false;
            }

            return unlink($file);
        }

        if (!is_file($file)) {
            return false;
        }

        $data = $this->all($name);
        $segments = $this->segments($key);
        $last = array_pop($segments);

        $target = &$data;
        foreach ($segments as $segment) {
            if (!is_array($target) || !array_key_exists($segment, $target)) {
                return false;
            }
            $target = &$target[$segment];
        }

        if (!is_array($target) || !array_key_exists($last, $target)) {
            return false;
        }

        unset($target[$last]);

        return $this->write($name, $data);
    }

    /**
     * @return string[]
     */
    private function segments(string $key): array
    {
        $segments = explode('.', trim($key));

        foreach ($segments as $segment) {
            if ($segment === '') {
                throw new ConfigException("Invalid config key: '{$key}'.");
            }
        }

        return $segments;
    }

    private function find(array $data, string $key, bool &$found): mixed
    {
        $target = $data;

        foreach ($this->segments($key) as $segment) {
            if (!is_array($target) || !array_key_exists($segment, $target)) {
                $found = false;
                return null;
            }
            $target = $target[$segment];
        }

        $found = true;

        return $target;
    }

    private function ensureDirectory(): void
    {
        if (is_dir($this->root)) {
            return;
        }

        if (!mkdir($this->root, 0775, true) && !is_dir($this->root)) {
            throw new ConfigException("Cannot create config directory: '{$this->root}'.");
        }
    }
}
