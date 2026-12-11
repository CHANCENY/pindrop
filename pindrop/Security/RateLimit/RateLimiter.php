<?php

declare(strict_types=1);

namespace Simp\Pindrop\Security\RateLimit;

use Closure;
use RuntimeException;

final class RateLimiter
{
    private const WINDOWS = [
        'burst' => ['limit' => 20, 'seconds' => 5],
        'sustained' => ['limit' => 300, 'seconds' => 300],
    ];

    private readonly Closure $clock;

    public function __construct(
        private readonly string $storageDirectory,
        ?callable $clock = null
    ) {
        $this->clock = $clock === null
            ? static fn(): int => time()
            : Closure::fromCallable($clock);
    }

    /**
     * Count a request for a client and return its allowance and retry delay.
     *
     * @return array{allowed: bool, retry_after: int}
     */
    public function consume(string $clientIdentifier): array
    {
        $now = ($this->clock)();
        $clientFile = rtrim($this->storageDirectory, DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR
            . hash('sha256', $clientIdentifier)
            . '.json';

        $this->ensureStorageDirectory();
        $maintenanceLock = $this->openMaintenanceLock();
        if (!flock($maintenanceLock, LOCK_SH)) {
            fclose($maintenanceLock);
            throw new RuntimeException('Unable to lock the rate-limit storage directory.');
        }

        $handle = fopen($clientFile, 'c+');
        if ($handle === false) {
            flock($maintenanceLock, LOCK_UN);
            fclose($maintenanceLock);
            throw new RuntimeException('Unable to open the rate-limit state file.');
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException('Unable to lock the rate-limit state file.');
            }

            if (!chmod($clientFile, 0600)) {
                throw new RuntimeException('Unable to secure the rate-limit state file.');
            }

            rewind($handle);
            $contents = stream_get_contents($handle);
            if ($contents === false) {
                throw new RuntimeException('Unable to read the rate-limit state file.');
            }

            $state = $contents === '' ? [] : json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
            if (!\is_array($state)) {
                throw new RuntimeException('Rate-limit state is not a valid JSON object.');
            }

            $retryAfter = 0;
            foreach (self::WINDOWS as $name => $policy) {
                $window = $state[$name] ?? null;
                if ($window !== null && (
                    !\is_array($window)
                    || !isset($window['started_at'], $window['count'])
                    || !\is_int($window['started_at'])
                    || !\is_int($window['count'])
                )) {
                    throw new RuntimeException('Rate-limit state contains an invalid window.');
                }

                if ($window === null || $now >= $window['started_at'] + $policy['seconds']) {
                    $window = ['started_at' => $now, 'count' => 0];
                }

                $window['count']++;
                $state[$name] = $window;

                if ($window['count'] > $policy['limit']) {
                    $retryAfter = max(
                        $retryAfter,
                        $window['started_at'] + $policy['seconds'] - $now
                    );
                }
            }

            $encodedState = json_encode($state, JSON_THROW_ON_ERROR);
            if (!ftruncate($handle, 0) || !rewind($handle)) {
                throw new RuntimeException('Unable to update the rate-limit state file.');
            }

            if (fwrite($handle, $encodedState) !== \strlen($encodedState) || !fflush($handle)) {
                throw new RuntimeException('Unable to persist the rate-limit state file.');
            }

            $result = [
                'allowed' => $retryAfter === 0,
                'retry_after' => max(0, $retryAfter),
            ];
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
            flock($maintenanceLock, LOCK_UN);
            fclose($maintenanceLock);
        }

        if (random_int(1, 100) === 1) {
            $this->removeExpiredFiles($now);
        }

        return $result;
    }

    private function ensureStorageDirectory(): void
    {
        if (!is_dir($this->storageDirectory)
            && !mkdir($this->storageDirectory, 0700, true)
            && !is_dir($this->storageDirectory)
        ) {
            throw new RuntimeException('Unable to create the rate-limit storage directory.');
        }

        if (!is_writable($this->storageDirectory)) {
            throw new RuntimeException('Rate-limit storage directory is not writable.');
        }
    }

    /**
     * @return resource
     */
    private function openMaintenanceLock()
    {
        $lockFile = rtrim($this->storageDirectory, DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR
            . 'maintenance.lock';
        $handle = fopen($lockFile, 'c+');
        if ($handle === false) {
            throw new RuntimeException('Unable to open the rate-limit maintenance lock.');
        }

        if (!chmod($lockFile, 0600)) {
            fclose($handle);
            throw new RuntimeException('Unable to secure the rate-limit maintenance lock.');
        }

        return $handle;
    }

    private function removeExpiredFiles(int $now): void
    {
        $maintenanceLock = $this->openMaintenanceLock();
        try {
            if (!flock($maintenanceLock, LOCK_EX)) {
                throw new RuntimeException('Unable to lock rate-limit storage for cleanup.');
            }

            $expiration = $now - 600;
            foreach (glob(rtrim($this->storageDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '*.json') ?: [] as $file) {
                $modifiedAt = filemtime($file);
                if ($modifiedAt === false) {
                    throw new RuntimeException('Unable to inspect a rate-limit state file.');
                }
                if ($modifiedAt < $expiration && !unlink($file)) {
                    throw new RuntimeException('Unable to remove an expired rate-limit state file.');
                }
            }
        } finally {
            flock($maintenanceLock, LOCK_UN);
            fclose($maintenanceLock);
        }
    }
}
