<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/** Private chat objects only; no default-disk or local-storage fallback. */
class MessengerImageStorage
{
    public const DISK = 'messenger_s3';
    private const EXTENSIONS = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];

    public function metadata(UploadedFile $file): array
    {
        $mime = $file->getMimeType();
        $dimensions = @getimagesize($file->getRealPath());
        if (!isset(self::EXTENSIONS[$mime]) || !$dimensions || $dimensions['mime'] !== $mime
            || $dimensions[0] < 1 || $dimensions[1] < 1 || $dimensions[0] > 6000 || $dimensions[1] > 6000) {
            throw ValidationException::withMessages(['image' => 'تصویر معتبر نیست.']);
        }
        $hash = hash_file('sha256', $file->getRealPath());
        if ($hash === false) throw new RuntimeException('Image checksum failed.');
        return ['image_mime' => $mime, 'image_size' => $file->getSize(), 'image_width' => $dimensions[0], 'image_height' => $dimensions[1], 'image_hash' => $hash];
    }

    public function store(UploadedFile $file, array $metadata, bool $profile = false): string
    {
        $this->ensurePrivateBucket();
        $key = ($profile ? 'messenger/profiles/' : 'messenger/images/').Str::uuid().'.'.self::EXTENSIONS[$metadata['image_mime']];
        try {
            $stored = Storage::disk(self::DISK)->putFileAs(dirname($key), $file, basename($key), [
                'visibility' => 'private', 'ContentType' => $metadata['image_mime'], 'CacheControl' => 'private, no-store',
            ]);
            if ($stored !== $key) throw new RuntimeException('Image upload failed.');
        } catch (Throwable $exception) {
            $this->discard($key);
            throw new RuntimeException('Image upload failed.', 0, $exception);
        }
        return $key;
    }

    /** A forwarded image owns a new private object; deleting either message cannot break the other. */
    public function duplicate(string $source, string $mime): string
    {
        if (!isset(self::EXTENSIONS[$mime])) throw new RuntimeException('Invalid image type.');
        $stream = $this->stream($source);
        $key = 'messenger/images/'.Str::uuid().'.'.self::EXTENSIONS[$mime];
        try {
            if (!Storage::disk(self::DISK)->put($key, $stream, [
                'visibility' => 'private', 'ContentType' => $mime, 'CacheControl' => 'private, no-store',
            ])) throw new RuntimeException('Image copy failed.');
            return $key;
        } catch (Throwable $exception) {
            $this->discard($key);
            throw new RuntimeException('Image copy failed.', 0, $exception);
        } finally {
            if (is_resource($stream)) fclose($stream);
        }
    }

    public function stream(string $key)
    {
        $this->ensurePrivateBucket();
        if (!preg_match('#^messenger/(?:images|profiles)/[a-f0-9-]{36}\.(jpg|png|webp|gif)$#D', $key)) throw new RuntimeException('Invalid image key.');
        $stream = Storage::disk(self::DISK)->readStream($key);
        if (!is_resource($stream)) throw new RuntimeException('Image unavailable.');
        return $stream;
    }

    public function discard(string $key): void
    {
        try { $this->ensurePrivateBucket(); Storage::disk(self::DISK)->delete($key); }
        catch (Throwable) { /* Do not expose storage credentials or private object paths in logs. */ }
    }

    private function ensurePrivateBucket(): void
    {
        $bucket = config('filesystems.disks.'.self::DISK.'.bucket');
        if (!is_string($bucket) || trim($bucket) === '' || $bucket === config('filesystems.disks.arvan.bucket')) {
            throw new RuntimeException('A separate private messenger bucket is required.');
        }
    }
}
