<?php

declare(strict_types=1);

namespace App\Support\View;

use RuntimeException;

/** Atomic compiled-view publication with bounded retries for Windows file locks. */
class AtomicBladeCacheWriter
{
    private const DELAYS_US = [50_000, 100_000, 200_000, 400_000, 800_000];

    public function replace(string $path, string $contents, ?int $mode = null): void
    {
        clearstatcache(true, $path);
        $path = realpath($path) ?: $path;
        $directory = realpath(dirname($path));
        if ($directory === false || ! is_dir($directory)) {
            throw new RuntimeException('Compiled view directory does not exist: '.dirname($path));
        }

        // Keep the staging file on the same filesystem as the destination.
        $temporary = @tempnam($directory, 'blade-');
        if ($temporary === false) {
            throw new RuntimeException('Unable to create compiled view staging file: '.$directory);
        }

        try {
            if (realpath(dirname($temporary)) !== $directory) {
                throw new RuntimeException('Compiled view staging file was created outside its cache directory.');
            }
            if ($mode !== null || PHP_OS_FAMILY !== 'Windows') {
                @chmod($temporary, $mode ?? (0666 & ~umask()));
            }
            if (@file_put_contents($temporary, $contents) !== strlen($contents)) {
                throw new RuntimeException('Unable to write complete compiled view: '.$path);
            }

            $expected = hash('sha256', $contents);
            $attempts = count(self::DELAYS_US) + 1;
            for ($attempt = 0; $attempt < $attempts; ++$attempt) {
                if ($this->move($temporary, $path)) {
                    clearstatcache(true, $path);
                    $this->invalidateOpcodeCache($path);
                    return;
                }

                // Another worker may have published exactly the same output already.
                clearstatcache(true, $path);
                $actual = is_file($path) ? @hash_file('sha256', $path) : false;
                if ($actual !== false && hash_equals($expected, $actual)) {
                    $this->invalidateOpcodeCache($path);
                    return;
                }

                if ($attempt < count(self::DELAYS_US)) {
                    $this->pause(self::DELAYS_US[$attempt]);
                }
            }

            // Never delete or overwrite the destination in place, or serve stale PHP.
            throw new RuntimeException('Unable to atomically replace compiled view after 6 attempts: '.$path.' (check Windows file locks or permissions).');
        } finally {
            clearstatcache(true, $temporary);
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    protected function move(string $source, string $target): bool
    {
        return @rename($source, $target);
    }

    protected function pause(int $microseconds): void
    {
        usleep($microseconds);
    }

    private function invalidateOpcodeCache(string $path): void
    {
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($path, true);
        }
    }
}
