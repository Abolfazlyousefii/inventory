<?php

namespace App\Support;

/** Small catalog previews only. A null result always means serve the original. */
final class ProductThumbnail
{
    public const MAX_INPUT_BYTES = 5 * 1024 * 1024;
    private const MAX_EDGE = 160;

    public static function supported(): bool
    {
        return function_exists('imagewebp') && function_exists('imagecreatefromstring')
            && self::hasMemory(self::MAX_INPUT_BYTES * 2);
    }

    public static function make(string $bytes): ?string
    {
        if (strlen($bytes) > self::MAX_INPUT_BYTES || !self::supported()) {
            return null;
        }

        try {
            $info = @getimagesizefromstring($bytes);
            if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
                return null;
            }
            [$width, $height] = $info;
            $edge = max($width, $height);
            $pixels = $width * $height;
            if (min($width, $height) < 1 || $edge <= self::MAX_EDGE || $edge > 8192
                || $pixels > 10000000 || !self::hasMemory($pixels * 8 + strlen($bytes))) {
                return null;
            }

            $source = @imagecreatefromstring($bytes);
            if (!$source) {
                return null;
            }
            $w = max(1, (int) round($width * self::MAX_EDGE / $edge));
            $h = max(1, (int) round($height * self::MAX_EDGE / $edge));
            $canvas = imagecreatetruecolor($w, $h);
            imagealphablending($canvas, false);
            imagesavealpha($canvas, true);
            if (!imagecopyresampled($canvas, $source, 0, 0, 0, 0, $w, $h, $width, $height)) {
                return null;
            }

            ob_start();
            try {
                $ok = @imagewebp($canvas, null, 82);
                $preview = ob_get_contents();
            } finally {
                ob_end_clean();
            }

            return $ok && $preview && strlen($preview) < strlen($bytes) ? $preview : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function hasMemory(int $bytes): bool
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));

        return $limit < 0 || memory_get_usage(true) + $bytes + 16 * 1024 * 1024 < $limit;
    }
}
