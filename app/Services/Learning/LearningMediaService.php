<?php

namespace App\Services\Learning;

use App\Models\LearningLesson;
use App\Models\LearningMedia;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

final class LearningMediaService
{
    public function __construct(private readonly LearningS3MultipartClient $multipartClient)
    {
    }

    public function temporaryUrl(?LearningMedia $media, bool $download = false): ?string
    {
        if (! $media || $media->status !== 'ready') {
            return null;
        }

        try {
            $disk = Storage::disk($media->disk ?: config('learning.disk'));
            $expiresAt = now()->addHours(max(1, (int) config('learning.playback_url_hours', 8)));
            $options = [];

            if ($download) {
                $options['ResponseContentType'] = 'application/octet-stream';
                $filename = trim(str_replace(["\r", "\n", '"'], ['', '', '_'], $media->original_name));
                $ascii = Str::ascii($filename) ?: 'learning-file';
                $ascii = preg_replace('/[^A-Za-z0-9._-]+/', '_', $ascii) ?: 'learning-file';
                $options['ResponseContentDisposition'] = 'attachment; filename="'.$ascii.'"; filename*=UTF-8\'\''.rawurlencode($filename);
            }

            return $disk->temporaryUrl($media->path, $expiresAt, $options);
        } catch (Throwable $exception) {
            Log::warning('Learning media URL could not be generated.', [
                'media_id' => $media->id,
                'disk' => $media->disk,
                'download' => $download,
                'exception' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Start a private S3 multipart upload. The browser only receives the media
     * record ID for server-relayed chunks; S3 credentials and UploadId stay
     * on the application server.
     *
     * @param array{file_name:string,extension:string,mime_type:string,size_bytes:int} $file
     * @return array{media_id:int,part_size_bytes:int,part_count:int}
     */
    public function initiateVideoMultipartUpload(LearningLesson $lesson, User $user, array $file): array
    {
        $this->cleanupExpiredPendingUploads();

        $diskName = (string) config('learning.disk', 'learning');
        $path = 'videos/'.$lesson->id.'/'.Str::uuid().'.'.$file['extension'];
        $partSizeBytes = max(5, min(32, (int) config('learning.multipart_relay_part_size_mb', 8))) * 1024 * 1024;
        $partCount = (int) ceil(((int) $file['size_bytes']) / $partSizeBytes);

        if ($partCount < 1 || $partCount > 10000) {
            throw ValidationException::withMessages([
                'video' => 'تعداد بخش‌های فایل از محدودیت فضای ذخیره‌سازی بیشتر است؛ اندازه بخش‌ها یا سقف فایل را افزایش دهید.',
            ]);
        }

        $expiresAt = now()->addHours(max(1, (int) config('learning.multipart_upload_session_hours', 24)));
        $media = LearningMedia::create([
            'learning_lesson_id' => $lesson->id,
            'uploaded_by' => $user->id,
            'kind' => 'video',
            'disk' => $diskName,
            'path' => $path,
            'original_name' => basename($file['file_name']),
            'mime_type' => $file['mime_type'],
            'size_bytes' => (int) $file['size_bytes'],
            'status' => 'pending',
            'is_primary' => false,
            'upload_expires_at' => $expiresAt,
            'multipart_part_size_bytes' => $partSizeBytes,
        ]);

        $uploadId = null;
        try {
            $uploadId = $this->multipartClient->initiate($diskName, $path, $file['mime_type']);
            $media->update(['multipart_upload_id' => $uploadId]);
        } catch (Throwable $exception) {
            if (is_string($uploadId) && $uploadId !== '') {
                try {
                    $this->multipartClient->abort($diskName, $path, $uploadId);
                } catch (Throwable $abortException) {
                    Log::warning('Multipart upload could not be aborted after media initialization failed.', [
                        'lesson_id' => $lesson->id,
                        'exception' => $abortException->getMessage(),
                    ]);
                }
            }
            $media->delete();
            throw $exception;
        }

        return [
            'media_id' => (int) $media->id,
            'part_size_bytes' => $partSizeBytes,
            'part_count' => $partCount,
        ];
    }

    /** @param array<int, int> $partNumbers
     *  @return array<int, array{part_number:int, upload_url:string}>
     */
    public function createVideoPartUrls(LearningMedia $media, array $partNumbers): array
    {
        $this->assertActiveMultipartUpload($media);
        $partSizeBytes = $this->partSizeBytes($media);
        $partCount = (int) ceil(((int) $media->size_bytes) / $partSizeBytes);
        $expiresMinutes = max(5, (int) config('learning.multipart_part_url_minutes', 240));
        $urls = [];

        foreach (array_values(array_unique(array_map('intval', $partNumbers))) as $partNumber) {
            if ($partNumber < 1 || $partNumber > $partCount) {
                throw ValidationException::withMessages(['part_numbers' => 'شماره یکی از بخش‌های بارگذاری معتبر نیست.']);
            }

            $urls[] = [
                'part_number' => $partNumber,
                'upload_url' => $this->multipartClient->presignPart(
                    $media->disk,
                    $media->path,
                    (string) $media->multipart_upload_id,
                    $partNumber,
                    $expiresMinutes,
                ),
            ];
        }

        return $urls;
    }

    /** @return array{completed_parts:array<int,int>,uploaded_bytes:int,part_count:int,part_size_bytes:int,concurrency:int} */
    public function videoMultipartStatus(LearningMedia $media): array
    {
        $this->assertActiveMultipartUpload($media, true);
        $partSizeBytes = $this->partSizeBytes($media);
        $partCount = (int) ceil(((int) $media->size_bytes) / $partSizeBytes);
        try {
            $parts = $this->multipartClient->listParts($media->disk, $media->path, (string) $media->multipart_upload_id);
        } catch (Throwable $exception) {
            $completedSize = $this->multipartClient->objectSize($media->disk, $media->path);
            if ($completedSize !== (int) $media->size_bytes) {
                throw $exception;
            }

            return [
                'completed_parts' => range(1, $partCount),
                'uploaded_bytes' => $completedSize,
                'part_count' => $partCount,
                'part_size_bytes' => $partSizeBytes,
                'concurrency' => max(1, min(3, (int) config('learning.multipart_relay_concurrency', 2))),
            ];
        }
        $completed = [];
        $uploadedBytes = 0;

        foreach ($parts as $part) {
            $number = (int) ($part['PartNumber'] ?? 0);
            $size = (int) ($part['Size'] ?? 0);
            if ($number < 1 || $number > $partCount || $size !== min($partSizeBytes, (int) $media->size_bytes - (($number - 1) * $partSizeBytes))) {
                continue;
            }
            $completed[] = $number;
            $uploadedBytes += $size;
        }

        sort($completed);

        return [
            'completed_parts' => array_values(array_unique($completed)),
            'uploaded_bytes' => $uploadedBytes,
            'part_count' => $partCount,
            'part_size_bytes' => $partSizeBytes,
            'concurrency' => max(1, min(3, (int) config('learning.multipart_relay_concurrency', 2))),
        ];
    }

    /**
     * Relay one raw chunk via Laravel. Only the expected bytes of this part are
     * accepted, and the full video is never buffered by PHP or stored locally.
     * The seekable temporary stream also lets the SDK retry safely.
     * @param resource $input
     */
    public function relayVideoPart(LearningMedia $media, int $partNumber, $input, ?int $contentLength = null): void
    {
        $this->assertActiveMultipartUpload($media);
        $partSize = $this->partSizeBytes($media);
        $total = (int) $media->size_bytes;
        $partCount = (int) ceil($total / $partSize);
        if ($partNumber < 1 || $partNumber > $partCount) {
            throw ValidationException::withMessages(['video' => 'شماره بخش بارگذاری نامعتبر است.']);
        }
        $expected = min($partSize, $total - (($partNumber - 1) * $partSize));
        if ($contentLength !== null && $contentLength !== $expected) {
            throw ValidationException::withMessages(['video' => 'اندازه بخش با فایل انتخاب‌شده مطابقت ندارد.']);
        }
        $body = tmpfile();
        if ($body === false) {
            throw new RuntimeException('Could not open temporary chunk stream.');
        }
        try {
            $copied = stream_copy_to_stream($input, $body, $expected + 1);
            if ($copied !== $expected) {
                throw ValidationException::withMessages(['video' => 'بخش دریافت‌شده ناقص یا بیش از حد مجاز است.']);
            }
            rewind($body);
            $this->multipartClient->uploadPart($media->disk, $media->path, (string) $media->multipart_upload_id, $partNumber, $body, $expected);
        } finally {
            if (is_resource($body)) fclose($body);
        }
    }

    public function finalizeVideoMultipartUpload(
        LearningMedia $media,
        LearningLesson $lesson,
        ?int $durationSeconds = null,
    ): void {
        $this->assertActiveMultipartUpload($media, true);

        $partSizeBytes = $this->partSizeBytes($media);
        $expectedSize = (int) $media->size_bytes;
        $expectedPartCount = (int) ceil($expectedSize / $partSizeBytes);
        $alreadyCompleted = false;
        try {
            $parts = $this->multipartClient->listParts($media->disk, $media->path, (string) $media->multipart_upload_id);
        } catch (Throwable $exception) {
            // A retry may arrive after Arvan completed the object but before the
            // application received the final response. Treat a matching object
            // as completed rather than starting a duplicate upload.
            $existingSize = $this->multipartClient->objectSize($media->disk, $media->path);
            if ($existingSize !== $expectedSize) {
                throw $exception;
            }
            $alreadyCompleted = true;
            $parts = [];
        }

        if (! $alreadyCompleted) {
            usort($parts, fn (array $a, array $b): int => (int) $a['PartNumber'] <=> (int) $b['PartNumber']);
            if (count($parts) !== $expectedPartCount) {
                throw ValidationException::withMessages(['video' => 'همه بخش‌های ویدئو بارگذاری نشده‌اند؛ بارگذاری را ادامه دهید.']);
            }

            $completeParts = [];
            $totalBytes = 0;
            foreach ($parts as $index => $part) {
                $partNumber = (int) ($part['PartNumber'] ?? 0);
                $partSize = (int) ($part['Size'] ?? 0);
                $etag = (string) ($part['ETag'] ?? '');
                $expectedPartNumber = $index + 1;
                $expectedPartSize = min($partSizeBytes, $expectedSize - (($expectedPartNumber - 1) * $partSizeBytes));

                if ($partNumber !== $expectedPartNumber || $partSize !== $expectedPartSize || $etag === '') {
                    throw ValidationException::withMessages(['video' => 'یکی از بخش‌های ویدئو ناقص یا نامعتبر است؛ همان بخش را دوباره بارگذاری کنید.']);
                }

                $completeParts[] = ['PartNumber' => $partNumber, 'ETag' => $etag];
                $totalBytes += $partSize;
            }

            if ($totalBytes !== $expectedSize) {
                throw ValidationException::withMessages(['video' => 'حجم بخش‌های بارگذاری‌شده با فایل انتخاب‌شده مطابقت ندارد.']);
            }

            $this->multipartClient->complete($media->disk, $media->path, (string) $media->multipart_upload_id, $completeParts);
        }

        $actualSize = $this->multipartClient->objectSize($media->disk, $media->path);
        $maxBytes = (int) config('learning.max_video_size_mb', 20480) * 1024 * 1024;

        if ($actualSize !== $expectedSize || $actualSize < 1 || $actualSize > $maxBytes) {
            try {
                Storage::disk($media->disk)->delete($media->path);
            } catch (Throwable $exception) {
                Log::warning('Invalid completed learning video could not be removed.', [
                    'media_id' => $media->id,
                    'exception' => $exception->getMessage(),
                ]);
            }
            $media->delete();
            throw ValidationException::withMessages(['video' => 'حجم فایل نهایی با فایل انتخاب‌شده مطابقت ندارد؛ ویدئو حذف شد.']);
        }

        $oldVideos = LearningMedia::query()
            ->where('learning_lesson_id', $lesson->id)
            ->where('kind', 'video')
            ->where('status', 'ready')
            ->where('is_primary', true)
            ->where('id', '<>', $media->id)
            ->get();

        DB::transaction(function () use ($media, $lesson, $durationSeconds, $actualSize): void {
            LearningMedia::query()
                ->where('learning_lesson_id', $lesson->id)
                ->where('kind', 'video')
                ->where('is_primary', true)
                ->update(['is_primary' => false]);

            $media->update([
                'status' => 'ready',
                'is_primary' => true,
                'size_bytes' => $actualSize,
                'upload_expires_at' => null,
                'multipart_upload_id' => null,
            ]);

            if ($durationSeconds) {
                $lesson->update(['duration_seconds' => $durationSeconds]);
            }
        });

        foreach ($oldVideos as $oldVideo) {
            try {
                $oldVideo->refresh();
                $this->deleteMedia($oldVideo);
            } catch (Throwable $exception) {
                Log::warning('Old learning video could not be removed after replacement.', [
                    'media_id' => $oldVideo->id,
                    'exception' => $exception->getMessage(),
                ]);
            }
        }
    }

    public function abortVideoMultipartUpload(LearningMedia $media): void
    {
        if ($media->multipart_upload_id) {
            $this->multipartClient->abort($media->disk, $media->path, (string) $media->multipart_upload_id);
        }

        $media->delete();
    }

    public function storeAttachment(LearningLesson $lesson, User $user, UploadedFile $file): LearningMedia
    {
        $diskName = config('learning.disk', 'learning');
        $extension = strtolower($file->getClientOriginalExtension());
        $path = $file->storeAs('attachments/'.$lesson->id, Str::uuid().'.'.$extension, $diskName);
        if (! is_string($path) || $path === '') {
            throw new RuntimeException('Learning attachment could not be stored.');
        }

        return LearningMedia::create([
            'learning_lesson_id' => $lesson->id,
            'uploaded_by' => $user->id,
            'kind' => 'attachment',
            'disk' => $diskName,
            'path' => $path,
            'original_name' => mb_substr(basename($file->getClientOriginalName()), 0, 255),
            'mime_type' => $file->getMimeType(),
            'size_bytes' => $file->getSize(),
            'status' => 'ready',
            'is_primary' => false,
        ]);
    }

    public function deleteMedia(LearningMedia $media): void
    {
        $this->deleteStorageObject($media);

        if ($media->kind === 'video' && $media->is_primary) {
            $media->lesson?->update(['is_published' => false]);
        }
        $media->delete();
    }

    public function deleteFiles(iterable $media): void
    {
        // Stop on storage failure so the lesson/course record remains available for retry.
        foreach ($media as $item) {
            $this->deleteStorageObject($item);
        }
    }

    private function deleteStorageObject(LearningMedia $media): void
    {
        if ($media->status === 'pending' && $media->multipart_upload_id) {
            try {
                $this->multipartClient->abort($media->disk, $media->path, (string) $media->multipart_upload_id);
            } catch (\Aws\Exception\AwsException $exception) {
                // Already aborted (or completed before DB finalization). Delete the exact object below.
                if ($exception->getAwsErrorCode() !== 'NoSuchUpload') {
                    throw $exception;
                }
            }
        }

        // S3 DELETE is idempotent; no HEAD/exists permission is needed. It also
        // handles a completed object whose pending database row was not finalized.
        if (! Storage::disk($media->disk)->delete($media->path)) {
            throw new RuntimeException('Learning media object could not be deleted.');
        }
    }

    private function assertActiveMultipartUpload(LearningMedia $media, bool $allowCompletedAfterExpiry = false): void
    {
        if ($media->kind !== 'video' || $media->status !== 'pending' || blank($media->multipart_upload_id)) {
            throw ValidationException::withMessages(['video' => 'جلسه بارگذاری ویدئو معتبر نیست.']);
        }

        if ($media->upload_expires_at && $media->upload_expires_at->isPast()) {
            if ($allowCompletedAfterExpiry) {
                try {
                    if ($this->multipartClient->objectSize($media->disk, $media->path) === (int) $media->size_bytes) {
                        return;
                    }
                } catch (Throwable) {
                    // The object is not finalized yet; abort the incomplete session below.
                }
            }

            try {
                $this->multipartClient->abort($media->disk, $media->path, (string) $media->multipart_upload_id);
                $media->delete();
            } catch (Throwable $exception) {
                Log::warning('Expired learning multipart upload could not be aborted.', [
                    'media_id' => $media->id,
                    'exception' => $exception->getMessage(),
                ]);
            }
            throw ValidationException::withMessages(['video' => 'مهلت بارگذاری تمام شده است؛ ویدئو را دوباره انتخاب کنید.']);
        }
    }

    private function partSizeBytes(LearningMedia $media): int
    {
        return $media->multipart_part_size_bytes ?: max(5, (int) config('learning.multipart_part_size_mb', 32)) * 1024 * 1024;
    }

    public function cleanupExpiredPendingUploads(): int
    {
        $expiredUploads = LearningMedia::query()
            ->where('kind', 'video')
            ->where('status', 'pending')
            ->whereNotNull('upload_expires_at')
            ->where('upload_expires_at', '<', now())
            ->limit(100)
            ->get();

        $cleaned = 0;
        foreach ($expiredUploads as $expiredUpload) {
            try {
                if ($expiredUpload->multipart_upload_id) {
                    try {
                        $this->finalizeVideoMultipartUpload($expiredUpload, $expiredUpload->lesson, null);
                        $cleaned++;
                        continue;
                    } catch (ValidationException) {
                        // The expired upload was incomplete and the service aborted it.
                        if (! $expiredUpload->exists) {
                            $cleaned++;
                            continue;
                        }
                    }
                    $this->multipartClient->abort($expiredUpload->disk, $expiredUpload->path, (string) $expiredUpload->multipart_upload_id);
                } else {
                    Storage::disk($expiredUpload->disk)->delete($expiredUpload->path);
                }
                $expiredUpload->delete();
                $cleaned++;
            } catch (Throwable $exception) {
                Log::warning('Expired learning upload cleanup failed.', [
                    'media_id' => $expiredUpload->id,
                    'exception' => $exception->getMessage(),
                ]);
            }
        }

        return $cleaned;
    }
}
