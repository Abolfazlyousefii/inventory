<?php

namespace App\Http\Controllers;

use App\Support\ArchivedUsers;
use App\Models\ActivityLog;
use App\Models\Cheque;
use App\Models\Customer;
use App\Services\PaymentRegistrationService;
use App\Services\ReceivedChequeCollection;
use App\Services\ChequeReceiptParts;
use App\Services\ReceivedChequeRegister;
use App\Services\ChequeTrackingStart;
use App\Services\SalesDocumentAccessService;
use App\Support\PageAccessCatalog;
use Illuminate\Support\Facades\Schema;
use Morilog\Jalali\Jalalian;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ChequeController extends Controller
{
    public function index(Request $request, ReceivedChequeRegister $register)
    {
        return response()->view('finance.registered-cheques-index', $register->page($request))
            ->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, Cheque $cheque, ReceivedChequeRegister $register, SalesDocumentAccessService $access)
    {
        $actor = $request->user();
        $cheque->load([...$register->relations(), 'payment.creator:id,name']);
        $record = $register->detail($cheque);
        $archive = $cheque->id <= ChequeTrackingStart::lastChequeId();
        $payment = $cheque->payment;
        $canManage = !$record->conflict && ReceivedChequeCollection::canManage($actor, $cheque);
        $version = $canManage ? ReceivedChequeCollection::version($cheque) : null;
        $history = ActivityLog::with('user:id,name')->where('subject_type', Cheque::class)
            ->where('subject_id', $cheque->id)->whereIn('action', ['cheque.collection_changed', 'cheque.details_added'])
            ->orderByDesc('id')->get();
        $parts = $payment?->invoice_id ? collect([$payment->invoice])->filter() : ($payment?->allocatedInvoices ?? collect());
        $shares = null;
        if ($record->is_split && !$record->conflict) {
            $shares = ChequeReceiptParts::intervalShares($payment->shares(), ChequeReceiptParts::offset($cheque), $cheque->amount);
            $parts = $parts->filter(fn ($invoice) => isset($shares[$invoice->id]));
            // The register counts this reminder once per receipt. Every child can open that receipt.
            $record->unallocated = $payment->unappliedAmount();
        }
        $invoices = $parts->map(function ($invoice) use ($actor, $access, $payment, $shares) {
            $canView = PageAccessCatalog::userCanRoute($actor, 'invoices.show') && $access->canViewInvoiceReadonly($invoice, $actor);
            return [
                'number' => $invoice->uuid, 'seller' => $invoice->effectiveSeller()?->name,
                'cancelled' => $invoice->isCancelled() || $invoice->cancelled_at,
                'amount' => (int) ($shares[$invoice->id] ?? $invoice->pivot?->amount ?? $payment->amount),
                'url' => $canView ? route('invoices.show', $invoice->uuid).'#invoice-cheques' : null,
            ];
        });
        $canViewReceipt = $payment && PageAccessCatalog::userCanRoute($actor, 'account-statements.documents.payments.show');
        $resolutions = collect();
        $divisions = collect();
        $available = !$archive && $payment && Schema::hasTable('cheque_resolutions');
        $canResolve = $available && $canManage && $record->bank_state === 'bounced'
            && PageAccessCatalog::userCanRoute($actor, 'finance.cheques.resolution');
        if ($available) {
            $resolutions = DB::table('cheque_resolutions as r')
                ->join('cheques as src', 'src.id', '=', 'r.cheque_id')
                ->leftJoin('cheques as dest', 'dest.id', '=', 'r.replacement_id')
                ->leftJoin('users as u', 'u.id', '=', 'r.created_by')
                ->where('src.invoice_payment_id', $payment->id)
                ->where(fn ($q) => $q->whereNull('r.replacement_id')->orWhere('dest.invoice_payment_id', $payment->id))
                ->orderByDesc('r.id')->get(['r.*', 'src.cheque_number as original_number',
                    'dest.cheque_number as new_number', DB::raw(ArchivedUsers::nameSql('u.id', 'u.name').' AS operator')]);
            if ($resolutions->contains('kind', 'split') && ChequeReceiptParts::supported()) {
                $divisions = DB::table('cheque_resolution_parts as cp')
                    ->leftJoin('cheques as part', 'part.id', '=', 'cp.cheque_id')
                    ->where('cp.invoice_payment_id', $payment->id)
                    ->where(fn ($q) => $q->whereNull('cp.cheque_id')->orWhere('part.invoice_payment_id', $payment->id))
                    ->orderBy('cp.offset_rial')->get(['cp.*', 'part.cheque_number', 'part.bank_name', 'part.due_date'])
                    ->groupBy('resolution_id');
                // Show this instrument's own outcome first, never a sibling's latest action.
                $resolutions = $resolutions->sortByDesc(fn ($event) =>
                    $event->cheque_id == $cheque->id || $event->replacement_id == $cheque->id
                    || $divisions->get($event->id, collect())->contains('cheque_id', $cheque->id));
            }
        }
        $canAllocate = ($canManage || ($available && $record->bank_state === 'cash_settled'
                && ReceivedChequeCollection::permitted($actor) && !$record->conflict && !$record->cancelled))
            && !$record->has_bounce && $record->bank_state !== 'bounced' && $record->unallocated > 0 && !$payment->invoice_id
            && PageAccessCatalog::userCanRoute($actor, 'account-statements.payments.edit');
        $calendarUrl = null;
        $entry = $cheque->depositEntry;
        if ($actor->hasAnyRole(['admin', 'finance']) || $actor->can('finance.approve')) {
            if ($entry) {
                $calendarUrl = route('finance.saeidian-cheques.index', [
                    'month' => Jalalian::fromDateTime($entry->calendarDate())->format('Y/m'), 'entry_id' => $entry->id,
                ]);
            } elseif ($canManage && $record->bank_state === 'in_hand' && $record->due_on) {
                $calendarUrl = route('finance.saeidian-cheques.index', ['cheque_id' => $cheque->id]);
            }
        }
        $supportsDetails = Schema::hasTable('received_cheque_details');
        $extra = $supportsDetails ? DB::table('received_cheque_details')->where('cheque_id', $cheque->id)->first() : null;
        $hasImage = ReceivedChequeDetailsController::source($cheque, $extra) !== null;

        return response()->view('finance.received-cheques.detail', compact(
            'cheque', 'record', 'payment', 'invoices', 'history', 'canManage', 'version', 'archive',
            'canViewReceipt', 'canAllocate', 'resolutions', 'divisions', 'canResolve', 'calendarUrl', 'entry', 'extra', 'supportsDetails', 'hasImage'
        ))->header('Cache-Control', 'private, no-store');
    }

    public function store(InvoicePayment $payment, Request $request, PaymentRegistrationService $payments)
    {
        abort_unless($this->canHandleFinanceActions(), 403);
        abort_if($payment->method !== 'cheque' || $payment->invoice_id === null, 403);

        $data = $request->validate([
            'bank_name' => 'nullable|string|max:255',
            'branch_name' => 'nullable|string|max:255',
            'cheque_number' => 'nullable|string|max:255',
            'amount' => 'nullable|integer|min:1',
            'due_date' => 'nullable|date',
            'received_at' => 'nullable|date',
            'customer_name' => 'nullable|string|max:255',
            'customer_code' => 'nullable|string|max:255',
            'account_number' => 'nullable|string|max:255',
            'account_holder' => 'nullable|string|max:255',
            'image' => 'nullable|image|max:4096',
            'status' => 'nullable|in:registered,unregistered',
        ]);

        DB::transaction(function () use ($payment, $request, $data, $payments) {
            if ($payment->customer_id) {
                Customer::withTrashed()->whereKey($payment->customer_id)->lockForUpdate()->firstOrFail(['id']);
            }
            $invoice = Invoice::whereKey($payment->invoice_id)->lockForUpdate()->firstOrFail();
            $current = InvoicePayment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $invoice->assertNotCancelled();
            if ($current->method !== 'cheque' || (int) $current->invoice_id !== (int) $invoice->id
                || (int) $current->customer_id !== (int) $payment->customer_id
                || (int) $current->customer_id !== (int) $invoice->customer_id
                || (int) $current->amount !== (int) $payment->amount) {
                throw ValidationException::withMessages(['cheque' => 'ارتباط دریافت با فاکتور معتبر نیست. صفحه را تازه کنید.']);
            }
            if ((int) $current->amount <= 0 || (int) ($data['amount'] ?? $current->amount) !== (int) $current->amount) {
                throw ValidationException::withMessages(['amount' => 'مبلغ چک باید برابر مبلغ دریافت باشد.']);
            }
            if ($current->cheque()->lockForUpdate()->first()) {
                throw ValidationException::withMessages(['cheque' => 'چک این دریافت قبلاً ثبت شده است.']);
            }
            if ($current->customer_id) {
                $payments->assertNewCheques($current->customer_id, [['amount' => (int) $current->amount] + $data]);
            }

            $path = $request->file('image')?->store('invoices/cheques', 'public');
            $current->cheque()->create([
                ...Cheque::newReceiptState(),
                'bank_name' => $data['bank_name'] ?? null,
                'branch_name' => $data['branch_name'] ?? null,
                'cheque_number' => $data['cheque_number'] ?? null,
                'amount' => (int) $current->amount,
                'due_date' => $data['due_date'] ?? null,
                'received_at' => $data['received_at'] ?? now()->toDateString(),
                'customer_name' => $data['customer_name'] ?? $invoice->customer_name,
                'customer_code' => $data['customer_code'] ?? null,
                'account_number' => $data['account_number'] ?? null,
                'account_holder' => $data['account_holder'] ?? null,
                'image' => $path,
                'status' => $data['status'] ?? 'unregistered',
            ]);
        });

        return back()->with('success', '✅ چک ثبت شد.');
    }

    private function canHandleFinanceActions(): bool
    {
        $user = auth()->user();

        return $user && ! \App\Support\AccountStatementAccess::cannotPost($user) && (
            $user->hasAnyRole(['admin', 'finance']) ||
            $user->can('finance.approve')
        );
    }
}
