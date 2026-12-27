<?php

namespace Tests\Feature;

use App\Models\{ActivityLog, Cheque, Customer, CustomerLedger, InvoicePayment, User};
use App\Services\{PaymentRegistrationService, ReceivedChequeCollection};
use App\Support\AccountStatementAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class ReceivedChequeDetailsTest extends TestCase
{
    use RefreshDatabase;

    private Cheque $cheque;
    private string $store;
    private string $image;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('Admin', 'web'));
        $this->actingAs($user);
        $this->cheque = $this->receipt('10001');
        $this->store = route('finance.cheques.details', $this->cheque);
        $this->image = route('finance.cheques.image', $this->cheque);
    }

    private function receipt(string $number): Cheque
    {
        return app(PaymentRegistrationService::class)->registerForInvoice(null, [
            'method' => 'cheque', 'amount' => 80_000, 'cheque_number' => $number,
            'cheque_bank_name' => 'ملی', 'cheque_status' => 'registered',
            'received_at' => today()->toDateString(), 'due_date' => today()->addMonth()->toDateString(),
        ], Customer::factory()->create()->id, auth()->id())->cheque;
    }

    private function version(?Cheque $cheque = null): array
    {
        return ['version' => ReceivedChequeCollection::version(($cheque ?? $this->cheque)->fresh())];
    }

    private function books(): array
    {
        return array_map(fn ($model) => $model::orderBy('id')->get()->map->getAttributes()->all(), [
            Customer::class, CustomerLedger::class, InvoicePayment::class, Cheque::class,
        ]);
    }

    public function test_private_image_and_sayad_id_can_be_added_separately_and_never_replaced(): void
    {
        $before = $this->books();
        $this->get($this->image)->assertNotFound();
        $this->postJson($this->store, $this->version() + ['sayad_id' => '۰۱۲۳۴۵۶۷۸۹۰۱۲۳۴۵'])->assertOk();
        $this->assertDatabaseHas('received_cheque_details', [
            'cheque_id' => $this->cheque->id, 'sayad_id' => '0123456789012345', 'image_path' => null,
        ]);
        $scan = UploadedFile::fake()->image('cheque.png', 10, 5);
        $bytes = $scan->getContent();
        $this->postJson($this->store, $this->version() + ['scan' => $scan])->assertOk();
        $row = DB::table('received_cheque_details')->sole();
        $this->assertStringStartsWith('received-cheques/', $row->image_path);
        Storage::disk('local')->assertExists($row->image_path);
        Storage::disk('public')->assertMissing($row->image_path);
        $response = $this->get($this->image)->assertOk()->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff')->assertStreamedContent($bytes);
        $this->assertTrue($response->headers->hasCacheControlDirective('private'));
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));

        $this->postJson($this->store, $this->version() + ['sayad_id' => '9999999999999999'])->assertUnprocessable();
        $this->postJson($this->store, $this->version() + ['scan' => UploadedFile::fake()->image('other.jpg')])->assertUnprocessable();
        $this->assertEquals($row, DB::table('received_cheque_details')->sole());
        $this->assertSame([$row->image_path], Storage::disk('local')->allFiles());
        $this->assertSame($bytes, Storage::disk('local')->get($row->image_path));
        $logs = ActivityLog::where('action', 'cheque.details_added')->orderBy('id')->get();
        $this->assertCount(2, $logs);
        $this->assertSame(auth()->id(), $logs->first()->user_id);
        $this->assertSame($this->cheque->id, $logs->first()->subject_id);
        $this->assertSame(['sayad' => true, 'image' => false], $logs->first()->properties);
        $this->assertSame(['sayad' => false, 'image' => true], $logs->last()->properties);
        $this->assertSame($before, $this->books());

        $this->actingAs(User::factory()->create())->getJson($this->image)->assertForbidden();
    }

    public function test_supplement_cannot_be_lost_by_deleting_or_converting_the_original_payment(): void
    {
        $payment = $this->cheque->payment;
        $args = [$payment->customer_id, $payment];
        $before = $this->books();
        $edit = route('account-statements.payments.edit', $args);
        $version = $this->get($edit)->assertOk()->viewData('version');
        $this->postJson($this->store, $this->version() + ['sayad_id' => '0123456789012345'])->assertOk();
        $this->get($edit)->assertOk()->assertDontSee('data-payment-delete', false);
        $data = ['reason' => 'اصلاح دریافت آزمایشی', 'version' => $version, 'amount' => 80_000];
        $this->delete(route('account-statements.payments.destroy', $args), $data)->assertSessionHasErrors('payment');
        $this->put(route('account-statements.payments.update', $args), $data + [
            'method' => 'cash', 'payment_date' => '1405/01/01',
        ])->assertSessionHasErrors('payment');
        $this->put(route('account-statements.payments.update', $args), $data + [
            'method' => 'cheque', 'cheque_number' => '11112', 'received_date' => '1405/01/01', 'due_date' => '1405/01/02',
        ])->assertSessionHasErrors('payment');
        $this->assertSame($before, $this->books());
        $this->assertDatabaseHas('received_cheque_details', ['cheque_id' => $this->cheque->id, 'sayad_id' => '0123456789012345']);
    }

    public function test_duplicate_identifier_rolls_back_both_fields_and_discards_the_new_file(): void
    {
        $other = $this->receipt('10002');
        $before = $this->books();
        $this->postJson($this->store, $this->version() + [
            'sayad_id' => '1234567890123456', 'scan' => UploadedFile::fake()->image('first.png'),
        ])->assertOk();
        $original = DB::table('received_cheque_details')->sole();
        $this->postJson(route('finance.cheques.details', $other), $this->version($other) + [
            'sayad_id' => '۱۲۳۴۵۶۷۸۹۰۱۲۳۴۵۶', 'scan' => UploadedFile::fake()->image('duplicate.png'),
        ])->assertUnprocessable()->assertJsonValidationErrors('sayad_id');
        $this->assertEquals($original, DB::table('received_cheque_details')->sole());
        $this->assertSame([$original->image_path], Storage::disk('local')->allFiles());
        $this->assertSame(1, ActivityLog::where('action', 'cheque.details_added')->count());
        $this->assertSame($before, $this->books());
    }

    public function test_image_first_preserves_the_original_scan_when_the_identifier_arrives_later(): void
    {
        $before = $this->books();
        $this->postJson($this->store, $this->version() + ['scan' => UploadedFile::fake()->image('scan.jpg')])->assertOk();
        $row = DB::table('received_cheque_details')->sole();
        $this->assertNull($row->sayad_id);
        $this->postJson($this->store, $this->version() + ['sayad_id' => '١٢٣٤٥٦٧٨٩٠١٢٣٤٥٦'])->assertOk();
        $this->assertDatabaseHas('received_cheque_details', [
            'cheque_id' => $this->cheque->id, 'sayad_id' => '1234567890123456', 'image_path' => $row->image_path,
        ]);
        $this->get($this->image)->assertOk()->assertHeader('Content-Type', 'image/jpeg')
            ->assertStreamedContent(Storage::disk('local')->get($row->image_path));
        $this->assertSame($before, $this->books());
    }

    public function test_stale_invalid_and_read_only_requests_save_nothing(): void
    {
        $version = $this->version();
        $before = $this->books();
        $this->postJson($this->store, $version)->assertUnprocessable();
        $this->postJson($this->store, $version + ['sayad_id' => '12345'])->assertJsonValidationErrors('sayad_id');
        $this->postJson($this->store, $version + ['scan' => UploadedFile::fake()->create('file.pdf', 2, 'application/pdf')])
            ->assertJsonValidationErrors('scan');
        $this->postJson($this->store, ['version' => str_repeat('0', 64), 'scan' => UploadedFile::fake()->image('stale.png')])
            ->assertUnprocessable()->assertJsonValidationErrors('version');
        $reader = User::factory()->create();
        $reader->assignRole(Role::findOrCreate('Accountant', 'web'), Role::findOrCreate(AccountStatementAccess::ROLE, 'web'));
        $this->actingAs($reader)->postJson($this->store, $version + ['sayad_id' => '1234567890123456'])->assertForbidden();
        $this->assertDatabaseCount('received_cheque_details', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame(0, ActivityLog::where('action', 'cheque.details_added')->count());
        $this->assertSame($before, $this->books());
    }

    public function test_an_existing_cheque_scan_is_preserved_and_only_valid_image_paths_are_served(): void
    {
        $bytes = UploadedFile::fake()->image('original.png')->getContent();
        Storage::disk('public')->put('invoices/cheques/existing.png', $bytes);
        $this->cheque->update(['image' => 'invoices/cheques/existing.png']);
        $this->get($this->image)->assertOk()->assertStreamedContent($bytes);
        $this->postJson($this->store, $this->version() + ['scan' => UploadedFile::fake()->image('replacement.png')])
            ->assertUnprocessable();
        $this->assertDatabaseCount('received_cheque_details', 0);
        $this->get($this->image)->assertOk()->assertStreamedContent($bytes);
        Storage::disk('public')->put('invoices/cheques/not-image.png', 'plain text');
        $this->cheque->update(['image' => 'invoices/cheques/not-image.png']);
        $this->get($this->image)->assertNotFound();
        Storage::disk('public')->put('receipts/cash.png', $bytes);
        $this->cheque->update(['image' => 'receipts/cash.png']);
        $this->get($this->image)->assertNotFound();
    }
}
