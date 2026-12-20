<?php

namespace App\Services\Personnel;

use App\Models\Customer;
use App\Models\CustomerLedger;
use App\Models\PersonnelAccountDocument;
use App\Models\PersonnelAccountLink;
use App\Models\PersonnelEntry;
use App\Models\PersonnelStep;
use App\Models\User;
use App\Support\ActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class AdvancePosting
{
    /** Called only by the authorized payout transition, with the entry and payout step locked. */
    public function record(PersonnelEntry $entry, PersonnelStep $step, User $actor, ?int $linkId, ?string $period): array
    {
        if (DB::transactionLevel() < 1 || $entry->kind !== 'advance' || $entry->status !== 'awaiting_payment'
            || (int) $step->personnel_entry_id !== (int) $entry->id || $step->stage !== 'payout'
            || $step->status !== 'paid' || ! $step->decided_at || (int) $step->approver_id !== (int) $actor->id) {
            throw new \LogicException('ثبت سند مساعده فقط در مرحلهٔ ثبت واریز مجاز است.');
        }

        if ($entry->advanceDocument()->exists() || $entry->events()->where('action', 'paid')->exists()) {
            throw ValidationException::withMessages(['payment_confirmed' => 'برای این مساعده قبلاً واریز یا سند ثبت شده است. گردش حساب را بررسی کنید.']);
        }

        $amount = $entry->payload['amount_rial'] ?? null;
        if ((! is_int($amount) && ! is_string($amount)) || ! preg_match('/^[1-9][0-9]{0,14}$/D', (string) $amount)) {
            throw ValidationException::withMessages(['amount_rial' => 'مبلغ ریالی درخواست معتبر نیست. ثبت واریز انجام نشد.']);
        }

        // Only previously archived approvals can represent an old transfer being acknowledged today.
        if ($entry->payload['payout_review_required'] ?? false) {
            if ($period === 'previous') {
                return ['advance_posting' => 'previous_payout_for_review'];
            }
            if ($period !== 'new') {
                throw ValidationException::withMessages(['advance_payout_period' => 'مشخص کنید واریز جدید است یا قبلاً انجام شده است.']);
            }
        } elseif ($period === 'previous') {
            throw ValidationException::withMessages(['advance_payout_period' => 'این درخواست مربوط به واریزهای قبلی نیست.']);
        }

        // The form identifies the link that was displayed. Resolve its owner server-side
        // and re-check under lock in the same order used by finance when unlinking.
        $link = PersonnelAccountLink::where('user_id', $entry->user_id)->whereKey($linkId);
        $customerId = (clone $link)->value('customer_id');
        $customer = $customerId ? Customer::active()->whereKey($customerId)->lockForUpdate()->first() : null;
        if (! $customer || ! $link->where('customer_id', $customer->id)->lockForUpdate()->first()) {
            throw ValidationException::withMessages([
                'advance_account_link_id' => 'اتصال حساب مالی موجود نیست یا تغییر کرده است. پس از بررسی واحد مالی، صفحه را تازه کنید.',
            ]);
        }

        $document = PersonnelAccountDocument::create([
            'personnel_entry_id' => $entry->id,
            'customer_id' => $customer->id,
            'type' => 'debit',
            'amount' => (int) $amount,
            'document_date' => $step->decided_at->toDateString(),
            'description' => 'مساعده پرسنل · درخواست شماره '.$entry->id,
            'created_by' => $actor->id,
            'submission_token' => (string) Str::uuid(),
        ]);
        $ledger = CustomerLedger::create([
            'customer_id' => $customer->id,
            'type' => $document->type,
            'amount' => $document->amount,
            'reference_type' => PersonnelAccountDocument::class,
            'reference_id' => $document->id,
            // The raw note is also used in commercial views. Finance resolves the full PER document.
            'note' => 'ثبت بدهکار',
        ]);
        $meta = ['advance_posting' => 'posted', 'document_id' => $document->id, 'ledger_id' => $ledger->id];
        ActivityLogger::logForActor($actor->id, 'personnel_advance_posted', $document,
            'ثبت بدهکاری مساعده در گردش حساب پرسنل.', $meta + [
                'personnel_entry_id' => $entry->id, 'user_id' => $entry->user_id,
                'customer_id' => $customer->id, 'link_id' => $linkId, 'amount_rial' => $document->amount,
            ]);

        return $meta;
    }
}
