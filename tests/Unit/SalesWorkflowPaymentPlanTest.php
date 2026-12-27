<?php

namespace Tests\Unit;

use App\Services\Finance\PaymentScenarioCalculator;
use App\Services\Finance\PaymentScheduleCalculator;
use App\Services\SalesWorkflow\PaymentPlan;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class SalesWorkflowPaymentPlanTest extends TestCase
{
    private const BASE = '2026-12-20'; // 1405/09/29
    private const D30 = '1405/10/29';
    private const D60 = '1405/11/29';

    public function test_open_credit_rate_only_prices_the_known_cheque_regardless_of_the_uncovered_amount(): void
    {
        $service = new PaymentPlan;
        $input = [
            'open_account' => '1', 'cash' => '۳۰٬۰۰۰٬۰۰۰',
            'cheques' => [['due_date' => self::D30, 'amount' => '۲۰٬۶۰۰٬۰۰۰']],
        ];
        $zero = $service->calculate(90_000_000, $input, self::BASE);
        $this->assertSame(0.0, $zero['rate']);
        $this->assertSame(0, $zero['increase']);
        $this->assertSame(39_400_000, $zero['open_amount']);

        foreach ([90_000_000, 120_000_000] as $net) {
            $plan = $service->calculate($net, $input + ['rate' => '۳'], self::BASE);
            $this->assertSame(600_000, $plan['increase']);
            $this->assertSame(20_600_000, $plan['cheques'][0]['amount']);
            $this->assertSame($net - 50_000_000, $plan['open_amount']);
            $this->assertSame($net + 600_000, $plan['total']);
        }
    }

    #[DataProvider('invalidOpenCredit')]
    public function test_open_credit_cannot_invent_receipts_or_charge_interest_on_uncovered_debt(array $input, string $field): void
    {
        try {
            (new PaymentPlan)->calculate(90_000_000, ['open_account' => true] + $input, self::BASE);
            $this->fail('Invalid open-account terms were accepted.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
        }
    }

    public static function invalidOpenCredit(): iterable
    {
        yield 'interest without cheque' => [['rate' => 3, 'cash' => 1_000_000], 'rate'];
        yield 'automatic cheque' => [['cheques' => [['due_date' => self::D30]]], 'cheques.0.amount'];
        yield 'undated cheque' => [['cheques' => [['amount' => 20_600_000]]], 'cheques.0.due_date'];
        yield 'automatic cash' => [['auto_cash' => 1], 'open_account'];
        yield 'no remaining balance' => [['cash' => 90_000_000], 'open_account'];
        yield 'cash and cheque exceed invoice' => [[
            'cash' => 80_000_000, 'cheques' => [['due_date' => self::D30, 'amount' => 11_000_000]],
        ], 'open_account'];
    }

    public function test_three_percent_over_sixty_days_on_six_million_toman_after_cash(): void
    {
        $plan = (new PaymentPlan)->calculate(90_000_000, [
            'cash' => '۳۰٬۰۰۰٬۰۰۰', 'rate' => '۳٫۰',
            'cheques' => [['due_date' => '۱۴۰۵/۱۱/۲۹', 'amount' => '']],
        ], self::BASE);

        $this->assertSame(90_000_000, $plan['net']);
        $this->assertSame(30_000_000, $plan['cash']);
        $this->assertSame(3.0, $plan['rate']);
        $this->assertSame(3_654_000, $plan['increase']);
        $this->assertSame(93_654_000, $plan['total']);
        $this->assertSame([[
            'due_date' => self::D60, 'amount' => 63_654_000, 'day' => 60, 'weight' => 1.0, 'fixed' => false,
        ]], $plan['cheques']);
    }

    public function test_mixed_schedule_preserves_order_and_allocates_only_remaining_principal(): void
    {
        $plan = (new PaymentPlan)->calculate(90_000_000, [
            'cash' => 30_000_000, 'rate' => 3,
            'cheques' => [
                ['due_date' => self::D60, 'amount' => 0, 'weight' => 2],
                ['due_date' => self::D30, 'amount' => 30_900_000],
                ['due_date' => self::D30],
            ],
        ], self::BASE);

        $this->assertSame([21_218_000, 30_900_000, 10_300_000], array_column($plan['cheques'], 'amount'));
        $this->assertSame([false, true, false], array_column($plan['cheques'], 'fixed'));
        $this->assertSame(92_418_000, $plan['total']);
        $this->assertSame(2_418_000, $plan['increase']);
    }

    public function test_cash_only_and_fixed_cheques_can_cover_the_contract_exactly(): void
    {
        $service = new PaymentPlan;
        $cash = $service->calculate(90_000_000, ['cash' => 90_000_000, 'rate' => 3], self::BASE);
        $this->assertSame(90_000_000, $cash['total']);
        $this->assertSame(0, $cash['increase']);
        $this->assertSame([], $cash['cheques']);
        $fixed = $service->calculate(90_000_000, [
            'cash' => 30_000_000, 'rate' => 3,
            'cheques' => [['due_date' => self::D60, 'amount' => 63_654_000]],
        ], self::BASE);
        $this->assertSame(93_654_000, $fixed['total']);
        $this->assertTrue($fixed['cheques'][0]['fixed']);
    }

    #[DataProvider('calculatorScenarios')]
    public function test_multiple_automatic_cheques_match_the_existing_calculator_including_its_rounding(
        int $net, float $rate, array $weights
    ): void
    {
        $reference = (new PaymentScheduleCalculator)->calculate($net, $rate / 100, [], [
            ['day'=>0, 'weight'=>$weights[0]],
            ['day'=>30, 'weight'=>$weights[1]],
            ['day'=>60, 'weight'=>$weights[2]],
        ]);
        $plan = (new PaymentPlan)->calculate($net, [
            'cash' => 0, 'rate' => $rate, 'cheques' => [
                ['due_date' => '1405-9-29', 'weight' => $weights[0]],
                ['due_date' => self::D30, 'weight' => $weights[1]],
                ['due_date' => self::D60, 'weight' => $weights[2]],
            ],
        ], self::BASE);
        $this->assertSame(array_column($reference['flexible_payments'], 'amount_rial'), array_column($plan['cheques'], 'amount'));
        $this->assertSame($reference['total_nominal_rial'], $plan['total']);
        $this->assertSame($reference['nominal_increase_rial'], $plan['increase']);
        $this->assertSame('1405/09/29', $plan['cheques'][0]['due_date']);
        $this->assertSame(0, $plan['cheques'][0]['day']);
    }

    public static function calculatorScenarios(): iterable
    {
        yield 'fractional weights' => [90_000_001, 3.125, [1, 2.5, 0.75]];
        yield 'different weights' => [124_345_311, 7.5, [3, 5, 1]];
    }

    #[DataProvider('fixedCashScenarios')]
    public function test_automatic_and_manual_cash_both_match_the_standalone_reverse_quote(int $price, int $known, int $expected): void
    {
        $reference = (new PaymentScenarioCalculator(new PaymentScheduleCalculator))->calculate(
            'cash_needed', $price, 0.03, [['day' => 30, 'amount_rial' => $known]],
        );
        $this->assertSame($expected, $reference['calculated_cash_rial']);
        $input = ['rate' => '۳', 'cheques' => [['due_date' => self::D30, 'amount' => $known]]];
        $service = new PaymentPlan;
        $plan = $service->calculate($price, $input + ['auto_cash' => '1', 'cash' => 123], self::BASE);
        $this->assertSame($expected, $plan['cash']);
        $this->assertSame($reference['total_nominal_rial'], $plan['total']);
        $this->assertSame($reference['nominal_increase_rial'], $plan['increase']);
        $this->assertSame($known, $plan['cheques'][0]['amount']);
        $this->assertSame($plan, $service->calculate($price, $input + ['cash' => $expected], self::BASE));

        foreach ([$expected + 1, $expected - 1] as $incorrect) {
            if ($incorrect < 0) {
                continue;
            }
            try {
                $service->calculate($price, $input + ['cash' => $incorrect], self::BASE);
                $this->fail('A one-rial difference in cash must be rejected.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('cheques', $e->errors());
                $this->assertStringContainsString('مبلغ نقدی باید '.number_format($expected).' ریال باشد', $e->errors()['cheques'][0]);
            }
        }
    }

    public static function fixedCashScenarios(): iterable
    {
        yield 'round down' => [53_000_000, 20_000_000, 33_582_524];
        yield 'round up' => [53_000_000, 20_000_010, 33_582_515];
        yield 'no cash needed' => [53_000_000, 54_590_000, 0];
    }

    #[DataProvider('zeroFeeScenarios')]
    public function test_only_automatic_cheques_absorb_rounding_when_no_fee_is_due(int $principal, array $expected): void
    {
        $service = new PaymentPlan;
        $plan = $service->calculate($principal + 100, [
            'cash' => 40, 'rate' => 0,
            'cheques' => [['due_date' => self::D30], ['due_date' => self::D60, 'amount' => 60], ['due_date' => self::D30], ['due_date' => self::D60]],
        ], self::BASE);
        $this->assertSame([$expected[0], 60, $expected[1], $expected[2]], array_column($plan['cheques'], 'amount'));
        $this->assertSame($principal + 100, $plan['total']);
        $this->assertSame(0, $plan['increase']);
        $this->assertSame($plan['total'], $plan['cash'] + array_sum(array_column($plan['cheques'], 'amount')));
    }

    public static function zeroFeeScenarios(): iterable
    {
        yield 'indivisible rials' => [1_000, [333, 333, 334]];
        yield 'round down' => [55_000_000, [18_333_333, 18_333_333, 18_333_334]];
        yield 'round up' => [53_000_000, [17_666_667, 17_666_667, 17_666_666]];
    }

    public function test_remainder_corrections_keep_forty_cheques_balanced_without_repricing_standalone_results(): void
    {
        $reference = (new PaymentScheduleCalculator)->calculate(
            1_020, 0, [], array_fill(0, 40, ['day' => 30, 'weight' => 1]),
        );
        $this->assertSame(1_040, $reference['total_nominal_rial']);
        $plan = (new PaymentPlan)->calculate(1_020, [
            'rate' => 0, 'cheques' => array_fill(0, 40, ['due_date' => self::D30]),
        ], self::BASE);
        $this->assertSame(1_020, $plan['total']);
        $this->assertSame(0, $plan['increase']);
        $this->assertEquals([25 => 20, 26 => 20], array_count_values(array_column($plan['cheques'], 'amount')));
    }

    public function test_multiple_known_cheques_can_require_zero_or_positive_cash_without_a_fee(): void
    {
        $input = ['auto_cash' => 1, 'rate' => 0, 'cheques' => [
            ['due_date' => self::D30, 'amount' => 30_000_000],
            ['due_date' => self::D60, 'amount' => 20_000_000],
        ]];
        $plan = new PaymentPlan;
        $this->assertSame(0, $plan->calculate(50_000_000, $input, self::BASE)['cash']);
        $this->assertSame(1, $plan->calculate(50_000_001, $input, self::BASE)['cash']);
    }

    #[DataProvider('invalidPlans')]
    public function test_invalid_inputs_are_rejected_with_persian_field_errors(
        array $input, string $field, string $text = '', string $base = self::BASE, int $net = 90_000_000
    ): void {
        try {
            (new PaymentPlan)->calculate($net, $input, $base);
            $this->fail('Invalid plan was accepted.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
            $message = $e->errors()[$field][0];
            $this->assertMatchesRegularExpression('/[آ-ی]/u', $message);
            if ($text !== '') $this->assertStringContainsString($text, $message);
        }
    }

    public static function invalidPlans(): iterable
    {
        $check = ['due_date'=>self::D30];
        $auto = ['auto_cash'=>true, 'rate'=>3];
        yield 'automatic cash needs a cheque' => [$auto, 'cheques'];
        yield 'automatic cash needs an explicit rate' => [['auto_cash'=>1, 'cheques'=>[$check+['amount'=>500]]], 'rate'];
        yield 'automatic cash needs positive known amounts' => [$auto+['cheques'=>[$check+['amount'=>0]]], 'cheques.0.amount'];
        yield 'automatic cash forbids unknown amounts' => [$auto+['cheques'=>[$check+['amount'=>500], $check]], 'cheques.1.amount'];
        yield 'automatic cash needs a date' => [$auto+['cheques'=>[['amount'=>500]]], 'cheques.0.due_date'];
        yield 'automatic cash rejects excess cheque value' => [$auto+['cheques'=>[$check+['amount'=>92_700_002]]], 'cheques'];
        yield 'invalid auto cash flag' => [['auto_cash'=>'maybe'], 'auto_cash'];
        yield 'cash short' => [['cash'=>89_000_000], 'cash', '1,000,000'];
        yield 'cash excess' => [['cash'=>90_000_001], 'cash'];
        yield 'cash negative' => [['cash'=>-1], 'cash'];
        yield 'cash malformed' => [['cash'=>'9,000,00'], 'cash'];
        yield 'rate negative' => [['rate'=>-3], 'rate'];
        yield 'rate excess' => [['rate'=>101], 'rate'];
        yield 'rate non-finite' => [['rate'=>INF], 'rate'];
        yield 'rate boolean' => [['rate'=>true], 'rate'];
        yield 'base day' => [[], 'base_date', '', '2026-02-29'];
        yield 'zero net' => [[], 'net', '', self::BASE, 0];
        yield 'invalid month' => [['cheques'=>[['due_date'=>'1405/13/01']]], 'cheques.0.due_date'];
        yield 'invalid Esfand' => [['cheques'=>[['due_date'=>'1405/12/30']]], 'cheques.0.due_date'];
        yield 'before base' => [['cheques'=>[['due_date'=>'1405/09/28']]], 'cheques.0.due_date'];
        yield 'far future' => [['cheques'=>[['due_date'=>'1420/01/01']]], 'cheques.0.due_date'];
        yield 'bad fields' => [['cheques'=>[1]], 'cheques.0.due_date'];
        yield 'invalid list' => [['cheques'=>'bad'], 'cheques'];
        yield 'zero weight' => [['cheques'=>[$check+['weight'=>0]]], 'cheques.0.weight'];
        yield 'fractional money' => [['cheques'=>[$check+['amount'=>2.3]]], 'cheques.0.amount'];
        yield 'negative money' => [['cheques'=>[$check+['amount'=>-2]]], 'cheques.0.amount'];
        yield 'extra cheque' => [['cash'=>90_000_000,'cheques'=>[$check]], 'cheques.0.amount'];
        yield 'fixed short' => [['rate'=>3,'cheques'=>[$check+['amount'=>91_670_000]]], 'cheques', '1,000,000'];
        yield 'fixed excess' => [['rate'=>3,'cheques'=>[$check+['amount'=>93_730_000]]], 'cheques', '1,000,000'];
        yield 'fraction of rial short' => [['rate'=>3,'cheques'=>[$check+['amount'=>92_699_999]]], 'cheques', 'کمتر از یک ریال'];
    }
}
