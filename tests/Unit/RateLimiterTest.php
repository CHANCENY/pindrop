<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Simp\Pindrop\Security\RateLimit\RateLimiter;

final class RateLimiterTest extends TestCase
{
    private string $storageDirectory;

    protected function setUp(): void
    {
        $this->storageDirectory = sys_get_temp_dir() . '/pindrop-rate-limiter-test-' . bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->storageDirectory . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->storageDirectory)) {
            rmdir($this->storageDirectory);
        }
    }

    public function testBurstLimitBlocksTheTwentyFirstRequestAndResetsAfterFiveSeconds(): void
    {
        $now = 1_000;
        $limiter = new RateLimiter($this->storageDirectory, static function () use (&$now): int {
            return $now;
        });

        for ($request = 0; $request < 20; $request++) {
            self::assertTrue($limiter->consume('192.0.2.10')['allowed']);
        }

        self::assertSame(
            ['allowed' => false, 'retry_after' => 5],
            $limiter->consume('192.0.2.10')
        );

        $now += 5;
        self::assertTrue($limiter->consume('192.0.2.10')['allowed']);
    }

    public function testSustainedLimitBlocksAfterThreeHundredRequestsInFiveMinutes(): void
    {
        $now = 1_000;
        $limiter = new RateLimiter($this->storageDirectory, static function () use (&$now): int {
            return $now;
        });

        for ($request = 1; $request <= 300; $request++) {
            if ($request > 1 && ($request - 1) % 15 === 0) {
                $now += 5;
            }
            $limiter->consume('192.0.2.11');
        }

        $result = $limiter->consume('192.0.2.11');
        self::assertFalse($result['allowed']);
        self::assertGreaterThan(0, $result['retry_after']);
    }
}
