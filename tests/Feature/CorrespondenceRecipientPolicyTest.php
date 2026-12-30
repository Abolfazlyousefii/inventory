<?php

namespace Tests\Feature;

use App\Models\Letter;
use App\Models\User;
use App\Services\Correspondence\RecipientPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class CorrespondenceRecipientPolicyTest extends TestCase
{
    use RefreshDatabase;

    private function person(string $level, string $department, ?User $manager = null, array $extra = []): User
    {
        return User::factory()->create($extra + [
            'organization_level' => $level,
            'department' => $department,
            'manager_id' => $manager?->id,
            'show_in_organization_chart' => true,
            'is_active' => true,
            'can_access_erp' => true,
        ]);
    }

    private function payload(array $to, array $extra = []): array
    {
        return $extra + [
            'submission_key' => (string) Str::uuid(),
            'intent' => 'send',
            'subject' => 'نامه آزمایشی',
            'body' => 'متن نامه آزمایشی',
            'priority' => 'normal',
            'to' => $to,
        ];
    }

    private function chart(): array
    {
        $ceo = $this->person('ceo', 'مدیریت');
        $executive = $this->person('executive_manager', 'مدیریت', $ceo);
        $internal = $this->person('internal_manager', 'فروش', $executive);
        $salesManager = $this->person('department_manager', 'فروش', $internal);
        $salesSupervisor = $this->person('supervisor', 'فروش', $salesManager);
        $salesStaffOne = $this->person('staff', 'فروش', $salesSupervisor);
        $salesStaffTwo = $this->person('staff', 'فروش', $salesSupervisor);
        $secondSupervisor = $this->person('supervisor', 'فروش', $salesManager);
        $salesStaffThree = $this->person('staff', 'فروش', $secondSupervisor);
        $financeManager = $this->person('department_manager', 'مالی', $internal);
        $financeSupervisor = $this->person('supervisor', 'مالی', $financeManager);
        $financeStaff = $this->person('staff', 'مالی', $financeSupervisor);

        return compact(
            'ceo', 'executive', 'internal', 'salesManager', 'salesSupervisor',
            'salesStaffOne', 'salesStaffTwo', 'secondSupervisor', 'salesStaffThree',
            'financeManager', 'financeSupervisor', 'financeStaff'
        );
    }

    public function test_designated_sender_can_address_every_active_colleague_without_changing_other_senders(): void
    {
        $chart = $this->chart();
        $sender = $chart['ceo'];
        $sender->assignRole(\Spatie\Permission\Models\Role::findOrCreate('Admin', 'web'));
        $peer = $this->person('ceo', 'مدیریت');
        $peer->assignRole('Admin');
        $staff = $chart['financeStaff'];
        $policy = app(RecipientPolicy::class);
        $this->assertNotContains($staff->id, $policy->availableTo($sender)->modelKeys());
        $peerBefore = $policy->availableTo($peer)->modelKeys();
        $staffBefore = $policy->availableTo($staff)->modelKeys();

        config(['correspondence.all_recipient_sender_ids' => [$sender->id]]);
        $expected = collect($chart)->except('ceo')->push($peer)->pluck('id')->all();
        $this->assertEqualsCanonicalizing($expected, $policy->availableTo($sender)->modelKeys());
        $this->assertSame([], $policy->invalidRecipientNames($sender, $expected));
        $this->assertSame($peerBefore, $policy->availableTo($peer)->modelKeys());
        $this->assertSame($staffBefore, $policy->availableTo($staff)->modelKeys());

        $newHire = $this->person('staff', 'انبار');
        $expected[] = $newHire->id;
        $this->actingAs($sender)->get('/correspondence/create')->assertOk()
            ->assertViewHas('people', fn ($people) => $people->count() === count($expected)
                && ! array_diff($expected, $people->modelKeys()));
        $this->post('/correspondence', $this->payload($expected))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertEqualsCanonicalizing($expected, Letter::sole()->recipients()->where('kind', 'to')->pluck('user_id')->all());

        config(['correspondence.all_recipient_sender_ids' => []]);
        $this->post('/correspondence', $this->payload([$staff->id]))->assertSessionHasErrors('to');
        $this->assertSame(1, Letter::count());
    }

    public function test_all_recipients_grant_still_requires_two_distinct_active_chart_members(): void
    {
        $sender = $this->person('ceo', 'مدیریت');
        $allowed = $this->person('staff', 'انبار');
        $archived = $this->person('staff', 'مالی');
        config([
            'correspondence.all_recipient_sender_ids' => [$sender->id],
            'personnel.archived_user_ids' => [$archived->id],
        ]);
        $forbidden = [
            $sender->id, $archived->id,
            $this->person('staff', 'فروش', null, ['is_active' => false])->id,
            $this->person('staff', 'مالی', null, ['can_access_erp' => false])->id,
            $this->person('staff', 'انبار', null, ['show_in_organization_chart' => false])->id,
            999999,
        ];
        $policy = app(RecipientPolicy::class);
        $this->assertSame([$allowed->id], $policy->availableTo($sender)->modelKeys());
        $this->assertCount(count($forbidden), $policy->invalidRecipientNames($sender, $forbidden));
        $this->actingAs($sender)->post('/correspondence', $this->payload([$allowed->id], ['cc' => [$archived->id]]))
            ->assertSessionHasErrors('cc');
        $this->assertSame(0, Letter::count());
        $sender->update(['show_in_organization_chart' => false]);
        $this->assertTrue($policy->availableTo($sender)->isEmpty());
        $this->assertNotEmpty($policy->invalidRecipientNames($sender, [$allowed->id]));
    }

    public function test_explicit_recipient_exception_does_not_open_other_users_or_inactive_accounts(): void
    {
        $staff=$this->person('staff','');
        $executive=$this->person('executive_manager','مدیریت');
        $other=$this->person('staff','مالی');
        config(['correspondence.recipient_exceptions'=>[$staff->id=>[$executive->id]]]);
        $policy=app(RecipientPolicy::class);
        $this->assertSame([$executive->id],$policy->availableTo($staff)->modelKeys());
        $this->assertSame([],$policy->invalidRecipientNames($staff,[$executive->id]));
        $this->assertNotEmpty($policy->invalidRecipientNames($staff,[$other->id]));
        $this->assertNotEmpty($policy->invalidRecipientNames($other,[$executive->id]));
        $this->actingAs($staff)->get('/correspondence/create')->assertOk()->assertViewHas('people',fn($people)=>$people->contains('id',$executive->id));
        $this->post('/correspondence',$this->payload([$executive->id]))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('letter_recipients',['letter_id'=>Letter::sole()->id,'user_id'=>$executive->id,'kind'=>'to']);
        $executive->update(['is_active'=>false]);
        $this->assertSame([],$policy->availableTo($staff)->modelKeys());
        $this->assertNotEmpty($policy->invalidRecipientNames($staff,[$executive->id]));
    }


    public function test_dastamooz_can_send_new_letters_and_reply_to_asgari(): void
    {
        $dastamooz = $this->person('executive_manager', 'مدیریت', null, ['id' => 152]);
        $asgari = $this->person('staff', 'مالی', null, ['id' => 161]);
        $other = $this->person('staff', 'مالی');

        $this->actingAs($asgari)->post('/correspondence', $this->payload([$dastamooz->id]))
            ->assertRedirect()->assertSessionHasNoErrors();
        $original = Letter::sole();

        $this->actingAs($dastamooz)->get('/correspondence/create')->assertOk()
            ->assertViewHas('people', fn ($people) => $people->contains('id', $asgari->id)
                && ! $people->contains('id', $other->id));
        $this->post('/correspondence', $this->payload([$asgari->id], ['subject' => 'نامه جدید']))
            ->assertRedirect()->assertSessionHasNoErrors();
        $newLetter = Letter::where('subject', 'نامه جدید')->sole();
        $this->assertDatabaseHas('letter_recipients', [
            'letter_id' => $newLetter->id, 'user_id' => $asgari->id, 'kind' => 'to',
        ]);

        $this->get('/correspondence/create?related='.$original->id.'&type=reply')
            ->assertOk()->assertSee('data-co-fixed-recipient', false);
        $this->post('/correspondence', $this->payload([$asgari->id], [
            'related_letter_id' => $original->id, 'relation_type' => 'reply',
        ]))->assertRedirect()->assertSessionHasNoErrors();
        $reply = Letter::where('related_letter_id', $original->id)->sole();
        $this->assertDatabaseHas('letter_recipients', [
            'letter_id' => $reply->id, 'user_id' => $asgari->id, 'kind' => 'to',
        ]);
    }

    public function test_asgari_can_exchange_letters_with_managers_and_supervisors_across_units(): void
    {
        $chart = $this->chart();
        $asgari = $this->person('staff', 'مالی', $chart['financeSupervisor'], ['id' => 161]);
        $policy = app(RecipientPolicy::class);
        $tiers = ['ceo', 'executive', 'internal', 'salesManager', 'salesSupervisor'];

        $this->actingAs($asgari)->get('/correspondence/create')->assertOk()
            ->assertViewHas('people', fn ($people) => $people->contains('id', $chart['salesSupervisor']->id)
                && ! $people->contains('id', $chart['salesStaffOne']->id))
            ->assertDontSee('value="directive"', false);

        foreach ($tiers as $tier) {
            $manager = $chart[$tier];
            $this->assertSame([], $policy->invalidRecipientNames($asgari, [$manager->id]));
            $this->assertSame([], $policy->invalidRecipientNames($manager, [$asgari->id]));
        }

        $this->post('/correspondence', $this->payload([$chart['salesSupervisor']->id]))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($chart['salesSupervisor'])->get('/correspondence/create')->assertOk()
            ->assertViewHas('people', fn ($people) => $people->contains('id', $asgari->id));
        $this->post('/correspondence', $this->payload([$asgari->id]))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('letter_recipients', ['user_id' => $asgari->id, 'kind' => 'to']);
        $this->assertSame('staff', $asgari->fresh()->organization_level);

        $asgari->update(['is_active' => false]);
        $this->assertNotEmpty($policy->invalidRecipientNames($chart['salesSupervisor'], [$asgari->id]));
        $this->assertTrue($policy->availableTo($asgari)->isEmpty());
    }

    public function test_active_erp_administrator_outside_chart_can_select_directive_without_bypassing_recipient_policy(): void
    {
        $chart = $this->chart();
        $admin = $this->person('staff', 'فروش', null, [
            'organization_level' => null,
            'show_in_organization_chart' => false,
        ]);
        $admin->assignRole(\Spatie\Permission\Models\Role::findOrCreate('admin', 'web'));

        $this->actingAs($admin)->get('/correspondence/create')
            ->assertOk()->assertSee('value="directive"', false)
            ->assertViewHas('people', fn ($people) => $people->isEmpty());

        $this->post('/correspondence', $this->payload([], [
            'intent' => 'draft', 'priority' => 'directive',
        ]))->assertRedirect();
        $draft = Letter::sole();
        $this->assertSame('directive', $draft->priority);
        $this->assertNull($draft->sent_at);

        $this->put('/correspondence/'.$draft->id, [
            'intent' => 'send', 'subject' => 'Directive', 'body' => 'Body',
            'priority' => 'directive', 'to' => [$chart['salesStaffOne']->id],
        ])->assertSessionHasErrors('to');
        $this->assertNull($draft->fresh()->sent_at);

        // A chart-visible administrator can issue a directive to an otherwise permitted recipient.
        $admin->update(['organization_level' => 'staff', 'show_in_organization_chart' => true]);
        $this->post('/correspondence', $this->payload([$chart['salesStaffOne']->id], [
            'priority' => 'directive',
        ]))->assertRedirect();
        $this->assertDatabaseHas('letters', ['sender_id' => $admin->id, 'priority' => 'directive']);
        $this->assertSame(1, Letter::whereNotNull('sent_at')->count());

        $this->post('/correspondence', $this->payload([$chart['financeStaff']->id], [
            'priority' => 'directive',
        ]))->assertSessionHasErrors('to');
        $this->assertSame(1, Letter::whereNotNull('sent_at')->count());
    }

    public function test_directive_administrator_exception_requires_current_role_and_active_erp_access(): void
    {
        $admin = $this->person('staff', 'فروش', null, [
            'name' => 'Admin',
            'organization_level' => null,
            'show_in_organization_chart' => false,
        ]);
        $policy = app(RecipientPolicy::class);
        $this->assertFalse($policy->canIssueDirective($admin));

        $role = \Spatie\Permission\Models\Role::findOrCreate('admin', 'web');
        $admin->assignRole($role);
        $this->assertTrue($policy->canIssueDirective($admin));

        $admin->update(['is_active' => false]);
        $this->assertFalse($policy->canIssueDirective($admin));
        $admin->update(['is_active' => true, 'can_access_erp' => false]);
        $this->assertFalse($policy->canIssueDirective($admin));
        $admin->update(['can_access_erp' => true]);
        $this->assertTrue($policy->canIssueDirective($admin));

        $admin->removeRole($role);
        $this->assertFalse($policy->canIssueDirective($admin));
        $admin->assignRole(\Spatie\Permission\Models\Role::findOrCreate('super_admin', 'web'));
        $this->assertTrue($policy->canIssueDirective($admin));
    }

    public function test_directive_is_available_to_management_only_and_respects_recipient_policy(): void
    {
        $chart = $this->chart();
        $manager = $chart['salesManager'];
        $staff = $chart['salesStaffOne'];
        $inactive = $this->person('staff', 'فروش', $chart['salesSupervisor'], ['is_active' => false]);
        $withoutErp = $this->person('staff', 'فروش', $chart['salesSupervisor'], ['can_access_erp' => false]);

        foreach (['ceo', 'executive', 'internal', 'salesManager', 'salesSupervisor'] as $key) {
            $this->actingAs($chart[$key])->get('/correspondence/create')
                ->assertOk()->assertSee('value="directive"', false);
        }

        $this->actingAs($staff)->get('/correspondence/create')
            ->assertOk()->assertDontSee('value="directive"', false)
            ->assertViewHas('people', fn ($people) => ! $people->contains('id', $inactive->id)
                && ! $people->contains('id', $withoutErp->id));

        foreach (['send', 'draft'] as $intent) {
            $this->post('/correspondence', $this->payload([$chart['salesStaffTwo']->id], [
                'priority' => 'directive', 'intent' => $intent,
            ]))->assertSessionHasErrors('priority');
        }
        $this->assertSame(0, Letter::count());

        $this->actingAs($manager)->post('/correspondence', $this->payload([$chart['financeStaff']->id], [
            'priority' => 'directive',
        ]))->assertSessionHasErrors('to');
        $this->post('/correspondence', $this->payload([$inactive->id], [
            'priority' => 'directive',
        ]))->assertSessionHasErrors('to');
        $this->assertSame(0, Letter::count());

        $this->post('/correspondence', $this->payload([$staff->id], [
            'priority' => 'directive', 'subject' => 'Directive-only subject',
        ]))->assertRedirect();
        $letter = Letter::sole();
        $this->assertSame('directive', $letter->priority);
        $this->assertSame('directive', $letter->versions()->firstOrFail()->snapshot['priority']);
        $this->assertDatabaseHas('notifications', [
            'user_id' => $staff->id, 'type' => 'correspondence',
            'notifiable_id' => $letter->id, 'priority' => 'directive',
        ]);

        $this->actingAs($staff)->get('/correspondence?box=inbox&priority=directive')
            ->assertOk()->assertSee('Directive-only subject')->assertSee('ابلاغی');
        $this->get('/correspondence/'.$letter->id)->assertOk()->assertSee('ابلاغی');
        $this->get('/correspondence?box=inbox&priority=normal')
            ->assertOk()->assertDontSee('Directive-only subject');

        // Staff may reply normally to an authorized manager but cannot issue a directive reply.
        $this->post('/correspondence', $this->payload([$manager->id], [
            'priority' => 'directive', 'related_letter_id' => $letter->id, 'relation_type' => 'reply',
        ]))->assertSessionHasErrors('priority');
        $this->post('/correspondence', $this->payload([$manager->id], [
            'related_letter_id' => $letter->id, 'relation_type' => 'reply',
        ]))->assertRedirect();
        $this->assertSame(2, Letter::count());
    }

    public function test_directive_is_revalidated_on_draft_send_and_sent_letter_edit(): void
    {
        $chart = $this->chart();
        $manager = $chart['salesManager'];
        $staff = $chart['salesStaffOne'];
        $this->actingAs($manager)->post('/correspondence', $this->payload([$staff->id], [
            'intent' => 'draft', 'priority' => 'directive',
        ]))->assertRedirect();
        $draft = Letter::sole();
        $this->get('/correspondence/'.$draft->id.'/edit')->assertOk()->assertSee('value="directive"', false);

        $this->post('/correspondence', $this->payload([$staff->id]))->assertRedirect();
        $sent = Letter::whereNotNull('sent_at')->sole();
        $this->put('/correspondence/'.$sent->id, [
            'intent' => 'update', 'subject' => 'Revised', 'body' => 'Revised body', 'priority' => 'directive',
        ])->assertRedirect();
        $this->assertSame('directive', $sent->fresh()->priority);

        $manager->update(['organization_level' => 'staff']);
        $this->get('/correspondence/'.$draft->id.'/edit')->assertOk()->assertDontSee('value="directive"', false);
        $this->put('/correspondence/'.$draft->id, [
            'intent' => 'send', 'subject' => 'Draft', 'body' => 'Draft body',
            'priority' => 'directive', 'to' => [$staff->id],
        ])->assertSessionHasErrors('priority');
        $this->assertNull($draft->fresh()->sent_at);
        $this->put('/correspondence/'.$sent->id, [
            'intent' => 'update', 'subject' => 'Rejected edit', 'body' => 'Body', 'priority' => 'directive',
        ])->assertSessionHasErrors('priority');
        $this->assertSame('Revised', $sent->fresh()->subject);
        $this->assertSame('directive', $sent->fresh()->priority);
    }

    public function test_staff_can_contact_only_same_unit_staff_and_their_own_unit_manager_and_supervisor(): void
    {
        $chart = $this->chart();
        $people = app(RecipientPolicy::class)->availableTo($chart['salesStaffOne'])->modelKeys();

        $this->assertEqualsCanonicalizing([
            $chart['salesStaffTwo']->id,
            $chart['salesStaffThree']->id,
            $chart['salesSupervisor']->id,
            $chart['salesManager']->id,
        ], $people);
        $this->assertNotContains($chart['internal']->id, $people);
        $this->assertNotContains($chart['secondSupervisor']->id, $people);
        $this->assertNotContains($chart['financeManager']->id, $people);
        $this->assertNotContains($chart['financeStaff']->id, $people);
    }

    public function test_managers_and_supervisors_can_contact_each_other_across_units_but_staff_contacts_stay_in_their_branch(): void
    {
        $chart = $this->chart();
        $policy = app(RecipientPolicy::class);

        $managementRecipients = $policy->availableTo($chart['salesManager'])->modelKeys();
        foreach (['ceo', 'executive', 'internal', 'salesSupervisor', 'secondSupervisor', 'financeManager', 'financeSupervisor'] as $key) {
            $this->assertContains($chart[$key]->id, $managementRecipients);
        }
        $this->assertContains($chart['salesStaffOne']->id, $managementRecipients);
        $this->assertContains($chart['salesStaffThree']->id, $managementRecipients);
        $this->assertNotContains($chart['financeStaff']->id, $managementRecipients);

        $supervisorRecipients = $policy->availableTo($chart['salesSupervisor'])->modelKeys();
        $this->assertContains($chart['salesStaffOne']->id, $supervisorRecipients);
        $this->assertContains($chart['salesStaffTwo']->id, $supervisorRecipients);
        $this->assertNotContains($chart['salesStaffThree']->id, $supervisorRecipients);
        $this->assertContains($chart['financeManager']->id, $supervisorRecipients);
        $this->assertContains($chart['financeSupervisor']->id, $supervisorRecipients);
    }

    public function test_unknown_hidden_inactive_and_out_of_chart_users_fail_closed(): void
    {
        $chart = $this->chart();
        $hidden = $this->person('staff', 'فروش', $chart['salesSupervisor'], ['show_in_organization_chart' => false]);
        $inactive = $this->person('staff', 'فروش', $chart['salesSupervisor'], ['is_active' => false]);
        $unknown = $this->person('staff', 'فروش', $chart['salesSupervisor'], ['organization_level' => null]);
        $unknownSender = $this->person('unknown', 'فروش');
        $policy = app(RecipientPolicy::class);

        $recipients = $policy->availableTo($chart['salesStaffOne'])->modelKeys();
        $this->assertNotContains($hidden->id, $recipients);
        $this->assertNotContains($inactive->id, $recipients);
        $this->assertNotContains($unknown->id, $recipients);
        $this->assertSame([], $policy->availableTo($unknownSender)->modelKeys());
    }

    public function test_http_send_and_referral_reject_forged_cross_unit_recipients(): void
    {
        $chart = $this->chart();
        $this->actingAs($chart['salesStaffOne'])
            ->post('/correspondence', $this->payload([$chart['financeStaff']->id]))
            ->assertSessionHasErrors('to');
        $this->assertSame(0, Letter::count());

        $this->post('/correspondence', $this->payload([$chart['salesStaffTwo']->id], [
            'cc' => [$chart['financeStaff']->id],
        ]))->assertSessionHasErrors('cc');
        $this->assertSame(0, Letter::count());

        $this->actingAs($chart['salesManager'])
            ->post('/correspondence', $this->payload([$chart['salesStaffOne']->id]))
            ->assertRedirect();
        $letter = Letter::firstOrFail();

        $this->actingAs($chart['salesStaffOne'])
            ->post('/correspondence/'.$letter->id.'/refer', [
                'targets' => [$chart['financeStaff']->id],
                'note' => 'ارجاع آزمایشی',
            ])
            ->assertSessionHasErrors('targets');
        $this->assertSame(0, $letter->referrals()->count());
    }

    public function test_reply_revalidates_all_existing_participants_against_the_current_chart(): void
    {
        $chart = $this->chart();
        $this->actingAs($chart['salesManager'])
            ->post('/correspondence', $this->payload([$chart['salesStaffOne']->id]))
            ->assertRedirect();
        $letter = Letter::firstOrFail();

        // A chart edit after the original send must not silently preserve old reply access.
        $chart['salesManager']->update(['department' => 'مالی']);
        $this->actingAs($chart['salesStaffOne'])
            ->post('/correspondence/'.$letter->id.'/reply', ['body' => 'پاسخ پس از تغییر چارت'])
            ->assertSessionHasErrors('body');

        $this->assertSame(0, $letter->events()->where('type', 'reply')->count());
    }

    public function test_related_reply_recipient_is_revalidated_and_not_preselected_when_no_longer_allowed(): void
    {
        $chart = $this->chart();
        $this->actingAs($chart['salesManager'])
            ->post('/correspondence', $this->payload([$chart['salesStaffOne']->id]))
            ->assertRedirect();
        $letter = Letter::firstOrFail();
        $chart['salesManager']->update(['department' => 'مالی']);

        $this->actingAs($chart['salesStaffOne'])
            ->get('/correspondence/create?related='.$letter->id.'&type=reply')
            ->assertOk()
            ->assertSee('فرستنده نامه مبنا طبق چارت فعلی در فهرست گیرندگان مجاز نیست')
            ->assertSee('data-co-reply-blocked', false)
            ->assertDontSee('data-co-fixed-recipient', false)
            ->assertDontSee('type="checkbox" name="to[]"', false)
            ->assertViewHas('people', fn ($people) => ! $people->contains('id', $chart['salesManager']->id));

        $this->post('/correspondence', $this->payload([$chart['salesManager']->id], [
            'related_letter_id' => $letter->id,
            'relation_type' => 'reply',
        ]))->assertSessionHasErrors('to');
        $this->post('/correspondence', $this->payload([], [
            'related_letter_id' => $letter->id,
            'relation_type' => 'reply',
        ]))->assertSessionHasErrors('to');
        $this->assertSame(1, Letter::count());
    }
}
