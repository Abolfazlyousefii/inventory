<?php

namespace Tests\Feature;

use App\Models\PersonnelEntry;
use App\Models\PersonnelStep;
use App\Models\SystemNotification;
use App\Models\User;
use App\Services\Correspondence\UnreadCorrespondence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ArchivedPersonnelDisplaysTest extends TestCase
{
    use RefreshDatabase;

    public function test_archived_staff_names_are_masked_in_bell_and_popup_without_rewriting_notifications(): void
    {
        $staff = [
            'is_active' => true, 'can_access_erp' => true, 'organization_level' => 'staff',
            'department' => 'فروش', 'show_in_organization_chart' => true,
        ];
        $sender = User::factory()->create(['name' => 'Former Sender'] + $staff);
        $recipient = User::factory()->create(['name' => 'Recipient'] + $staff);
        $this->actingAs($sender)->post('/correspondence', [
            'submission_key' => (string) Str::uuid(), 'intent' => 'send',
            'subject' => 'Warehouse report', 'body' => 'Check inventory today',
            'priority' => 'normal', 'to' => [$recipient->id],
        ])->assertRedirect();
        $notice = SystemNotification::where('user_id', $recipient->id)->where('type', 'correspondence')->sole();
        config(['personnel.archived_user_ids' => [$sender->id]]);

        $this->actingAs($recipient)->getJson(route('notifications.latest'))
            ->assertOk()->assertJsonPath('items.0.title', 'نامه جدید از همکار سابق');
        $popup = app(UnreadCorrespondence::class)->snapshot($recipient);
        $this->assertSame('نامه جدید از همکار سابق', $popup['items']->first()->notice_title);
        $this->assertSame('نامه جدید از Former Sender', $notice->fresh()->title);
    }

    public function test_advance_and_approver_snapshots_are_masked_without_changing_expense_payees(): void
    {
        config(['personnel.archived_user_ids' => [47]]);
        $entry = new PersonnelEntry([
            'kind' => 'advance', 'user_id' => 47, 'payload' => ['beneficiary' => 'Original Name'],
        ]);
        $step = new PersonnelStep(['approver_id' => 47, 'approver_name' => 'Original Name']);

        $this->assertSame('همکار سابق', $entry->displayBeneficiary());
        $this->assertSame('Original Name', $entry->payload['beneficiary']);
        $this->assertSame('همکار سابق', $step->approver_name);
        $this->assertSame('Original Name', $step->getAttributes()['approver_name']);
        $entry->kind = 'expense';
        $this->assertSame('Original Name', $entry->displayBeneficiary());
    }
}
