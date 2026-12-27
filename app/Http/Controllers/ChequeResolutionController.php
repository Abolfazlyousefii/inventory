<?php

namespace App\Http\Controllers;

use App\Models\Cheque;
use App\Services\{ChequeResolutionService, ReceivedChequeCollection};
use App\Support\PageAccessCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

final class ChequeResolutionController extends Controller
{
    public function store(Request $request, Cheque $cheque, ChequeResolutionService $service): JsonResponse
    {
        $actor = $request->user();
        abort_unless(ReceivedChequeCollection::permitted($actor)
            && PageAccessCatalog::userCanRoute($actor, 'finance.cheques.resolution'), 403);
        abort_unless(Schema::hasTable('cheque_resolutions'), 503);
        if ($request->input('kind') === 'split') {
            abort_unless(Schema::hasTable('cheque_resolution_parts'), 503);
            $money = static function ($value) {
                if (!is_string($value)) return is_int($value) ? $value : null;
                $value = \App\Support\PhoneNormalizer::normalizeDigits(trim($value));
                return preg_match('/^[0-9]{1,3}(?:[٬,][0-9]{3})+$/Du', $value) ? str_replace(['٬', ','], '', $value) : $value;
            };
            $rows = $request->input('replacements');
            if (is_array($rows)) {
                foreach ($rows as $i => $item) {
                    if (is_array($item)) $rows[$i]['amount'] = $money($item['amount'] ?? null);
                }
            }
            $request->merge(['cash_amount'=>$money($request->input('cash_amount') ?? 0), 'replacements'=>$rows]);
        }
        $data = $request->validate([
            'kind' => ['required', 'string', Rule::in(array_keys(ChequeResolutionService::LABELS))],
            'date' => 'required|string|max:10',
            'note' => 'nullable|string|max:500',
            'confirmed' => 'required|accepted',
            'version' => 'required|string|size:64',
            'cash_reference' => 'required_if:kind,cash|nullable|string|max:100',
            'cash_amount' => 'exclude_unless:kind,split|integer|min:0|max:999999999999999999',
            'replacements' => 'exclude_unless:kind,split|required|array|list|min:1|max:20',
            'replacements.*' => 'array:amount,bank,number,due_date,sayad_status',
            'replacements.*.number' => 'required|string|max:100',
            'replacements.*.bank' => 'required|string|max:100',
            'replacements.*.due_date' => 'required|string|max:10',
            'replacements.*.amount' => 'required|integer|min:1|max:999999999999999999',
            'replacements.*.sayad_status' => 'nullable|in:registered,unregistered',
            'bank' => 'exclude_unless:kind,replace|required|string|max:100',
            'number' => 'exclude_unless:kind,replace|required|string|max:100',
            'due_date' => 'exclude_unless:kind,replace|required|string|max:10',
            'sayad_status' => 'exclude_unless:kind,replace|nullable|in:registered,unregistered',
            'amount' => 'prohibited',
        ], [
            'cash_amount.*' => 'مبلغ نقدی را به ریال و بدون اعشار وارد کنید.',
            'replacements.*' => 'مشخصات و مبلغ هر چک را کامل کنید. امکان ثبت حداکثر ۲۰ چک وجود دارد.',
            'replacements.*.amount.*' => 'مبلغ هر چک باید عدد صحیح و مثبت به ریال باشد.',
            'replacements.*.number.*' => 'شماره چک ردیف :position را وارد کنید.',
            'replacements.*.bank.*' => 'بانک چک ردیف :position را وارد کنید.',
            'replacements.*.due_date.*' => 'تاریخ سررسید چک ردیف :position را وارد کنید.',
            'kind.*' => 'نتیجهٔ پیگیری را انتخاب کنید.',
            'date.*' => 'تاریخ پیگیری را وارد کنید.',
            'note.*' => 'یادداشت حداکثر ۵۰۰ حرف باشد.',
            'confirmed.*' => 'صحت اطلاعات را تأیید کنید.',
            'version.*' => 'صفحه را تازه کنید و چک را دوباره بررسی کنید.',
            'cash_reference.*' => 'شماره رسید تسویه نقدی را وارد کنید.',
            'bank.*' => 'نام بانک چک جایگزین را وارد کنید.',
            'number.*' => 'شماره چک جایگزین را وارد کنید.',
            'due_date.*' => 'سررسید چک جایگزین را وارد کنید.',
            'amount.*' => 'تعیین تکلیف فقط برای کل مبلغ چک امکان‌پذیر است.',
        ]);
        $replacements = $service->record($actor, $cheque, $data);

        return response()->json([
            'message' => match ($data['kind']) {
                'split' => 'تسویه روی همان سند ثبت شد. ماندهٔ مشتری و سهم فاکتورها تغییر نکرد.',
                'replace' => 'چک جایگزین با همان سهم فاکتورها ثبت شد.',
                'cash' => 'رسید تسویه نقدی ثبت شد. ماندهٔ حساب مشتری تغییری نکرد.',
                'recover' => 'وصول مجدد همین چک ثبت شد.',
                'waiting' => 'پیگیری ثبت شد. چک تا تعیین تکلیف در برگشتی‌ها می‌ماند.',
            },
            'replacement_id' => $replacements[0] ?? null,
            'replacement_ids' => $replacements,
        ]);
    }
}
