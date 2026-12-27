<?php

namespace App\Support;

use App\Models\Invoice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Only the first two groups represent work the warehouse can act on. */
final class CollectionQueue
{
    private const GROUPS = [
        'waiting' => [Invoice::STATUS_PENDING_COLLECTION, Invoice::STATUS_WAREHOUSE_RECEIVED],
        'collecting' => [Invoice::STATUS_COLLECTING],
        'finance' => [Invoice::STATUS_PENDING_FINANCE_REAPPROVAL],
        'ready' => [Invoice::STATUS_READY_TO_SHIP],
    ];

    public readonly string $bucket;
    public readonly string $q;
    public readonly int $page;

    public function __construct(Request $request)
    {
        $filter = $request->query('bucket');
        $this->bucket = is_string($filter) && isset(self::GROUPS[$filter]) ? $filter : 'active';
        $query = $request->query('q');
        $this->q = is_string($query) ? PhoneNormalizer::normalizeDigits(mb_substr(trim($query), 0, 100)) : '';
        $page = $request->query('page');
        $this->page = is_scalar($page) ? max(1, min(1000000, (int) $page)) : 1;
    }

    public static function activeStatuses(): array
    {
        return [...self::GROUPS['waiting'], ...self::GROUPS['collecting']];
    }

    /** One JSON object also works when an invoice exceeds PHP's max_input_vars. */
    public static function readCounts(Request $request): array
    {
        $data = $request->validate([
            'version' => ['required', 'string', 'size:64'],
            'quantities_json' => ['required', 'string', 'max:500000'],
        ], [
            'version.*' => 'نسخهٔ فاکتور مشخص نیست. فاکتور را دوباره از صف باز کنید.',
            'quantities_json.*' => 'تعداد واقعی هر ردیف را بررسی و تأیید کنید.',
        ]);
        $counts = json_decode($data['quantities_json'], false, 4);
        if (!is_object($counts) || !(array) $counts) {
            throw ValidationException::withMessages(['quantities_json' => 'فهرست اقلام کامل دریافت نشد.']);
        }
        foreach ($counts as $id => $quantity) {
            if (!preg_match('/^[1-9][0-9]*$/D', $id) || !is_int($quantity) || $quantity < 0) {
                throw ValidationException::withMessages(['quantities_json' => 'تعداد واقعی هر ردیف باید یک عدد صحیح و نامنفی باشد.']);
            }
        }
        return [$data['version'], (array) $counts];
    }

    public static function visible(): Builder
    {
        return Invoice::query()->whereIn('status', array_merge(...array_values(self::GROUPS)))
            ->whereNull('cancelled_at')->whereNull('shipped_at');
    }

    /** Keep navigation local, including after a POST. Never follow a caller-provided return URL. */
    public function context(): array
    {
        $context = [];
        if ($this->bucket !== 'active') $context['bucket'] = $this->bucket;
        if ($this->q !== '') $context['q'] = $this->q;
        if ($this->page > 1) $context['page'] = $this->page;

        return $context;
    }

    public function search(Builder $query): Builder
    {
        return self::searchInvoices($query, $this->q);
    }

    public static function searchInvoices(Builder $query, string $value, bool $tracking = false): Builder
    {
        if ($value === '') return $query;

        $text = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
        $mobile = preg_match('/^[+0-9\s()-]+$/D', $text) ? preg_replace('/\D/', '', $text) : '';
        if (strlen($mobile) >= 10) $mobile = PhoneNormalizer::normalize($mobile);
        return $query->where(function (Builder $where) use ($text, $mobile, $tracking) {
            $where->whereRaw("uuid LIKE ? ESCAPE '!'", ["%{$text}%"]);
            foreach (array_unique([$text, ...ProductFinderSearchNormalizer::databaseVariants($text)]) as $name) {
                $where->orWhereRaw("customer_name LIKE ? ESCAPE '!'", ["%{$name}%"]);
            }
            if ($mobile !== '') {
                $where->orWhere('customer_mobile', 'like', "%{$mobile}%");
            }
            if ($tracking) {
                $where->orWhereHas('dispatchReceipt', fn ($r) => $r->whereRaw("tracking_code LIKE ? ESCAPE '!'", ["%{$text}%"]));
            }
        });
    }

    public function counts(): array
    {
        $numbers = $this->search(self::visible())->groupBy('status')
            ->selectRaw('status, count(*) as qty')->pluck('qty', 'status');

        return array_map(static fn ($statuses) => (int) $numbers->only($statuses)->sum(), self::GROUPS);
    }

    public function rows(): Builder
    {
        return $this->search(self::visible())
            ->whereIn('status', self::GROUPS[$this->bucket] ?? self::activeStatuses())
            ->withCasts(['status_changed_at' => 'datetime'])
            ->with([
                'seller:id,name', 'preinvoiceOrder:id,seller_id,created_by,sales_stage',
                'preinvoiceOrder.seller:id,name', 'preinvoiceOrder.creator:id,name',
                'warehouseReceivedBy:id,name', 'collectionStartedBy:id,name', 'collectedBy:id,name',
            ])
            ->withCount('items as lines_count')
            ->withSum('items as units_count', 'quantity')
            ->withSum(['items as showroom_units' => fn ($q) => $q->whereNotNull('source_warehouse_id')], 'quantity')
            ->orderByDesc('invoices.created_at')->orderByDesc('invoices.id');
    }
}
