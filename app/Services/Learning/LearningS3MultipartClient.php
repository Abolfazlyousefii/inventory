<?php

namespace App\Services\Learning;

use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Thin S3-compatible multipart adapter. New uploads relay through the server;
 * legacy direct part signing remains available for older clients.
 */
class LearningS3MultipartClient
{
    /** @var array<string, object> */
    private array $clients = [];

    public function initiate(string $diskName, string $path, string $contentType): string
    {
        $result = $this->client($diskName)->createMultipartUpload([
            'Bucket' => $this->bucket($diskName),
            'Key' => $this->objectKey($diskName, $path),
            'ContentType' => $contentType,
            'Metadata' => ['managed-by' => 'learning-module'],
        ]);

        $uploadId = (string) ($result['UploadId'] ?? '');
        if ($uploadId === '') {
            throw new RuntimeException('Arvan did not return a multipart upload identifier.');
        }

        return $uploadId;
    }

    public function presignPart(
        string $diskName,
        string $path,
        string $uploadId,
        int $partNumber,
        int $expiresMinutes,
    ): string {
        $client = $this->client($diskName);
        $command = $client->getCommand('UploadPart', [
            'Bucket' => $this->bucket($diskName),
            'Key' => $this->objectKey($diskName, $path),
            'UploadId' => $uploadId,
            'PartNumber' => $partNumber,
        ]);

        $request = $client->createPresignedRequest($command, now()->addMinutes(max(5, $expiresMinutes)));

        return (string) $request->getUri();
    }

    /** @param resource $body Seekable, bounded temporary chunk stream. */
    public function uploadPart(string $diskName, string $path, string $uploadId, int $partNumber, $body, int $size): void
    {
        $result = $this->client($diskName)->uploadPart([
            'Bucket' => $this->bucket($diskName),
            'Key' => $this->objectKey($diskName, $path),
            'UploadId' => $uploadId,
            'PartNumber' => $partNumber,
            'Body' => $body,
            'ContentLength' => $size,
        ]);

        if (blank($result['ETag'] ?? null)) {
            throw new RuntimeException('S3 returned no ETag for the uploaded part.');
        }
    }

    /** @return array<int, array{PartNumber:int, Size:int, ETag:string}> */
    public function listParts(string $diskName, string $path, string $uploadId): array
    {
        $client = $this->client($diskName);
        $parts = [];
        $marker = null;
        $pages = 0;

        do {
            $arguments = [
                'Bucket' => $this->bucket($diskName),
                'Key' => $this->objectKey($diskName, $path),
                'UploadId' => $uploadId,
            ];
            if ($marker !== null) {
                $arguments['PartNumberMarker'] = $marker;
            }

            $result = $client->listParts($arguments);
            foreach (($result['Parts'] ?? []) as $part) {
                $parts[] = [
                    'PartNumber' => (int) $part['PartNumber'],
                    'Size' => (int) $part['Size'],
                    'ETag' => (string) $part['ETag'],
                ];
            }

            $truncated = (bool) ($result['IsTruncated'] ?? false);
            $nextMarker = (int) ($result['NextPartNumberMarker'] ?? 0);
            $marker = $nextMarker > 0 ? $nextMarker : null;
            $pages++;
        } while ($truncated && $marker !== null && $pages < 12);

        if ($truncated) {
            throw new RuntimeException('Arvan returned an incomplete multipart part listing.');
        }

        return $parts;
    }

    /** @param array<int, array{PartNumber:int, ETag:string}> $parts */
    public function complete(string $diskName, string $path, string $uploadId, array $parts): void
    {
        $this->client($diskName)->completeMultipartUpload([
            'Bucket' => $this->bucket($diskName),
            'Key' => $this->objectKey($diskName, $path),
            'UploadId' => $uploadId,
            'MultipartUpload' => ['Parts' => $parts],
        ]);
    }

    public function abort(string $diskName, string $path, string $uploadId): void
    {
        $this->client($diskName)->abortMultipartUpload([
            'Bucket' => $this->bucket($diskName),
            'Key' => $this->objectKey($diskName, $path),
            'UploadId' => $uploadId,
        ]);
    }

    public function objectSize(string $diskName, string $path): int
    {
        $result = $this->client($diskName)->headObject([
            'Bucket' => $this->bucket($diskName),
            'Key' => $this->objectKey($diskName, $path),
        ]);

        return (int) ($result['ContentLength'] ?? 0);
    }

    private function client(string $diskName): object
    {
        if (isset($this->clients[$diskName])) {
            return $this->clients[$diskName];
        }

        $filesystem = Storage::disk($diskName);
        if (is_callable([$filesystem, 'getClient'])) {
            // Laravel's S3 filesystem wrapper exposes the configured SDK client.
            $client = $filesystem->getClient();
        } else {
            // Compatibility fallback for a direct Flysystem S3 adapter.
            $adapter = $filesystem->getAdapter();
            $client = is_object($adapter) && is_callable([$adapter, 'getClient'])
                ? $adapter->getClient()
                : null;
        }

        if (! is_object($client)
            || ! is_callable([$client, 'createMultipartUpload'])
            || ! is_callable([$client, 'createPresignedRequest'])) {
            throw new RuntimeException('The configured Learning disk client does not support S3 multipart operations.');
        }

        return $this->clients[$diskName] = $client;
    }

    private function bucket(string $diskName): string
    {
        $bucket = trim((string) config('filesystems.disks.'.$diskName.'.bucket', ''));
        if ($bucket === '') {
            throw new RuntimeException('The Learning S3 bucket is not configured.');
        }

        return $bucket;
    }

    private function objectKey(string $diskName, string $path): string
    {
        $root = trim((string) config('filesystems.disks.'.$diskName.'.root', ''), '/');

        return trim(($root !== '' ? $root.'/' : '').ltrim($path, '/'), '/');
    }
}
