<?php

namespace Tests\Feature;

use App\Models\PreinvoiceOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class SalesWorkflowFinanceQueueScheduleTest extends TestCase
{
    use RefreshDatabase;

    private function renderRow(array $plan, int $total, array $history = [], bool $expired = false): string
    {
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        config(['sales_workflow.enabled' => true]);
        $order = (new PreinvoiceOrder)->forceFill([
            'id' => 17, 'uuid' => '09999', 'sales_stage' => 'finance', 'total_price' => $total,
            'sales_terms' => ['plan' => $plan], 'sales_history' => $history,
            'stock_frozen_until' => $expired ? now()->subMinute() : now()->addHour(),
            'finance_reservation_expired' => $expired,
        ]);
        $order->setRelation('creator', null)->setRelation('items', collect());

        return view('preinvoice.partials.finance-row', ['o' => $order, 'approvedSales' => true])->render();
    }

    public function test_finance_can_expand_the_exact_approved_cheques_in_agreement_order(): void
    {
        $html = $this->renderRow(['cash' => 2000, 'total' => 7500, 'cheques' => [
            ['amount' => 4500, 'due_date' => '1405/12/14'],
            ['amount' => 1000, 'due_date' => '1405/11/01'],
        ]], 7500);

        foreach (['۷,۵۰۰', '۲,۰۰۰', 'جمع ۲ فقره چک', '۵,۵۰۰', 'ریز سررسیدها', 'تطبیق و ثبت اسناد'] as $label) {
            $this->assertStringContainsString($label, $html);
        }
        $this->assertMatchesRegularExpression('/۱۴۰۵\/۱۲\/۱۴.*۴,۵۰۰.*۱۴۰۵\/۱۱\/۰۱.*۱,۰۰۰/su', $html);
        $this->assertSame(1, substr_count($html, '<details class="fq-sale-schedule">'));
    }

    public function test_full_and_partial_open_sales_separate_the_debt_from_the_expected_receipts(): void
    {
        $full = $this->renderRow([
            'open_account' => true, 'open_amount' => 7500,
            'cash' => 0, 'cheques' => [], 'total' => 7500,
        ], 7500);
        $this->assertStringContainsString('حساب‌باز · <bdi dir="ltr">۷,۵۰۰</bdi> ریال', $full);
        $this->assertStringContainsString('بدون دریافت', $full);
        $this->assertStringContainsString('بررسی حساب‌باز', $full);
        $this->assertStringNotContainsString('تطبیق و ثبت اسناد', $full);
        $this->assertStringNotContainsString('fq-sale-schedule', $full);

        $plan = ['open_account' => true, 'open_amount' => 3000, 'cash' => 2000, 'total' => 7500,
            'cheques' => [['amount' => 2500, 'due_date' => '1405/11/01']]];
        $mixed = $this->renderRow($plan, 7500);
        foreach (['حساب‌باز · <bdi dir="ltr">۳,۰۰۰</bdi> ریال', '۲,۰۰۰', '۲,۵۰۰', '۱۴۰۵/۱۱/۰۱', 'تطبیق و ثبت اسناد'] as $label) {
            $this->assertStringContainsString($label, $mixed);
        }
        $invalid = $this->renderRow(['open_amount' => 2999] + $plan, 7500);
        $this->assertStringContainsString('fq-sale-alert', $invalid);
        $this->assertStringNotContainsString('fq-sale-open', $invalid);
    }

    public function test_cash_only_and_unreconciled_rows_never_offer_a_misleading_schedule(): void
    {
        $cash = $this->renderRow(['cash' => 7500, 'total' => 7500, 'cheques' => []], 7500);
        $this->assertStringContainsString('بدون چک', $cash);
        $this->assertStringNotContainsString('fq-sale-schedule', $cash);
        foreach ([
            ['amount' => 5000, 'due_date' => '1405/11/01'],
            ['amount' => 5500, 'due_date' => '1405/12/31'],
        ] as $cheque) {
            $html = $this->renderRow(['cash' => 2000, 'total' => 7500, 'cheques' => [$cheque]], 7500);
            $this->assertStringContainsString('fq-sale-alert', $html);
            $this->assertStringNotContainsString('fq-sale-schedule', $html);
        }
    }

    public function test_finance_can_compare_the_latest_return_with_the_managers_reply_without_repeating_notes(): void
    {
        $plan = ['cash' => 7500, 'total' => 7500, 'cheques' => []];
        $history = [
            ['action' => 'برگشت به ثبت‌کننده', 'note' => 'اصلاح تعداد'],
            ['action' => 'تأیید مدیر فروش و ارسال به مالی', 'note' => 'اولین توافق'],
        ];
        $first = $this->renderRow($plan, 7500, $history);
        $this->assertStringNotContainsString('ارسال مجدد', $first);
        $this->assertStringNotContainsString('علت ارجاع قبلی', $first);

        $html = $this->renderRow($plan, 7500, [
            ...$history,
            ['action' => 'برگشت به مدیر فروش', 'note' => 'علت قدیمی'],
            ['action' => 'تأیید مدیر فروش و ارسال به مالی', 'note' => 'پاسخ قدیمی'],
            ['action' => 'برگشت به مدیر فروش', 'note' => 'مغایرت چک 2 <b>نمونه</b>'],
            ['action' => 'تأیید مدیر فروش و ارسال به مالی', 'note' => 'تغییر به نقدی'],
        ]);
        foreach (['ارسال مجدد', 'علت ارجاع قبلی', 'مغایرت چک ۲ &lt;b&gt;نمونه&lt;/b&gt;', 'پاسخ مدیر فروش', 'تغییر به نقدی'] as $label) {
            $this->assertSame(1, substr_count($html, $label), $label);
        }
        $this->assertStringNotContainsString('قدیمی', $html);
        $this->assertStringNotContainsString('اولین توافق', $html);
    }

    public function test_referral_opens_the_decision_section_without_posting_and_obeys_the_deadline(): void
    {
        $plan = ['cash' => 7500, 'total' => 7500, 'cheques' => []];
        $html = $this->renderRow($plan, 7500);
        $this->assertStringContainsString('method="get"', $html);
        $this->assertStringContainsString('formaction="'.route('sales-workflow.show', 17).'#finance-decision"', $html);
        $this->assertStringContainsString('ارجاع به مدیر فروش', $html);
        $this->assertStringNotContainsString('method="post"', $html);
        $this->assertSame(2, substr_count($html, 'data-disable-on-expire'));
        $expired = $this->renderRow($plan, 7500, expired: true);
        $this->assertSame(2, preg_match_all('/<button[^>]+\bdisabled\b/', $expired));
    }
}
