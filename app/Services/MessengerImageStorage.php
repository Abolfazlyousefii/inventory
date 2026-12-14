<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/** Chat attachments use private S3. Account photos can use a separate private disk. */
class MessengerImageStorage
{
    public const DISK = 'messenger_s3';
    private const PROFILE_DISK = 'profile_photos';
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
        $prefix = $profile ? ($this->hasPrivateBucket() ? 'messenger/profiles/' : 'profiles/') : 'messenger/images/';
        $key = $prefix.Str::uuid().'.'.self::EXTENSIONS[$metadata['image_mime']];
        $disk = $this->diskFor($key);
        try {
            $stored = Storage::disk($disk)->putFileAs(dirname($key), $file, basename($key), [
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
        $key = 'messenger/images/'.Str::uuid().'.'.self::EXTENSIONS[$mime];
        $disk = $this->diskFor($key);
        $stream = $this->stream($source);
        try {
            if (!Storage::disk($disk)->put($key, $stream, [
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
        $stream = Storage::disk($this->diskFor($key))->readStream($key);
        if (!is_resource($stream)) throw new RuntimeException('Image unavailable.');
        return $stream;
    }

    public function discard(string $key): void
    {
        try { Storage::disk($this->diskFor($key))->delete($key); }
        catch (Throwable) { /* Do not expose storage credentials or private object paths in logs. */ }
    }

    private function diskFor(string $key): string
    {
        if (!preg_match('#^(?:messenger/(?:images|profiles)|profiles)/[a-f0-9-]{36}\.(jpg|png|webp|gif)$#D', $key)) {
            throw new RuntimeException('Invalid image key.');
        }
        if (str_starts_with($key, 'profiles/')) {
            return self::PROFILE_DISK;
        }
        if (! $this->hasPrivateBucket()) {
            throw new RuntimeException('A separate private messenger bucket is required.');
        }

        return self::DISK;
    }

    private function hasPrivateBucket(): bool
    {
        $bucket = config('filesystems.disks.'.self::DISK.'.bucket');

        return is_string($bucket) && trim($bucket) !== '' && $bucket !== config('filesystems.disks.arvan.bucket');
    }
}
