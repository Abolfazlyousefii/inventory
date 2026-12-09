<?php

use App\Models\{ActivityLog, Customer, CustomerLedger, PersonnelAccountDocument, User};
use App\Support\AccountStatementAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Route};
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutVite();
    $this->actor = User::factory()->create();
    $this->actor->assignRole(Role::findOrCreate('Owner', 'web'));
    $this->customer = Customer::factory()->create(['opening_balance' => 1000]);
    $this->actingAs($this->actor);
});

it('retires the named route and rejects direct submissions without financial or audit writes', function () {
    expect(Route::has('account-statements.personnel.store'))->toBeFalse();
    $url = '/account-statements/'.$this->customer->id.'/personnel-documents';
    $payload = ['type' => 'credit', 'document_amount' => '۲۰۰', 'document_date' => '1405/08/10',
        'description' => 'حقوق', 'reference' => 'SZ-100', 'submission_token' => (string) Str::uuid()];
    $admin = User::factory()->create();
    $admin->assignRole(Role::findOrCreate('Admin', 'web'));
    $reader = User::factory()->create();
    $reader->assignRole(Role::findOrCreate(AccountStatementAccess::ROLE, 'web'));
    $writer = User::factory()->create();
    $writer->permissions()->attach(DB::table('permissions')->where('key', 'page.finance.accounts')->value('id'));
    $auditCount = ActivityLog::where('action', 'personnel_account_document_created')->count();
    foreach ([$admin, $this->actor, $writer, $reader, User::factory()->create()] as $user) {
        $this->actingAs($user)->postJson($url, $payload)->assertNotFound();
    }
    expect(PersonnelAccountDocument::count())->toBe(0)
        ->and(CustomerLedger::where('customer_id', $this->customer->id)->count())->toBe(0)
        ->and(ActivityLog::where('action', 'personnel_account_document_created')->count())->toBe($auditCount);
});

it('preserves independent historical debit and credit fixtures in the statement, print and workbook', function () {
    $other = Customer::factory()->create(['opening_balance' => 500]);
    $description = '<script>alert(1)</script> '.str_repeat('شرح حقوق ', 100);
    $credit = PersonnelAccountDocument::create([
        'customer_id' => $this->customer->id, 'type' => 'credit', 'amount' => 200,
        'document_date' => '2026-11-01', 'description' => $description, 'reference' => 'SZ-100',
        'created_by' => $this->actor->id, 'submission_token' => (string) Str::uuid(),
    ]);
    $debit = PersonnelAccountDocument::create([
        'customer_id' => $this->customer->id, 'type' => 'debit', 'amount' => 50,
        'document_date' => '2026-11-02', 'description' => 'مساعده پرسنلی',
        'created_by' => $this->actor->id, 'submission_token' => (string) Str::uuid(),
    ]);
    $rows = collect([$credit, $debit])->map(function ($document) {
        $row = new CustomerLedger(['customer_id' => $this->customer->id, 'type' => $document->type,
            'amount' => $document->amount, 'reference_type' => PersonnelAccountDocument::class,
            'reference_id' => $document->id, 'note' => 'سند پرسنلی']);
        $row->created_at = '2026-12-01 10:00:00';
        $row->save();
        return $row;
    });
    $before = DB::table('personnel_account_documents')->orderBy('id')->get()->toJson();
    $ledgerBefore = DB::table('customer_ledgers')->orderBy('id')->get()->toJson();
    $url = route('account-statements.show', $this->customer);
    $page = $this->get($url)->assertOk()->assertDontSee('افزودن سند پرسنلی')
        ->assertDontSee('personnelDocumentModal')->assertDontSee('personnel-account-document.js')
        ->assertSee('PER-'.$credit->id)->assertSee('SZ-100')->assertSee($this->actor->name)
        ->assertSee('1405/08/10')->assertSee(e($description), false)->assertDontSee($description, false);
    expect($page['netBalance'])->toBe(850)
        ->and($page['ledgers']->pluck('id')->all())->toBe([$rows[1]->id, $rows[0]->id])
        ->and($page['ledgerBalances'])->toBe([$rows[1]->id => 850, $rows[0]->id => 800]);
    $this->get($url.'?print=1')->assertOk()->assertSee('PER-'.$credit->id)->assertSee('SZ-100')->assertSee($this->actor->name);
    $response = $this->get($url.'?export=xlsx')->assertOk();
    $book = IOFactory::load($response->baseResponse->getFile()->getPathname());
    $sheet = $book->getActiveSheet();
    expect($sheet->getCell('B5')->getValue())->toBe('PER-'.$debit->id)
        ->and($sheet->getCell('B6')->getValue())->toBe('PER-'.$credit->id)
        ->and($sheet->getCell('C6')->getValue())->toContain($description, 'SZ-100', $this->actor->name)
        ->and($sheet->getCell('A6')->getValue())->toBe('1405/08/10')
        ->and($sheet->getCell('F6')->getValue())->toEqual(800);
    $book->disconnectWorksheets();
    expect(DB::table('personnel_account_documents')->orderBy('id')->get()->toJson())->toBe($before)
        ->and(DB::table('customer_ledgers')->orderBy('id')->get()->toJson())->toBe($ledgerBefore)
        ->and((int) Customer::withBalance()->find($other->id)->balance)->toBe(500);
});
