<?php

namespace App\Http\Controllers;

use App\Models\Cheque;
use App\Services\ReceivedChequeCollection;
use App\Support\ActivityLogger;
use App\Support\PhoneNormalizer;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

final class ReceivedChequeDetailsController extends Controller
{
    /** A cheque scan is distinct from a generic cash receipt attachment. */
    public static function source(Cheque $cheque, ?object $extra): ?array
    {
        $path = $extra?->image_path ?: $cheque->image;
        if (!$path || !preg_match('~^(received-cheques|invoices/cheques)/[a-zA-Z0-9_-]+\.(?:png|jpe?g|webp)$~iD', $path)) return null;
        $disk = $extra?->image_path ? 'local' : 'public';
        return Storage::disk($disk)->exists($path) ? [$disk, $path] : null;
    }

    public function image(Cheque $cheque)
    {
        $extra = Schema::hasTable('received_cheque_details')
            ? DB::table('received_cheque_details')->where('cheque_id', $cheque->id)->first() : null;
        $source = self::source($cheque, $extra);
        abort_unless($source, 404);
        [$disk, $path] = $source;
        $type = @getimagesize(Storage::disk($disk)->path($path))['mime'] ?? null;
        abort_unless(in_array($type, ['image/jpeg','image/png','image/webp'], true), 404);
        return Storage::disk($disk)->response($path, null, [
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'Content-Type' => $type,
        ]);
    }

    /** Fill missing fields only. Never edit the original receipt or a previous attachment. */
    public function store(Request $request, Cheque $cheque)
    {
        $actor = $request->user();
        abort_unless(Schema::hasTable('received_cheque_details') && ReceivedChequeCollection::canManage($actor, $cheque), 403);
        if (is_string($request->input('sayad_id'))) {
            $request->merge(['sayad_id' => PhoneNormalizer::normalizeDigits(trim($request->input('sayad_id')))]);
        }
        $input = $request->validate([
            'version' => 'required|string|size:64',
            'sayad_id' => ['nullable', 'required_without:scan', 'string', 'regex:/^[0-9]{16}$/D'],
            'scan' => 'nullable|required_without:sayad_id|file|image|mimes:jpeg,png,webp|max:4096',
        ], [
            'sayad_id.regex' => 'شناسهٔ صیادی باید ۱۶ رقم باشد.',
            '*.required_without' => 'شناسهٔ صیادی یا تصویر چک را وارد کنید.',
            'scan.*' => 'تصویر باید JPG، PNG یا WebP و حداکثر ۴ مگابایت باشد.',
        ]);

        $path = null;
        try {
            DB::transaction(function () use ($cheque, $actor, $input, &$path) {
                $current = Cheque::whereKey($cheque->id)->lockForUpdate()->firstOrFail();
                if (!ReceivedChequeCollection::canManage($actor, $current)
                    || !hash_equals(ReceivedChequeCollection::version($current), $input['version'])) {
                    throw ValidationException::withMessages(['version' => 'مشخصات چک تغییر کرده است. دوباره بررسی کنید.']);
                }
                $table = DB::table('received_cheque_details')->where('cheque_id', $current->id);
                $previous = $table->lockForUpdate()->first();
                if ((!empty($input['sayad_id']) && $previous?->sayad_id) ||
                    (!empty($input['scan']) && ($previous?->image_path || $current->image))) {
                    throw ValidationException::withMessages(['scan' => 'این مشخصات قبلاً ثبت شده‌اند. صفحه را تازه کنید.']);
                }
                $fields = ['updated_at' => now()];
                if (isset($input['sayad_id'])) $fields['sayad_id'] = $input['sayad_id'];
                if (isset($input['scan'])) {
                    $path = $input['scan']->store('received-cheques', 'local');
                    if (!$path) throw ValidationException::withMessages(['scan' => 'ذخیرهٔ تصویر انجام نشد.']);
                    $fields['image_path'] = $path;
                }
                if ($previous) $table->update($fields);
                else DB::table('received_cheque_details')->insert($fields + ['cheque_id' => $current->id, 'created_at' => now()]);
                ActivityLogger::log('cheque.details_added', $current, 'تکمیل مشخصات چک', [
                    'sayad' => isset($fields['sayad_id']), 'image' => isset($fields['image_path']),
                ]);
            });
        } catch (\Throwable $e) {
            if ($path) Storage::disk('local')->delete($path);
            if ($e instanceof UniqueConstraintViolationException) {
                throw ValidationException::withMessages(['sayad_id' => 'این شناسهٔ صیادی قبلاً ثبت شده است.']);
            }
            throw $e;
        }

        return response()->json(['message' => 'مشخصات تکمیلی چک ثبت شد.']);
    }
}
