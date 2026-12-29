<?php

use App\Models\{Customer, CustomerLedger, User};
use App\Services\{InvoiceChequeSettlement, ReceivedChequeCollection};
use App\Support\{AccountStatementAccess, PageAccessCatalog, PermissionCatalog, SalesWorkflow};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\{Spreadsheet, Writer\Xlsx};
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutVite();
    $this->actor = User::factory()->create(['is_active'=>true, 'can_access_erp'=>true]);
    $this->actor->assignRole(Role::findOrCreate('Admin', 'web'));
    $this->actingAs($this->actor);
    config([
        'sales_workflow.enabled' => true, 'sales_workflow.separate_queues' => false,
        'sensitive_access' => ['enabled'=>true, 'finance'=>[], 'bank'=>[], 'staff'=>[]],
    ]);
});

it('caps broad role and direct grants before Gate, page and action shortcuts', function () {
    $this->actor->permissions()->attach(DB::table('permissions')->whereIn('key',
        ['page.roles','account_statements.adjust','settings.edit','payments.create'])->pluck('id'));
    foreach (['page.roles', 'page.users', 'users.sync', 'permissions.edit', 'roles.view',
        'account_statements.adjust', 'payments.create', 'cheques.create'] as $ability) {
        expect($this->actor->hasPermission($ability), $ability)->toBeFalse()
            ->and(PermissionCatalog::userHasPermission($this->actor, $ability))->toBeFalse()
            ->and($this->actor->can($ability))->toBeFalse();
    }
    expect(InvoiceChequeSettlement::canManage($this->actor))->toBeFalse()
        ->and(ReceivedChequeCollection::permitted($this->actor))->toBeFalse()
        ->and(SalesWorkflow::canReview($this->actor, 'manager'))->toBeTrue()
        ->and(SalesWorkflow::canReview($this->actor, 'finance'))->toBeTrue();
    foreach (['preinvoice.create','warehouse.shipping.customer-print','vouchers.sales.queue.start-collection',
        'warehouse.shipping.ship','account-statements.show','finance.cheques.index','admin.cny-pricing.index'] as $route) {
        expect(PageAccessCatalog::userCanRoute($this->actor, $route), $route)->toBeTrue();
    }
});

it('blocks administrative requests even when an Admin uses the URL directly', function () {
    $this->getJson(route('users.index', ['draw'=>1]))->assertForbidden();
    $this->postJson(route('users.sync'))->assertForbidden();
    $this->getJson(route('admin.roles.index'))->assertForbidden();
    $this->postJson(route('admin.roles.store'))->assertForbidden();
    $this->getJson(route('admin.permissions.index'))->assertForbidden();
    $this->putJson(route('admin.permissions.update', $this->actor))->assertForbidden();
    $this->putJson(route('admin.personnel.organization.update', $this->actor))->assertForbidden();
    $this->getJson(route('admin.invoice-payment-settings.edit'))->assertForbidden();
    $this->putJson(route('admin.invoice-payment-settings.update'))->assertForbidden();
});

it('keeps customer balances readable and prevents all manual postings including direct URLs', function () {
    $customer = Customer::factory()->create(['opening_balance'=>72000]);
    $count = CustomerLedger::count();
    $this->get(route('account-statements.show', $customer))->assertOk()->assertSee('فقط مشاهده')
        ->assertDontSee('id="openPaymentModalBtn"', false)->assertDontSee('id="balanceAdjustmentModal"', false)
        ->assertDontSee('id="financialDocumentModal"', false)->assertDontSee(route('users.index'), false)
        ->assertDontSee(route('admin.invoice-payment-settings.edit'), false);
    foreach (['payments','adjustments','financial-documents','personnel-link'] as $action) {
        $this->postJson(route("account-statements.$action.store", $customer), ['amount'=>2000])->assertForbidden();
    }
    $this->postJson(route('persons.supplier-transactions.store','supplier-1'))->assertForbidden();
    $this->postJson(route('invoices.payments.store','TEST'))->assertForbidden();
    expect($customer->fresh()->opening_balance)->toEqual(72000)->and(CustomerLedger::count())->toBe($count);
});

it('protects the calendar separately from access to viewing and printing it', function () {
    $this->get(route('finance.saeidian-cheques.index', ['dialog'=>'deposit']))->assertOk()
        ->assertDontSee('data-open="depositDialog"', false)->assertDontSee('data-day-create="issuedDialog"', false)
        ->assertSee('چاپ تقویم');
    $this->postJson(route('finance.saeidian-cheques.store'))->assertForbidden();
    config(['sensitive_access.finance'=>[$this->actor->id]]);
    $this->get(route('finance.saeidian-cheques.index'))->assertOk()->assertSee('data-open="depositDialog"', false);
});

it('keeps the approved scopes independent and never turns a list into a permission grant', function () {
    $ids = [$this->actor->id];
    config(['sensitive_access.finance'=>$ids]);
    expect(PermissionCatalog::userHasPermission($this->actor, 'account_statements.adjust'))->toBeTrue()
        ->and(InvoiceChequeSettlement::canHandleFinance($this->actor))->toBeTrue()
        ->and(PageAccessCatalog::userCanRoute($this->actor,'admin.roles.index'))->toBeFalse()
        ->and(PageAccessCatalog::userCanRoute($this->actor,'admin.invoice-payment-settings.update'))->toBeFalse();
    config(['sensitive_access.staff'=>$ids]);
    expect(PageAccessCatalog::userCan($this->actor, 'page.roles'))->toBeTrue()
        ->and(PageAccessCatalog::userCanRoute($this->actor,'admin.permissions.update'))->toBeTrue()
        ->and(PageAccessCatalog::userCanRoute($this->actor,'admin.invoice-payment-settings.edit'))->toBeFalse();
    config(['sensitive_access.bank'=>$ids]);
    $this->get(route('admin.invoice-payment-settings.edit'))->assertOk();
    $reader = User::factory()->create();
    config(['sensitive_access.staff'=>[$reader->id],'sensitive_access.bank'=>[$reader->id],
        'sensitive_access.finance'=>[$reader->id]]);
    expect(PageAccessCatalog::userCan($reader,'page.roles'))->toBeFalse()
        ->and(PermissionCatalog::userHasPermission($reader,'account_statements.adjust'))->toBeFalse();
    $this->actingAs($reader)->getJson(route('admin.invoice-payment-settings.edit'))->assertForbidden();
    $reader->assignRole(Role::findOrCreate(AccountStatementAccess::ROLE, 'web'));
    expect(AccountStatementAccess::cannotPost($reader))->toBeTrue();
});

it('does not replace balances from Excel while importing nonfinancial customer data', function () {
    $customer = Customer::factory()->create(['mobile'=>'09123450001','opening_balance'=>72000]);
    $book = new Spreadsheet();
    $book->getActiveSheet()->fromArray([['header'],
        ['1','Updated','Example','',96000,null,null,null,null,null,'09123450001'],
        ['2','New','Example','',31000,null,null,null,null,null,'09123450002']]);
    $file = UploadedFile::fake()->create('customers.xlsx');
    (new Xlsx($book))->save($file->getRealPath());
    $this->post(route('customers.import'), ['file'=>$file])->assertSessionHas('success');
    expect($customer->fresh()->first_name)->toBe('Updated')
        ->and($customer->fresh()->opening_balance)->toEqual(72000)
        ->and(Customer::where('mobile','09123450002')->firstOrFail()->opening_balance)->toEqual(0);
});
