<?php

namespace Tests\Feature;

use App\Contracts\OtpSender;
use App\Http\Middleware\ProtectAuthenticationCsrf;
use App\Models\User;
use App\Models\UserLoginCode;
use App\Support\OtpPasswordSetup;
use App\Support\PhoneNormalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\DatabaseSessionHandler;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\TracksBrowserSession;
use Tests\TestCase;

class UserOtpPasswordSetupTest extends TestCase
{
    use RefreshDatabase, TracksBrowserSession;

    protected function setUp(): void
    {
        parent::setUp();
        $this->trackBrowserSession();
        config(['cache.default' => 'array', 'jahesh.otp.user_cooldown_seconds' => 60,
            'jahesh.otp.expires_minutes' => 5, 'jahesh.otp.password_setup_minutes' => 10]);
    }

    private function account(array $attributes = []): User
    {
        return User::factory()->create($attributes + [
            'is_active' => true, 'can_access_erp' => true, 'password' => Hash::make('password'),
        ]);
    }

    private function sender(): OtpSender
    {
        $sender = new class implements OtpSender {
            public ?string $code = null;
            public int $calls = 0;
            public bool $fail = false;

            public function send(string $phone, string $code): void
            {
                $this->calls++;
                if ($this->fail) {
                    throw new \RuntimeException('Synthetic transport failure');
                }
                $this->code = $code;
            }
        };
        $this->app->instance(OtpSender::class, $sender);
        return $sender;
    }

    private function issue(User $user): string
    {
        $this->assertTrue(Schema::hasTable('user_login_codes'), 'ERP OTP storage migration is missing from the test database.');
        $response = $this->post(route('login.otp.request'), ['phone' => $user->phone]);
        $exception = $response->baseResponse->exception ?? null;
        if ($response->getStatusCode() >= 500 && $exception instanceof \Throwable) {
            // Identify unexpected failures without printing SQL bindings, OTPs or credentials.
            $this->fail(sprintf('ERP OTP request: %s in %s:%d', $exception::class, basename($exception->getFile()), $exception->getLine()));
        }
        $response->assertRedirect(route('login.otp'))->assertSessionHasNoErrors();
        $challenge = session('user_otp_challenge.id');
        $this->assertIsString($challenge);
        return $challenge;
    }

    private function otpLogin(User $user): void
    {
        $sender = $this->sender();
        $challenge = $this->issue($user);
        $this->assertIsString($sender->code, 'The fake SMS sender did not receive a code.');
        $this->post(route('login.otp.verify'), ['challenge' => $challenge, 'code' => $sender->code])
            ->assertRedirect(route('access.unassigned'))->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($user, 'web');
        $this->assertTrue(OtpPasswordSetup::recent(request(), $user),
            'Successful OTP verification must create a valid recent proof before redirecting.');
        $this->reloadPersistedBrowserSession();
    }

    public function test_erp_otp_storage_exists_in_migrated_test_database(): void
    {
        $this->assertTrue(Schema::hasColumns('user_login_codes', [
            'id', 'user_id', 'phone', 'code_hash', 'attempts', 'expires_at', 'consumed_at', 'created_at', 'updated_at',
        ]));
    }

    public function test_erp_otp_compatibility_migration_preserves_existing_records(): void
    {
        $user = $this->account();
        $record = UserLoginCode::create([
            'user_id' => $user->id,
            'phone' => $user->phone,
            'code_hash' => Hash::make('123456'),
            'expires_at' => now()->addMinutes(5),
        ]);
        $migration = require database_path('migrations/2026_12_13_000001_ensure_user_login_codes_table_exists.php');
        $migration->up();
        $migration->down();
        $this->assertDatabaseHas('user_login_codes', ['id' => $record->id, 'user_id' => $user->id]);
    }

    public function test_otp_login_offers_password_setup_and_can_save_a_new_password(): void
    {
        $user = $this->account();
        $oldToken = $user->remember_token;
        $this->otpLogin($user);
        $page = $this->get(route('access.unassigned'))->assertOk();
        $this->assertAuthenticatedAs($user, 'web');
        $this->assertTrue(OtpPasswordSetup::recent(request(), $user),
            'The recent proof must survive the redirect using the returned session cookie.');
        $this->assertTrue(str_contains($page->getContent(), 'otp-password-setup-dialog'),
            'Valid local OTP proof must render the password setup dialog.');
        $this->get(route('access.unassigned'))->assertOk()->assertSee('otp-password-setup-dialog')
            ->assertDontSee('data-erp-auth-required', false)->assertSee('data-erp-auth-dismiss', false);
        $this->getJson(route('session.csrf-token'))->assertOk()->assertJsonPath('ok', true);
        $previousSessionId = session()->getId();
        $this->put(route('password.otp-setup'), ['password' => 'New-Synthetic-Password-27', 'password_confirmation' => 'New-Synthetic-Password-27'])
            ->assertRedirect(route('access.unassigned'))->assertSessionHas('success');
        $this->assertFalse(hash_equals($previousSessionId, session()->getId()), 'Password setup must rotate the session ID.');
        $this->assertFalse(OtpPasswordSetup::recent(request(), $user), 'A successful setup must consume the proof.');
        $user->refresh();
        $this->assertTrue(Hash::check('New-Synthetic-Password-27', $user->password));
        $this->assertFalse(Hash::check('password', $user->password));
        $this->assertFalse(hash_equals((string) $oldToken, (string) $user->remember_token),
            'Password setup must rotate the remember token.');
        $this->reloadPersistedBrowserSession();
        $this->get(route('access.unassigned'))->assertOk()->assertDontSee('otp-password-setup-dialog');
        $this->assertAuthenticatedAs($user, 'web');
        $this->put(route('password.otp-setup'), ['password' => 'Another-Test-Password-27', 'password_confirmation' => 'Another-Test-Password-27'])->assertForbidden();
        $this->post(route('logout'))->assertRedirect(route('login'));
        $this->post(route('login'), ['phone' => $user->phone, 'password' => 'password'])->assertSessionHasErrors('phone');
        $this->assertGuest('web');
        $this->post(route('login'), ['phone' => $user->phone, 'password' => 'New-Synthetic-Password-27'])
            ->assertRedirect(route('access.unassigned'))->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($user);
        $this->get(route('access.unassigned'))->assertDontSee('otp-password-setup-dialog');
    }

    public function test_otp_password_setup_can_be_skipped_without_changing_the_account(): void
    {
        $user = $this->account();
        $oldPassword = $user->password;
        $oldToken = $user->remember_token;
        $this->otpLogin($user);
        $this->get(route('access.unassigned'))->assertOk()->assertSee('data-erp-auth-dismiss', false);
        $this->getJson(route('session.csrf-token'))->assertOk()->assertJsonPath('ok', true);

        $this->put(route('password.otp-setup'), ['skip' => '1'])
            ->assertRedirect(route('access.unassigned'))->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($user, 'web');
        $this->assertFalse(OtpPasswordSetup::pending(request(), $user));
        $this->reloadPersistedBrowserSession();
        $this->get(route('access.unassigned'))->assertOk()->assertDontSee('otp-password-setup-dialog');
        $this->assertAuthenticatedAs($user, 'web');
        $this->assertSame($oldPassword, $user->fresh()->password);
        $this->assertSame($oldToken, $user->fresh()->remember_token);
        $this->put(route('password.otp-setup'), [
            'password' => 'Synthetic-New-Password-27',
            'password_confirmation' => 'Synthetic-New-Password-27',
        ])->assertForbidden();
        $this->post(route('logout'))->assertRedirect(route('login'));
        $this->post(route('login'), ['phone' => $user->phone, 'password' => 'password'])
            ->assertRedirect(route('access.unassigned'))->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($user, 'web');
        $this->get(route('access.unassigned'))->assertOk()->assertDontSee('otp-password-setup-dialog');
    }

    public function test_password_login_does_not_force_setup_and_otp_setup_is_available_to_every_account(): void
    {
        $user = $this->account();
        $this->post(route('login'), ['phone' => $user->phone, 'password' => 'password'])
            ->assertSessionHasNoErrors()->assertRedirect(route('access.unassigned'));
        $this->assertAuthenticatedAs($user, 'web');
        $this->put(route('password.otp-setup'), [])->assertForbidden();
        $this->get(route('access.unassigned'))->assertOk()->assertDontSee('otp-password-setup-dialog');
        $this->post(route('logout'));
        // Legacy CRM metadata must not block local password setup now that CRM is retired.
        $account = $this->account(['crm_user_id' => '12345']);
        $this->otpLogin($account);
        $page = $this->get(route('access.unassigned'))->assertOk()->assertSee('otp-password-setup-dialog')
            ->assertSee('name="password"', false)->assertDontSee('CRM');
        $this->put(route('password.otp-setup'), [
            'password' => 'Synthetic-New-Password-27',
            'password_confirmation' => 'Synthetic-New-Password-27',
        ])->assertRedirect(route('access.unassigned'))->assertSessionHas('success');
        $this->assertTrue(Hash::check('Synthetic-New-Password-27', $account->fresh()->password));
    }

    public function test_expired_recent_auth_cannot_change_password(): void
    {
        $user = $this->account();
        $this->otpLogin($user);
        $this->get(route('access.unassigned'))->assertOk()->assertSee('otp-password-setup-dialog');
        $this->assertTrue(OtpPasswordSetup::recent(request(), $user));
        $this->travel(11)->minutes();
        $this->get(route('access.unassigned'))->assertOk()->assertDontSee('otp-password-setup-dialog');
        $this->assertAuthenticatedAs($user, 'web');
        $this->assertFalse(OtpPasswordSetup::pending(request(), $user));
        $this->put(route('password.otp-setup'), [
            'password' => 'Synthetic-New-Password-27',
            'password_confirmation' => 'Synthetic-New-Password-27',
        ])->assertForbidden();
        $this->put(route('password.otp-setup'), ['skip' => '1'])->assertRedirect(route('access.unassigned'));
        $this->assertAuthenticatedAs($user, 'web');
        $this->assertTrue(Hash::check('password', $user->fresh()->password));
    }

    public function test_invalid_password_reopens_optional_setup_without_flashing_secrets(): void
    {
        $user = $this->account();
        $this->otpLogin($user);
        $this->get(route('access.unassigned'))->assertOk()->assertSee('otp-password-setup-dialog');
        $this->from(route('access.unassigned'))->put(route('password.otp-setup'), ['password' => 'x', 'password_confirmation' => 'y'])
            ->assertRedirect(route('access.unassigned'))
            ->assertSessionHasErrorsIn('otpPasswordSetup', ['password', 'password_confirmation'])
            ->assertSessionMissing('_old_input.password')->assertSessionMissing('_old_input.password_confirmation');
        $this->get(route('access.unassigned'))->assertSee('otp-password-setup-dialog');
        $this->assertTrue(Hash::check('password', $user->fresh()->password));
    }

    public function test_unknown_phone_has_same_challenge_and_public_message_and_resend_is_limited(): void
    {
        $sender = $this->sender();
        $user = $this->account();
        $challenge = $this->issue($user);
        $status = session('status');
        $this->post(route('login.otp.request'), ['challenge' => $challenge])->assertSessionHasErrors('phone');
        $this->assertSame(1, $sender->calls);
        $this->post(route('login.otp.edit'), ['challenge' => $challenge])->assertRedirect();
        $this->post(route('login.otp.request'), ['phone' => '09123456780'])->assertSessionHas('status', $status);
        $this->assertSame(1, $sender->calls);
        $this->assertNotNull(session('user_otp_challenge.id'));
        $this->post(route('login.otp.verify'), ['challenge' => $challenge, 'code' => $sender->code])->assertRedirect();
        $this->assertGuest();
    }

    public function test_persian_otp_is_accepted_and_cannot_be_replayed(): void
    {
        $sender = $this->sender();
        $user = $this->account();
        $challenge = $this->issue($user);
        $code = strtr($sender->code, array_combine(str_split('0123456789'), preg_split('//u', '۰۱۲۳۴۵۶۷۸۹', -1, PREG_SPLIT_NO_EMPTY)));
        $this->post(route('login.otp.verify'), ['challenge' => $challenge, 'code' => $code])->assertRedirect();
        $this->assertAuthenticatedAs($user);
        $this->assertNotNull(UserLoginCode::where('user_id', $user->id)->firstOrFail()->consumed_at);
        $this->post(route('logout'));
        $this->post(route('login.otp.verify'), ['challenge' => $challenge, 'code' => $code])->assertRedirect();
        $this->assertGuest();
    }

    public function test_auto_verification_returns_success_only_after_the_server_accepts_the_otp(): void
    {
        $sender = $this->sender();
        $user = $this->account();
        $challenge = $this->issue($user);
        $wrongCode = $sender->code === '111111' ? '222222' : '111111';

        $this->postJson(route('login.otp.verify'), ['challenge' => $challenge, 'code' => $wrongCode])
            ->assertStatus(422)->assertJsonPath('ok', false);
        $this->assertGuest('web');

        $this->postJson(route('login.otp.verify'), ['challenge' => $challenge, 'code' => $sender->code])
            ->assertOk()->assertJsonPath('ok', true)
            ->assertJsonPath('redirect', route('access.unassigned', [], false));
        $this->assertAuthenticatedAs($user, 'web');
        $this->assertTrue(OtpPasswordSetup::recent(request(), $user));
    }

    public function test_failed_delivery_is_publicly_indistinguishable_and_preserves_a_valid_code(): void
    {
        $sender = $this->sender();
        $user = $this->account();
        $challenge = $this->issue($user);
        $status = session('status');
        $record = UserLoginCode::where('user_id', $user->id)->sole();
        $this->travel(61)->seconds();
        $sender->fail = true;
        $this->post(route('login.otp.request'), ['challenge' => $challenge])->assertSessionHas('status', $status);
        $this->assertSame(2, $sender->calls);
        $this->assertNull($record->fresh()->consumed_at);
        $this->assertSame(1, UserLoginCode::where('user_id', $user->id)->count());
        $this->post(route('login.otp.verify'), ['challenge' => session('user_otp_challenge.id'), 'code' => $sender->code])->assertRedirect();
        $this->assertAuthenticatedAs($user);
    }

    public function test_expired_code_and_attempt_limit_are_enforced_before_login(): void
    {
        config(['jahesh.otp.expires_minutes' => 1]);
        $sender = $this->sender();
        $user = $this->account();
        $challenge = $this->issue($user);
        $this->travel(61)->seconds();
        $this->post(route('login.otp.verify'), ['challenge' => $challenge, 'code' => $sender->code])->assertSessionHasErrors('code');
        $this->assertGuest();
        $this->post(route('login.otp.request'), ['challenge' => $challenge])->assertRedirect();
        $challenge = session('user_otp_challenge.id');
        $wrongCode = $sender->code === '111111' ? '222222' : '111111';
        for ($i = 0; $i < 5; $i++) {
            $this->post(route('login.otp.verify'), ['challenge' => $challenge, 'code' => $wrongCode])->assertSessionHasErrors('code');
        }
        $this->post(route('login.otp.verify'), ['challenge' => $challenge, 'code' => $sender->code])->assertSessionHasErrors('code');
        $this->assertGuest();
        $this->assertSame(5, UserLoginCode::where('user_id', $user->id)->latest('id')->firstOrFail()->attempts);
        $this->assertNull(session('_old_input.code'));
    }

    public function test_account_selector_and_another_accounts_proof_are_rejected(): void
    {
        $user = $this->account();
        $other = $this->account();
        $this->otpLogin($user);
        $payload = ['password' => 'Synthetic-New-Password-27', 'password_confirmation' => 'Synthetic-New-Password-27'];
        $this->put(route('password.otp-setup'), $payload + ['user_id' => $other->id])->assertForbidden();
        $this->assertTrue(OtpPasswordSetup::recent(request(), $user), 'A forbidden account selector must not consume the valid proof.');
        // Simulate a different authenticated account encountering the original
        // account's proof, without issuing a new OTP or altering the proof.
        $this->actingAs($other, 'web')->put(route('password.otp-setup'), $payload)->assertForbidden();
        $this->assertTrue(Hash::check('password', $user->fresh()->password));
        $this->assertTrue(Hash::check('password', $other->fresh()->password));
    }

    public function test_recent_proof_cannot_be_used_after_the_session_cookie_is_lost(): void
    {
        $user = $this->account();
        $this->otpLogin($user);
        $this->get(route('access.unassigned'))->assertOk()->assertSee('otp-password-setup-dialog');
        $this->assertTrue(OtpPasswordSetup::recent(request(), $user));

        // Deliberately keep the in-memory authenticated guard and proof, but
        // stop sending the original browser cookie. The binding must still fail.
        $this->forgetBrowserSessionCookie();
        $this->put(route('password.otp-setup'), [
            'password' => 'Synthetic-New-Password-27',
            'password_confirmation' => 'Synthetic-New-Password-27',
        ])->assertRedirect(route('login.otp'));
        $this->assertGuest('web');
        $this->assertTrue(Hash::check('password', $user->fresh()->password));
    }

    public function test_password_login_normalizes_phone(): void
    {
        $user = $this->account(['phone' => '09123456781']);
        $this->assertTrue(Hash::check('password', $user->fresh()->password));
        foreach (['09123456781', '۰۹۱۲۳۴۵۶۷۸۱', '٠٩١٢٣٤٥٦٧٨١', '+98 912 345 6781'] as $phone) {
            $this->assertSame($user->phone, PhoneNormalizer::normalize($phone));
            $this->post(route('login'), ['phone' => $phone, 'password' => 'password'])
                ->assertSessionHasNoErrors()->assertRedirect(route('access.unassigned'));
            $this->assertAuthenticatedAs($user, 'web');
            $this->post(route('logout'))->assertRedirect(route('login'));
            $this->assertGuest('web');
        }
    }

    public function test_password_login_rejects_disabled_or_site_only_accounts(): void
    {
        foreach ([['is_active' => false], ['can_access_erp' => false]] as $attributes) {
            $blocked = $this->account($attributes);
            $this->post(route('login'), ['phone' => $blocked->phone, 'password' => 'password'])->assertSessionHasErrors('phone');
            $this->assertGuest();
        }
    }

    public function test_ordinary_password_change_still_requires_the_current_password(): void
    {
        $user = $this->account();
        $this->actingAs($user)->put(route('password.update'), ['password' => 'Synthetic-New-Password-27', 'password_confirmation' => 'Synthetic-New-Password-27'])
            ->assertSessionHasErrorsIn('updatePassword', 'current_password');
        $this->assertTrue(Hash::check('password', $user->fresh()->password));
    }

    public function test_ordinary_password_change_is_available_without_legacy_crm_restrictions(): void
    {
        $user = $this->account(['crm_user_id' => 'legacy-123']);
        $this->actingAs($user)->put(route('password.update'), [
            'current_password' => 'password',
            'password' => 'Synthetic-New-Password-27',
            'password_confirmation' => 'Synthetic-New-Password-27',
        ])->assertRedirect()->assertSessionHas('status', 'password-updated');

        $this->assertTrue(Hash::check('Synthetic-New-Password-27', $user->fresh()->password));
    }

    public function test_setup_rejects_missing_csrf_even_with_a_valid_recent_proof(): void
    {
        $user = $this->account();
        $this->otpLogin($user);
        $this->get(route('access.unassigned'))->assertOk()->assertSee('otp-password-setup-dialog');
        $this->assertTrue(OtpPasswordSetup::recent(request(), $user));
        $this->app->bind(ProtectAuthenticationCsrf::class, fn ($app) => new class($app, $app['encrypter']) extends ProtectAuthenticationCsrf {
            protected function runningUnitTests() { return false; }
        });
        $this->putJson(route('password.otp-setup'), ['password' => 'Synthetic-New-Password-27', 'password_confirmation' => 'Synthetic-New-Password-27'])->assertStatus(419);
        $this->putJson(route('password.otp-setup'), ['skip' => '1'])->assertStatus(419);
        $this->assertTrue(Hash::check('password', $user->fresh()->password));
    }

    public function test_database_session_revocation_targets_only_the_otp_account(): void
    {
        // Select the real database session handler before the first HTTP request.
        config(['session.driver' => 'database', 'session.connection' => null, 'session.table' => 'sessions']);
        // Refresh any guard/store singletons resolved while booting the test app.
        Auth::forgetGuards();
        $this->app->forgetInstance('auth.driver');
        $this->app->forgetInstance('session.store');
        $user = $this->account();
        $other = $this->account();
        $this->otpLogin($user);
        $this->get(route('access.unassigned'))->assertOk()->assertSee('otp-password-setup-dialog');
        $this->assertInstanceOf(DatabaseSessionHandler::class, request()->session()->getHandler());
        $previousSessionId = session()->getId();
        $this->assertTrue(DB::table('sessions')->where('id', $previousSessionId)->where('user_id', $user->id)->exists(),
            'The authenticated browser must have a persisted database session.');
        foreach (['other-device' => $user, 'unrelated-account' => $other] as $id => $owner) {
            DB::table('sessions')->insert(['id' => $id, 'user_id' => $owner->id, 'payload' => '', 'last_activity' => now()->timestamp]);
        }
        $this->put(route('password.otp-setup'), ['password' => 'Synthetic-New-Password-27', 'password_confirmation' => 'Synthetic-New-Password-27'])
            ->assertRedirect(route('access.unassigned'))->assertSessionHas('success');
        $this->assertDatabaseMissing('sessions', ['id' => 'other-device']);
        $this->assertDatabaseHas('sessions', ['id' => 'unrelated-account']);
        $this->assertFalse(DB::table('sessions')->where('id', $previousSessionId)->exists(),
            'The prior browser session must be destroyed.');
        $this->assertTrue(DB::table('sessions')->where('id', session()->getId())->where('user_id', $user->id)->exists(),
            'The rotated browser session must be persisted.');
        $this->reloadPersistedBrowserSession();
        $this->get(route('access.unassigned'))->assertOk()->assertDontSee('otp-password-setup-dialog');
        $this->assertAuthenticatedAs($user, 'web');
    }

}
