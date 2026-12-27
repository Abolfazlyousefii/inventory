<?php

namespace App\Services;

use App\Models\{Cheque, User};
use App\Support\{ActivityLogger, JalaliDate, PhoneNormalizer};
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ChequeResolutionService
{
    public const LABELS = [
        'waiting' => 'در انتظار مشتری',
        'replace' => 'دریافت چک جایگزین',
        'split' => 'چند چک یا نقد و چک',
        'cash' => 'تسویه نقدی',
        'recover' => 'وصول مجدد همین چک',
    ];

    public function __construct(
        private ReceivedChequeCollection $collection,
        private PaymentRegistrationService $payments,
    ) {}

    /** @return list<int> New physical instruments on the original receipt. */
    public function record(User $actor, Cheque $cheque, array $data): array
    {
        $date = $this->date($data['date']);
        if ($date > today('Asia/Tehran')->toDateString()) {
            $this->fail('تاریخ پیگیری نمی‌تواند بعد از امروز باشد.');
        }
        $kind = $data['kind'];
        $cash = $kind === 'split' ? (int) $data['cash_amount'] : 0;
        $reference = $kind === 'cash' || $cash > 0 ? PhoneNormalizer::normalizeDigits(trim($data['cash_reference'] ?? '')) : null;
        if ($reference !== null && !preg_match('/[\p{L}\p{N}]/u', $reference)) $this->fail('شماره رسید مبلغ نقدی را وارد کنید.');
        $note = trim($data['note'] ?? '');

        return DB::transaction(function () use ($actor, $cheque, $data, $kind, $date, $reference, $note, $cash) {
            $current = $this->collection->forUpdate($actor, $cheque, $data['version']);
            if (InvoiceChequeSettlement::state($current) !== 'bounced') {
                $this->fail('فقط چک برگشتیِ باز قابل پیگیری است.');
            }
            $payment = $current->payment;
            $last = DB::table('cheque_resolutions')->where('cheque_id', $current->id)
                ->orderByDesc('revision')->lockForUpdate()->first();
            $received = InvoiceChequeSettlement::date($current->received_at) ?? substr((string) $payment->paid_at, 0, 10);
            $bounceDate = $current->collection_date?->toDateString();
            if ($date < max($received, $bounceDate, $last?->effective_date)) {
                $this->fail('تاریخ پیگیری نباید پیش از دریافت، برگشت یا آخرین پیگیری باشد.');
            }

            $new = [];
            if ($kind === 'split') {
                $remaining = $current->amount - $cash;
                if (!$cash && count($data['replacements']) < 2) {
                    $this->fail('حداقل دو چک وارد کنید یا گزینهٔ دریافت چک جایگزین را انتخاب کنید.');
                }
                foreach ($data['replacements'] as $row) {
                    $remaining -= (int) $row['amount'];
                    if ($remaining < 0) break;
                }
                if ($remaining !== 0) $this->fail('جمع نقدی و چک‌های جایگزین باید دقیقاً برابر مبلغ چک برگشتی باشد.');
                foreach ($data['replacements'] as $row) {
                    $new[] = $this->replace($current, $row, $date, (int) $row['amount']);
                }
            } elseif ($kind === 'replace') {
                $new[] = $this->replace($current, $data, $date, $current->amount);
            }
            $ids = array_map(fn (Cheque $child) => $child->id, $new);
            $state = match ($kind) {
                'waiting' => 'bounced', 'replace', 'split' => 'replaced',
                'cash' => 'cash_settled', 'recover' => 'cleared',
            };
            $current->forceFill([
                'collection_state' => $state,
                'collection_date' => $kind === 'waiting' ? $bounceDate : $date,
                'collection_revision' => (int) $current->collection_revision + 1,
            ])->save();
            $id = DB::table('cheque_resolutions')->insertGetId([
                'cheque_id' => $current->id, 'replacement_id' => $ids[0] ?? null,
                'kind' => $kind, 'effective_date' => $date, 'cash_reference' => $reference,
                'note' => $note === '' ? null : $note, 'created_by' => $actor->id,
                'revision' => $current->collection_revision, 'created_at' => now(),
            ]);
            if ($kind === 'split' || ($kind === 'replace' && $current->amount !== (int) $payment->amount)) {
                $offset = ChequeReceiptParts::offset($current);
                $parts = [];
                if ($cash > 0) {
                    $parts[] = ['resolution_id'=>$id, 'invoice_payment_id'=>$payment->id,
                        'cheque_id'=>null, 'offset_rial'=>$offset, 'amount'=>$cash];
                    $offset += $cash;
                }
                foreach ($new as $child) {
                    $parts[] = ['resolution_id'=>$id, 'invoice_payment_id'=>$payment->id,
                        'cheque_id'=>$child->id, 'offset_rial'=>$offset, 'amount'=>$child->amount];
                    $offset += $child->amount;
                }
                DB::table('cheque_resolution_parts')->insert($parts);
                $active = $payment->currentInstruments()->lockForUpdate()->get();
                $layout = ChequeReceiptParts::active([$payment->id], true)->get($payment->id, collect());
                if (!ChequeReceiptParts::valid($payment, $active, $layout)) {
                    $this->fail('جمع اجزای دریافت با سند اولیه یکسان نیست. تغییری ثبت نشد.');
                }
            }
            ActivityLogger::logForActor($actor->id, 'cheque.resolved', $current, self::LABELS[$kind], [
                'resolution_id' => $id, 'kind' => $kind, 'customer_id' => $payment->customer_id,
                'payment_id' => $payment->id, 'replacement_id' => $ids[0] ?? null,
                'replacement_ids' => $ids, 'cash_amount' => $kind === 'cash' ? $current->amount : $cash,
                'before' => 'bounced', 'after' => $state, 'previous_date' => $bounceDate,
                'date' => $date, 'reason' => $note, 'revision' => $current->collection_revision,
            ]);
            return $ids;
        }, 3);
    }

    private function replace(Cheque $current, array $data, string $date, int $amount): Cheque
    {
        $due = $this->date($data['due_date']);
        if ($due < $date) $this->fail('سررسید چک جایگزین نباید قبل از تاریخ دریافت آن باشد.');
        $bank = trim($data['bank']);
        $number = PhoneNormalizer::normalizeDigits(trim($data['number']));
        $key = static fn ($value) => mb_strtolower(preg_replace('/[\s\p{Cf}]+/u', '',
            strtr(PhoneNormalizer::normalizeDigits((string) $value), ['ي'=>'ی', 'ك'=>'ک'])));
        if ($key($bank) === '' || $key($number) === '') $this->fail('بانک و شماره چک را وارد کنید.');
        $previous = Cheque::where('invoice_payment_id', $current->invoice_payment_id)->lockForUpdate()->get();
        if ($previous->contains(fn ($c) => $key($c->cheque_number) === $key($number)
            && $key($c->bank_name ?: $current->payment->bank_name) === $key($bank))) {
            $this->fail('این شماره و بانک قبلاً برای همین دریافت ثبت شده است.');
        }
        $this->payments->assertNewCheques($current->payment->customer_id, [[
            'cheque_bank_name' => $bank, 'cheque_number' => $number, 'due_date' => $due, 'amount' => $amount,
        ]]);
        return Cheque::create([
            'invoice_payment_id' => $current->invoice_payment_id,
            'bank_name' => $bank, 'cheque_number' => $number, 'amount' => $amount,
            'due_date' => $due, 'received_at' => $date, 'customer_name' => $current->customer_name,
            'customer_code' => $current->customer_code, 'status' => $data['sayad_status'] ?? 'unregistered',
            'collection_state' => 'in_hand',
        ]);
    }

    private function date(string $value): string
    {
        $solar = PhoneNormalizer::normalizeDigits(trim($value));
        $day = preg_match('~^1[34]\d{2}/\d{1,2}/\d{1,2}$~D', $solar) ? JalaliDate::toGregorianDate($solar) : null;
        return $day ?: $this->fail('تاریخ شمسی معتبر وارد کنید.');
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['resolution' => $message]);
    }
}
