<?php

namespace App\Services\SalesWorkflow;

use App\Models\PreinvoiceOrder;
use App\Models\User;
use App\Services\PreinvoiceDiscountService;
use App\Services\SalesWorkflowItems;
use App\Support\OpenAccountAccess;
use App\Support\PhoneNormalizer;
use App\Support\SalesWorkflow;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

final class ManagerReview
{
    public function __construct(
        private readonly PaymentPlan $plans,
        private readonly SalesWorkflowItems $items,
        private readonly PreinvoiceDiscountService $discounts,
    ) {}

    public function baseDate(PreinvoiceOrder $order): Carbon
    {
        // A finance return does not restart the agreement's clock.
        return $order->stock_frozen_until->copy()->setTimezone('Asia/Tehran')->subHours(24)->startOfDay();
    }

    private function integer(mixed $value, string $key, int $maxDigits): int
    {
        $text = is_string($value) || is_int($value) ? PhoneNormalizer::normalizeDigits(trim((string) $value)) : '';
        if ($maxDigits > 9 && preg_match('/^\d{1,3}(?:[,٬]\d{3})+$/uD', $text)) {
            $text = str_replace([',','٬'], '', $text);
        }
        if (! preg_match('/^[0-9]+$/D', $text) || strlen($text) > $maxDigits) {
            throw ValidationException::withMessages([$key => 'تعداد و مبلغ را به‌صورت عدد صحیح و غیرمنفی وارد کنید.']);
        }
        return (int) $text;
    }

    public function quote(PreinvoiceOrder $order, array $input, bool $lockPermission = false): array
    {
        $values = $input['quantities'] ?? null;
        if (! is_array($values) || ! $values || count($values) !== $order->items->count()
            || array_diff($order->items->modelKeys(), array_keys($values))) {
            throw ValidationException::withMessages(['quantities' => 'اقلام سفارش تغییر کرده‌اند. صفحه را دوباره باز کنید.']);
        }
        $subtotal = 0;
        $quantities = [];
        foreach ($order->items as $item) {
            $id = $item->id;
            $qty = $this->integer($values[$id], "quantities.$id", 9);
            if ($qty < 1 || $item->price < 1 || $item->line_discount_amount
                || $qty > intdiv(999_999_999_999_999 - $subtotal, $item->price)) {
                throw ValidationException::withMessages(["quantities.$id" => 'تعداد و فی هر ردیف باید مثبت و مبلغ کل حداکثر ۱۵ رقم باشد.']);
            }
            $quantities[$id] = $qty;
            $subtotal += $qty * $item->price;
        }
        if (!$lockPermission) {
            $this->items->previewIncreases($order, $quantities);
        }
        $discount = $this->integer($input['discount'] ?? 0, 'discount', 15);
        if ($discount >= $subtotal) {
            throw ValidationException::withMessages(['discount' => 'تخفیف کل باید کمتر از مجموع کالاها باشد.']);
        }
        // Even a returned proposal may still carry a freight estimate from the
        // former manager form. New approvals never finance or collect that cost.
        if (array_key_exists('shipping', $input) && $this->integer($input['shipping'], 'shipping', 15) !== 0) {
            throw ValidationException::withMessages(['shipping' => 'کرایه فقط در صف ارسال ثبت می‌شود. صفحه را دوباره باز کنید.']);
        }
        $spread = array_key_exists('spread_fee', $input) ? $input['spread_fee'] : false;
        if (is_string($spread)) {
            $spread = PhoneNormalizer::normalizeDigits(trim($spread));
        }
        if (! in_array($spread, [false, true, 0, 1, '0', '1'], true)) {
            throw ValidationException::withMessages(['spread_fee' => 'نحوهٔ نمایش کارمزد فروش اقساطی را مشخص کنید.']);
        }
        $net = $subtotal - $discount;
        $payment = $input['payment'] ?? null;
        if (! is_array($payment) || (empty($payment['open_account']) && isset($payment['cheques']) && !isset($payment['rate']))) {
            throw ValidationException::withMessages(['payment' => 'روش پرداخت و نرخ فروش چکی را مشخص کنید.']);
        }
        if (! empty($payment['open_account']) && ! OpenAccountAccess::allowed($order->customer_id, $lockPermission)) {
            throw ValidationException::withMessages(['payment.open_account' => 'مجوز فروش حساب‌باز برای این مشتری فعال نیست. روش پرداخت دیگری را انتخاب کنید.']);
        }
        if (is_array($payment['cheques'] ?? null)) {
            foreach ($payment['cheques'] as $i => $row) {
                if (is_array($row)) {
                    $payment['cheques'][$i]['amount'] = $row['amount'] ?? 0;
                    $payment['cheques'][$i]['weight'] = $row['weight'] ?? 1;
                }
            }
        }
        $baseDate = $this->baseDate($order)->toDateString();
        $plan = $this->plans->calculate($net, $payment, $baseDate);
        $credit = app(SalesCredit::class)->price((int) $order->customer_id, $plan, $input['credit_version'] ?? null, $lockPermission);
        return compact('quantities', 'subtotal', 'discount', 'net', 'plan', 'baseDate') + [
            'credit' => $credit,
            'auto_cash' => in_array($payment['auto_cash'] ?? false, [true, 1, '1'], true),
            'shipping' => 0,
            'shipping_at_dispatch' => true,
            'spread_fee' => (bool) $spread,
        ];
    }

    /**
     * Manager-only estimate. Never include these figures in the shared agreement or its history.
     *
     * @return array{cost:?int,gross:?int,with_fee:?int,missing:int}
     */
    public function profit(PreinvoiceOrder $order, array $terms): array
    {
        $order->loadMissing('items.variant');
        $cost = $missing = 0;
        foreach ($order->items as $item) {
            $qty = $terms['quantities'][$item->id] ?? $item->quantity;
            $buy = $item->variant?->buy_price;
            if ($qty < 1 || $buy < 1 || $buy > intdiv(PHP_INT_MAX - $cost, $qty)) {
                ++$missing;
                continue;
            }
            $cost += $buy * $qty;
        }
        if ($missing) {
            return ['cost' => null, 'gross' => null, 'with_fee' => null, 'missing' => $missing];
        }

        $gross = $terms['subtotal'] - $terms['discount'] - $cost;

        return [
            'cost' => $cost, 'gross' => $gross,
            'with_fee' => $gross + ($terms['plan']['increase'] ?? 0), 'missing' => 0,
        ];
    }

    /** Called with an order lock inside the shared reservation transaction. */
    public function approve(PreinvoiceOrder $order, User $actor, array $input, string $note): void
    {
        $terms = $this->quote($order, $input, lockPermission: true);
        $changes = [];
        foreach ($order->items as $item) {
            $qty = $terms['quantities'][$item->id];
            if ($qty !== $item->quantity) {
                $label = $item->variant_name_snapshot ?: $item->variant?->variant_name ?: 'ردیف '.$item->id;
                $changes[] = $label.' از '.$item->quantity.' به '.$qty.' عدد';
            }
        }
        $order = $this->items->sync($order, $terms['quantities'], $actor);
        $order->shipping_price = $terms['shipping'];
        $contract = $this->discounts->applyToOrder($order, [
            'discount_breakdown' => [
                'groups' => [], 'order_discount_type' => 'amount', 'order_discount_value' => $terms['discount'],
            ],
        ]);
        if ((int) $contract['grand_total'] !== $terms['net'] || (int) $contract['invoice_discount_amount'] !== $terms['discount']) {
            throw ValidationException::withMessages(['discount' => 'جمع اقلام با توافق مدیر فروش یکسان نیست.']);
        }
        $plan = $terms['plan'];
        $contract['sales_increase'] = $plan['increase'];
        $contract['spread_fee'] = $terms['spread_fee'];
        $contract['grand_total'] = $plan['total'];
        $changes[] = 'تخفیف کل '.number_format($terms['discount']).' ریال';
        if ($plan['increase'] > 0) {
            $changes[] = 'کارمزد فروش اقساطی '.number_format($plan['increase']).' ریال'
                .($terms['spread_fee'] ? ' (سرشکن در فی کالاها)' : ' (جداگانه)');
        }
        $summary = ['نقد '.number_format($plan['cash']).' ریال'];
        if (isset($plan['open_amount'])) {
            $terms['open_customer_id'] = (int) $order->customer_id;
            $summary[] = 'حساب‌باز '.number_format($plan['open_amount']).' ریال';
        }
        if ($plan['cheques']) {
            $summary[] = count($plan['cheques']).' چک به جمع '.number_format(SalesWorkflow::paymentSummary($plan)['cheque_total']).' ریال، نرخ ماهانه '.$plan['rate'].'٪';
            $changes[] = $terms['auto_cash'] ? 'محاسبهٔ خودکار ماندهٔ نقدی' : 'تعیین نقد توسط مدیر فروش';
            foreach ($plan['cheques'] as $index => $cheque) {
                $changes[] = 'چک '.($index + 1).' به مبلغ '.number_format($cheque['amount']).' ریال به سررسید '.$cheque['due_date'];
            }
        }
        $summary[] = 'جمع فروش '.number_format($plan['total']).' ریال';
        $excess = $terms['credit']['excess'] ?? 0;
        if ($excess > 0) {
            $changes[] = 'مازاد بر سقف '.number_format($excess).' ریال';
        }
        if (isset($plan['open_principal'])) {
            $changes[] = 'مانده پیش از کارمزد '.number_format($plan['open_principal']).' ریال، '
                .$terms['credit']['months'].' ماه با نرخ ماهانه '.$terms['credit']['rate'].'٪';
        }
        $order->sales_terms = $terms;
        $order->sales_stage = 'finance';
        $order->discount_breakdown = $contract;
        $order->total_price = $plan['total'];
        $order->payment_terms_note = implode('، ', $summary);
        SalesWorkflow::record($order, $actor, 'تأیید مدیر فروش و ارسال به مالی',
            $note, implode('، ', [...$changes, ...$summary]));
        $order->save();
    }
}
