<?php

declare(strict_types=1);

// Run: php tests/Support/WindowsBladeCacheRegression.php
require dirname(__DIR__, 2).'/app/Support/View/AtomicBladeCacheWriter.php';

use App\Support\View\AtomicBladeCacheWriter;

function check(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

$directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'blade-cache-test-'.bin2hex(random_bytes(8));
mkdir($directory, 0700);
$target = $directory.DIRECTORY_SEPARATOR.'compiled.php';
$checks = 0;

try {
    $writer = new AtomicBladeCacheWriter();
    $writer->replace($target, '<?php echo "first";');
    check(file_get_contents($target) === '<?php echo "first";', 'Initial atomic write failed.');
    $writer->replace($target, '<?php echo "second";');
    check(file_get_contents($target) === '<?php echo "second";', 'Replacement failed.');
    $checks += 2;

    // Reproduce a Windows sharing violation for the first two rename attempts.
    $writer = new class extends AtomicBladeCacheWriter {
        public int $attempts = 0;
        protected function move(string $source, string $target): bool
        {
            ++$this->attempts;
            return $this->attempts <= 2 ? false : parent::move($source, $target);
        }
        protected function pause(int $microseconds): void {}
    };
    $writer->replace($target, '<?php echo "recovered";');
    check($writer->attempts === 3 && file_get_contents($target) === '<?php echo "recovered";', 'Transient sharing violation not recovered.');
    ++$checks;

    // Another worker publishes the exact same compiled content during the rename.
    $writer = new class extends AtomicBladeCacheWriter {
        public int $attempts = 0;
        protected function move(string $source, string $target): bool
        {
            ++$this->attempts;
            file_put_contents($target, file_get_contents($source));
            return false;
        }
        protected function pause(int $microseconds): void {}
    };
    $writer->replace($target, '<?php echo "concurrent";');
    check($writer->attempts === 1 && file_get_contents($target) === '<?php echo "concurrent";', 'Identical concurrent result was not accepted.');
    ++$checks;

    // A permanent error must never delete, truncate, or silently serve stale content.
    $writer = new class extends AtomicBladeCacheWriter {
        public int $attempts = 0;
        protected function move(string $source, string $target): bool
        {
            ++$this->attempts;
            return false;
        }
        protected function pause(int $microseconds): void {}
    };
    $failed = false;
    try {
        $writer->replace($target, '<?php echo "different";');
    } catch (RuntimeException $exception) {
        $failed = str_contains($exception->getMessage(), 'Unable to atomically replace');
    }
    check($failed && $writer->attempts === 6, 'Persistent failure did not terminate as expected.');
    check(file_get_contents($target) === '<?php echo "concurrent";', 'Existing compiled file was damaged.');
    check(count(glob($directory.DIRECTORY_SEPARATOR.'*')) === 1, 'Temporary files leaked.');
    $checks += 3;
    echo "PASS: {$checks} assertions (simulated lock + real filesystem writes).\n";
} finally {
    foreach (glob($directory.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($directory);
}
