<?php

namespace App\Services\SalesWorkflow;

use App\Services\Finance\PaymentScenarioCalculator;
use App\Services\Finance\PaymentScheduleCalculator;
use App\Support\JalaliDate;
use DateTimeImmutable;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/** A quotation in rials. Calculating it never books a receipt or a customer credit. */
final class PaymentPlan
{
    public function __construct(private readonly PaymentScheduleCalculator $calculator = new PaymentScheduleCalculator)
    {
    }

    /**
     * @return array{cash:int,rate:float,cheques:list<array{due_date:string,amount:int,day:int,weight:float,fixed:bool}>,net:int,increase:int,total:int,open_account?:true,open_amount?:int}
     */
    public function calculate(int $net, array $input, string $baseDate): array
    {
        if ($net < 1 || $net > 999_999_999_999_999) {
            $this->fail('net', 'مبلغ خالص فاکتور باید مثبت و حداکثر ۱۵ رقم به ریال باشد.');
        }
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $baseDate, $d)
            || ! checkdate((int) $d[2], (int) $d[3], (int) $d[1])) {
            $this->fail('base_date', 'تاریخ مبنای فاکتور معتبر نیست.');
        }
        $base = new DateTimeImmutable($baseDate);
        $autoCash = $input['auto_cash'] ?? false;
        if (! in_array($autoCash, [true, false, 1, 0, '1', '0'], true)) {
            $this->fail('auto_cash', 'روش محاسبهٔ پیش‌پرداخت معتبر نیست.');
        }
        $autoCash = (bool) $autoCash;
        $open = $input['open_account'] ?? false;
        if (! in_array($open, [true, false, 1, 0, '1', '0'], true) || ($open && $autoCash)) {
            $this->fail('open_account', 'در حساب‌باز فقط مبالغ قطعی را وارد کنید. محاسبهٔ خودکار نقدی مجاز نیست.');
        }
        if ($autoCash && ! isset($input['rate'])) {
            $this->fail('rate', 'برای محاسبهٔ پیش‌پرداخت، نرخ ماهانه را وارد کنید.');
        }
        $cash = $autoCash ? 0 : $this->rials($input['cash'] ?? 0, 'cash');
        $rate = $this->decimal($input['rate'] ?? 0, 'rate');
        $rows = array_key_exists('cheques', $input) ? $input['cheques'] : [];
        if (! is_array($rows) || ! array_is_list($rows) || count($rows) > 40) {
            $this->fail('cheques', 'فهرست چک‌ها معتبر نیست. حداکثر ۴۰ چک وارد کنید.');
        }
        if ($autoCash && ! $rows) {
            $this->fail('cheques', 'برای محاسبهٔ پیش‌پرداخت، حداقل یک چک با مبلغ مشخص وارد کنید.');
        }
        if ($open && ! $rows && $rate > 0) {
            $this->fail('rate', 'برای ماندهٔ حساب‌باز کارمزد محاسبه نمی‌شود. ابتدا چک مشخص را وارد کنید.');
        }
        if ($cash > $net || (! $open && ! $rows && $cash !== $net)) {
            $this->fail('cash', $cash > $net
                ? 'مبلغ نقدی از مبلغ خالص فاکتور بیشتر است.'
                : 'در فروش نقدی باید کل مبلغ خالص فاکتور پرداخت شود. مانده '.number_format($net - $cash).' ریال است.');
        }

        $fixed = $automatic = $cheques = [];
        foreach ($rows as $i => $row) {
            $field = "cheques.$i";
            $due = is_array($row) ? ($row['due_date'] ?? null) : null;
            $date = is_string($due) ? JalaliDate::toGregorianDate($due) : null;
            if ($date === null) {
                $this->fail("$field.due_date", 'تاریخ شمسی سررسید چک '.($i + 1).' معتبر نیست.');
            }
            $day = (int) $base->diff(new DateTimeImmutable($date))->format('%r%a');
            if ($day < 0 || $day > 3650) {
                $this->fail("$field.due_date", 'سررسید چک باید از تاریخ فاکتور تا حداکثر ۳۶۵۰ روز بعد باشد.');
            }
            $amount = $this->rials($row['amount'] ?? 0, "$field.amount");
            if ($open && ! $amount) {
                $this->fail("$field.amount", 'مبلغ چک را مشخص کنید یا چک نامشخص را از فهرست حذف کنید.');
            }
            if ($autoCash && ! $amount) {
                $this->fail("$field.amount", 'برای محاسبهٔ پیش‌پرداخت، مبلغ همهٔ چک‌ها باید مشخص و مثبت باشد.');
            }
            $weight = $this->decimal($row['weight'] ?? 1, "$field.weight");
            $cheques[] = [
                'due_date' => JalaliDate::date($date), 'amount' => $amount, 'day' => $day,
                'weight' => $weight, 'fixed' => $amount > 0,
            ];
            if ($amount > 0) {
                $fixed[] = ['day' => $day, 'amount_rial' => $amount];
            } else {
                $automatic[$i] = ['day' => $day, 'weight' => $weight];
            }
        }

        if ($open) {
            // The existing calculator discounts only the known cheques. The rest
            // stays on account at face value, with no synthetic date or receipt.
            $required = $fixed ? $this->fixedCash($net, $rate, $fixed, null) : $net;
            $openAmount = $required - $cash;
            if ($openAmount <= 0) {
                $this->fail('open_account', $openAmount < 0
                    ? 'جمع نقد و ارزش فعلی چک‌ها از مبلغ فاکتور بیشتر است.'
                    : 'مانده‌ای برای حساب‌باز نمانده است. روش پرداخت عادی را انتخاب کنید.');
            }
            $total = $required + array_sum(array_column($fixed, 'amount_rial'));
            if ($total > 999_999_999_999_999) {
                $this->fail('cheques', 'مبلغ نهایی باید حداکثر ۱۵ رقم باشد.');
            }
            return compact('cash', 'rate', 'cheques', 'net', 'total') + [
                'increase' => $total - $net, 'open_account' => true, 'open_amount' => $openAmount,
            ];
        }

        if (! $automatic && $fixed) {
            $cash = $this->fixedCash($net, $rate, $fixed, $autoCash ? null : $cash);
            $total = $cash + array_sum(array_column($fixed, 'amount_rial'));

            return compact('cash', 'rate', 'cheques', 'net') + ['increase' => $total - $net, 'total' => $total];
        }

        array_unshift($fixed, ['day' => 0, 'amount_rial' => $cash]);
        try {
            $schedule = $this->calculator->calculate($net, $rate / 100, $fixed, $automatic);
        } catch (InvalidArgumentException $exception) {
            // Only format the shortfall after the calculator rejects the quotation.
            $known = $this->calculator->summarizeKnownPayments($rate / 100, $fixed);
            $balance = $net - $known['fixed_present_value_rial'];
            if ($balance < 0) {
                $this->failBalance($balance);
            }
            $this->fail('cheques', $exception->getMessage());
        }

        $amounts = $this->automaticAmounts($schedule);
        foreach (array_keys($automatic) as $position => $index) {
            $amount = $amounts[$position];
            if ($amount < 1) {
                $this->fail("cheques.$index.amount", 'مبلغ محاسبه‌شدهٔ چک کمتر از یک ریال است. مبلغ، تعداد یا وزن چک‌ها را اصلاح کنید.');
            }
            $cheques[$index]['amount'] = $amount;
        }

        $total = $schedule['fixed_total_rial'] + array_sum($amounts);

        return compact('cash', 'rate', 'cheques', 'net') + ['increase' => $total - $net, 'total' => $total];
    }

    /** Compare whole rials to the same rounded cash amount quoted by the standalone calculator. */
    private function fixedCash(int $net, float $rate, array $fixed, ?int $entered): int
    {
        try {
            $scenario = (new PaymentScenarioCalculator($this->calculator))->calculate('cash_needed', $net, $rate / 100, $fixed);
        } catch (InvalidArgumentException $exception) {
            $known = $this->calculator->summarizeKnownPayments($rate / 100, $fixed);
            $balance = $net - $known['fixed_present_value_rial'] - ($entered ?? 0);
            if ($balance < 0) {
                $this->failBalance($balance);
            }
            $this->fail('cheques', $exception->getMessage());
        }

        $required = $scenario['calculated_cash_rial'];
        if ($entered !== null && $entered !== $required) {
            $this->failBalance($net - $scenario['fixed_present_value_rial'] - $entered, $required);
        }

        return $required;
    }

    private function failBalance(float $balance, ?int $requiredCash = null): never
    {
        $difference = abs($balance) < 1 ? 'کمتر از یک ریال' : number_format(abs($balance)).' ریال';
        $message = $balance < 0
            ? "ارزش نقدی پرداخت‌ها $difference بیشتر از مبلغ خالص فاکتور است."
            : "مانده به ارزش نقدی $difference است.";
        if ($requiredCash !== null) {
            $message .= ' با این چک‌ها، مبلغ نقدی باید '.number_format($requiredCash).' ریال باشد. می‌توانید «خودکار» را کنار نقدی بزنید.';
        }
        $this->fail('cheques', $message);
    }

    /** Reconcile rounding only in new sales quotes, never change the amount of a known cheque. */
    private function automaticAmounts(array $schedule): array
    {
        $rows = $schedule['flexible_payments'];
        $amounts = array_column($rows, 'amount_rial');
        $delta = $schedule['total_price_rial'] - $schedule['total_nominal_rial'];
        if (! $rows || $delta === 0) {
            return $amounts;
        }

        // Preserve the calculator's normal interest. A zero-rate or same-day sale
        // cannot earn a fee, and rounding alone must never create a negative fee.
        if ($delta < 0 && $schedule['monthly_rate'] > 0
            && (max(array_column($rows, 'day')) > 0 || $schedule['fixed_total_rial'] > $schedule['fixed_present_value_rial'])) {
            return $amounts;
        }

        // Each rounded row can be off by less than one rial. Spread corrections
        // from the last automatic cheque backwards, keeping every cheque positive.
        for ($i = count($amounts) - 1; $delta && $i >= 0; --$i) {
            if ($delta < 0 && $amounts[$i] <= 1) {
                continue;
            }
            $adjustment = $delta > 0 ? 1 : -1;
            $amounts[$i] += $adjustment;
            $delta -= $adjustment;
        }
        if ($delta !== 0) {
            $this->fail('cheques', 'برای مبلغ باقیمانده، تعداد چک‌ها یا وزن آن‌ها را اصلاح کنید.');
        }

        return $amounts;
    }

    private function rials(mixed $value, string $field): int
    {
        $value = $this->normalize($value);
        if ($value === '') return 0;
        if (! preg_match('/^(?:[0-9]{1,15}|[0-9]{1,3}(?:,[0-9]{3}){1,4})$/D', $value)) {
            $this->fail($field, 'مبلغ را به ریال، بدون اعشار و با حداکثر ۱۵ رقم وارد کنید.');
        }

        return (int) str_replace(',', '', $value);
    }

    private function decimal(mixed $value, string $field): float
    {
        $text = $this->normalize($value);
        $isRate = $field === 'rate';
        $number = (float) $text;
        if (! preg_match('/^[0-9]{1,7}(?:\.[0-9]{1,4})?$/D', $text)
            || ($isRate ? $number > 100 : ($number <= 0 || $number > 1_000_000))) {
            $this->fail($field, $isRate
                ? 'درصد ماهانه باید بین صفر و صد و حداکثر چهار رقم اعشار باشد.'
                : 'وزن چک باید مثبت، حداکثر یک میلیون و با حداکثر چهار رقم اعشار باشد.');
        }

        return $number;
    }

    private function normalize(mixed $value): string
    {
        if (! is_int($value) && ! is_string($value) && ! is_float($value)) return 'invalid';

        return strtr(trim((string) $value), [
            '۰'=>'0', '۱'=>'1', '۲'=>'2', '۳'=>'3', '۴'=>'4', '۵'=>'5', '۶'=>'6', '۷'=>'7', '۸'=>'8', '۹'=>'9',
            '٠'=>'0', '١'=>'1', '٢'=>'2', '٣'=>'3', '٤'=>'4', '٥'=>'5', '٦'=>'6', '٧'=>'7', '٨'=>'8', '٩'=>'9',
            '٫'=>'.', '٬'=>',',
        ]);
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
