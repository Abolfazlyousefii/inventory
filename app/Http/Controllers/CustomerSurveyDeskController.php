<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\CustomerFollowup;
use App\Models\CustomerInteraction;
use App\Models\CustomerSatisfaction;
use App\Models\Invoice;
use App\Models\SalesReturnDocument;
use App\Models\User;
use App\Services\CustomerCallPlan;
use App\Services\Personnel\PersonnelDates;
use App\Support\PhoneNormalizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CustomerSurveyDeskController extends Controller
{
    private function access(Request $r): void
    {
        abort_unless($r->user()?->is_active && $r->user()?->can_access_erp && $r->user()->hasPermission('commercial.satisfaction.manage'), 403);
    }

    private function json($data)
    {
        return response()->json($data)->header('Cache-Control', 'private, no-store');
    }

    private function invoiceQuery(int $id)
    {
        return Invoice::where('customer_id', $id)->whereNull('cancelled_at')->where('status', Invoice::STATUS_SHIPPED);
    }

    public function plan(Request $r, CustomerCallPlan $plan)
    {
        $this->access($r);
        $plan->prepare($r->user()->id);

        return $this->json($plan->queue($r->user()->id, ''));
    }

    public function queue(Request $r, CustomerCallPlan $plan)
    {
        $this->access($r);
        $data = $r->validate(['q' => 'nullable|string|max:100', 'page' => 'nullable|integer|min:1|max:10000']);

        return $this->json($plan->queue($r->user()->id, trim(PersonnelDates::digits($data['q'] ?? ''))));
    }

    public function context(Request $r, int $customer)
    {
        $this->access($r);
        $c = Customer::with('assignment.seller')->findOrFail($customer);
        $q = $this->invoiceQuery($customer);
        $invoices = (clone $q)->orderByRaw('COALESCE(document_date, created_at, shipped_at) DESC')
            ->orderByDesc('id')->limit(4)->get();
        $last = $invoices->first();
        $history = $invoices->map(fn ($i) => 'فاکتور '.$i->uuid.' · '
            .PersonnelDates::display($i->document_date ?? $i->created_at ?? $i->shipped_at)
            .' · '.number_format($i->total).' ریال · ارسال‌شده')->all();
        $notes = CustomerInteraction::where('customer_id', $customer)->latest()->limit(3)->get()->map(fn ($n) => PersonnelDates::display($n->created_at).' · '.$n->body)->all();
        $forms = CustomerSatisfaction::where('customer_id', $customer)->latest()->limit(3)->get()->map(fn ($f) => 'نظرسنجی '.PersonnelDates::display($f->submitted_at).' · '.($f->answers['description'] ?? 'بدون توضیح'))->all();

        return $this->json(['id' => $c->id, 'name' => $c->display_name, 'phone' => PhoneNormalizer::normalize((string) $c->mobile), 'seller' => $c->assignment?->seller?->name ?? 'بدون مسئول', 'bought' => (clone $q)->exists(), 'count' => (clone $q)->count(), 'total' => number_format((clone $q)->sum('total')), 'last' => $last ? PersonnelDates::display($last->document_date ?? $last->created_at) : '—', 'history' => implode("\n", $history) ?: 'خرید نهایی ثبت نشده است.', 'note' => implode("\n", array_merge($notes, $forms)) ?: 'سابقه تماس یا نظرسنجی ندارد.', 'returns' => SalesReturnDocument::where('customer_id', $customer)->where('status', SalesReturnDocument::STATUS_APPLIED)->count()]);
    }

    private const OUTCOMES = [
        'answered' => 'نظرسنجی تکمیل شد',
        'interested' => 'علاقه‌مند به خرید',
        'not_now' => 'فعلاً نیاز ندارد',
        'no_answer' => 'پاسخ نداد',
        'retry' => 'تماس مجدد',
        'wrong' => 'شماره اشتباه',
        'do_not_call' => 'درخواست عدم تماس',
    ];

    public function store(Request $r, CustomerCallPlan $plan)
    {
        $this->access($r);
        $data = $r->validate([
            'request_key' => 'required|uuid',
            'customer_id' => 'required|integer',
            'plan_id' => 'nullable|integer|min:1',
            'result' => ['required', Rule::in(array_keys(self::OUTCOMES))],
            'description' => 'nullable|string|max:5000',
            'due_date' => 'nullable|required_with:due_time|required_if:result,retry|prohibited_if:result,wrong,do_not_call,not_now|string|max:10',
            'due_time' => 'nullable|required_with:due_date|required_if:result,retry|date_format:H:i',
        ]);
        $hash = hash('sha256', json_encode(collect($r->except('_token'))->sortKeys()->all(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $saved = DB::transaction(function () use ($r, $data, $hash, $plan) {
            $operator = (int) $r->user()->id;
            User::whereKey($operator)->lockForUpdate()->firstOrFail();
            $old = DB::table('customer_survey_calls')->where('request_key', $data['request_key'])->first();
            if ($old) {
                abort_unless($old->operator_id === $operator && hash_equals($old->request_hash, $hash), 409, 'این درخواست قبلاً با اطلاعات دیگری ثبت شده است.');

                return $old->id;
            }

            $customer = Customer::whereKey($data['customer_id'])->lockForUpdate()->firstOrFail();
            $entry = $plan->lockEntry($operator, $customer, $data['plan_id'] ?? null);
            $result = $data['result'];
            $due = ! empty($data['due_date'])
                ? PersonnelDates::parse($data['due_date'], 'due_date')->setTimeFromTimeString($data['due_time'])
                : null;
            // Older clients can still record historical, unplanned interactions.
            if ($due && ($entry || array_key_exists('plan_id', $data)) && ! $due->isFuture()) {
                throw ValidationException::withMessages(['due_date' => 'برای پیگیری، زمان آینده را انتخاب کنید.']);
            }

            $survey = null;
            $followup = null;
            if ($result === 'answered') {
                if ($due) {
                    $r->merge(['followup_title' => 'پیگیری رضایت مشتری']);
                }
                app(CustomerSatisfactionController::class)->store($r);
                $survey = CustomerSatisfaction::where('request_key', $data['request_key'])->firstOrFail();
                $followup = $survey->followup_id;
            } else {
                // Retry a missed first call once. Repeating callbacks require a chosen time.
                if ($result === 'no_answer' && ! $due && ! $entry?->followup_id) {
                    $due = today()->addDay()->setTime(10, 0);
                }
                $note = CustomerInteraction::create([
                    'customer_id' => $customer->id, 'author_id' => $operator, 'kind' => 'call',
                    'body' => 'تماس فروش · '.self::OUTCOMES[$result].(filled($data['description'] ?? null) ? ' · '.$data['description'] : ''),
                    'request_key' => (string) Str::uuid(), 'request_hash' => $hash,
                ]);
                if ($due) {
                    $followup = CustomerFollowup::create([
                        'customer_id' => $customer->id, 'interaction_id' => $note->id, 'assigned_to' => $operator,
                        'title' => 'تماس مجدد · '.self::OUTCOMES[$result], 'due_at' => $due,
                    ])->id;
                }
            }

            $id = DB::table('customer_survey_calls')->insertGetId([
                'request_key' => $data['request_key'], 'request_hash' => $hash, 'operator_id' => $operator,
                'customer_id' => $customer->id, 'satisfaction_id' => $survey?->id, 'followup_id' => $followup,
                'result' => $result, 'note' => $data['description'] ?? null, 'created_at' => now(), 'updated_at' => now(),
            ]);
            if (! $entry && $followup && $due?->isToday()) {
                $plan->scheduleManualCallback($operator, $customer, $followup);
            } else {
                $plan->complete($entry, $id, self::OUTCOMES[$result], $followup);
            }
            ActivityLog::create([
                'user_id' => $operator, 'action' => 'customer_support_call_recorded', 'subject_type' => 'customer_survey_call',
                'subject_id' => $id, 'description' => 'ثبت نتیجه تماس پشتیبانی',
                'properties' => ['customer_id' => $customer->id, 'result' => $result, 'plan_id' => $entry?->id],
                'occurred_at' => now(),
            ]);

            return $id;
        }, 3);

        return $this->json(['ok' => true, 'id' => $saved]);
    }

    public function records(Request $r)
    {
        $this->access($r);
        $data = $r->validate(['page' => 'nullable|integer|min:1', 'q' => 'nullable|string|max:100']);
        $term = PersonnelDates::digits($data['q'] ?? '');
        $creator = \App\Support\ArchivedUsers::nameSql('created_by', 'creator_name');
        $forms = DB::table('customer_satisfactions')->selectRaw("id as survey_id, NULL as call_id, customer_name as name, customer_phone as phone, created_at as sort_date, submitted_at as date, 'answered' as result, purchase_status as purchase, {$creator} as creator, answers, NULL as note, followup_id");
        if ($term !== '') {
            $forms->where(fn ($q) => $q->where('customer_name', 'like', '%'.$term.'%')->orWhere('customer_phone', 'like', '%'.$term.'%'));
        }
        $calls = DB::table('customer_survey_calls as call')->join('customers as c', 'c.id', '=', 'call.customer_id')->joinSub(\App\Support\ArchivedUsers::names(), 'u', 'u.id', '=', 'call.operator_id')->where('call.result', '!=', 'answered')->selectRaw('NULL as survey_id, call.id as call_id, COALESCE(c.name,c.first_name) as name, c.mobile as phone, call.created_at as sort_date, call.created_at as date, call.result, NULL as purchase, u.name as creator, NULL as answers, call.note, call.followup_id');
        if ($term !== '') {
            $calls->where(fn ($q) => $q->where('c.name', 'like', '%'.$term.'%')->orWhere('c.mobile', 'like', '%'.$term.'%'));
        }
        $rows = DB::query()->fromSub($forms->unionAll($calls), 'entries')->orderByDesc('sort_date')->orderByDesc('survey_id')->orderByDesc('call_id')->paginate(20);
        $tasks = CustomerFollowup::whereIn('id', $rows->getCollection()->pluck('followup_id')->filter())->get()->keyBy('id');

        return $this->json(['surveys' => $rows->getCollection()->map(function ($row) use ($tasks) {
            $task = $tasks->get($row->followup_id);

            return ['id' => $row->survey_id ? 'survey-'.$row->survey_id : 'call-'.$row->call_id, 'call_id' => $row->call_id, 'name' => $row->name, 'phone' => $row->phone, 'date' => PersonnelDates::display($row->date), 'result' => $row->result, 'purchase' => $row->purchase, 'creator' => $row->creator, 'answers' => $row->answers ? json_decode($row->answers, true) : [], 'note' => $row->note, 'url' => $row->survey_id ? route('commercial.satisfaction.show', $row->survey_id) : null, 'followup' => $task ? ['status' => $task->status, 'date' => PersonnelDates::display($task->due_at, 'Y/m/d H:i'), 'version' => $task->version, 'result' => $task->result] : null];
        }), 'other_calls' => [], 'page' => $rows->currentPage(), 'last_page' => $rows->lastPage(), 'total' => $rows->total()]);
    }

    public function reports(Request $r)
    {
        $this->access($r);
        $data = $r->validate(['range' => 'nullable|in:today,month', 'from' => 'nullable|string|max:10', 'to' => 'nullable|string|max:10']);
        $from = ($data['range'] ?? 'today') === 'month' ? today()->subDays(29) : today();
        $to = today()->endOfDay();
        if (! empty($data['from'])) {
            $from = PersonnelDates::parse($data['from'], 'from');
        }if (! empty($data['to'])) {
            $to = PersonnelDates::parse($data['to'], 'to')->endOfDay();
        }if ($from->gt($to) || $from->diffInDays($to) > 366) {
            throw ValidationException::withMessages(['from' => 'بازه باید حداکثر یک سال و تاریخ شروع پیش از پایان باشد.']);
        }
        $calls = DB::table('customer_survey_calls')->whereBetween('created_at', [$from, $to])->selectRaw('result,COUNT(*) as total')->groupBy('result')->pluck('total', 'result');
        $count = 0;
        $buyers = 0;
        $non = 0;
        $scored = 0;
        $sum = 0;
        $reasons = [];
        $forms = CustomerSatisfaction::whereBetween('submitted_at', [$from->toDateString(), $to->toDateString()]);
        foreach ($forms->cursor() as $f) {
            $count++;
            if ($f->purchase_status === 'purchased') {
                $buyers++;
                $scores = collect($f->answers)->only(['sales_response_score', 'product_quality_score', 'shipping_time_score', 'packaging_quality_score'])->filter(fn ($s) => is_numeric($s) && $s >= 1 && $s <= 5);
                if ($scores->count()) {
                    $scored++;
                    $sum += $scores->avg();
                }
            }if ($f->purchase_status === 'not_purchased') {
                $non++;
                $reason = $f->answers['no_purchase_reason'] ?? null;
                if ($reason) {
                    $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
                }
            }
        }

        return $this->json(['calls' => $calls, 'surveys' => $count, 'buyers' => $buyers, 'non_buyers' => $non, 'reasons' => $reasons, 'average' => $scored ? round($sum / $scored, 1) : null, 'scored' => $scored, 'from' => PersonnelDates::display($from), 'to' => PersonnelDates::display($to)]);
    }

    public function close(Request $r, int $call)
    {
        $this->access($r);
        $data = $r->validate(['result' => 'required|string|max:1500', 'version' => 'required|integer|min:0']);
        DB::transaction(function () use ($r, $call, $data) {
            $record = DB::table('customer_survey_calls')->where('id', $call)->first();
            abort_unless($record, 404);
            $task = CustomerFollowup::whereKey($record->followup_id)->lockForUpdate()->firstOrFail();
            abort_unless($task->assigned_to === $r->user()->id || $r->user()->isAdministrator(), 403);
            abort_unless($task->version === (int) $data['version'] && $task->status === 'open', 409, 'پیگیری تغییر کرده؛ فهرست را تازه کنید.');
            $task->update(['status' => 'done', 'result' => $data['result'], 'closed_at' => now(), 'closed_by' => $r->user()->id, 'version' => $task->version + 1]);
            ActivityLog::create(['user_id' => $r->user()->id, 'action' => 'customer_support_followup_closed', 'subject_type' => CustomerFollowup::class, 'subject_id' => $task->id, 'description' => 'ثبت نتیجه تماس مجدد پشتیبانی', 'properties' => ['call_id' => $call], 'occurred_at' => now()]);
        });

        return $this->json(['ok' => true]);
    }
}
