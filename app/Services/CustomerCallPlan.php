<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\CustomerFollowup;
use App\Models\User;
use App\Support\JalaliDate;
use App\Support\PhoneNormalizer;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CustomerCallPlan
{
    private const TABLE = 'customer_call_plan_entries';
    public const TARGET = 50;
    public const OUTCOMES = [
        'answered' => 'نظرسنجی تکمیل شد',
        'interested' => 'علاقه‌مند به خرید',
        'not_now' => 'فعلاً نیاز ندارد',
        'no_answer' => 'پاسخ نداد',
        'retry' => 'تماس مجدد',
        'wrong' => 'شماره اشتباه',
        'do_not_call' => 'درخواست عدم تماس',
    ];

    public function __construct(private readonly CustomerCallCandidates $candidates) {}

    private function entries(int $operator): Builder
    {
        return DB::table(self::TABLE)->where('plan_date', today()->toDateString())->where('operator_id', $operator);
    }

    private function key(string $phone): string
    {
        return hash_hmac('sha256', PhoneNormalizer::normalize($phone), config('app.key'));
    }

    private function suppressed(): Builder
    {
        return DB::table('customer_survey_calls')->whereIn('result', ['wrong', 'do_not_call'])->select('customer_id');
    }

    /** Only tasks created by this desk or by the survey form belong in this queue. */
    private function callbacks(int $operator): Collection
    {
        return CustomerFollowup::query()->with('customer')->where('status', 'open')
            ->where('assigned_to', $operator)->where('due_at', '<', today()->addDay())
            ->whereNotIn('customer_id', $this->suppressed())
            ->where(fn ($query) => $query
                ->whereIn('id', DB::table('customer_survey_calls')->select('followup_id')->whereNotNull('followup_id'))
                ->orWhereIn('id', DB::table('customer_satisfactions')->select('followup_id')->whereNotNull('followup_id')))
            ->orderBy('due_at')->orderBy('id')->get()->unique('customer_id');
    }

    /** Planning never changes the customer's assigned salesperson or their sales data. */
    public function prepare(int $operator): void
    {
        if ($this->entries($operator)->exists()) {
            return;
        }

        DB::transaction(function () use ($operator) {
            User::whereKey($operator)->lockForUpdate()->firstOrFail();
            if ($this->entries($operator)->exists()) {
                return;
            }

            $date = today()->toDateString();
            $taken = DB::table(self::TABLE)->where('plan_date', $date)->pluck('phone_key', 'customer_id');
            $reserved = array_fill_keys($taken->all(), true);
            $plan = [];
            $append = function (int $id, array $row) use (&$plan, &$reserved, $date, $operator, $taken) {
                $key = $this->key($row['phone']);
                if (isset($plan[$id]) || $taken->has($id) || isset($reserved[$key])) {
                    return;
                }
                $reserved[$key] = true;
                $plan[$id] = [
                    'plan_date' => $date, 'operator_id' => $operator, 'customer_id' => $id,
                    'position' => count($plan) + 1, 'phone_key' => $key,
                    'segment' => $row['segment'], 'reason' => $row['reason'],
                    'carried' => $row['carried'] ?? false, 'followup_id' => $row['followup_id'] ?? null,
                    'purchases' => $row['purchases'] ?? null, 'last_date' => $row['last_date'] ?? null,
                    'product' => $row['product'] ?? null, 'created_at' => now(), 'updated_at' => now(),
                ];
            };

            foreach ($this->callbacks($operator) as $task) {
                if ($task->customer && $this->candidates->isContactable($task->customer)) {
                    $append($task->customer_id, [
                        'phone' => $task->customer->mobile, 'segment' => 'callback',
                        'reason' => $task->due_at->isBefore(today()) ? 'پیگیری عقب‌افتاده' : 'قرار تماس امروز',
                        'followup_id' => $task->id,
                    ]);
                }
                if (count($plan) >= self::TARGET) {
                    break;
                }
            }

            if (count($plan) < self::TARGET) {
                // Recheck eligibility before carrying over a missed lead. A new sale,
                // another call or an opt-out can make yesterday's suggestion obsolete.
                $fresh = $this->candidates->ranked();
                $recent = DB::table(self::TABLE)->whereBetween('plan_date', [today()->subDays(7)->toDateString(), today()->subDay()->toDateString()])
                    ->whereNull('call_id')->whereNull('followup_id')
                    ->orderByDesc('plan_date')->orderBy('position')
                    ->get(['customer_id', 'operator_id', 'phone_key'])->unique('customer_id');
                foreach ($recent as $previous) {
                    $id = $previous->customer_id;
                    if (! isset($fresh[$id]) || $this->key($fresh[$id]['phone']) !== $previous->phone_key) {
                        continue;
                    }
                    if ($previous->operator_id === $operator && count($plan) < self::TARGET) {
                        $append($id, $fresh[$id] + ['carried' => true]);
                    }
                    unset($fresh[$id]);
                }
                // Reserve one in five fresh slots for a first purchase, after all
                // promises and carried calls. Either group can fill unused places.
                $fresh = array_diff_key($fresh, $taken->all(), $plan);
                $slots = self::TARGET - count($plan);
                $buyers = array_filter($fresh, fn ($row) => $row['segment'] !== 'prospect');
                $prospects = array_diff_key($fresh, $buyers);
                $buyerSlots = max($slots - intdiv($slots, 5), $slots - count($prospects));
                $chosen = array_slice($buyers, 0, $buyerSlots, true);
                $chosen += array_slice($prospects, 0, $slots - count($chosen), true);
                foreach ($chosen as $id => $row) {
                    if (count($plan) === self::TARGET) {
                        break;
                    }
                    $append($id, $row);
                }
            }

            if ($plan) {
                // Unique day/phone and day/customer constraints settle cross-operator races.
                DB::table(self::TABLE)->insertOrIgnore(array_values($plan));
            }
        }, 3);
    }

    public function queue(int $operator, string $term): array
    {
        $entries = $this->entries($operator)->orderBy('position')->get()->keyBy('customer_id');
        $pending = $entries->whereNull('call_id');
        $tasks = CustomerFollowup::whereIn('id', $pending->pluck('followup_id')->filter())
            ->where('assigned_to', $operator)->where('status', 'open')->where('due_at', '<', today()->addDay())
            ->get()->keyBy('id');

        $customers = Customer::with('assignment.seller:id,name')->where('is_active', true)
            ->whereNotIn('id', $this->suppressed())->whereIntegerInRaw('id', $pending->keys()->all())
            ->get()->keyBy('id');
        $freshIds = $pending->whereNull('followup_id')->keys()->all();
        $eligible = $freshIds ? $this->candidates->stillEligible($freshIds) : [];
        $remaining = $pending->filter(function ($row) use ($customers, $tasks, $eligible) {
            $customer = $customers->get($row->customer_id);

            return $customer && $this->candidates->isContactable($customer)
                && $this->key($customer->mobile) === $row->phone_key
                && ($row->followup_id ? $tasks->has($row->followup_id) : isset($eligible[$row->customer_id]));
        })->sortBy(fn ($row) => $tasks->get($row->followup_id)?->due_at->timestamp ?? now()->timestamp);
        $done = $entries->count() - $pending->count();
        $stats = $this->stats($operator) + [
            'target' => self::TARGET, 'planned' => $done + $remaining->count(), 'done' => $done,
            'remaining' => $remaining->count(), 'due' => $remaining->whereNotNull('followup_id')->count(),
        ];

        if ($term === '') {
            $rows = $remaining->map(fn ($row) => $customers[$row->customer_id])->values();
            $pagination = ['page' => 1, 'last_page' => 1, 'total' => $rows->count()];
        } else {
            $query = Customer::with('assignment.seller:id,name')->where('is_active', true)
                ->whereNotIn('id', $this->suppressed())
                ->whereNotIn('id', DB::table(self::TABLE)->where('plan_date', today()->toDateString())
                    ->where('operator_id', '<>', $operator)->select('customer_id'))
                ->whereNotIn('id', $entries->keys()->diff($remaining->keys()))
                ->where(function ($q) use ($term) {
                    if (preg_match('/^[+\d\s-]+$/', $term)) {
                        $number = PhoneNormalizer::normalize($term);
                        $q->where('mobile', 'like', '%'.($number ?: $term).'%');
                        if (ctype_digit($term)) {
                            $q->orWhere('id', (int) $term);
                        }

                        return;
                    }
                    foreach (preg_split('/\s+/u', $term, -1, PREG_SPLIT_NO_EMPTY) as $token) {
                        $like = '%'.$token.'%';
                        $q->where(fn ($part) => $part->where('name', 'like', $like)
                            ->orWhere('first_name', 'like', $like)->orWhere('last_name', 'like', $like)
                            ->orWhere('company_name', 'like', $like));
                    }
                })->orderBy('id')->paginate(self::TARGET);
            $rows = $query->getCollection()->filter(fn ($c) => $this->candidates->isContactable($c))->values();
            $pagination = ['page' => $query->currentPage(), 'last_page' => $query->lastPage(), 'total' => $query->total()];
        }

        $items = $rows->map(function ($customer) use ($remaining, $tasks) {
            $item = $remaining->get($customer->id);
            $task = $tasks->get($item?->followup_id);

            return [
                'id' => $customer->id, 'name' => $customer->display_name, 'active' => true,
                'phone' => PhoneNormalizer::normalize($customer->mobile),
                'seller' => $customer->assignment?->seller?->name ?? 'بدون مسئول',
                'plan_id' => $item?->id, 'rank' => $item?->position,
                'segment' => $item?->segment, 'reason' => $item?->reason, 'carried' => (bool) $item?->carried,
                'due_at' => $task ? JalaliDate::dateTime($task->due_at) : null,
                'upcoming' => $task && $task->due_at->isFuture(),
                'purchases' => $item?->purchases, 'product' => $item?->product,
                'last_date' => $item?->last_date ? JalaliDate::date($item->last_date) : null,
            ];
        });

        return $pagination + ['customers' => $items, 'stats' => $stats];
    }

    private function stats(int $operator): array
    {
        $calls = DB::table('customer_survey_calls')->where('operator_id', $operator)
            ->where('created_at', '>=', today())->where('created_at', '<', today()->addDay())
            ->get(['customer_id', 'result']);

        return [
            'calls' => $calls->count(), 'unique' => $calls->unique('customer_id')->count(),
            'completed' => $calls->where('result', 'answered')->count(),
            'interested' => $calls->where('result', 'interested')->count(),
            'retry' => $calls->whereIn('result', ['retry', 'no_answer'])->count(),
        ];
    }

    /** Called after locking the operator and customer in the call transaction. */
    public function lockEntry(int $operator, Customer $customer, ?int $planId): ?object
    {
        $key = $this->key((string) $customer->mobile);
        $entry = DB::table(self::TABLE)->where('plan_date', today()->toDateString())
            ->where(fn ($q) => $q->where('customer_id', $customer->id)->orWhere('phone_key', $key))
            ->lockForUpdate()->first();
        abort_if($entry && $entry->operator_id !== $operator, 403, 'این شماره در برنامهٔ همکار دیگری است.');
        abort_if($planId && $entry?->id !== $planId, 409, 'برنامهٔ تماس تغییر کرده است. فهرست را تازه کنید.');
        abort_if($entry && ($entry->customer_id !== $customer->id || $entry->phone_key !== $key || $entry->call_id),
            409, 'شماره تغییر کرده یا تماس قبلاً ثبت شده است.');
        abort_unless($this->candidates->isContactable($customer) && ! $this->suppressed()->where('customer_id', $customer->id)->exists(),
            409, 'مشتری برای تماس در دسترس نیست.');
        if ($entry && ! $entry->followup_id) {
            abort_unless($this->candidates->stillEligible([$customer->id]), 409, 'وضعیت این مشتری تغییر کرده است. فهرست را تازه کنید.');
        }

        return $entry;
    }

    /** A promise made via search takes priority over an unworked suggestion. */
    public function scheduleManualCallback(int $operator, Customer $customer, int $task): void
    {
        // The call transaction already holds the operator and customer locks.
        $entries = $this->entries($operator)->orderByDesc('position')->lockForUpdate()->get();
        $row = [
            'customer_id' => $customer->id, 'phone_key' => $this->key($customer->mobile),
            'followup_id' => $task, 'segment' => 'callback', 'reason' => 'قرار تماس مجدد امروز',
            'carried' => false, 'purchases' => null, 'last_date' => null, 'product' => null,
            'updated_at' => now(),
        ];
        if ($entries->count() < self::TARGET) {
            DB::table(self::TABLE)->insert($row + [
                'plan_date' => today()->toDateString(), 'operator_id' => $operator,
                'position' => ($entries->first()?->position ?? 0) + 1, 'created_at' => now(),
            ]);

            return;
        }

        $slot = $entries->whereNull('call_id')->whereNull('followup_id')->first();
        if (! $slot) {
            throw ValidationException::withMessages(['due_date' => 'ظرفیت قرارهای امروز تکمیل است. روز دیگری را انتخاب کنید.']);
        }
        $this->entries($operator)->where('id', $slot->id)->update($row);
    }

    public function complete(?object $entry, int $callId, string $result, ?int $nextTask): void
    {
        if (! $entry) {
            return;
        }
        if ($entry->followup_id) {
            $task = CustomerFollowup::whereKey($entry->followup_id)->lockForUpdate()->first();
            abort_unless($task && $task->status === 'open' && $task->customer_id === $entry->customer_id
                && $task->assigned_to === $entry->operator_id && $task->due_at->lt(today()->addDay()),
                409, 'وضعیت پیگیری عوض شده است. فهرست را تازه کنید.');
            $task->update([
                'status' => 'done', 'closed_at' => now(), 'closed_by' => $entry->operator_id,
                'result' => $result, 'version' => $task->version + 1,
            ]);
        }

        // A callback specifically requested for later today keeps its original slot.
        $sameDay = $nextTask && CustomerFollowup::whereKey($nextTask)->whereDate('due_at', today())->exists();
        $changes = $sameDay
            ? ['followup_id' => $nextTask, 'reason' => 'قرار تماس مجدد امروز', 'segment' => 'callback']
            : ['call_id' => $callId];
        DB::table(self::TABLE)->where('id', $entry->id)->update($changes + ['updated_at' => now()]);
    }
}
