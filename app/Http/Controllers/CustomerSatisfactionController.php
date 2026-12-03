<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\CustomerSatisfaction;
use App\Services\Personnel\PersonnelDates;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
        $data = $r->validate(['q' => 'nullable|string|max:100', 'status' => 'nullable|in:purchased,not_purchased,legacy']);
        $q = CustomerSatisfaction::query();
        if ($search = trim($data['q'] ?? '')) {
            $q->where(fn ($q) => $q->where('customer_name', 'like', '%'.$search.'%')->orWhere('customer_phone', 'like', '%'.$search.'%'));
        }
        if ($status = $data['status'] ?? null) {
            $status === 'legacy' ? $q->whereNull('purchase_status') : $q->where('purchase_status', $status);
        }

        return response()->view('commercial.satisfaction.index', ['forms' => $q->orderByDesc('submitted_at')->orderByDesc('id')->paginate(20)->withQueryString(), 'total' => CustomerSatisfaction::count()])->header('Cache-Control', 'private, no-store');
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

        return view('commercial.satisfaction.form', compact('customer'));
    }

    public function store(Request $r)
    {
        $this->access($r);
        $rules = ['request_key' => 'required|uuid', 'customer_id' => 'required|integer', 'purchase_status' => 'required|in:purchased,not_purchased', 'description' => 'nullable|string|max:5000', 'no_purchase_reason' => ['nullable', 'required_if:purchase_status,not_purchased', Rule::in(array_keys(CustomerSatisfaction::REASONS))], 'support_positive_features' => 'nullable|array|max:3', 'support_positive_features.*' => [Rule::in(array_keys(CustomerSatisfaction::FEATURES))]];
        foreach (CustomerSatisfaction::QUESTIONS as $key => $label) {
            $rules[$key] = str_ends_with($key, '_score') ? 'nullable|required_if:purchase_status,purchased|integer|between:1,5' : 'nullable|required_if:purchase_status,purchased|in:yes,no';
        }
        $data = $r->validate($rules);
        $customer = Customer::with('assignment.seller')->findOrFail($data['customer_id']);
        $record = DB::transaction(function () use ($data, $customer, $r) {
            $existing = CustomerSatisfaction::where('request_key', $data['request_key'])->first();
            if ($existing) {
                abort_unless($existing->created_by === $r->user()->id && $existing->customer_id === $customer->id, 409);

                return $existing;
            }
            $answers = collect($data)->except(['customer_id', 'request_key', 'purchase_status'])->all();
            if ($data['purchase_status'] === 'not_purchased') {
                $answers = collect($answers)->only(['description', 'no_purchase_reason'])->all();
            } else {
                unset($answers['no_purchase_reason']);
            }
            $id = DB::table('customer_satisfactions')->insertOrIgnore(['request_key' => $data['request_key'], 'customer_id' => $customer->id, 'created_by' => $r->user()->id, 'customer_name' => $customer->display_name, 'customer_phone' => $customer->mobile, 'creator_name' => $r->user()->name, 'seller_name' => $customer->assignment?->seller?->name, 'submitted_at' => today()->toDateString(), 'purchase_status' => $data['purchase_status'], 'answers' => json_encode($answers, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
            $record = CustomerSatisfaction::where('request_key', $data['request_key'])->firstOrFail();
            abort_unless($record->created_by === $r->user()->id && $record->customer_id === $customer->id, 409);
            if ($id) {
                ActivityLog::create(['user_id' => $r->user()->id, 'action' => 'customer_satisfaction_created', 'subject_type' => CustomerSatisfaction::class, 'subject_id' => $record->id, 'description' => 'ثبت رضایت مشتری', 'properties' => ['customer_id' => $customer->id], 'occurred_at' => now()]);
            }

return $record;
        });

        return redirect()->route('commercial.satisfaction.show', $record)->with('success', 'رضایت مشتری ثبت شد.');
    }

    public function show(Request $r, CustomerSatisfaction $satisfaction)
    {
        $this->access($r);

        return response()->view('commercial.satisfaction.show',['form' => $satisfaction])->header('Cache-Control','private, no-store');
    }
}
