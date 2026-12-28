<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\PreinvoiceOrder;
use App\Models\SalesReturnDocument;
use App\Support\PhoneNormalizer;
use App\Support\SalesActivityFormat;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Fresh sales calls only. Existing callbacks have their own schedule and owner. */
final class CustomerCallCandidates
{
    private const QUIET_DAYS = 14;

    /**
     * Recheck existing fresh slots, without fetching invoice lines or ranking the pool again.
     *
     * @param  list<int>  $ids
     * @return array<int, string> Current mobile by customer ID.
     */
    public function stillEligible(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn ($id) => $id > 0)));

        return $ids ? $this->eligiblePhones(CarbonImmutable::today()->subDays(self::QUIET_DAYS - 1), $ids) : [];
    }

    /**
     * @return array<int, array{phone:string, reason:string, segment:'repeat'|'first'|'prospect', purchases:int, last_date:?string, product:?string}>
     */
    public function ranked(): array
    {
        $today = CarbonImmutable::today();
        $phones = $this->eligiblePhones($today->subDays(self::QUIET_DAYS - 1));
        if (! $phones) {
            return [];
        }

        $history = $this->purchases(array_keys($phones));
        $result = [];
        foreach ($phones as $id => $phone) {
            $days = $history[$id] ?? [];
            // A fully returned sale is neither a retained purchase nor a new lead.
            if (isset($history[$id]) && ! $days) {
                continue;
            }
            ksort($days);
            $last = array_key_last($days);
            [$segment, $reason, $priority] = $this->priority(array_keys($days), $today);
            $result[$id] = [
                'phone' => $phone, 'reason' => $reason, 'segment' => $segment,
                'purchases' => count($days), 'last_date' => $last,
                'product' => $days[$last] ?? null, 'priority' => $priority,
            ];
        }

        // Stable ties retain the most recently registered customer first.
        uasort($result, static fn ($a, $b) => $b['priority'] <=> $a['priority']);
        foreach ($result as $id => $row) {
            unset($result[$id]['priority']);
        }

        return $result;
    }

    /** Recheck mutable contact details when showing or recording a scheduled call. */
    public function isContactable(object $customer): bool
    {
        $notes = implode(' ', [$customer->notes ?? '', $customer->extra_description ?? '', $customer->name ?? '']);

        return ! empty($customer->is_active) && empty($customer->deleted_at)
            && $this->mobile($customer->mobile ?? null) !== null && ! $this->declinedContact($notes);
    }

    private function mobile(?string $raw): ?string
    {
        $phone = PhoneNormalizer::normalize((string) $raw);

        return preg_match('/^09[0-9]{9}$/D', $phone) && $phone !== '09000000000' ? $phone : null;
    }

    /** Excluded customer IDs, phone numbers and legacy names, indexed for constant-time lookup. */
    private function exclusions(CarbonImmutable $recentFrom, ?array $ids, array $mobiles): array
    {
        $blocked = [];
        foreach (['customer_interactions', 'customer_followups', 'customer_survey_calls', 'personnel_account_links'] as $table) {
            $source = DB::table($table)->when($ids, fn ($q) => $q->whereIntegerInRaw('customer_id', $ids));
            foreach ($source->distinct()->pluck('customer_id') as $id) {
                $blocked[$id] = true;
            }
        }
        $returns = DB::table('sales_return_documents')->whereNull('cancelled_at')
            ->when($ids, fn ($q) => $q->whereIntegerInRaw('customer_id', $ids))
            ->whereIn('status', [SalesReturnDocument::STATUS_DRAFT, SalesReturnDocument::STATUS_PENDING_WAREHOUSE]);
        foreach ($returns->distinct()->pluck('customer_id') as $id) {
            $blocked[$id] = true;
        }

        $numbers = $names = [];
        $surveys = DB::table('customer_satisfactions')->select('customer_id', 'customer_phone', 'customer_name');
        if ($ids) {
            $surveys->whereIntegerInRaw('customer_id', $ids)->orWhereNull('customer_id')
                ->orWhere(fn ($q) => $this->phoneMatches($q, 'customer_phone', $mobiles));
        }
        foreach ($surveys->cursor() as $survey) {
            if ($survey->customer_id) {
                $blocked[$survey->customer_id] = true;
            } else {
                // Imported surveys can lack both the current customer ID and a usable phone.
                $names[$this->nameKey($survey->customer_name)] = true;
            }
            $numbers[PhoneNormalizer::normalize((string) $survey->customer_phone)] = true;
        }
        unset($names['']);

        $orders = DB::table('preinvoice_orders')->select('customer_id', 'customer_mobile')
            ->where(fn ($q) => $q->whereNotIn('status', [
                PreinvoiceOrder::STATUS_CONVERTED_TO_INVOICE, PreinvoiceOrder::STATUS_RESERVATION_EXPIRED,
                PreinvoiceOrder::STATUS_CANCELLED_BY_FINANCE, PreinvoiceOrder::STATUS_CANCELLED_BY_WAREHOUSE,
            ])->orWhere('created_at', '>=', $recentFrom)->orWhere('document_date', '>=', $recentFrom));
        $invoices = DB::table('invoices')->select('customer_id', 'customer_mobile')
            ->whereNull('cancelled_at')->whereNotIn('status', Invoice::cancelledStatuses())
            ->where(fn ($q) => $q->where('status', '<>', Invoice::STATUS_SHIPPED)
                ->orWhere('shipped_at', '>=', $recentFrom)
                ->orWhereRaw('COALESCE(document_date, created_at, shipped_at) >= ?', [$recentFrom->toDateString()]));
        $leads = DB::table('seller_business_card_leads')->select('customer_id', 'mobile as customer_mobile');
        foreach ([$orders, $invoices, $leads] as $source) {
            if ($ids) {
                $field = $source === $leads ? 'mobile' : 'customer_mobile';
                $source->where(fn ($q) => $q->whereIntegerInRaw('customer_id', $ids)
                    ->orWhere(fn ($q) => $this->phoneMatches($q, $field, $mobiles)));
            }
            foreach ($source->cursor() as $entry) {
                $blocked[$entry->customer_id] = true;
                $numbers[PhoneNormalizer::normalize((string) $entry->customer_mobile)] = true;
            }
        }
        foreach (DB::table('users')->get(['phone', 'profile_contact_phone']) as $user) {
            $numbers[PhoneNormalizer::normalize((string) $user->phone)] = true;
            $numbers[PhoneNormalizer::normalize((string) $user->profile_contact_phone)] = true;
        }
        foreach (DB::table('seller_business_cards')->pluck('work_phone') as $phone) {
            $numbers[PhoneNormalizer::normalize((string) $phone)] = true;
        }
        if ($ids) {
            // A number may have acquired another owner since the initial daily plan.
            foreach ([['customers', 'id', 'mobile'], ['customer_phones', 'customer_id', 'phone']] as [$table, $owner, $field]) {
                $others = DB::table($table)->whereIntegerNotInRaw($owner, $ids)
                    ->where(fn ($q) => $this->phoneMatches($q, $field, $mobiles));
                foreach ($others->pluck($field) as $phone) {
                    $numbers[PhoneNormalizer::normalize((string) $phone)] = true;
                }
            }
        }

        return [$blocked, $numbers, $names];
    }

    /** Keep noncanonical strings for PHP normalization, e.g. +98, Persian digits or separators. */
    private function phoneMatches(Builder $query, string $field, array $mobiles): void
    {
        $column = $query->getGrammar()->wrap($field);
        $query->whereIn($field, $mobiles)->orWhereRaw("LENGTH({$column}) <> 11")->orWhere($field, 'not like', '09%');
    }

    /** @return array<int, string> */
    private function eligiblePhones(CarbonImmutable $recentFrom, ?array $ids = null): array
    {
        $aliases = [];
        $secondary = DB::table('customer_phones')->when($ids, fn ($q) => $q->whereIntegerInRaw('customer_id', $ids));
        foreach ($secondary->get(['customer_id', 'phone']) as $entry) {
            $aliases[$entry->customer_id][] = $entry->phone;
        }
        // Include inactive and deleted records in ownership checks, never in the output.
        $customers = DB::table('customers')->orderByDesc('created_at')->orderByDesc('id')
            ->when($ids, fn ($q) => $q->whereIntegerInRaw('id', $ids))
            ->get(['id', 'mobile', 'name', 'first_name', 'last_name', 'company_name', 'is_active', 'deleted_at', 'notes', 'extra_description']);
        $owners = $phones = $shared = [];
        foreach ($customers as $customer) {
            $id = (int) $customer->id;
            foreach ([$customer->mobile, ...($aliases[$id] ?? [])] as $raw) {
                $phone = $this->mobile($raw);
                if ($phone === null) {
                    continue;
                }
                if (isset($owners[$phone]) && $owners[$phone] !== $id) {
                    $shared[$owners[$phone]] = $shared[$id] = true;
                }
                $owners[$phone] = $id;
            }
        }
        if (! $owners) {
            return [];
        }

        [$blocked, $numbers, $names] = $this->exclusions($recentFrom, $ids, array_keys($owners));
        $blocked += $shared;
        foreach (array_intersect_key($owners, $numbers) as $id) {
            $blocked[$id] = true;
        }
        foreach ($customers as $customer) {
            $id = (int) $customer->id;
            if (isset($blocked[$id])) {
                continue;
            }
            $fullName = $customer->first_name.' '.$customer->last_name;
            if ($this->isContactable($customer) && ! $this->placeholder($customer)
                && ! isset($names[$this->nameKey($customer->name)])
                && ! isset($names[$this->nameKey($fullName)]) && ! isset($names[$this->nameKey($customer->company_name)])) {
                $phones[$id] = PhoneNormalizer::normalize($customer->mobile);
            }
        }

        return $phones;
    }

    /** Anonymous accounts and demonstration data should never generate an automatic sales call. */
    private function placeholder(object $customer): bool
    {
        $name = trim((string) $customer->name) ?: trim($customer->first_name.' '.$customer->last_name);
        if (preg_match('/(?<!\p{L})(?:دمو|آزمایشی|تستی?|test|demo|متفرقه|همکار(?:ان)?)(?!\p{L})/ui', $name)) {
            return true;
        }
        $key = $this->nameKey($name ?: $customer->company_name);
        if (! preg_match('/\p{L}/u', $key) || preg_match(
            '/^(?:نمونه|(?:مشتری|خریدار|فروش)?(?:تستی?|test|sample|demo|دمو|ازمایشی|نمونهدمو
              |همکار(?:ان)?|متفرقه(?:حضوری)?|نقدی(?:حضوری)?|حضوری(?:نقدی)?|عمومی|ناشناس|بدوننام|مشترک))\p{N}*$/ux',
            $key
        )) {
            return true;
        }

        return (bool) preg_match('/^(?:09([0-9])\1{8}|09[0-9]{2}0{7}|09123456789|09987654321)$/D',
            PhoneNormalizer::normalize($customer->mobile));
    }

    private function nameKey(?string $value): string
    {
        $text = strtr(mb_strtolower(trim((string) $value)), ['ي' => 'ی', 'ى' => 'ی', 'ك' => 'ک', 'آ' => 'ا']);

        return preg_replace('/[^\p{L}\p{N}]+/u', '', preg_replace('/^(?:(?:اقای|خانم|جناب)\s+)+/u', '', $text));
    }

    private function declinedContact(string $text): bool
    {
        return (bool) preg_match(
            '/عدم(?:تمایلبه)?(?:تماس|پیگیری) | تمایلی?بهتماسندارد
             | تماس(?:مجدد)?(?:باایشان)?(?:گرفته|برقرار|حاصل)?(?:نگیر(?:ید|ند|یم|د)|نشود|نشه|ممنوع|نزنید|نمیخواهد)
             | ازتماس(?:مجدد)?خودداری | زنگنزنید | شماره(?:اشتباه|غلط|نامعتبر)
             | مزاحم | لیستسیاه | donotcall | donotcontact | optout/ux',
            $this->nameKey($text)
        );
    }

    /** @return array<int, array<string, ?string>> customer => invoiced day of shipped sale => retained product */
    private function purchases(array $ids): array
    {
        $metrics = app(ProductReportMetrics::class);
        $history = [];
        DB::table('invoices')->whereIntegerInRaw('customer_id', $ids)
            ->where('status', Invoice::STATUS_SHIPPED)->whereNull('cancelled_at')
            ->select('id', 'customer_id')->selectRaw('COALESCE(document_date, created_at, shipped_at) AS sold_at')
            ->chunkById(400, function ($batch) use ($metrics, &$history) {
                $items = DB::table('invoice_items as line')->leftJoin('products as p', 'p.id', '=', 'line.product_id')
                    ->whereIntegerInRaw('line.invoice_id', $batch->pluck('id')->all())
                    ->orderByDesc('line.quantity')->orderBy('line.id')
                    ->get(['line.id', 'line.invoice_id', 'line.quantity', 'p.name']);
                $returned = $metrics->linkedReturns($items->pluck('id')->all());
                $lines = $items->groupBy('invoice_id');
                foreach ($batch as $sale) {
                    $id = (int) $sale->customer_id;
                    $history[$id] ??= [];
                    if (! $sale->sold_at) {
                        continue;
                    }
                    $product = null;
                    if (isset($lines[$sale->id])) {
                        $kept = $lines[$sale->id]->first(fn ($line) => $line->quantity > ($returned[$line->id] ?? 0));
                        if (! $kept) {
                            continue;
                        }
                        $product = $kept->name;
                    }
                    $history[$id][substr($sale->sold_at, 0, 10)] ??= $product;
                }
            });

        return $history;
    }

    /** @return array{string, string, float|int} */
    private function priority(array $days, CarbonImmutable $today): array
    {
        $count = count($days);
        if (! $count) {
            return ['prospect', 'بدون خرید ثبت‌شده، بررسی نیاز مشتری', 0];
        }
        $dates = array_map(fn ($day) => CarbonImmutable::parse($day), array_slice($days, -7));
        $age = (int) end($dates)->diffInDays($today);
        $elapsed = SalesActivityFormat::fa($age).' روز از آخرین خرید';
        if ($count === 1) {
            return ['first', 'یک خرید، '.$elapsed, 1 + 1 / (1 + $age)];
        }

        // Median of up to six gaps limits the effect of a single unusually long absence.
        $gaps = [];
        for ($i = 1; $i < count($dates); $i++) {
            $gaps[] = (int) $dates[$i - 1]->diffInDays($dates[$i]);
        }
        $interval = (int) round(collect($gaps)->median());
        $due = max(self::QUIET_DAYS, $interval);
        $timing = min($age, $due) / max($age, $due);
        $score = 0.6 * $timing + 0.25 * min(1, ($count - 1) / 6) + 0.15 / (1 + $age / 90);
        $pattern = $count === 2 ? 'فاصلهٔ دو خرید' : 'فاصلهٔ معمول';

        return ['repeat', $elapsed.'، '.$pattern.' '.SalesActivityFormat::fa($interval).' روز', 2 + $score];
    }
}
