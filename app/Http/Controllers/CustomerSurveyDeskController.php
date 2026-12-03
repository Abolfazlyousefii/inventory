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
use App\Services\Personnel\PersonnelDates;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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
        return Invoice::where('customer_id', $id)->whereNull('cancelled_at')->whereNotIn('status', Invoice::cancelledStatuses());
    }

    public function queue(Request $r)
    {
        $this->access($r);
        $data = $r->validate(['q' => 'nullable|string|max:100', 'page' => 'nullable|integer|min:1|max:10000']);
        $term = PersonnelDates::digits($data['q'] ?? '');
        $q = Customer::with('assignment.seller:id,name')->select('customers.*')->selectSub(DB::table('customer_survey_calls')->selectRaw('MAX(created_at)')->whereColumn('customer_id', 'customers.id'), 'last_support_call');
        if ($term !== '') {
            $q->where(fn ($q) => $q->where('name', 'like', '%'.$term.'%')->orWhere('first_name', 'like', '%'.$term.'%')->orWhere('last_name', 'like', '%'.$term.'%')->orWhere('mobile', 'like', '%'.$term.'%')->orWhere('id', ctype_digit($term) ? (int) $term : 0));
        } else {
            $q->where('is_active', true)->whereNotExists(fn ($q) => $q->selectRaw('1')->from('customer_survey_calls')->whereColumn('customer_id', 'customers.id')->where('created_at', '>=', today()));
        }
        $rows = $q->orderBy('last_support_call')->orderBy('id')->paginate(40);
        $calls = DB::table('customer_survey_calls')->where('operator_id', $r->user()->id)->where('created_at', '>=', today());

        return $this->json(['customers' => $rows->getCollection()->map(fn ($c) => ['id' => $c->id, 'name' => $c->display_name, 'phone' => $c->mobile, 'seller' => $c->assignment?->seller?->name ?? 'بدون مسئول', 'active' => (bool) $c->is_active]), 'page' => $rows->currentPage(), 'last_page' => $rows->lastPage(), 'total' => $rows->total(), 'stats' => ['calls' => (clone $calls)->count(), 'unique' => (clone $calls)->distinct()->count('customer_id'), 'completed' => (clone $calls)->where('result', 'answered')->count(), 'retry' => (clone $calls)->whereIn('result', ['retry', 'no_answer'])->count()]]);
    }

    public function context(Request $r, int $customer)
    {
        $this->access($r);
        $c = Customer::with('assignment.seller')->findOrFail($customer);
        $q = $this->invoiceQuery($customer);
        $last = (clone $q)->orderByDesc('id')->first();
        $history = (clone $q)->orderByDesc('id')->limit(4)->get()->map(fn ($i) => 'فاکتور '.$i->uuid.' · '.PersonnelDates::display($i->document_date ?? $i->created_at).' · '.number_format($i->total).' ریال · '.($i->shipped_at ? 'ارسال‌شده' : 'ارسال نهایی نشده'))->all();
        $notes = CustomerInteraction::where('customer_id', $customer)->latest()->limit(3)->get()->map(fn ($n) => PersonnelDates::display($n->created_at).' · '.$n->body)->all();
        $forms = CustomerSatisfaction::where('customer_id', $customer)->latest()->limit(3)->get()->map(fn ($f) => 'نظرسنجی '.PersonnelDates::display($f->submitted_at).' · '.($f->answers['description'] ?? 'بدون توضیح'))->all();

        return $this->json(['id' => $c->id, 'name' => $c->display_name, 'phone' => $c->mobile, 'seller' => $c->assignment?->seller?->name ?? 'بدون مسئول', 'bought' => (clone $q)->exists(), 'count' => (clone $q)->count(), 'total' => number_format((clone $q)->sum('total')), 'last' => $last ? PersonnelDates::display($last->document_date ?? $last->created_at) : '—', 'history' => implode("\n", $history) ?: 'خرید نهایی ثبت نشده است.', 'note' => implode("\n", array_merge($notes, $forms)) ?: 'سابقه تماس یا نظرسنجی ندارد.', 'returns' => SalesReturnDocument::where('customer_id', $customer)->where('status', SalesReturnDocument::STATUS_APPLIED)->count()]);
    }

    public function store(Request $r)
    {
        $this->access($r);
        $data = $r->validate(['request_key' => 'required|uuid', 'customer_id' => 'required|integer', 'result' => 'required|in:answered,no_answer,retry,wrong', 'description' => 'nullable|string|max:5000', 'due_date' => 'nullable|string|max:10', 'due_time' => 'nullable|date_format:H:i']);
        $hash = hash('sha256', json_encode(collect($r->except('_token'))->sortKeys()->all(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $saved = DB::transaction(function () use ($r, $data, $hash) {
            User::whereKey($r->user()->id)->lockForUpdate()->firstOrFail();
            $old = DB::table('customer_survey_calls')->where('request_key', $data['request_key'])->first();
            if ($old) {
                abort_unless($old->operator_id === $r->user()->id && hash_equals($old->request_hash, $hash), 409, 'این درخواست قبلاً با اطلاعات دیگری ثبت شده است.');

                return $old->id;
            }
            $customer = Customer::findOrFail($data['customer_id']);
            $survey = null;
            $followup = null;
            if ($data['result'] === 'answered') {
                if (! empty($data['due_date'])) {
                    $r->merge(['followup_title' => 'پیگیری رضایت مشتری']);
                }app(CustomerSatisfactionController::class)->store($r);
                $survey = CustomerSatisfaction::where('request_key', $data['request_key'])->firstOrFail();
                $followup = $survey->followup_id;
            } else {
                if ($data['result'] === 'retry' && (empty($data['due_date']) || empty($data['due_time']))) {
                    throw ValidationException::withMessages(['due_date' => 'برای تماس مجدد، تاریخ و ساعت را مشخص کنید.']);
                }$due = ! empty($data['due_date']) ? PersonnelDates::parse($data['due_date'], 'due_date') : null;
                if ($due && empty($data['due_time'])) {
                    throw ValidationException::withMessages(['due_time' => 'ساعت پیگیری را مشخص کنید.']);
                }
                $note = CustomerInteraction::create(['customer_id' => $customer->id, 'author_id' => $r->user()->id, 'kind' => 'call', 'body' => ['no_answer' => 'تماس پشتیبانی: پاسخ نداد', 'retry' => 'تماس پشتیبانی: تماس مجدد', 'wrong' => 'تماس پشتیبانی: شماره اشتباه'][$data['result']].' · '.($data['description'] ?? ''), 'request_key' => (string) Str::uuid(), 'request_hash' => $hash]);
                if ($due) {
                    $followup = CustomerFollowup::create(['customer_id' => $customer->id, 'interaction_id' => $note->id, 'assigned_to' => $r->user()->id, 'title' => 'تماس مجدد پشتیبانی', 'due_at' => $due->setTimeFromTimeString($data['due_time'])])->id;
                }
            }
            $id = DB::table('customer_survey_calls')->insertGetId(['request_key' => $data['request_key'], 'request_hash' => $hash, 'operator_id' => $r->user()->id, 'customer_id' => $customer->id, 'satisfaction_id' => $survey?->id, 'followup_id' => $followup, 'result' => $data['result'], 'note' => $data['description'] ?? null, 'created_at' => now(), 'updated_at' => now()]);
            ActivityLog::create(['user_id' => $r->user()->id, 'action' => 'customer_support_call_recorded', 'subject_type' => 'customer_survey_call', 'subject_id' => $id, 'description' => 'ثبت نتیجه تماس پشتیبانی', 'properties' => ['customer_id' => $customer->id, 'result' => $data['result']], 'occurred_at' => now()]);

            return $id;
        });

        return $this->json(['ok' => true, 'id' => $saved]);
    }

    public function records(Request $r)
    {
        $this->access($r);
        $data = $r->validate(['page' => 'nullable|integer|min:1', 'q' => 'nullable|string|max:100']);
        $term = trim($data['q'] ?? '');
        $forms = DB::table('customer_satisfactions')->selectRaw("id as survey_id, NULL as call_id, customer_name as name, customer_phone as phone, created_at as sort_date, submitted_at as date, 'answered' as result, purchase_status as purchase, creator_name as creator, answers, NULL as note, followup_id");
        if ($term !== '') {
            $forms->where(fn ($q) => $q->where('customer_name', 'like', '%'.$term.'%')->orWhere('customer_phone', 'like', '%'.$term.'%'));
        }
        $calls = DB::table('customer_survey_calls as call')->join('customers as c', 'c.id', '=', 'call.customer_id')->join('users as u', 'u.id', '=', 'call.operator_id')->where('call.result', '!=', 'answered')->selectRaw('NULL as survey_id, call.id as call_id, COALESCE(c.name,c.first_name) as name, c.mobile as phone, call.created_at as sort_date, call.created_at as date, call.result, NULL as purchase, u.name as creator, NULL as answers, call.note, call.followup_id');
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
