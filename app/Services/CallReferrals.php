<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\User;
use App\Services\Personnel\PersonnelDates;
use App\Services\SalesActivity\Access;
use App\Support\ArchivedUsers;
use App\Support\PermissionCatalog;
use App\Support\PhoneNormalizer;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/** Call hand-offs are not changes to customer ownership, survey answers or personal callbacks. */
final class CallReferrals
{
    public const TABLE = 'customer_call_referrals';

    public const CALL_RULES = [
        'sales_lead' => 'sometimes|boolean',
        'referral_to' => 'nullable|required_with:referral_note,referral_due,referral_category|integer|min:1',
        'referral_category' => 'nullable|string|max:24',
        'referral_note' => 'nullable|required_with:referral_to|string|max:1000',
        'referral_due' => 'nullable|required_with:referral_to|string|max:10',
    ];

    public function __construct(private readonly Access $sales, private readonly CallReferralReports $reports) {}

    private function installed(): bool
    {
        return once(fn () => Schema::hasColumn(self::TABLE, 'rescheduled_at'));
    }

    private function active(User $user): bool
    {
        return $user->is_active && $user->can_access_erp && ! ArchivedUsers::contains($user->id);
    }

    public function canCreate(User $user): bool
    {
        return $this->active($user)
            && in_array((int) $user->id, config('call_referrals.operator_ids'), true)
            && $user->hasPermission('commercial.satisfaction.manage')
            && $this->installed();
    }

    public function canManage(User $user): bool
    {
        return $this->active($user)
            && (int) $user->id === config('call_referrals.manager_id')
            && $this->sales->canView($user)
            && $this->installed();
    }

    public function recipients(User $operator): Collection
    {
        abort_unless($this->canCreate($operator), 403);

        return User::activeErpUsers()->where('show_in_organization_chart', true)
            ->whereKeyNot($operator->id)->with(['permissions', 'roles.permissions'])->orderBy('name')
            ->get(['id', 'name', 'department', 'position', 'is_active', 'can_access_erp'])
            ->filter(fn (User $u) => PermissionCatalog::userHasPermission($u, 'dashboard.view'))
            ->map(fn (User $u) => $u->withoutRelations())->values();
    }

    public function suggestions(User $operator, ?Collection $recipients = null): array
    {
        $allowed = ($recipients ?? $this->recipients($operator))->pluck('id');

        return array_filter(config('call_referrals.suggestions'), fn ($item) => $allowed->contains($item['id']));
    }

    private function sellers(User $manager): Collection
    {
        $members = $this->sales->members($manager)->filter(fn (User $u) => $this->active($u));
        $members->loadMissing(['permissions', 'roles.permissions']);

        return $members->filter(fn (User $u) => PermissionCatalog::userHasPermission($u, 'dashboard.view'))
            ->map(fn (User $u) => $u->withoutRelations())->values();
    }

    private function deadline(string $value, string $field): string
    {
        $day = PersonnelDates::parse($value, $field);
        if ($day->isBefore(today())) {
            throw ValidationException::withMessages([$field => 'مهلت باید امروز یا بعد از امروز باشد.']);
        }

        return $day->toDateString();
    }

    /** Called only inside the same transaction as the original call and its plan entry. */
    public function fromCall(User $operator, Customer $customer, int $callId, array $data, ?array $answers): void
    {
        if (empty($data['sales_lead']) && empty($data['referral_to'])) {
            return;
        }
        abort_unless($this->canCreate($operator), 403);
        $base = [
            'call_id' => $callId, 'customer_id' => $customer->id, 'operator_id' => $operator->id,
            'contact_name' => $customer->display_name ?: 'مشتری '.$customer->id,
        ];
        if (! empty($data['sales_lead'])) {
            $summary = collect([$data['description'] ?? null, $answers['purchase_needs'] ?? null])
                ->filter(fn ($v) => filled($v))->unique()->implode("\n");
            if (! in_array($data['result'], ['interested', 'answered'], true) || blank($summary)) {
                throw ValidationException::withMessages(['sales_lead' => 'برای فرصت فروش، نتیجهٔ معتبر و نیاز مشتری را ثبت کنید.']);
            }
            $this->newLead($operator, $base + [
                'summary' => $summary, 'contact_phone' => PhoneNormalizer::normalize((string) $customer->mobile),
            ]);
        }
        if (! empty($data['referral_to'])) {
            $target = (int) $data['referral_to'];
            $recipients = $this->recipients($operator);
            if (! $recipients->contains('id', $target)) {
                throw ValidationException::withMessages(['referral_to' => 'گیرنده در فهرست همکاران فعال نیست.']);
            }
            $category = $data['referral_category'] ?? null;
            if ($category !== null && ! isset($this->suggestions($operator, $recipients)[$category])) {
                throw ValidationException::withMessages(['referral_category' => 'بخش انتخابی دیگر در دسترس نیست. گیرنده را دستی انتخاب کنید.']);
            }
            // Only the text explicitly addressed to this colleague, never the full call or survey.
            $id = DB::table(self::TABLE)->insertGetId($base + [
                'kind' => 'task', 'summary' => $data['referral_note'], 'assignee_id' => $target,
                'referral_category' => $category,
                'status' => 'assigned', 'due_date' => $this->deadline($data['referral_due'], 'referral_due'),
                'assigned_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit($operator, $id, 'referred', 'ارجاع کار از میز تماس', ['assignee_id' => $target]);
        }
    }

    private function newLead(User $operator, array $values): int
    {
        $manager = User::activeErpUsers()->find(config('call_referrals.manager_id'));
        if (! $manager || ! $this->canManage($manager)) {
            throw ValidationException::withMessages(['sales_lead' => 'مدیر فروش فعال تعیین نشده است. برای ثبت عادی، تیک فرصت فروش را بردارید.']);
        }
        $id = DB::table(self::TABLE)->insertGetId($values + [
            'kind' => 'lead', 'status' => 'new', 'operator_id' => $operator->id,
            'manager_id' => $manager->id, 'assignee_id' => $manager->id,
            'due_date' => today()->toDateString(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->audit($operator, $id, 'created', 'ثبت فرصت فروش', ['manager_id' => $manager->id]);

        return $id;
    }

    public function standalone(User $operator, array $data): int
    {
        abort_unless($this->canCreate($operator), 403);
        $phone = PhoneNormalizer::normalize($data['phone']);
        if (! preg_match('/^09[0-9]{9}$/D', $phone)) {
            throw ValidationException::withMessages(['phone' => 'شماره موبایل معتبر وارد کنید.']);
        }

        return DB::transaction(function () use ($operator, $data, $phone) {
            User::activeErpUsers()->whereKey($operator->id)->lockForUpdate()->firstOrFail();
            $existing = DB::table(self::TABLE)->where('request_key', $data['request_key'])->first();
            if ($existing) {
                abort_unless((int) $existing->operator_id === (int) $operator->id
                    && $existing->contact_name === $data['name'] && $existing->contact_phone === $phone
                    && $existing->summary === $data['note'], 409, 'این درخواست قبلاً با اطلاعات دیگری ثبت شده است.');

                return (int) $existing->id;
            }

            return $this->newLead($operator, [
                'request_key' => $data['request_key'], 'contact_name' => $data['name'],
                'contact_phone' => $phone, 'summary' => $data['note'],
            ]);
        }, 3);
    }

    private function managed(User $manager): Builder
    {
        abort_unless($this->canManage($manager), 403);

        return DB::table(self::TABLE)->where('manager_id', $manager->id)->where('kind', 'lead');
    }

    public function pendingCount(User $manager): int
    {
        return $this->managed($manager)->where('status', 'new')->count();
    }

    public function managerPanel(User $manager, int $page = 1, ?int $focusId = null): array
    {
        $leads = $this->managed($manager)->when($focusId, fn ($q) => $q->where('id', $focusId))
            ->orderByRaw("CASE status WHEN 'new' THEN 0 WHEN 'assigned' THEN 1 ELSE 2 END")
            ->orderByRaw("CASE WHEN status <> 'done' THEN due_date END")->orderByDesc('id')
            ->paginate(12, ['*'], 'page', $page);
        $leads->setCollection($this->reports->rows($leads->getCollection(), managerView: true));

        return ['leads' => $leads, 'sellers' => $this->sellers($manager),
            'daily' => $focusId ? [] : $this->reports->daily($manager)];
    }

    public function assign(User $manager, int $id, int $sellerId, string $due): void
    {
        DB::transaction(function () use ($manager, $id, $sellerId, $due) {
            $lead = $this->managed($manager)->where('id', $id)->lockForUpdate()->firstOrFail();
            abort_unless($lead->status === 'new', 409, 'این فرصت قبلاً تعیین تکلیف شده است. فهرست را تازه کنید.');
            if (! $this->sellers($manager)->contains('id', $sellerId)) {
                throw ValidationException::withMessages(['seller_id' => 'فروشندهٔ فعال از تیم مجاز انتخاب کنید.']);
            }
            DB::table(self::TABLE)->where('id', $id)->update([
                'assignee_id' => $sellerId, 'status' => 'assigned',
                'due_date' => $this->deadline($due, 'due_date'), 'assigned_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit($manager, $id, 'assigned', 'واگذاری فرصت فروش', ['assignee_id' => $sellerId]);
        }, 3);
    }

    public function closeLead(User $manager, int $id, string $reason): void
    {
        DB::transaction(function () use ($manager, $id, $reason) {
            $lead = $this->managed($manager)->where('id', $id)->lockForUpdate()->firstOrFail();
            abort_unless($lead->status === 'new', 409, 'این فرصت قبلاً تعیین تکلیف شده است. فهرست را تازه کنید.');
            DB::table(self::TABLE)->where('id', $id)->update([
                'status' => 'done', 'result' => $reason, 'completed_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit($manager, $id, 'closed', 'بستن فرصت فروش بدون واگذاری');
        }, 3);
    }

    public function reschedule(User $user, int $id, string $due, string $note, int $historyCount = 0): void
    {
        abort_unless($this->active($user) && $this->installed(), 403);
        $day = $this->deadline($due, 'due_date');
        if ($day <= today()->toDateString()) {
            throw ValidationException::withMessages(['due_date' => 'برای پیگیری بعدی، فردا یا روزهای بعد را انتخاب کنید.']);
        }
        DB::transaction(function () use ($user, $id, $day, $note, $historyCount) {
            $task = DB::table(self::TABLE)->where('assignee_id', $user->id)->where('id', $id)
                ->lockForUpdate()->firstOrFail();
            abort_unless($task->status === 'assigned'
                && DB::table('customer_call_referral_followups')->where('referral_id', $id)->count() === $historyCount,
                409, 'این کار بسته شده یا پیگیری تازه‌ای دارد. فهرست را تازه کنید.');
            DB::table('customer_call_referral_followups')->insert([
                'user_id' => $user->id, 'referral_id' => $id, 'due_date' => $day, 'note' => $note, 'created_at' => now(),
            ]);
            DB::table(self::TABLE)->where('id', $id)->update([
                'due_date' => $day, 'rescheduled_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit($user, $id, 'rescheduled', 'ثبت پیگیری و موعد بعدی', ['due_date' => $day]);
        }, 3);
    }

    private function inbox(User $user): ?Builder
    {
        if (! $this->active($user) || ! $this->installed()) {
            return null;
        }
        $query = DB::table(self::TABLE)->where('assignee_id', $user->id);
        if (! $this->canManage($user)) {
            $query->where('status', '!=', 'new');
        }

        return $query;
    }

    private function counts(?Builder $query, string $today): array
    {
        $totals = $query ? (clone $query)->selectRaw("
            COUNT(*) AS total,
            COUNT(CASE WHEN status = 'done' THEN 1 END) AS closed,
            COUNT(CASE WHEN status = 'assigned' AND rescheduled_at IS NOT NULL AND due_date > ? THEN 1 END) AS upcoming,
            COUNT(CASE WHEN status <> 'done' AND due_date < ? THEN 1 END) AS overdue,
            COUNT(CASE WHEN status <> 'done' AND due_date = ? THEN 1 END) AS due_today
        ", [$today, $today, $today])->first() : null;

        return [
            'open_count' => $totals ? $totals->total - $totals->closed - $totals->upcoming : 0,
            'done_count' => (int) ($totals->closed ?? 0), 'upcoming_count' => (int) ($totals->upcoming ?? 0),
            'overdue_count' => (int) ($totals->overdue ?? 0), 'today_count' => (int) ($totals->due_today ?? 0),
        ];
    }

    public function reminders(User $user): array
    {
        $query = PermissionCatalog::userHasPermission($user, 'dashboard.view') ? $this->inbox($user) : null;
        $counts = $this->counts($query?->where('status', '!=', 'done'), today()->toDateString());

        return array_intersect_key($counts, array_flip(['open_count', 'overdue_count', 'today_count']));
    }

    public function myTasks(User $user, bool $closed = false, int $page = 1, bool $upcoming = false): array
    {
        $today = today()->toDateString();
        $query = $this->inbox($user);
        $counts = $this->counts($query, $today);
        $total = $counts[$closed ? 'done_count' : ($upcoming ? 'upcoming_count' : 'open_count')];
        if (! $total) {
            return $counts + ['data' => [], 'current_page' => 1, 'last_page' => 1];
        }
        $last = max(1, (int) ceil($total / 3));
        $page = min($last, max(1, $page));
        if ($closed) {
            $query->where('status', 'done')->orderByDesc('completed_at');
        } elseif ($upcoming) {
            $query->where('status', 'assigned')->whereNotNull('rescheduled_at')->where('due_date', '>', $today)
                ->orderBy('due_date');
        } else {
            // New assignments appear immediately. Only deliberate callbacks wait for their selected day.
            $query->where('status', '!=', 'done')
                ->where(fn ($q) => $q->whereNull('rescheduled_at')->orWhere('due_date', '<=', $today))
                ->orderBy('due_date');
        }

        return $counts + [
            'data' => $this->reports->rows($query->orderByDesc('id')->forPage($page, 3)->get(), inbox: true)->all(),
            'current_page' => $page, 'last_page' => $last,
        ];
    }

    public function sent(User $operator, int $page): array
    {
        abort_unless($this->canCreate($operator), 403);
        $sent = DB::table(self::TABLE)->where('operator_id', $operator->id)
            ->orderByDesc('updated_at')->orderByDesc('id')->paginate(8, ['*'], 'page', $page);

        return ['data' => $this->reports->rows($sent->getCollection())->all(),
            'current_page' => $sent->currentPage(), 'last_page' => $sent->lastPage()];
    }

    public function finish(User $user, int $id, string $result): void
    {
        abort_unless($this->active($user) && $this->installed(), 403);
        DB::transaction(function () use ($user, $id, $result) {
            $task = DB::table(self::TABLE)->where('assignee_id', $user->id)->where('id', $id)
                ->lockForUpdate()->firstOrFail();
            abort_unless($task->status === 'assigned', 409, 'فقط کار واگذارشده و باز قابل تکمیل است.');
            DB::table(self::TABLE)->where('id', $id)->update([
                'result' => $result, 'status' => 'done', 'completed_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit($user, $id, 'completed', 'ثبت نتیجهٔ ارجاع تماس');
        }, 3);
    }

    private function audit(User $actor, int $id, string $action, string $description, array $properties = []): void
    {
        ActivityLog::create([
            'user_id' => $actor->id, 'action' => 'call_referral_'.$action, 'subject_type' => 'customer_call_referral',
            'subject_id' => $id, 'description' => $description, 'properties' => $properties, 'occurred_at' => now(),
        ]);
    }
}
