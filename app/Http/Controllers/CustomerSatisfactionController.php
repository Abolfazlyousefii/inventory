<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\CustomerFollowup;
use App\Models\CustomerInteraction;
use App\Models\CustomerSatisfaction;
use App\Models\Invoice;
use App\Models\SalesReturnDocument;
use App\Services\Personnel\PersonnelDates;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class CustomerSatisfactionController extends Controller
{
    private function access(Request $r): void
    {
        abort_unless($r->user()?->is_active && $r->user()?->can_access_erp && $r->user()->hasPermission('commercial.satisfaction.manage'), 403);
    }

    public function index(Request $r)
    {
        $this->access($r);

        return response()->view('commercial.satisfaction.desk')->header('Cache-Control', 'private, no-store');
    }

    public function archive(Request $r)
    {
        $this->access($r);
        $data = $r->validate(['q' => 'nullable|string|max:100', 'status' => 'nullable|in:purchased,not_purchased,legacy', 'followup' => 'nullable|in:open,overdue,done']);
        $q = CustomerSatisfaction::with('followup');
        if ($scope = $data['followup'] ?? null) {
            $q->whereHas('followup', function ($q) use ($scope) {
                $q->where('status', $scope === 'done' ? 'done' : 'open');
                if ($scope === 'overdue') {
                    $q->where('due_at', '<', now());
                }
            });
        }
        if ($search = trim($data['q'] ?? '')) {
            $q->where(fn ($q) => $q->where('customer_name', 'like', '%'.$search.'%')->orWhere('customer_phone', 'like', '%'.$search.'%'));
        }
        if ($status = $data['status'] ?? null) {
            $status === 'legacy' ? $q->whereNull('purchase_status') : $q->where('purchase_status', $status);
        }

        return response()->view('commercial.satisfaction.index', ['forms' => $q->orderByDesc('submitted_at')->orderByDesc('id')->paginate(20)->withQueryString(), 'total' => CustomerSatisfaction::count(), 'openFollowups' => CustomerSatisfaction::whereHas('followup', fn ($q) => $q->where('status', 'open'))->count()])->header('Cache-Control', 'private, no-store');
    }

    public function customers(Request $r)
    {
        $this->access($r);
        $data = $r->validate(['q' => 'nullable|string|max:100']);
        $term = trim(PersonnelDates::digits($data['q'] ?? ''));
        $q = Customer::query()->with('assignment.seller:id,name');
        if ($term !== '') {
            $q->where(fn ($q) => $q->where('name', 'like', '%'.$term.'%')->orWhere('mobile', 'like', '%'.$term.'%')->orWhere('id', ctype_digit($term) ? (int) $term : 0));
        }

        return response()->view('commercial.satisfaction.customers', ['customers' => $q->orderBy('name')->paginate(20)->withQueryString()])->header('Cache-Control', 'private, no-store');
    }

    public function create(Request $r)
    {
        $this->access($r);
        $r->validate(['customer' => 'required|integer']);
        $customer = Customer::with('assignment.seller')->findOrFail($r->integer('customer'));

        return response()->view('commercial.satisfaction.form', ['customer' => $customer] + $this->context($customer))->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $r)
    {
        $this->access($r);
        $rules = ['request_key' => 'required|uuid', 'customer_id' => 'required|integer', 'purchase_status' => 'required|in:purchased,not_purchased', 'description' => 'nullable|string|max:5000', 'purchase_timing' => 'nullable|in:week,month,later,seller_call', 'purchase_needs' => 'nullable|string|max:2000', 'no_purchase_reason' => ['nullable', 'required_if:purchase_status,not_purchased', Rule::in(array_keys(CustomerSatisfaction::REASONS))], 'support_positive_features' => 'nullable|array|max:3', 'support_positive_features.*' => [Rule::in(array_keys(CustomerSatisfaction::FEATURES))]];
        foreach (CustomerSatisfaction::QUESTIONS as $key => $label) {
            $rules[$key] = str_ends_with($key, '_score') ? 'nullable|required_if:purchase_status,purchased|integer|between:1,5' : 'nullable|required_if:purchase_status,purchased|in:yes,no';
        }
        $rules += ['followup_title' => 'nullable|string|max:200', 'due_date' => 'nullable|required_with:followup_title|string|max:10', 'due_time' => 'nullable|required_with:followup_title|date_format:H:i'];
        $data = $r->validate($rules);
        $due = ! empty($data['followup_title']) ? PersonnelDates::parse($data['due_date'], 'due_date')->setTimeFromTimeString($data['due_time']) : null;
        $customer = Customer::with('assignment.seller')->findOrFail($data['customer_id']);
        $record = DB::transaction(function () use ($data, $customer, $r, $due) {
            $existing = CustomerSatisfaction::where('request_key', $data['request_key'])->first();
            if ($existing) {
                abort_unless($existing->created_by === $r->user()->id && $existing->customer_id === $customer->id, 409);

                return $existing;
            }
            $answers = collect($data)->except(['customer_id', 'request_key', 'purchase_status', 'followup_title', 'due_date', 'due_time'])->all();
            if ($data['purchase_status'] === 'not_purchased') {
                $answers = collect($answers)->only(['description', 'no_purchase_reason', 'purchase_timing', 'purchase_needs'])->all();
            } else {
                unset($answers['no_purchase_reason']);
            }
            $id = DB::table('customer_satisfactions')->insertOrIgnore(['request_key' => $data['request_key'], 'customer_id' => $customer->id, 'created_by' => $r->user()->id, 'customer_name' => $customer->display_name, 'customer_phone' => $customer->mobile, 'creator_name' => $r->user()->name, 'seller_name' => $customer->assignment?->seller?->name, 'submitted_at' => today()->toDateString(), 'purchase_status' => $data['purchase_status'], 'answers' => json_encode($answers, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
            $record = CustomerSatisfaction::where('request_key', $data['request_key'])->firstOrFail();
            abort_unless($record->created_by === $r->user()->id && $record->customer_id === $customer->id, 409);
            if ($id) {
                if ($due) {
                    $note = CustomerInteraction::create(['customer_id' => $customer->id, 'author_id' => $r->user()->id, 'request_key' => (string) Str::uuid(), 'request_hash' => hash('sha256', 'satisfaction:'.$record->id), 'kind' => 'call', 'body' => 'ثبت رضایت مشتری #'.$record->id.' · '.($data['description'] ?? $data['followup_title'])]);
                    $task = CustomerFollowup::create(['customer_id' => $customer->id, 'interaction_id' => $note->id, 'assigned_to' => $r->user()->id, 'title' => $data['followup_title'], 'due_at' => $due]);
                    $record->update(['followup_id' => $task->id]);
                }
                ActivityLog::create(['user_id' => $r->user()->id, 'action' => 'customer_satisfaction_created', 'subject_type' => CustomerSatisfaction::class, 'subject_id' => $record->id, 'description' => 'ثبت رضایت مشتری', 'properties' => ['customer_id' => $customer->id], 'occurred_at' => now()]);
            }

            return $record;
        });

        return redirect()->route('commercial.satisfaction.show', $record)->with('success', 'رضایت مشتری ثبت شد.');
    }

    public function show(Request $r, CustomerSatisfaction $satisfaction)
    {
        $this->access($r);

        return response()->view('commercial.satisfaction.show', ['form' => $satisfaction->load('followup')])->header('Cache-Control', 'private, no-store');
    }

    private function context(Customer $customer): array
    {
        $invoices = Invoice::where('customer_id', $customer->id)->whereNull('cancelled_at')->whereNotIn('status', Invoice::cancelledStatuses());

        return ['purchaseCount' => (clone $invoices)->count(), 'purchaseTotal' => (int) (clone $invoices)->sum('total'),
            'recentInvoices' => (clone $invoices)->orderByDesc('id')->limit(5)->get(['id', 'uuid', 'total', 'document_date', 'created_at', 'status', 'shipped_at']),
            'returnCount' => SalesReturnDocument::where('customer_id', $customer->id)->where('status', SalesReturnDocument::STATUS_APPLIED)->count(),
            'recentContacts' => CustomerInteraction::where('customer_id', $customer->id)->with('author:id,name')->latest()->limit(5)->get(),
            'previousForms' => CustomerSatisfaction::where('customer_id', $customer->id)->latest()->limit(5)->get(),
            'customerTasks' => CustomerFollowup::where('customer_id', $customer->id)->where('status', 'open')->with('assignee:id,name')->orderBy('due_at')->limit(5)->get()];
    }

    public function closeFollowup(Request $r, CustomerSatisfaction $satisfaction)
    {
        $this->access($r);
        $data = $r->validate(['version' => 'required|integer|min:0', 'result' => 'required|string|max:1500']);
        DB::transaction(function () use ($r, $satisfaction, $data) {
            $task = CustomerFollowup::whereKey($satisfaction->followup_id)->lockForUpdate()->firstOrFail();
            abort_unless($r->user()->isAdministrator() || $task->assigned_to === $r->user()->id, 403);
            abort_unless($task->status === 'open' && $task->version === (int) $data['version'], 409, 'پیگیری تغییر کرده است؛ صفحه را تازه کنید.');
            $task->update(['status' => 'done', 'result' => $data['result'], 'closed_at' => now(), 'closed_by' => $r->user()->id, 'version' => $task->version + 1]);
            ActivityLog::create(['user_id' => $r->user()->id, 'action' => 'customer_satisfaction_followup_closed', 'subject_type' => CustomerFollowup::class, 'subject_id' => $task->id, 'description' => 'ثبت نتیجه پیگیری رضایت مشتری', 'properties' => ['satisfaction_id' => $satisfaction->id], 'occurred_at' => now()]);
        });

        return back()->with('success', 'نتیجه پیگیری ثبت شد.');
    }
}
