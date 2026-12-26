<?php

declare(strict_types=1);

namespace Simp\Pindrop\FileSystem;

use RuntimeException;
use Simp\StreamWrapper\Stream\StreamWrapper;

/**
 * One wrapper for any number of protocols.
 *
 * PHP does not tell the constructor which protocol is in use, so every method
 * that receives a path picks the protocol and folder from that path first.
 */
class ConfigurableStreamWrapper extends StreamWrapper
{
    /** @var array<string, string> protocol => directory */
    private static array $basePaths = [];

    protected string $stream_name;

    protected string $base_path;

    public static function configure(string $protocol, string $basePath): void
    {
        self::$basePaths[$protocol] = $basePath;
    }

    public function __construct()
    {
        parent::__construct();

        // Default for code that creates the class directly, e.g. getbase_path()
        $this->stream_name = 'public';
        $this->base_path = self::$basePaths['public'] ?? self::defaultPublicPath();
    }

    private static function defaultPublicPath(): string
    {
        return $_ENV['PUBLIC_STREAM_DIR'];
    }

    private function useProtocolOf(string $path): void
    {
        $protocol = strstr($path, '://', true);
        $basePath = self::$basePaths[$protocol]
            ?? ($protocol === 'public' ? self::defaultPublicPath() : null);

        // Never fall back to the public folder for another protocol
        if ($basePath === null) {
            throw new RuntimeException("No base_path configured for {$protocol}://");
        }

        $this->stream_name = $protocol;
        $this->base_path = $basePath;
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$opened_path): bool
    {
        $this->useProtocolOf($path);
        return parent::stream_open($path, $mode, $options, $opened_path);
    }

    public function url_stat(string $path, int $flags): array|false
    {
        $this->useProtocolOf($path);
        return parent::url_stat($path, $flags);
    }

    public function mkdir(string $path, int $mode, int $options): bool
    {
        $this->useProtocolOf($path);
        return parent::mkdir($path, $mode, $options);
    }

    public function unlink(string $path): bool
    {
        $this->useProtocolOf($path);
        return parent::unlink($path);
    }

    public function rename(string $path_from, string $path_to): bool
    {
        $this->useProtocolOf($path_from);
        return parent::rename($path_from, $path_to);
    }

    public function rmdir(string $path, int $options): bool
    {
        $this->useProtocolOf($path);
        return parent::rmdir($path, $options);
    }

    public function dir_opendir(string $path, int $options): bool
    {
        $this->useProtocolOf($path);
        return parent::dir_opendir($path, $options);
    }

    public function stream_metadata(string $path, int $option, mixed $value): bool
    {
        $this->useProtocolOf($path);
        return parent::stream_metadata($path, $option, $value);
    }
}
