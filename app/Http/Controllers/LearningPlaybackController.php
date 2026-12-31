<?php

namespace App\Http\Controllers;

use App\Models\LearningLesson;
use App\Models\LearningMedia;
use App\Services\Learning\LearningMediaService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** Private, range-aware fallback for browsers that cannot reach the signed S3 URL. */
final class LearningPlaybackController extends Controller
{
    public function __invoke(Request $request, LearningMedia $media, LearningMediaService $service): Response
    {
        abort_unless($media->kind === 'video' && $media->status === 'ready' && $media->is_primary, 404);
        abort_unless($request->user()->isAdministrator() || LearningLesson::query()->published()->whereKey($media->learning_lesson_id)->exists(), 404);
        $size = (int) $media->size_bytes;
        abort_if($size < 1, 502);

        $mime = match (strtolower((string) $media->mime_type)) {
            'video/mp4', 'video/x-m4v' => 'video/mp4',
            'video/webm' => 'video/webm',
            'video/quicktime' => 'video/quicktime',
            default => null,
        };
        abort_if($mime === null, 415);
        $headers = [
            'Content-Type' => $mime,
            'Accept-Ranges' => 'bytes',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
            'Cross-Origin-Resource-Policy' => 'same-origin',
            'X-Accel-Buffering' => 'no',
        ];

        if ($request->isMethod('HEAD')) {
            return response('', 200, $headers + ['Content-Length' => (string) $size]);
        }

        $range = $request->header('Range');
        $start = 0;
        $end = $size - 1;
        if ($range !== null) {
            // Native HTML video uses single ranges. Reject invalid or multi-range inputs.
            if (! preg_match('/^bytes=(\d*)-(\d*)$/D', $range, $parts) || ($parts[1] === '' && $parts[2] === '')) {
                return response('', 416, $headers + ['Content-Range' => 'bytes */'.$size]);
            }
            if ($parts[1] === '') {
                $suffix = (int) $parts[2];
                if ($suffix < 1) return response('', 416, $headers + ['Content-Range' => 'bytes */'.$size]);
                $start = max(0, $size - $suffix);
            } else {
                $start = (int) $parts[1];
                $end = $parts[2] === '' ? $size - 1 : min($size - 1, (int) $parts[2]);
            }
            if ($start >= $size || $start > $end) {
                return response('', 416, $headers + ['Content-Range' => 'bytes */'.$size]);
            }
        }

        // Only the server constructs the upstream URL from the authorized media record.
        $url = $service->temporaryUrl($media);
        abort_if(! $url, 503);
        $upstreamHeaders = ['Accept-Encoding' => 'identity'];
        if ($range !== null) $upstreamHeaders['Range'] = 'bytes='.$start.'-'.$end;
        $expectedStatus = $range === null ? 200 : 206;
        $expectedLength = $end - $start + 1;
        $expectedRange = 'bytes '.$start.'-'.$end.'/'.$size;

        try {
            $upstream = Http::withHeaders($upstreamHeaders)->withOptions([
                'stream' => true,
                'allow_redirects' => false,
                'decode_content' => false,
                'read_timeout' => 30,
            ])->connectTimeout(8)->timeout(0)->get($url);
            $body = $upstream->toPsrResponse()->getBody();
        } catch (Throwable $exception) {
            // Do not log exception messages that can contain signed URLs or credentials.
            Log::warning('Learning playback relay connection failed.', ['media_id' => $media->id, 'error_type' => get_class($exception)]);
            abort(502, 'دریافت ویدئو از فضای ذخیره‌سازی ممکن نیست.');
        }
        $upstreamMime = strtolower(trim(explode(';', (string) $upstream->header('Content-Type'))[0]));
        $validMime = $upstreamMime === $mime || $upstreamMime === 'application/octet-stream'
            || ($mime === 'video/mp4' && $upstreamMime === 'video/x-m4v');
        if ($upstream->status() !== $expectedStatus || ! $validMime
            || ($range !== null && $upstream->header('Content-Range') !== $expectedRange)
            || ($upstream->header('Content-Length') !== '' && (string) $upstream->header('Content-Length') !== (string) $expectedLength)
            || ! in_array(strtolower((string) $upstream->header('Content-Encoding')), ['', 'identity'], true)) {
            $body->close();
            Log::warning('Learning playback relay invalid upstream response.', ['media_id' => $media->id, 'status' => $upstream->status(), 'content_type' => $upstreamMime]);
            abort(502, 'پاسخ فضای ذخیره‌سازی برای پخش ویدئو معتبر نیست.');
        }

        if ($range !== null) $headers['Content-Range'] = $expectedRange;
        $headers['Content-Length'] = (string) $expectedLength;
        return response()->stream(static function () use ($body, $expectedLength, $media): void {
            $remaining = $expectedLength;
            try {
                while ($remaining > 0 && ! $body->eof() && ! connection_aborted()) {
                    $chunk = $body->read(min(65536, $remaining));
                    if ($chunk === '') break;
                    echo $chunk;
                    $remaining -= strlen($chunk);
                    flush();
                }
                if ($remaining > 0 && ! connection_aborted()) {
                    Log::warning('Learning playback relay truncated.', ['media_id' => $media->id, 'remaining' => $remaining]);
                }
            } catch (Throwable $exception) {
                Log::warning('Learning playback relay interrupted.', ['media_id' => $media->id, 'error_type' => get_class($exception)]);
            } finally {
                $body->close();
            }
        }, $expectedStatus, $headers);
    }
}
