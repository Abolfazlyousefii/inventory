<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\SellerReassignmentAudit;
use App\Services\CommercialTransferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\Concerns\CreatesSellerCommissionDocuments;
use Tests\TestCase;

class CommercialTransferSearchTest extends TestCase
{
    use CreatesSellerCommissionDocuments, RefreshDatabase;

    private function activity(int $id, string $action, string $type = Customer::class): int
    {
        return DB::table('activity_logs')->insertGetId([
            'subject_type' => $type, 'subject_id' => $id, 'action' => $action,
            'description' => 'Test transfer', 'occurred_at' => now(),
        ]);
    }

    private function search(string $query): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $this->getJson('/commercial/transfers/search?'.$query)->assertOk();
            $tables = collect(DB::getQueryLog())->pluck('query')->map(function ($sql) {
                preg_match('/^select .*? from "(\w+)"/i', $sql, $matches);

                return $matches[1] ?? '';
            })->countBy();

            return [$response, $tables];
        } finally {
            DB::disableQueryLog();
        }
    }

    public function test_customer_search_batches_only_page_revisions_and_rejects_a_later_event(): void
    {
        $this->actingAs($this->erpUser()->assignRole(Role::findOrCreate('admin', 'web')));
        $seller = $this->erpUser();
        $customers = Customer::factory()->count(21)->create();
        foreach ($customers as $customer) {
            $customer->assignment()->create(['seller_id' => $seller->id]);
        }
        $customer = $customers->last();
        $this->activity($customer->id, 'customer_seller_assigned');
        $latest = $this->activity($customer->id, 'customer_seller_transferred');
        $this->activity($customer->id, 'unrelated_action');
        $this->activity($customer->id, 'customer_seller_transferred', Invoice::class);
        $this->activity($customers->first()->id, 'customer_transfer_cancelled');

        [$response, $reads] = $this->search('kind=customer&from_id='.$seller->id);
        $response->assertJsonCount(20, 'data')->assertJsonPath('pages', 2)->assertJsonPath('total', 21);
        $service = app(CommercialTransferService::class);
        foreach ($response->json('data') as $row) {
            $target = $customers->find($row['id']);
            $assignment = $target->assignment;
            $revision = $target->is($customer) ? $latest : null;
            $snapshot = [
                'seller_id' => $seller->id, 'version' => $assignment->version,
                'stamp' => hash('sha256', json_encode([$assignment->getAttributes(), $revision])),
            ];
            $this->assertSame($service->token('customer', $target->id, $snapshot), $row['token']);
        }
        $this->assertSame(2, $reads['activity_logs']);
        $this->assertSame(1, $reads['customer_assignments']);

        [$lastPage] = $this->search('kind=customer&from_id='.$seller->id.'&page=2');
        $lastPage->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $customers->first()->id);
        $snapshot = $service->snapshot('customer', $customers->first());
        $this->assertSame($service->token('customer', $customers->first()->id, $snapshot), $lastPage->json('data.0.token'));

        $this->activity($customer->id, 'customer_transfer_cancelled');
        $this->postJson('/commercial/transfers', [
            'submission_key' => (string) Str::uuid(), 'kind' => 'customer',
            'from_id' => $seller->id, 'to_id' => $this->erpUser()->id,
            'action' => 'register', 'reason' => 'Test stale customer',
            'items' => [['id' => $customer->id, 'token' => $response->json('data.0.token')]],
        ])->assertConflict();
        $this->assertDatabaseCount('commercial_transfer_documents', 0);
        $this->assertSame($seller->id, $customer->assignment()->firstOrFail()->seller_id);

        [$empty, $reads] = $this->search('kind=customer&from_id='.$seller->id.'&page=3');
        $empty->assertJsonCount(0, 'data');
        $this->assertFalse($reads->has('activity_logs'));
    }

    public function test_busy_customer_history_reuses_only_old_events_and_always_checks_later_transfers(): void
    {
        $this->actingAs($this->erpUser()->assignRole(Role::findOrCreate('admin', 'web')));
        $customer = Customer::factory()->create();
        $other = Customer::factory()->create();
        $event = [
            'subject_type' => Customer::class, 'subject_id' => $customer->id,
            'action' => 'unrelated_action', 'description' => 'Test', 'occurred_at' => now(),
        ];
        DB::table('activity_logs')->insert(['id' => 80, 'action' => 'customer_seller_assigned'] + $event);
        foreach (range(1, 10) as $batch) {
            DB::table('activity_logs')->insert(array_fill(0, 100, $event));
        }
        DB::table('activity_logs')->insert(['id' => 100002] + $event);
        $this->activity($other->id, 'customer_seller_transferred');
        $service = app(CommercialTransferService::class);
        $targets = Customer::with('assignment')->whereKey([$customer->id, $other->id])->get();
        $read = function () use ($service, $targets) {
            $snapshots = $service->searchSnapshots('customer', $targets);
            foreach ($targets as $target) {
                $this->assertSame($service->snapshot('customer', $target), $snapshots[$target->id]);
            }

            return $snapshots;
        };
        $cold = $read();
        $this->assertSame($cold, $read());
        // Simulate a delayed transaction committing below the historical boundary.
        DB::table('activity_logs')->insert(['id' => 50000, 'action' => 'customer_transfer_cancelled'] + $event);
        $late = $read();
        $this->assertNotSame($cold[$customer->id], $late[$customer->id]);
        $this->activity($customer->id, 'customer_seller_transferred');
        $this->assertNotSame($late[$customer->id], $read()[$customer->id]);
    }

    public function test_invoice_search_batches_claims_and_revisions_and_matches_locked_tokens(): void
    {
        $actor = $this->erpUser()->assignRole(Role::findOrCreate('admin', 'web'));
        $seller = $this->erpUser(['is_seller' => true]);
        $invoices = collect(range(1, 4))->map(fn () => $this->makeInvoice($seller));
        $this->createCommissionDocument($seller, [$invoices->first()], $actor);
        SellerReassignmentAudit::create([
            'invoice_id' => $invoices->last()->id, 'new_seller_id' => $seller->id, 'changed_by' => $actor->id,
            'source' => 'test', 'reason' => 'Test transfer', 'changed_at' => now(),
        ]);

        $this->actingAs($actor);
        [$response, $reads] = $this->search('kind=invoice&from_id='.$seller->id);
        $response->assertJsonCount(4, 'data');
        $service = app(CommercialTransferService::class);
        foreach ($response->json('data') as $row) {
            $invoice = $service->target('invoice', $row['id']);
            $snapshot = $service->snapshot('invoice', $invoice);
            $this->assertSame($service->token('invoice', $row['id'], $snapshot), $row['token']);
        }
        $this->assertSame(1, $reads['preinvoice_orders']);
        $this->assertSame(1, $reads['seller_sales_document_items']);
        $this->assertSame(1, $reads['seller_reassignment_audits']);
    }
}
