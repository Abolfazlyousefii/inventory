<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Customer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;

final class CustomerAdjustmentHistory
{
    private const SEGMENT_SIZE = 100_000;
    private const MIN_EVENTS = 1_000;
    private const MAX_IDS = 512;

    public function forCustomer(Customer $customer, bool $deferLarge = false): ?LengthAwarePaginator
    {
        $events = ActivityLog::query()->where('subject_type', Customer::class)
            ->where('subject_id', $customer->id);
        $documents = (clone $events)->where('action', 'customer_balance_adjusted');
        // A bounded index-only probe avoids counting or reading every log entry
        // before the user even opens the collapsed adjustment panel.
        $large = (clone $events)->toBase()->offset(self::MIN_EVENTS - 1)->value('id') !== null;
        if ($large && $deferLarge) {
            return null;
        }
        $boundary = $large ? intdiv((int) ActivityLog::max('id'), self::SEGMENT_SIZE) * self::SEGMENT_SIZE : 0;

        if ($boundary > 0) {
            // The subject index covers this count. Late inserts and purges change
            // the key even when the largest event ID has not changed.
            $history = $events->where('id', '<=', $boundary)
                ->selectRaw('COUNT(*) AS entries, MAX(id) AS last_id')->first();
            if ($history->entries >= self::MIN_EVENTS) {
                $key = "statement:adjustment-ids:v1:{$customer->id}:{$history->entries}:{$history->last_id}";
                $ids = $this->historicalIds($documents, $boundary, $key);
                if ($ids !== null) {
                    // Re-read documents (including edits/deletions) and users live.
                    // Always include the latest segment, even on a cache hit.
                    $documents->where(function (Builder $query) use ($boundary, $ids) {
                        $query->where('id', '>', $boundary);
                        if ($ids) {
                            $query->orWhereIntegerInRaw('id', $ids);
                        }
                    });
                }
            }
        }

        return $documents->with('user:id,name')->orderByDesc('id')->paginate(10, ['*'], 'adjustments_page')
            ->appends(request()->only(['from', 'to', 'page']))->fragment('statement-adjustments');
    }

    /** @return list<int>|null Null uses the original unbounded database query. */
    private function historicalIds(Builder $documents, int $boundary, string $key): ?array
    {
        $ids = rescue(fn () => Cache::get($key), false);
        if ($ids === null) {
            $ids = (clone $documents)->where('id', '<=', $boundary)
                ->limit(self::MAX_IDS + 1)->pluck('id')->all();
            if (count($ids) > self::MAX_IDS) {
                $ids = false;
            }
            rescue(fn () => Cache::put($key, $ids, now()->addHours(12)));
        }

        return is_array($ids) ? $ids : null;
    }
}
