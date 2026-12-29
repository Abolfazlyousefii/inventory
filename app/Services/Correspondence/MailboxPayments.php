<?php

namespace App\Services\Correspondence;

use App\Models\PersonnelEntry;
use App\Models\SystemNotification;
use App\Models\User;
use App\Services\Personnel\PersonnelAccess;
use App\Services\Personnel\PersonnelDates;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class MailboxPayments
{
    public const LABELS = ['advance' => 'مساعده', 'expense' => 'پیگیری پرداخت و هزینه'];

    public const BOXES = ['inbox', 'sent', 'archive', 'search'];

    public function __construct(private PersonnelAccess $access) {}

    // The sidebar is rendered on every page, including during a deployment.
    private static function viewsAvailable(): bool
    {
        $attributes = request()->attributes;
        if (! $attributes->has('correspondence.payment_views_available')) {
            $attributes->set('correspondence.payment_views_available', Schema::hasTable('personnel_payment_views'));
        }

        return $attributes->get('correspondence.payment_views_available');
    }

    public function canList(User $actor, string $box): bool
    {
        return match ($box) {
            'inbox' => $this->access->canReview($actor, 'payment'),
            'sent' => $this->access->canUse($actor, 'payment'),
            'archive', 'search' => $this->access->canUse($actor, 'payment') || $this->access->canReview($actor, 'payment'),
            default => false,
        };
    }

    public function query(User $actor, string $box, array $filters): Builder
    {
        $query = PersonnelEntry::query()->whereIn('kind', array_keys(self::LABELS))
            ->where('status', '!=', 'draft');

        if (! $this->canList($actor, $box) || !empty($filters['priority']) || !empty($filters['near'])) {
            return $query->whereRaw('1 = 0');
        }
        if (! $this->access->canUse($actor, 'payment')) {
            $query->where('user_id', '!=', $actor->id);
        }

        $query->where(function (Builder $visible) use ($actor, $box) {
            if ($box !== 'inbox' && $this->access->canUse($actor, 'payment')) {
                $visible->orWhere(fn (Builder $own) => $this->access->visible($own, $actor, 'payment', false));
            }
            if ($box !== 'sent' && $this->access->canReview($actor, 'payment')) {
                $visible->orWhere(fn (Builder $assigned) => $this->access->visible($assigned, $actor, 'payment', true));
            }
        });

        if ($box === 'archive') {
            $query->whereIn('status', PersonnelEntry::PAYMENT_ARCHIVE);
        } elseif ($box !== 'search') {
            $query->whereNotIn('status', PersonnelEntry::PAYMENT_ARCHIVE);
        }
        if (!empty($filters['attention']) || !empty($filters['read'])) {
            if (! self::viewsAvailable() || (!empty($filters['attention']) && ($filters['read'] ?? null) === 'yes')) {
                return $query->whereRaw('1 = 0');
            }
            $this->filterAttention($query, $actor, ($filters['read'] ?? null) !== 'yes');
        }
        if (!empty($filters['subject'])) {
            $term = '%'.$filters['subject'].'%';
            $query->where(fn (Builder $match) => $match->where('description', 'like', $term)
                ->orWhere(fn (Builder $entry) => $entry->whereBeneficiaryLike($term))
                ->orWhere('title', 'like', $term)
                ->orWhereHas('user', fn (Builder $user) => $user->withoutArchived()->where('name', 'like', $term)));
        }
        if (!empty($filters['number'])) {
            $number = PersonnelDates::digits($filters['number']);
            if (!ctype_digit($number)) {
                return $query->whereRaw('1 = 0');
            }
            $query->whereKey($number);
        }
        if (!empty($filters['sender'])) {
            $query->whereHas('user', fn (Builder $user) => $user->withoutArchived()->where('name', 'like', '%'.$filters['sender'].'%'));
        }
        if (!empty($filters['status'])) {
            $query->where('status', $filters['status'] === 'sent' ? 'submitted' : $filters['status']);
        }
        if (!empty($filters['from'])) {
            $query->whereDate(DB::raw('coalesce(submitted_at, created_at)'), '>=', $filters['from']);
        }
        if (!empty($filters['until'])) {
            $query->whereDate(DB::raw('coalesce(submitted_at, created_at)'), '<=', $filters['until']);
        }

        return $query;
    }

    /** A view acknowledges only the version actually opened, independently of the bell. */
    private function filterAttention(Builder $query, User $actor, bool $unread): void
    {
        $needsView = function (Builder $pending) use ($actor) {
            $pending->whereNotExists(fn ($views) => $views->selectRaw('1')->from('personnel_payment_views')
                ->whereColumn('personnel_entry_id', 'personnel_entries.id')
                ->where('user_id', $actor->id)->whereColumn('version', 'personnel_entries.version'))
                ->where(function (Builder $audience) use ($actor) {
                    // This includes restored payouts, even when no notification was generated.
                    $audience->where(fn (Builder $assigned) => $assigned
                        ->whereIn('status', ['pending', 'awaiting_payment'])
                        ->whereHas('steps', fn (Builder $step) => $step->where('approver_id', $actor->id)
                            ->where('status', 'pending')));

                    // The initial submission and the author's own actions are already known.
                    $audience->orWhere(fn (Builder $own) => $own->where('user_id', $actor->id)
                        ->where('version', '>', 1)->where('status', '!=', 'cancelled')
                        ->whereDoesntHave('steps', fn (Builder $step) => $step
                            ->where('approver_id', $actor->id)->where('status', 'paid')));
                });
        };
        $unread ? $query->where($needsView) : $query->whereNot($needsView);
    }

    public function markViewed(User $actor, PersonnelEntry $entry): void
    {
        if (! isset(self::LABELS[$entry->kind]) || ! self::viewsAvailable()) {
            return;
        }
        DB::transaction(function () use ($actor, $entry) {
            $current = PersonnelEntry::whereKey($entry->id)->lockForUpdate()->firstOrFail();
            if ($current->version !== $entry->version || ! $this->access->view($actor, $current)) {
                return;
            }
            DB::table('personnel_payment_views')->insertOrIgnore([
                'personnel_entry_id' => $entry->id, 'user_id' => $actor->id,
                'version' => $entry->version, 'viewed_at' => now(),
            ]);
            SystemNotification::markAllAsReadFor($actor, $entry);
        });
    }

    public function paginate(Builder $letters, Builder $payments, ?string $entryKind): LengthAwarePaginator
    {
        if (isset(self::LABELS[$entryKind])) {
            $payments->where('kind', $entryKind);
        }

        $paymentRows = (clone $payments)->selectRaw("id as row_id, 'payment' as row_type, updated_at as list_date")->toBase();
        $rows = $entryKind === null
            ? (clone $letters)->selectRaw("id as row_id, 'letter' as row_type, updated_at as list_date")->toBase()->unionAll($paymentRows)
            : $paymentRows;

        $page = DB::query()->fromSub($rows, 'mailbox_rows')
            ->orderByDesc('list_date')->orderByDesc('row_id')->orderBy('row_type')->paginate(20)->withQueryString();
        $references = $page->getCollection()->groupBy('row_type');
        $pageLetters = $letters->whereKey($references->get('letter', collect())->pluck('row_id')->all())->get()->keyBy('id');
        $pagePayments = $payments->whereKey($references->get('payment', collect())->pluck('row_id')->all())
            ->with(['user:id,name', 'steps', 'events' => fn ($events) => $events->where('action', 'reject')])->get()->keyBy('id');
        $pagePayments->filter(fn ($entry) => $entry->kind === 'advance' && $entry->status === 'paid')
            ->load('advanceDocument:id,personnel_entry_id');

        return $page->setCollection($page->getCollection()
            ->map(fn ($row) => ($row->row_type === 'letter' ? $pageLetters : $pagePayments)->get($row->row_id))
            ->filter()->values());
    }
}
