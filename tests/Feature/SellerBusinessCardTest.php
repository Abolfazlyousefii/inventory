<?php

namespace Tests\Feature;

use App\Http\Middleware\ProtectSalesCsrf;
use App\Models\Customer;
use App\Models\SellerBusinessCardLead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SellerBusinessCardTest extends TestCase
{
    use RefreshDatabase;

    public function test_card_is_opened_from_the_existing_profile_menu_and_publication_is_explicit(): void
    {
        $seller = $this->seller();
        $this->get(route('seller-card.show'))->assertRedirect(route('login'));

        $this->actingAs($seller)->get(route('seller-card.show'))->assertOk()
            ->assertSee('app-user-menu')->assertSee(route('seller-card.show'))
            ->assertSee('کارت غیرفعال')->assertDontSee('data-card-qr', false)->assertDontSee('name="work_phone"', false);
        $public = $this->publish($seller);
        $this->get(route('seller-card.show'))->assertOk()->assertSee($public)->assertSee('data-card-qr', false);

        Auth::forgetGuards();
        $this->get($public)->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee($seller->name)->assertDontSee($seller->email)->assertSee('tel:+989121110000')->assertSee('ذخیره شماره فروشنده');
        $this->get($public.'/contact.vcf')->assertOk()->assertSee('TEL;TYPE=WORK,VOICE:+989121110000', false);

        $seller->forceFill(['phone' => '09121234567', 'profile_national_code' => '0012345679', 'profile_birth_date' => '1996-03-20'])->save();
        $this->get($public)->assertOk()->assertDontSee('tel:')->assertDontSee('0012345679')->assertDontSee('1996-03-20');
        $this->get($public.'/contact.vcf')->assertNotFound();

        $this->actingAs($seller)->post(route('seller-card.save'), ['is_published' => '1', 'work_phone' => '09129999999'])
            ->assertRedirect(route('seller-card.show'));
        $this->get($public.'/contact.vcf')->assertOk()->assertSee('TEL;TYPE=WORK,VOICE:+989121234567', false);

        $this->patch(route('profile.update'), ['contact_phone' => '۰۹۱۲۹۹۹۹۹۹۹'])->assertRedirect(route('profile.edit'));
        $this->get($public.'/contact.vcf')->assertNotFound();
        $this->get($public)->assertOk()->assertDontSee('tel:');
        $this->publish($seller->fresh());
        $this->get($public.'/contact.vcf')->assertOk()->assertSee('TEL;TYPE=WORK,VOICE:+989129999999', false);

        $this->post(route('seller-card.save'), ['is_published' => '0'])->assertRedirect(route('seller-card.show'));
        $this->get($public)->assertNotFound();
        $this->post($public.'/request', $this->lead())->assertNotFound();

        $this->publish($seller);
        $seller->update(['is_seller' => false]);
        $this->actingAs($seller->fresh())->get(route('seller-card.show'))->assertForbidden();
        $this->get($public)->assertNotFound();
    }

    public function test_requests_are_validated_deduplicated_and_only_visible_to_the_card_owner(): void
    {
        $seller = $this->seller();
        $other = $this->seller();
        $public = $this->publish($seller);
        $this->publish($other);

        Auth::forgetGuards();
        $this->postJson($public.'/request', ['name' => ' ', 'mobile' => ['012'], 'topic' => 'fake'])
            ->assertUnprocessable()->assertJsonValidationErrors(['name', 'mobile', 'topic']);
        $this->from(route('login'))->post($public.'/request', ['name' => 'نگین مرادی', 'mobile' => 'invalid', 'topic' => 'inquiry'])
            ->assertRedirect($public)->assertSessionHasErrors('mobile');
        $this->post($public.'/request', $this->lead() + ['status' => 'customer', 'note' => 'fake', 'user_id' => $other->id])
            ->assertRedirect($public);
        $this->get($public)->assertOk()->assertSee('درخواست شما ثبت شد');
        $this->post($public.'/request', array_replace($this->lead(), ['name' => 'ارسال تکراری', 'mobile' => '۰۹۱۲-۰۰۰-۲۳۴۵']))
            ->assertRedirect($public);
        $this->assertDatabaseCount('seller_business_card_leads', 1);
        $lead = SellerBusinessCardLead::firstOrFail();
        $this->assertSame('09120002345', $lead->mobile);
        $this->assertSame('نگین مرادی', $lead->name);
        $this->assertSame('new', $lead->status);
        $this->assertNull($lead->note);
        $this->post($public.'/request', array_replace($this->lead(), ['request_key' => (string) Str::uuid(), 'topic' => 'wholesale']))->assertRedirect($public);
        $this->assertDatabaseCount('seller_business_card_leads', 2);

        $this->actingAs($other)->get(route('seller-card.inbox'))->assertOk()->assertDontSee($lead->name);
        $this->get(route('seller-card.followup', $lead))->assertNotFound();
        $this->patch(route('seller-card.update-followup', $lead), ['status' => 'followed', 'version' => 1])->assertNotFound();

        $this->actingAs($seller)->get(route('seller-card.inbox', ['status' => 'new', 'q' => '۰۹۱۲']))
            ->assertOk()->assertSee($lead->name);
        $this->get(route('seller-card.followup', $lead))->assertOk()->assertSee($lead->shop);
        $this->patch(route('seller-card.update-followup', $lead), [
            'status' => 'followed', 'note' => 'لیست قیمت ارسال شد.', 'version' => 1,
            'due_date' => '۱۴۰۵/۰۹/۲۲', 'due_time' => '10:00',
        ])->assertRedirect(route('seller-card.inbox'));
        $this->assertDatabaseHas('seller_business_card_leads', [
            'id' => $lead->id, 'status' => 'followed', 'version' => 2,
            'note' => 'لیست قیمت ارسال شد.', 'due_at' => '2026-12-13 10:00:00',
        ]);
        $this->patch(route('seller-card.update-followup', $lead), ['status' => 'new', 'version' => 1])
            ->assertRedirect(route('seller-card.followup', $lead))->assertSessionHas('error');
    }

    public function test_customer_form_has_a_rate_limit_and_all_card_writes_use_csrf(): void
    {
        $public = $this->publish($this->seller());
        Auth::forgetGuards();
        for ($submission = 0; $submission < 6; $submission++) {
            $this->post($public.'/request', $this->lead())->assertRedirect($public);
        }
        $this->post($public.'/request', $this->lead())->assertTooManyRequests();
        foreach (['seller-card.public.store', 'seller-card.save', 'seller-card.update-followup', 'seller-card.register-person'] as $name) {
            $this->assertContains(ProtectSalesCsrf::class, app('router')->getRoutes()->getByName($name)->gatherMiddleware());
        }
    }

    public function test_registration_uses_existing_person_permissions_and_reuses_the_owned_customer(): void
    {
        $seller = $this->seller();
        $other = $this->seller();
        $public = $this->publish($seller);
        $this->post($public.'/request', $this->lead())->assertRedirect($public);
        $lead = SellerBusinessCardLead::firstOrFail();
        $target = route('seller-card.register-person', $lead);
        $this->post($target)->assertForbidden();

        $role = Role::findOrCreate('Admin', 'web');
        $other->assignRole($role);
        $this->actingAs($other)->post($target)->assertNotFound();
        $seller->assignRole($role);
        $this->actingAs($seller)->post($target)->assertRedirect(route('seller-card.inbox'));
        $this->post($target)->assertRedirect(route('seller-card.inbox'));

        $customer = Customer::firstOrFail();
        $this->assertSame($lead->name, $customer->display_name);
        $this->assertSame($lead->shop, $customer->company_name);
        $this->assertSame($seller->id, $customer->assignment->seller_id);
        $this->assertSame($customer->id, $lead->fresh()->customer_id);
        $this->assertSame('customer', $lead->fresh()->status);
        $this->get(route('persons.index', ['q' => $lead->mobile]))->assertOk()->assertSee($lead->name);

        $this->post($public.'/request', array_replace($this->lead(), ['request_key' => (string) Str::uuid()]))->assertRedirect($public);
        $second = SellerBusinessCardLead::latest('id')->firstOrFail();
        $this->post(route('seller-card.register-person', $second))->assertRedirect(route('seller-card.inbox'));
        $this->assertSame($customer->id, $second->fresh()->customer_id);
        $this->assertDatabaseCount('customers', 1);
    }

    private function seller(): User
    {
        return User::factory()->create(['is_active' => true, 'can_access_erp' => true, 'is_seller' => true, 'phone' => '09121110000']);
    }

    private function publish(User $seller): string
    {
        $this->actingAs($seller)->post(route('seller-card.save'), ['is_published' => '1'])->assertRedirect(route('seller-card.show'));

        return route('seller-card.public.show', $seller->sellerBusinessCard()->firstOrFail()->public_key);
    }

    private function lead(): array
    {
        return ['request_key' => '47fb749b-8134-45ca-9105-3d1c847bc582', 'name' => 'نگین مرادی', 'mobile' => '+۹۸ ۹۱۲ ۰۰۰ ۲۳۴۵', 'shop' => 'فروشگاه آفتاب', 'city' => 'گرگان', 'topic' => 'inquiry'];
    }
}
