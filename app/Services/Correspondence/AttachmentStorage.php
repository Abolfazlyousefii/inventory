<?php

namespace App\Services\Correspondence;

use Aws\Exception\AwsException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/** Each saved key identifies its own private store, even after cloud recovery. */
final class AttachmentStorage
{
    public const DISK = 'messenger_s3';
    public const PREFIX = 'correspondence/s3/';
    private const LOCAL_PREFIX = 'correspondence/private/';
    private const CLOUD_UNAVAILABLE = 'correspondence.cloud_unavailable';

    public static function store(UploadedFile $file): string
    {
        // Skip repeated connection attempts for a batch, but retry the cloud on the next request.
        $request = request();
        if (!$request->attributes->get(self::CLOUD_UNAVAILABLE)) {
            try {
                return self::write(self::PREFIX, $file);
            } catch (Throwable $error) {
                if (!self::unavailable($error)) {
                    self::fail($error);
                }
                $request->attributes->set(self::CLOUD_UNAVAILABLE, true);
                Log::warning('Correspondence cloud storage unavailable; using private host storage.', [
                    'exception' => $error::class,
                ]);
            }
        }

        try {
            return self::write(self::LOCAL_PREFIX, $file);
        } catch (Throwable $error) {
            self::fail($error);
        }
    }

    private static function write(string $prefix, UploadedFile $file): string
    {
        $key = $prefix.Str::uuid();
        $disk = self::diskFor($key);
        try {
            $stored = $disk->putFileAs(rtrim($prefix, '/'), $file, basename($key), [
                'visibility' => 'private',
                'directory_visibility' => 'private',
                'ContentType' => 'application/octet-stream',
                'CacheControl' => 'private, no-store',
            ]);
            if ($stored !== $key || ($prefix === self::LOCAL_PREFIX && $disk->size($key) !== filesize($file->getRealPath()))) {
                throw new RuntimeException('Unable to store correspondence attachment.');
            }
        } catch (Throwable $error) {
            self::discard([$key]);
            throw $error;
        }
        return $key;
    }

    private static function unavailable(Throwable $error): bool
    {
        // Flysystem wraps the SDK and transport exceptions. Never bypass invalid bucket or ACL settings.
        do {
            if ($error instanceof AwsException) {
                $status = $error->getStatusCode();
                if ($status !== null) {
                    return $status >= 500 || in_array($status, [408, 429], true);
                }
                if ($error->isConnectionError()) {
                    return true;
                }
            }
            if ($error instanceof ConnectException || ($error instanceof RequestException && !$error->hasResponse())) {
                return true;
            }
        } while ($error = $error->getPrevious());

        return false;
    }

    private static function fail(Throwable $error): never
    {
        Log::error('Could not save correspondence attachment.', ['exception' => $error::class]);
        throw ValidationException::withMessages([
            'attachments' => 'پیوست ذخیره نشد و تغییرات نامه ثبت نشد. متن و گیرندگان را بررسی کنید و فایل‌ها را دوباره انتخاب کنید.',
        ]);
    }

    public static function diskFor(string $path): FilesystemAdapter
    {
        if (str_starts_with($path, self::PREFIX) || str_starts_with($path, self::LOCAL_PREFIX)) {
            $prefix = str_starts_with($path, self::PREFIX) ? self::PREFIX : self::LOCAL_PREFIX;
            if (!Str::isUuid(substr($path, strlen($prefix)))) {
                throw new RuntimeException('Invalid correspondence object key.');
            }
            if ($prefix === self::PREFIX) {
                return self::privateDisk();
            }
            if (config('filesystems.disks.local.driver') !== 'local'
                || config('filesystems.disks.local.root') !== storage_path('app/private')) {
                throw new RuntimeException('Private local storage is required.');
            }
            return Storage::disk('local');
        }
        // The previous uploader stored a single hashed filename under correspondence/.
        if (!preg_match('#^correspondence/[^/\\\\]+$#D', $path) || in_array(basename($path), ['.', '..'], true)) {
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
