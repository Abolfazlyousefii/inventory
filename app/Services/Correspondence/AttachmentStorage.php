<?php

namespace App\Services\Correspondence;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/** New attachments use the private messenger bucket; legacy keys remain local. */
final class AttachmentStorage
{
    public const DISK = 'messenger_s3';
    public const PREFIX = 'correspondence/s3/';

    public static function store(UploadedFile $file): string
    {
        $disk = self::privateDisk();
        $key = self::PREFIX.(string) Str::uuid();
        try {
            $stored = $disk->putFileAs(rtrim(self::PREFIX, '/'), $file, basename($key), [
                'visibility' => 'private',
                'ContentType' => 'application/octet-stream',
                'CacheControl' => 'private, no-store',
            ]);
            if ($stored !== $key) {
                throw new RuntimeException('Unable to store correspondence attachment.');
            }
        } catch (Throwable $error) {
            self::discard([$key]);
            throw new RuntimeException('Unable to store correspondence attachment.', 0, $error);
        }
        return $key;
    }

    public static function diskFor(string $path): FilesystemAdapter
    {
        if (str_starts_with($path, self::PREFIX)) {
            if (!preg_match('#^correspondence/s3/[a-f0-9-]{36}$#D', $path)) {
                throw new RuntimeException('Invalid correspondence object key.');
            }
            return self::privateDisk();
        }
        // The previous uploader stored a single hashed filename under correspondence/.
        if (!preg_match('#^correspondence/[^/\\\\]+$#D', $path)) {
            throw new RuntimeException('Invalid legacy correspondence path.');
        }
        return Storage::disk('local');
    }

    public static function discard(array $paths): void
    {
        foreach ($paths as $path) {
            try {
                if (!self::diskFor($path)->delete($path)) {
                    throw new RuntimeException('Correspondence attachment cleanup failed.');
                }
            } catch (Throwable $error) {
                // Cleanup must not turn a committed letter into a failed request.
                // Log a generic warning without private paths or storage credentials.
                try { report(new RuntimeException('Correspondence attachment cleanup failed.')); }
                catch (Throwable) { /* Best effort only. */ }
            }
        }
    }

    private static function privateDisk(): FilesystemAdapter
    {
        $bucket = config('filesystems.disks.'.self::DISK.'.bucket');
        if (!is_string($bucket) || trim($bucket) === '' || $bucket === config('filesystems.disks.arvan.bucket')) {
            throw new RuntimeException('A separate private messenger bucket is required.');
        }
        return Storage::disk(self::DISK);
    }
}
