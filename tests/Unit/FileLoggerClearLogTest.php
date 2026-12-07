<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Simp\Pindrop\Logger\FileLogger;

final class FileLoggerClearLogTest extends TestCase
{
    public function testClearLogRemovesActiveAndAllNumericRotations(): void
    {
        $directory = sys_get_temp_dir() . '/pindrop-file-logger-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($directory, 0700));

        $path = $directory . '/app.log';
        $logger = new FileLogger($path, maxFiles: 2);
        $rotatedFiles = [$path . '.1', $path . '.7'];
        $otherFile = $path . '.archive';
        $files = [$path, ...$rotatedFiles, $otherFile];

        try {
            foreach ($files as $file) {
                self::assertNotFalse(file_put_contents($file, 'log entry'));
            }

            $logger->clearLog();

            self::assertFileDoesNotExist($path);
            foreach ($rotatedFiles as $file) {
                self::assertFileDoesNotExist($file);
            }
            self::assertFileExists($otherFile);
        } finally {
            foreach ($files as $file) {
                if (file_exists($file)) {
                    unlink($file);
                }
            }
            rmdir($directory);
        }
    }
}
