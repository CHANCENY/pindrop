<?php

declare(strict_types=1);

namespace Simp\Pindrop\Config;

/**
 * Access to YAML config files stored in the CONFIG directory.
 *
 * A config name maps to a file: "{CONFIG}/{name}.yml".
 * Keys use dot notation for nested values: "theme.settings.logo".
 */
interface ConfigInterface
{
    /**
     * Get the config directory path.
     */
    public function getRoot(): string;

    /**
     * Get the full path of a config file.
     */
    public function path(string $name): string;

    /**
     * Check if a config file exists.
     */
    public function exists(string $name): bool;

    /**
     * List all config names in the config directory.
     *
     * @return string[]
     */
    public function list(): array;

    /**
     * Get one value or the full file data.
     *
     * @param string $name Config file name, without or with ".yml".
     * @param string|null $key Dot path to a value. Null returns the full data.
     * @param mixed $default Value to return when the file or key is missing.
     */
    public function get(string $name, ?string $key = null, mixed $default = null): mixed;

    /**
     * Get all values in a config file.
     */
    public function all(string $name): array;

    /**
     * Check if a config file exists, or if a key exists in the file.
     */
    public function has(string $name, ?string $key = null): bool;

    /**
     * Write all data to a config file. Creates the file if it does not exist.
     */
    public function write(string $name, array $data): bool;

    /**
     * Set one value in a config file. Creates the file if it does not exist.
     */
    public function set(string $name, string $key, mixed $value): bool;

    /**
     * Merge data into the top level of a config file.
     */
    public function merge(string $name, array $data): bool;

    /**
     * Delete a config file, or delete one key from it when a key is given.
     */
    public function delete(string $name, ?string $key = null): bool;
}
