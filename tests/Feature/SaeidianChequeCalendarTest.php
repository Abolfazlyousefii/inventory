<?php

namespace Tests\Feature;

use App\Models\Cheque;
use App\Models\SaeidianChequeEntry;
use App\Models\User;
use App\Services\ChequeCoverage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SaeidianChequeCalendarTest extends TestCase
{
    use RefreshDatabase;

    private function finance(): User
    {
        $u = User::factory()->create();
        Role::findOrCreate('finance', 'web');
        $u->assignRole('finance');

        return $u;
    }

    public function test_cancelled_entries_only_appear_in_archive(): void
    {
        $u=$this->finance();
        foreach (['active','settled','cancelled'] as $status) {
            SaeidianChequeEntry::create(['kind'=>'promise','category'=>'salary','party'=>'archive-test-'.$status,'amount'=>1000,'status'=>$status,'effective_date'=>'2026-11-25','created_by'=>$u->id]);
        }
        $html=$this->actingAs($u)->get('/finance/saeidian-cheques?month=1405/09')->assertOk()->getContent();
        $day=explode('<dialog id="dayDetails"',$html)[1];
        $day=explode('</dialog>',$day)[0];
        $this->assertStringContainsString('archive-test-active',$day);
        $this->assertStringContainsString('archive-test-settled',$day);
        $this->assertStringNotContainsString('archive-test-cancelled',$day);
        $archive=explode('<dialog id="archiveDetails"',$html)[1];
        $archive=explode('</dialog>',$archive)[0];
        $this->assertStringContainsString('archive-test-cancelled',$archive);
        $this->assertStringNotContainsString('data-entry-day=',$archive);
        $this->assertStringNotContainsString('archive-test-active',$archive);
        $this->assertSame(3,SaeidianChequeEntry::count());
    }

    public function test_investor_commitment_can_be_created_edited_and_displayed_without_accounting_entries(): void
    {
        $this->actingAs($this->finance());
        $before=DB::table('customer_ledgers')->count();
        $this->post('/finance/saeidian-cheques',['kind'=>'promise','party'=>'تعهد سرمایه‌گذار','category'=>'investor','amount'=>700000,'effective_date'=>'1405/09/28'])->assertSessionHasNoErrors();
        $entry=SaeidianChequeEntry::where('category','investor')->firstOrFail();
        $this->assertSame('سرمایه‌گذار',$entry->categoryLabel());
        $this->put('/finance/saeidian-cheques/'.$entry->id,['party'=>'تعهد سرمایه‌گذار اصلاحی','category'=>'investor','amount'=>800000,'effective_date'=>'1405/09/28','reason'=>'اصلاح مبلغ تعهد','expected_version'=>1])->assertSessionHasNoErrors();
        $this->assertSame(800000,$entry->fresh()->amount);
        $this->get('/finance/saeidian-cheques?month=1405/09')->assertOk()->assertSee('سرمایه‌گذار')->assertSee('value="investor"',false);
        $this->assertSame($before,DB::table('customer_ledgers')->count());
    }

    public function test_construction_commitment_can_be_created_edited_and_displayed_without_accounting_entries(): void
    {
        $this->actingAs($this->finance());
        $before=DB::table('customer_ledgers')->count();
        $this->post('/finance/saeidian-cheques',['kind'=>'promise','party'=>'تعهد ساخت و ساز','category'=>'construction','amount'=>700000,'effective_date'=>'1405/09/28'])->assertSessionHasNoErrors();
        $entry=SaeidianChequeEntry::where('category','construction')->firstOrFail();
        $this->assertSame('ساخت و ساز',$entry->categoryLabel());
        $this->put('/finance/saeidian-cheques/'.$entry->id,['party'=>'تعهد ساخت و ساز اصلاحی','category'=>'construction','amount'=>800000,'effective_date'=>'1405/09/28','reason'=>'اصلاح مبلغ تعهد','expected_version'=>1])->assertSessionHasNoErrors();
        $this->assertSame(800000,$entry->fresh()->amount);
        $this->get('/finance/saeidian-cheques?month=1405/09')->assertOk()->assertSee('ساخت و ساز')->assertSee('value="construction"',false);
        $this->assertSame($before,DB::table('customer_ledgers')->count());
    }

    public function test_cheque_search_has_all_pages_and_filters_legacy_and_gregorian_dates(): void
    {
        $u=$this->finance();$this->actingAs($u);
        $invoice=DB::table('invoices')->insertGetId(['uuid'=>'search-cheques']);
        for($i=0;$i<43;$i++){
            $payment=DB::table('invoice_payments')->insertGetId(['invoice_id'=>$invoice,'method'=>'cheque','amount'=>200000000]);
            $c=Cheque::create(['invoice_payment_id'=>$payment,'amount'=>200000000,'customer_name'=>'مشتری جستجو','bank_name'=>'ملت','cheque_number'=>'SEARCH-'.$i,'status'=>'registered','due_date'=>$i===0?'1405-09-20':'2026-12-11']);
            if($i===42)SaeidianChequeEntry::create(['kind'=>'deposit','cheque_id'=>$c->id,'party'=>'مشتری جستجو','amount'=>$c->amount,'effective_date'=>'2026-12-11','created_by'=>$u->id]);
        }
        $url='/finance/saeidian-cheques?month=1405/09&dialog=deposit';
        $this->get($url)->assertOk()->assertViewHas('cheques',fn($p)=>$p->total()===42&&$p->count()===25);
        $this->get($url.'&cheque_page=2')->assertOk()->assertViewHas('cheques',fn($p)=>$p->count()===17)->assertSee('dialog=deposit',false);
        $this->get($url.'&include_deposited=1')->assertOk()->assertViewHas('cheques',fn($p)=>$p->total()===43);
        $this->get($url.'&cheque_from=۱۴۰۵/۰۹/۲۰&cheque_to=۱۴۰۵/۰۹/۲۰&filter_amount=۲۰۰٬۰۰۰٬۰۰۰')->assertOk()->assertViewHas('cheques',fn($p)=>$p->total()===42);
        $this->get($url.'&q=۱۴۰۵/۰۹/۲۰')->assertOk()->assertViewHas('cheques',fn($p)=>$p->total()===42);
        $this->get($url.'&q=ملت')->assertOk()->assertViewHas('cheques',fn($p)=>$p->total()===42);
        $this->get($url.'&cheque_from=1405/09/21')->assertOk()->assertViewHas('cheques',fn($p)=>$p->total()===0);
        $this->get($url.'&cheque_from=1405/09/21&cheque_to=1405/09/20')->assertSessionHasErrors('cheque_to');
        $this->get($url.'&filter_amount=1.5')->assertSessionHasErrors('filter_amount');
    }

    public function test_daily_coverage_never_carries_another_days_shortfall_or_funding(): void
    {
        $rows=collect([
            new SaeidianChequeEntry(['kind'=>'issued','amount'=>900,'effective_date'=>'2026-11-01']),
            new SaeidianChequeEntry(['kind'=>'deposit','amount'=>500,'effective_date'=>'2026-11-02']),
            new SaeidianChequeEntry(['kind'=>'issued','amount'=>200,'effective_date'=>'2026-11-03']),
            new SaeidianChequeEntry(['kind'=>'promise','amount'=>100,'effective_date'=>'2026-11-03']),
            new SaeidianChequeEntry(['kind'=>'deposit','amount'=>120,'effective_date'=>'2026-11-03']),
            new SaeidianChequeEntry(['kind'=>'deposit','status'=>'bounced','amount'=>1000,'effective_date'=>'2026-11-03']),
        ]);
        $coverage=new ChequeCoverage;
        $this->assertSame(['incoming'=>120,'outgoing'=>300,'funded'=>120,'shortfall'=>180,'surplus'=>0],$coverage->day($rows,'2026-11-03'));
        $this->assertSame(0,$coverage->day($rows,'2026-11-04')['shortfall']);
        $this->assertSame(500,$coverage->day($rows,'2026-11-02')['surplus']);
    }

    public function test_same_day_accepts_all_entry_kinds_and_supplier_commitment(): void
    {
        $u=$this->finance();$this->actingAs($u);
        $this->post('/finance/saeidian-cheques',['kind'=>'issued','party'=>'تأمین‌کننده','cheque_number'=>'SAME','amount'=>200,'effective_date'=>'1405/09/05'])->assertSessionHasNoErrors();
        $this->post('/finance/saeidian-cheques',['kind'=>'promise','category'=>'supplier','party'=>'تأمین‌کننده','amount'=>100,'effective_date'=>'1405/09/05'])->assertSessionHasNoErrors();
        $invoice=DB::table('invoices')->insertGetId(['uuid'=>'same-day-deposit']);
        $payment=DB::table('invoice_payments')->insertGetId(['invoice_id'=>$invoice,'method'=>'cheque','amount'=>120]);
        $cheque=Cheque::create(['invoice_payment_id'=>$payment,'amount'=>120,'customer_name'=>'مشتری','cheque_number'=>'SAME-IN','status'=>'registered','due_date'=>'2026-11-26']);
        $this->post('/finance/saeidian-cheques',['kind'=>'deposit','cheque_id'=>$cheque->id,'deposited_confirmation'=>1,'effective_date'=>'1405/09/05'])->assertSessionHasNoErrors();
        $this->assertSame(3,SaeidianChequeEntry::count());
        $payment2=DB::table('invoice_payments')->insertGetId(['invoice_id'=>$invoice,'method'=>'cheque','amount'=>500]);
        Cheque::create(['invoice_payment_id'=>$payment2,'amount'=>500,'customer_name'=>'قابل انتخاب','status'=>'registered','due_date'=>'2026-12-01']);
        $response=$this->get('/finance/saeidian-cheques?month=1405/09')->assertOk()->assertSee('data-day-jalali="1405/09/05"',false)->assertSee('data-day-create="depositDialog"',false)->assertDontSee('کسری تجمعی')->assertSee('تأمین‌کننده');
        if(getenv('SAEIDIAN_DAY_PREVIEW'))file_put_contents(base_path('tmp/saeidian-day-preview.html'),$response->getContent());
    }

    public function test_deposit_date_is_derived_from_due_date_even_without_or_with_a_different_submitted_date(): void
    {
        $u=$this->finance();$this->actingAs($u);
        foreach(['2026-12-01','1405-09-10'] as $i=>$due){
            $invoice=DB::table('invoices')->insertGetId(['uuid'=>'canonical-deposit-'.$i]);
            $payment=DB::table('invoice_payments')->insertGetId(['invoice_id'=>$invoice,'method'=>'cheque','amount'=>100]);
            $cheque=Cheque::create(['invoice_payment_id'=>$payment,'amount'=>100,'customer_name'=>'مشتری','status'=>'registered','due_date'=>$due]);
            $data=['kind'=>'deposit','cheque_id'=>$cheque->id,'deposited_confirmation'=>1];
            if($i===1)$data['effective_date']='1405/09/01';
            $this->post('/finance/saeidian-cheques',$data)->assertSessionHasNoErrors()->assertRedirect(route('finance.saeidian-cheques.index',['month'=>'1405/09']));
            $entry=SaeidianChequeEntry::where('cheque_id',$cheque->id)->sole();
            $this->assertSame('2026-12-01',$entry->effective_date->toDateString());
            $this->assertSame('2026-12-01',$entry->calendarDate());
            $this->assertSame($due,$cheque->fresh()->due_date->toDateString());
        }
    }

    public function test_settlement_is_audited_versioned_and_does_not_create_accounting_entries(): void
    {
        $u=$this->finance();$this->actingAs($u);$ledger=DB::table('customer_ledgers')->count();
        foreach(['issued','deposit','promise'] as $kind){
            $entry=SaeidianChequeEntry::create(['kind'=>$kind,'amount'=>100,'party'=>'تست','effective_date'=>'2026-11-26','created_by'=>$u->id]);
            $url='/finance/saeidian-cheques/'.$entry->id.'/status';
            $this->patch($url,['status'=>'settled','expected_status'=>'active','expected_version'=>1,'reason'=>'تأیید مدیر مالی'])->assertSessionHasNoErrors();
            $this->assertSame('settled',$entry->fresh()->status);$this->assertSame(2,$entry->fresh()->version);
            $this->patch($url,['status'=>'cancelled','expected_status'=>'settled','expected_version'=>2,'reason'=>'تغییر مجدد'])->assertSessionHasErrors('status');
            $this->assertDatabaseHas('activity_logs',['action'=>'saeidian_cheque.status_changed','subject_id'=>$entry->id]);
        }
        $this->assertSame($ledger,DB::table('customer_ledgers')->count());
    }

    public function test_cancel_removes_coverage_without_deleting_history_and_stale_requests_fail(): void
    {
        $u=$this->finance();$this->actingAs($u);
        $entry=SaeidianChequeEntry::create(['kind'=>'promise','amount'=>100,'party'=>'تست','effective_date'=>'2026-11-26','created_by'=>$u->id]);
        $data=['status'=>'cancelled','expected_status'=>'active','expected_version'=>1,'reason'=>'ثبت اشتباه بوده'];
        $this->patch('/finance/saeidian-cheques/'.$entry->id.'/status',$data)->assertSessionHasNoErrors();
        $this->assertSame(0,(new ChequeCoverage)->day(collect([$entry->fresh()]),'2026-11-26')['outgoing']);
        $this->assertSame(1,SaeidianChequeEntry::count());
        $this->patch('/finance/saeidian-cheques/'.$entry->id.'/status',$data)->assertSessionHasErrors('status');
        $this->assertSame(1,DB::table('activity_logs')->where('subject_id',$entry->id)->count());
    }

    public function test_edit_is_authorized_audited_and_optimistically_locked(): void
    {
        $u=$this->finance();$entry=SaeidianChequeEntry::create(['kind'=>'issued','amount'=>100,'party'=>'قبل','cheque_number'=>'A','effective_date'=>'2026-11-26','created_by'=>$u->id]);
        $data=['amount'=>200,'party'=>'بعد','cheque_number'=>'B','effective_date'=>'1405/09/06','reason'=>'اصلاح اشتباه ثبت','expected_version'=>1];$url='/finance/saeidian-cheques/'.$entry->id;
        $this->actingAs(User::factory()->create())->put($url,$data)->assertForbidden();
        $this->actingAs($u)->put($url,array_diff_key($data,['reason'=>1]))->assertSessionHasErrors('reason');
        $this->put($url,$data)->assertSessionHasNoErrors();
        $this->assertSame(200,$entry->fresh()->amount);$this->assertSame(2,$entry->fresh()->version);
        $this->assertSame('2026-11-27',$entry->fresh()->effective_date->toDateString());
        $this->put($url,$data)->assertSessionHasErrors('expected_version');
        $this->assertDatabaseHas('activity_logs',['action'=>'saeidian_cheque.updated','subject_id'=>$entry->id]);
        $this->getJson($url.'/history')->assertOk()->assertJsonPath('items.0.actor',$u->name)->assertJsonPath('items.0.reason','اصلاح اشتباه ثبت');
    }

    public function test_deposit_core_fields_cannot_be_edited_and_terminal_entries_are_locked(): void
    {
        $u=$this->finance();$this->actingAs($u);
        $entry=SaeidianChequeEntry::create(['kind'=>'deposit','amount'=>100,'party'=>'مشتری','effective_date'=>'2026-11-26','created_by'=>$u->id]);
        $url='/finance/saeidian-cheques/'.$entry->id;
        $this->put($url,['amount'=>999,'effective_date'=>'1405/09/01','party'=>'دیگر','notes'=>'یادداشت','reason'=>'اصلاح توضیحات','expected_version'=>1])->assertSessionHasErrors('entry');
        $this->put($url,['notes'=>'یادداشت','reason'=>'اصلاح توضیحات','expected_version'=>1])->assertSessionHasNoErrors();
        $this->assertSame(100,$entry->fresh()->amount);
        $entry->update(['status'=>'settled']);
        $this->put($url,['notes'=>'دوباره','reason'=>'اصلاح توضیحات','expected_version'=>2])->assertSessionHasErrors('entry');
    }

    public function test_exports_use_inclusive_jalali_dates_and_are_restricted(): void
    {
        $u=$this->finance();
        foreach(['2026-11-25','2026-11-26','2026-11-27','2026-11-28'] as $i=>$date)SaeidianChequeEntry::create(['kind'=>'issued','party'=>'طرف '.$i,'cheque_number'=>'N'.$i,'amount'=>100,'effective_date'=>$date,'created_by'=>$u->id]);
        $url='/finance/saeidian-cheques/export?from=1405/09/05&to=1405/09/06';
        $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
        $response=$this->actingAs($u)->get($url)->assertOk();$csv=$response->streamedContent();
        $this->assertStringContainsString('طرف 1',$csv);$this->assertStringContainsString('طرف 2',$csv);$this->assertStringNotContainsString('طرف 0',$csv);$this->assertStringNotContainsString('طرف 3',$csv);
        $this->get($url.'&format=print')->assertOk()->assertSee('طرف 1')->assertSee('طرف 2')->assertDontSee('طرف 0');
        $this->get('/finance/saeidian-cheques/export?from=1405/09/06&to=1405/09/05')->assertSessionHasErrors('to');
    }

    public function test_export_projects_deposits_by_due_date_and_escapes_spreadsheet_formulas(): void
    {
        $u=$this->finance();$this->actingAs($u);
        $invoice=DB::table('invoices')->insertGetId(['uuid'=>'export-due']);
        $payment=DB::table('invoice_payments')->insertGetId(['invoice_id'=>$invoice,'method'=>'cheque','amount'=>300]);
        $cheque=Cheque::create(['invoice_payment_id'=>$payment,'amount'=>300,'status'=>'registered','due_date'=>'1405-09-10']);
        SaeidianChequeEntry::create(['kind'=>'deposit','cheque_id'=>$cheque->id,'party'=>'=FORMULA()','amount'=>300,'effective_date'=>'2026-11-15','created_by'=>$u->id]);
        SaeidianChequeEntry::create(['kind'=>'promise','party'=>'لغو آزمایشی','amount'=>999,'effective_date'=>'2026-12-01','status'=>'cancelled','created_by'=>$u->id]);
        $url='/finance/saeidian-cheques/export?from=1405/09/10&to=1405/09/10';
        $csv=$this->get($url.'&kind=deposit')->assertOk()->streamedContent();
        $this->assertStringContainsString("'=FORMULA()",$csv);$this->assertStringContainsString('1405/09/10',$csv);$this->assertStringNotContainsString('لغو آزمایشی',$csv);
        $this->get($url.'&format=print')->assertOk()->assertViewHas('totals',fn($totals)=>$totals['deposit']===300&&$totals['promise']===0);
        $this->actingAs(User::factory()->create())->getJson('/finance/saeidian-cheques/1/history')->assertForbidden();
    }

    public function test_audit_failure_rolls_back_status_and_version(): void
    {
        $u=$this->finance();$this->actingAs($u);$entry=SaeidianChequeEntry::create(['kind'=>'issued','party'=>'تست','amount'=>100,'effective_date'=>'2026-11-26','created_by'=>$u->id]);
        \Illuminate\Support\Facades\Event::listen('eloquent.creating: App\Models\ActivityLog',function(){throw new \RuntimeException('audit unavailable');});
        $this->withoutExceptionHandling();
        try{$this->patch('/finance/saeidian-cheques/'.$entry->id.'/status',['status'=>'settled','expected_status'=>'active','expected_version'=>1,'reason'=>'تست تراکنش']);$this->fail('Audit failure must abort the transaction');}
        catch(\RuntimeException $exception){$this->assertSame('audit unavailable',$exception->getMessage());}
        $this->assertSame('active',$entry->fresh()->status);$this->assertSame(1,$entry->fresh()->version);
    }

    public function test_access_is_restricted(): void
    {
        $this->get('/finance/saeidian-cheques')->assertRedirect('/login');
        $this->actingAs(User::factory()->create())->get('/finance/saeidian-cheques')->assertForbidden();
    }

    public function test_issued_entry_and_jalali_validation(): void
    {
        $this->actingAs($this->finance())->post('/finance/saeidian-cheques', ['kind' => 'issued', 'party' => 'گیرنده', 'cheque_number' => '123', 'amount' => '1,000', 'effective_date' => '1405/08/24'])->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'چک در تقویم مالی آریا ثبت شد؛ گردش مالی مشتری تغییر نکرد.');
        $this->assertDatabaseHas('saeidian_cheque_entries', ['kind' => 'issued', 'amount' => 1000, 'effective_date' => '2026-11-15 00:00:00']);
        $this->post('/finance/saeidian-cheques', ['kind' => 'issued', 'party' => 'x', 'cheque_number' => '2', 'amount' => 100, 'effective_date' => '1405/13/44'])->assertSessionHasErrors('effective_date');
        $this->get('/finance/saeidian-cheques?month=1405/08')->assertOk()->assertSee('تقویم مالی آریا');
    }

    public function test_deposit_uses_original_amount_and_cannot_repeat_or_touch_customer_ledger(): void
    {
        $u = $this->finance();
        $invoice = DB::table('invoices')->insertGetId(['uuid' => 'test-cheque']);
        $payment = DB::table('invoice_payments')->insertGetId(['invoice_id' => $invoice, 'method' => 'cheque', 'amount' => 4500]);
        $c = new Cheque;
        $c->forceFill(['invoice_payment_id' => $payment, 'amount' => 4500, 'customer_name' => 'مشتری', 'cheque_number' => '456', 'status' => 'registered', 'due_date' => '1405-07-01']);
        $c->save();
        $this->actingAs($u)->get('/finance/saeidian-cheques')->assertOk();
        $before = DB::table('customer_ledgers')->count();
        $data = ['deposited_confirmation' => '1', 'kind' => 'deposit', 'cheque_id' => $c->id, 'effective_date' => '1405/08/24', 'amount' => 1];
        $this->actingAs($u)->post('/finance/saeidian-cheques', $data)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('saeidian_cheque_entries', ['cheque_id' => $c->id, 'amount' => 4500]);
        $this->post('/finance/saeidian-cheques', $data)->assertSessionHasErrors('cheque_id');
        $this->assertSame($before, DB::table('customer_ledgers')->count());
        $this->assertSame('registered', $c->fresh()->status);
    }

    public function test_coverage_carries_prior_month_and_ignores_future_funding(): void
    {
        $rows = collect([new SaeidianChequeEntry(['kind' => 'deposit', 'amount' => 100, 'effective_date' => '2026-10-01']), new SaeidianChequeEntry(['kind' => 'issued', 'amount' => 150, 'effective_date' => '2026-11-10']), new SaeidianChequeEntry(['kind' => 'deposit', 'amount' => 80, 'effective_date' => '2026-11-20'])]);
        $s = new ChequeCoverage;
        $this->assertSame(50, $s->balance($rows, '2026-11-10')['shortfall']);
        $this->assertSame(30, $s->balance($rows, '2026-11-20')['balance']);
    }

    public function test_promises_are_planning_only_and_include_salary_category(): void
    {
        $this->actingAs($this->finance());
        $before=DB::table('customer_ledgers')->count();
        $this->post('/finance/saeidian-cheques',['kind'=>'promise','party'=>'حقوق آذر','category'=>'salary','amount'=>700000,'effective_date'=>'1405/09/28'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('saeidian_cheque_entries',['kind'=>'promise','category'=>'salary','amount'=>700000]);
        $this->assertSame($before,DB::table('customer_ledgers')->count());
    }

    public function test_coverage_uses_due_date_without_rewriting_the_deposit_date(): void
    {
        $u=$this->finance();
        $invoice=DB::table('invoices')->insertGetId(['uuid'=>'due-date-qa']);
        $payment=DB::table('invoice_payments')->insertGetId(['invoice_id'=>$invoice,'method'=>'cheque','amount'=>4500]);
        $cheque=Cheque::create(['invoice_payment_id'=>$payment,'amount'=>4500,'customer_name'=>'تست','cheque_number'=>'DUE','status'=>'registered','due_date'=>'1405-09-10']);
        $entry=SaeidianChequeEntry::create(['kind'=>'deposit','cheque_id'=>$cheque->id,'amount'=>4500,'effective_date'=>'2026-11-15','party'=>'تست','created_by'=>$u->id]);
        $coverage=new ChequeCoverage;
        $this->assertSame(0,$coverage->balance(collect([$entry]),'2026-11-21')['incoming']);
        $this->assertSame(4500,$coverage->balance(collect([$entry]),'2026-12-01')['incoming']);
        $this->actingAs($u)->get('/finance/saeidian-cheques?month=1405/09')->assertOk()->assertViewHas('monthly',fn($rows)=>$rows->contains('id',$entry->id));
        $this->assertSame('2026-11-15',$entry->fresh()->effective_date->toDateString());
    }

    public function test_bounced_outgoing_remains_liability_but_bounced_incoming_is_excluded(): void
    {
        $rows=collect([new SaeidianChequeEntry(['kind'=>'issued','status'=>'bounced','amount'=>150,'effective_date'=>'2026-11-10']),new SaeidianChequeEntry(['kind'=>'promise','category'=>'insurance','amount'=>50,'effective_date'=>'2026-11-10']),new SaeidianChequeEntry(['kind'=>'deposit','status'=>'bounced','amount'=>100,'effective_date'=>'2026-11-10'])]);
        $this->assertSame(200,(new ChequeCoverage)->balance($rows,'2026-11-10')['shortfall']);
    }

    public function test_bounce_is_authorized_audited_and_requires_reason_and_current_version(): void
    {
        $u=$this->finance();$entry=SaeidianChequeEntry::create(['kind'=>'issued','party'=>'تست','cheque_number'=>'BOUNCE','amount'=>100,'effective_date'=>'2026-11-10','created_by'=>$u->id]);
        $url='/finance/saeidian-cheques/'.$entry->id.'/status';
        $this->actingAs(User::factory()->create())->patch($url,['status'=>'bounced','reason'=>'تست','expected_version'=>1,'expected_status'=>'active'])->assertForbidden();
        $this->actingAs($u)->patch($url,['status'=>'bounced','expected_version'=>1,'expected_status'=>'active'])->assertSessionHasErrors('reason');
        $this->patch($url,['status'=>'bounced','reason'=>'عدم پرداخت بانک','expected_version'=>1,'expected_status'=>'active'])->assertSessionHasNoErrors();
        $this->assertSame('bounced',$entry->fresh()->status);
        $this->assertDatabaseHas('activity_logs',['action'=>'saeidian_cheque.status_changed','subject_id'=>$entry->id]);
        $this->patch($url,['status'=>'active','reason'=>'بررسی مجدد','expected_version'=>1,'expected_status'=>'active'])->assertSessionHasErrors('status');
    }

    public function test_retries_cannot_duplicate_a_promise_and_invalid_category_is_rejected(): void
    {
        $this->actingAs($this->finance());
        $data=['kind'=>'promise','party'=>'بیمه','category'=>'insurance','amount'=>100,'effective_date'=>'1405/09/05','submission_token'=>(string)\Illuminate\Support\Str::uuid()];
        $this->post('/finance/saeidian-cheques',$data)->assertSessionHasNoErrors();
        $this->post('/finance/saeidian-cheques',$data)->assertSessionHasErrors('submission_token');
        $this->assertSame(1,SaeidianChequeEntry::count());
        $data['submission_token']=(string)\Illuminate\Support\Str::uuid();$data['category']='invalid';
        $this->post('/finance/saeidian-cheques',$data)->assertSessionHasErrors('category');
    }
    public function test_new_layout_is_rendered_for_ajax_month_changes_and_contains_native_details_popup(): void
    {
        $this->actingAs($this->finance())->get('/finance/saeidian-cheques?month=1405/09',['X-Requested-With'=>'XMLHttpRequest'])
            ->assertOk()->assertSee('خلاصه ماه')->assertSee('ثبت تعهد')->assertSee('<dialog id="dayDetails"',false)->assertSee('ماه قبل');
    }

    public function test_source_bounced_cheque_cannot_be_restored_by_the_planning_report(): void
    {
        $u=$this->finance();
        $invoice=DB::table('invoices')->insertGetId(['uuid'=>'source-bounce-qa']);
        $payment=DB::table('invoice_payments')->insertGetId(['invoice_id'=>$invoice,'method'=>'cheque','amount'=>4500]);
        $cheque=Cheque::create(['invoice_payment_id'=>$payment,'amount'=>4500,'customer_name'=>'تست','cheque_number'=>'SOURCE','status'=>'bounced','due_date'=>'2026-11-20']);
        $entry=SaeidianChequeEntry::create(['kind'=>'deposit','cheque_id'=>$cheque->id,'amount'=>4500,'status'=>'bounced','effective_date'=>'2026-11-15','party'=>'تست','created_by'=>$u->id]);
        $this->actingAs($u)->patch('/finance/saeidian-cheques/'.$entry->id.'/status',['status'=>'active','expected_version'=>1,'expected_status'=>'bounced','reason'=>'بررسی مجدد'])->assertSessionHasErrors('status');
        $this->assertSame('bounced',$entry->fresh()->status);
        $this->assertSame('bounced',$cheque->fresh()->status);
        $this->assertSame(0,(new ChequeCoverage)->balance(collect([$entry]),'2026-11-30')['incoming']);
    }

    public function test_management_page_with_entries_and_legacy_dates_renders(): void
    {
        $this->withoutVite();
        $u=$this->finance();
        foreach ([['issued',null,'نمونه چک تأمین‌کننده',180000000,'active'],['promise','salary','حقوق کارکنان',90000000,'active'],['promise','insurance','بیمه کارکنان',30000000,'active'],['issued',null,'نمونه چک برگشتی',20000000,'bounced']] as [$kind,$category,$party,$amount,$status]) {
            SaeidianChequeEntry::create(['kind'=>$kind,'category'=>$category,'party'=>$party,'amount'=>$amount,'status'=>$status,'cheque_number'=>$kind==='issued'?'123456':null,'effective_date'=>'2026-11-20','created_by'=>$u->id]);
        }
        $response=$this->actingAs($u)->get('/finance/saeidian-cheques?month=1405/08')->assertOk()->assertSee('حقوق کارکنان')->assertSee('بیمه کارکنان')->assertSee('برگشتی');
        if(getenv('SAEIDIAN_PREVIEW')) file_put_contents(base_path('tmp/saeidian-management-preview.html'),$response->getContent());
    }
}

