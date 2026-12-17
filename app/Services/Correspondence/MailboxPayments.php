<?php

namespace App\Services\Correspondence;

use App\Models\PersonnelEntry;
use App\Models\User;
use App\Services\Personnel\PersonnelAccess;
use App\Services\Personnel\PersonnelDates;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class MailboxPayments
{
    public const LABELS = ['advance' => 'مساعده', 'expense' => 'پیگیری پرداخت و هزینه'];

    public const BOXES = ['inbox', 'sent', 'archive'];

    public function __construct(private PersonnelAccess $access) {}

    public function canList(User $actor, string $box): bool
    {
        return match ($box) {
            'inbox' => $this->access->canReview($actor, 'payment'),
            'sent' => $this->access->canUse($actor, 'payment'),
            'archive' => $this->access->canUse($actor, 'payment') || $this->access->canReview($actor, 'payment'),
            default => false,
        };
    }

    public function query(User $actor, string $box, array $filters): Builder
    {
        $query = PersonnelEntry::query()->whereIn('kind', array_keys(self::LABELS))
            ->where('status', '!=', 'draft');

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
        } else {
            $query->whereNotIn('status', PersonnelEntry::PAYMENT_ARCHIVE);
        }
        if (!empty($filters['priority']) || !empty($filters['read']) || !empty($filters['near']) || !empty($filters['attention'])) {
            return $query->whereRaw('1 = 0');
        }
        if (!empty($filters['subject'])) {
            $term = '%'.$filters['subject'].'%';
            $query->where(fn (Builder $match) => $match->where('description', 'like', $term)
                ->orWhere('payload->beneficiary', 'like', $term)
                ->orWhere('title', 'like', $term)
                ->orWhereHas('user', fn (Builder $user) => $user->where('name', 'like', $term)));
        }
        if (!empty($filters['number'])) {
            $number = PersonnelDates::digits($filters['number']);
            if (!ctype_digit($number)) {
                return $query->whereRaw('1 = 0');
            }
            $query->whereKey($number);
        }
        if (!empty($filters['sender'])) {
            $query->whereHas('user', fn (Builder $user) => $user->where('name', 'like', '%'.$filters['sender'].'%'));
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

        return $page->setCollection($page->getCollection()
            ->map(fn ($row) => ($row->row_type === 'letter' ? $pageLetters : $pagePayments)->get($row->row_id))
            ->filter()->values());
    }
}
