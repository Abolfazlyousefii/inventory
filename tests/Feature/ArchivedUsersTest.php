<?php

namespace Tests\Feature;

use App\Models\{AssetDocument, CommercialTransferDocument, CustomerSatisfaction, DispatchReceipt, Invoice, PersonnelStep, User};
use App\Support\ArchivedUsers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ArchivedUsersTest extends TestCase
{
    use RefreshDatabase;

    public function test_archive_hides_only_selected_ids_and_preserves_a_same_name_employee_and_old_links(): void
    {
        $staff = ['name'=>'هم‌نام آزمایشی', 'is_active'=>false, 'can_access_erp'=>false];
        $former = User::factory()->create($staff);
        $inactive = User::factory()->create($staff);
        $current = User::factory()->create(['name'=>$staff['name'], 'is_active'=>true, 'can_access_erp'=>true]);
        $before = DB::table('users')->orderBy('id')->get()->toJson();
        config(['personnel.archived_user_ids'=>[$former->id]]);

        $this->assertFalse(User::withoutArchived()->whereKey($former->id)->exists());
        $this->assertTrue(User::withoutArchived()->whereKey($inactive->id)->exists());
        $this->assertSame($current->name, User::activeErpUsers()->findOrFail($current->id)->name);
        $this->assertSame($staff['name'], $current->name);
        $this->assertSame(ArchivedUsers::LABEL, User::select('id','name')->findOrFail($former->id)->name);
        $this->assertNull($former->phone);
        $this->assertNull($former->email);
        $this->assertSame(['id'=>$former->id, 'name'=>ArchivedUsers::LABEL], $former->attributesToArray());
        $names = DB::query()->fromSub(ArchivedUsers::names(), 'employees')->pluck('name', 'id');
        $this->assertSame(ArchivedUsers::LABEL, $names[$former->id]);
        $this->assertSame($staff['name'], $names[$current->id]);
        $invoice = (new Invoice())->forceFill(['seller_id'=>$former->id, 'customer_name'=>$staff['name'], 'total'=>123456]);
        $this->assertSame(ArchivedUsers::LABEL, $invoice->seller->name);
        $this->assertSame($former->id, $invoice->seller->id);
        $this->assertSame($staff['name'], $invoice->customer_name);
        $this->assertSame(123456, (int) $invoice->total);
        $this->assertSame($before, DB::table('users')->orderBy('id')->get()->toJson());
        $this->assertSame($staff['name'], $former->getRawOriginal('name'));
        config(['personnel.archived_user_ids'=>[]]);
        $this->assertSame($staff['name'], $former->name);
    }

    public function test_snapshot_labels_follow_identity_without_altering_stock_or_payment_metadata(): void
    {
        config(['personnel.archived_user_ids'=>[71]]);
        $receipt = new DispatchReceipt(['operator_id'=>71, 'operator_name'=>'نمونه', 'recipient'=>'نمونه', 'freight'=>600]);
        $this->assertSame(ArchivedUsers::LABEL, $receipt->operator_name);
        $this->assertSame('نمونه', $receipt->recipient);
        $this->assertSame('نمونه', $receipt->getAttributes()['operator_name']);
        $this->assertSame(600, $receipt->freight);
        $this->assertSame(ArchivedUsers::LABEL, (new PersonnelStep(['approver_id'=>71, 'approver_name'=>'نمونه']))->approver_name);
        $this->assertSame(ArchivedUsers::LABEL, (new CustomerSatisfaction(['created_by'=>71, 'creator_name'=>'نمونه']))->creator_name);
        $this->assertSame(ArchivedUsers::LABEL, (new AssetDocument(['trustee_user_id'=>71, 'trustee_name_snapshot'=>'نمونه']))->trusteeDisplayName());
        $doc = (new CommercialTransferDocument())->forceFill(['from_id'=>71, 'to_id'=>72, 'from_name'=>'نمونه', 'to_name'=>'نمونه']);
        $this->assertSame(ArchivedUsers::LABEL, $doc->from_name);
        $this->assertSame('نمونه', $doc->to_name);
    }
}
