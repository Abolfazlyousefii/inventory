<?php

use App\Models\Customer;
use App\Models\CustomerLedger;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Supplier;
use App\Models\User;
use App\Support\PageAccessCatalog;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutVite();
});

function statementReader(bool $broad = true): User
{
    $user = User::factory()->create();
    $role = Role::findOrCreate('Org:finance.account_statements_readonly', 'web');
    if ($broad) {
        $user->assignRole(Role::findOrCreate('Accountant', 'web'));
        foreach (['page.finance.accounts', 'page.finance.payments', 'payments.create', 'account_statements.adjust', 'account_statements.payments.create'] as $key) {
            $user->permissions()->attach(DB::table('permissions')->where('key', $key)->value('id'));
        }
    } else {
        $permission = Permission::where('key', 'page.finance.account_statements_readonly')->firstOrFail();
        $role->givePermissionTo($permission);
    }
    $user->assignRole($role);

    return $user->fresh();
}

it('denies financial mutations despite inherited broad permissions', function () {
    $user = statementReader();
    foreach (['persons.supplier-transactions.store', 'account-statements.payments.store', 'account-statements.payments.edit', 'account-statements.payments.update', 'account-statements.payments.destroy', 'account-statements.adjustments.store', 'invoices.payments.store', 'cheques.store', 'persons.supplier-transactions.store'] as $route) {
        expect(PageAccessCatalog::userCanRoute($user, $route), $route)->toBeFalse();
    }
    foreach (['account_statements.adjust', 'account_statements.payments.create', 'payments.create'] as $key) {
        expect($user->hasPermission($key), $key)->toBeFalse()
            ->and(PermissionCatalog::userHasPermission($user, $key))->toBeFalse();
    }
});

it('shows a read-only statement and rejects a forged payment or balance adjustment', function () {
    $user = statementReader();
    $customer = Customer::factory()->create();
    $invoice = Invoice::withoutEvents(fn () => Invoice::create(['uuid' => 'READONLY-TEST', 'customer_id' => $customer->id, 'customer_name' => 'Test', 'total' => 1000, 'status' => Invoice::STATUS_SHIPPED]));
    $payment = InvoicePayment::withoutEvents(fn () => InvoicePayment::create(['invoice_id' => $invoice->id, 'customer_id' => $customer->id, 'amount' => 100, 'method' => 'cash', 'paid_at' => '2026-10-26']));
    $this->actingAs($user)->get(route('account-statements.show', $customer))->assertOk()
        ->assertDontSee('id="openPaymentModalBtn"', false)
        ->assertDontSee('id="paymentModal"', false)
        ->assertDontSee('id="balanceAdjustmentModal"', false);
    $count = CustomerLedger::count();
    $this->postJson(route('account-statements.payments.store', $customer), [])->assertForbidden();
    $this->postJson(route('account-statements.adjustments.store', $customer), [])->assertForbidden();
    $supplier = Supplier::query()->create(['name' => 'تأمین‌کننده فقط خواندنی', 'phone' => '09120000099']);
    $this->postJson('/persons/supplier-'.$supplier->id.'/supplier-transactions', [])->assertForbidden();
    $this->get(route('account-statements.payments.edit', [$customer, $payment]))->assertForbidden();
    $this->putJson(route('account-statements.payments.update', [$customer, $payment]), [])->assertForbidden();
    $this->deleteJson(route('account-statements.payments.destroy', [$customer, $payment]))->assertForbidden();
    expect(CustomerLedger::count())->toBe($count);
    expect($payment->fresh())->not->toBeNull();
});

it('grants read routes and sidebar entry without opening financial reports or mutations', function () {
    $user = statementReader(false);
    foreach (['account-statements.index', 'account-statements.show', 'account-statements.documents.invoices.show', 'account-statements.documents.returns.show', 'account-statements.documents.payments.show', 'persons.account'] as $route) {
        expect(PageAccessCatalog::userCanRoute($user, $route), $route)->toBeTrue();
    }
    expect(PermissionCatalog::userHasPermission($user, 'account_statements.view'))->toBeTrue()
        ->and(PageAccessCatalog::userCanRoute($user, 'finance.reports.index'))->toBeFalse()
        ->and(PageAccessCatalog::userCanRoute($user, 'account-statements.payments.store'))->toBeFalse();

    $supplier = Supplier::query()->create(['name' => 'تأمین‌کننده فقط خواندنی', 'phone' => '09127778899']);
    $this->actingAs($user)->get('/persons/supplier-'.$supplier->id.'/account')->assertOk()->assertSee('گردش حساب')->assertDontSee('supplier-transactions.store');
});

it('preserves administrator and ordinary finance writer access', function () {
    $admin = statementReader();
    $admin->assignRole(Role::findOrCreate('Admin', 'web'));
    $writer = User::factory()->create();
    $writer->permissions()->attach(DB::table('permissions')->where('key', 'page.finance.accounts')->value('id'));
    expect(PageAccessCatalog::userCanRoute($admin->fresh(), 'account-statements.payments.store'))->toBeTrue()
        ->and(PageAccessCatalog::userCanRoute($writer, 'account-statements.payments.store'))->toBeTrue();
});

it('offers invoice printing from the statement to readers with invoice print access', function () {
    $invoice = Invoice::withoutEvents(fn () => Invoice::create([
        'uuid' => 'STATEMENT-PRINT', 'customer_id' => Customer::factory()->create()->id,
        'customer_name' => 'Test', 'total' => 1000, 'status' => Invoice::STATUS_SHIPPED,
    ]));
    $viewUrl = route('account-statements.documents.invoices.show', $invoice->uuid);
    $printUrl = route('invoices.print', ['uuid' => $invoice->uuid, 'mode' => 'customer']);
    $warehouseUrl = route('invoices.print', ['uuid' => $invoice->uuid, 'mode' => 'warehouse']);

    $this->actingAs(statementReader(false))->get($viewUrl)->assertOk()
        ->assertDontSee($printUrl)->assertDontSee($warehouseUrl);
    $this->get($printUrl)->assertForbidden();

    $reader = statementReader();
    $reader->permissions()->attach(Permission::where('key', 'invoices.print')->firstOrFail()->id);

    $this->actingAs($reader->fresh())->get($viewUrl)->assertOk()
        ->assertSeeText('چاپ نسخه مشتری')->assertSee($printUrl)
        ->assertSeeText('چاپ نسخه انبار')->assertSee($warehouseUrl);
    $this->get($printUrl)->assertOk()->assertSeeText('مبلغ نهایی فاکتور')->assertSee($viewUrl);
    $this->get($warehouseUrl)->assertOk()->assertSee($printUrl)
        ->assertSeeText('برگه جمع‌آوری و تحویل')->assertDontSeeText('مبلغ نهایی فاکتور');
});

it('offers the customer copy beside the warehouse copy on the statement voucher path', function () {
    $user = User::factory()->create();
    $user->assignRole(Role::findOrCreate('Admin', 'web'));
    $customer = Customer::factory()->create();
    $invoice = Invoice::withoutEvents(fn () => Invoice::create([
        'uuid' => 'STATEMENT-BOTH', 'customer_id' => $customer->id, 'customer_name' => 'فروشگاه آزمایشی',
        'subtotal' => 125000, 'total' => 125000, 'status' => Invoice::STATUS_SHIPPED,
    ]));
    CustomerLedger::create([
        'customer_id' => $customer->id, 'type' => 'debit', 'amount' => 125000,
        'reference_type' => Invoice::class, 'reference_id' => $invoice->id,
    ]);
    $statement = route('account-statements.show', $customer);
    $voucher = route('vouchers.sales.show', $invoice->uuid);
    $warehouse = route('vouchers.sales.print', $invoice->uuid);
    $customerCopy = route('invoices.print', ['uuid' => $invoice->uuid, 'mode' => 'customer']);

    $this->actingAs($user)->get($statement)->assertOk()->assertSee($voucher);
    $this->from($statement)->get($voucher)->assertOk()
        ->assertSeeText('چاپ نسخه مشتری')->assertSee($customerCopy)
        ->assertSeeText('چاپ نسخه انبار')->assertSee($warehouse);
    $this->get($warehouse)->assertOk()->assertSee($customerCopy)
        ->assertSeeText('برگه جمع‌آوری و تحویل')->assertDontSeeText('ریال')->assertDontSeeText('مشخصات واریز');
    $this->get($customerCopy)->assertOk()->assertSeeText('مبلغ نهایی فاکتور')
        ->assertSeeText('فروشگاه آزمایشی')->assertDontSeeText('برگه جمع‌آوری و تحویل');

    $document = route('account-statements.documents.invoices.show', $invoice->uuid);
    $this->get(route('persons.account', 'customer-'.$customer->id))->assertOk()->assertSee($document);
    $this->get($document)->assertOk()->assertSee($customerCopy);
});

it('denies an explicitly assigned inherited payment permission for a read-only account statement user', function () {
    $user = statementReader(false);
    expect($user->can('payments.create'))->toBeFalse();

    $role = Role::findOrCreate('LegacyPaymentWriter', 'web');
    $role->givePermissionTo(Permission::findOrCreate('payments.create', 'web'));
    $user->assignRole($role);

    $user = $user->fresh();
    // The underlying grant exists, but the read-only policy must override it.
    expect($user->hasPermissionTo('payments.create', 'web'))->toBeTrue()
        ->and($user->can('payments.create'))->toBeFalse()
        ->and($user->hasPermission('payments.create'))->toBeFalse()
        ->and(PermissionCatalog::userHasPermission($user, 'payments.create'))->toBeFalse()
        ->and(PageAccessCatalog::userCanRoute($user, 'account-statements.payments.store'))->toBeFalse()
        ->and(PageAccessCatalog::userCanRoute($user, 'invoices.payments.store'))->toBeFalse();
});

it('allows an explicit shipping exception without granting other warehouse pages', function () {
    $user = statementReader(false);
    $role = Role::findOrCreate('Org:warehouse.shipping', 'web');
    $role->givePermissionTo(Permission::where('key', 'page.warehouse.shipping')->firstOrFail());
    $user->assignRole($role);
    expect(PageAccessCatalog::userCanRoute($user->fresh(), 'warehouse.shipping.ship'))->toBeTrue()
        ->and(PageAccessCatalog::userCanRoute($user->fresh(), 'vouchers.sales.print'))->toBeTrue()
        ->and(PageAccessCatalog::userCanRoute($user->fresh(), 'warehouse.inbound.receive'))->toBeFalse()
        ->and(PageAccessCatalog::userCanRoute($user->fresh(),'account-statements.payments.store'))->toBeFalse();
});
