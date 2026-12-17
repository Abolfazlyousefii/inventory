<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\ActivityLogger;
use App\Support\FirstAllowedPageResolver;
use App\Support\OtpPasswordSetup;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

final class OtpPasswordSetupController extends Controller
{
    public function __invoke(Request $request, FirstAllowedPageResolver $resolver): RedirectResponse
    {
        $user = $request->user();
        // The form never accepts a target account identifier.
        abort_if($request->has('user_id'), 403);

        // Dismissing the offer only consumes this session's proof, even if it has expired.
        if ($request->boolean('skip')) {
            OtpPasswordSetup::clear($request);

            return redirect()->to($resolver->destination($user, $request));
        }

        abort_unless(OtpPasswordSetup::recent($request, $user), 403,
            'برای تنظیم رمز، دوباره با کد پیامکی وارد شوید.');

        $validator = Validator::make($request->only('password', 'password_confirmation'), [
            'password' => ['required', 'string', Password::defaults()],
            'password_confirmation' => ['required', 'string', 'same:password'],
        ], [
            'password.required' => 'رمز جدید را وارد کنید.',
            'password.string' => 'رمز جدید باید متن باشد.',
            'password.min' => 'رمز جدید باید حداقل :min نویسه داشته باشد.',
            'password_confirmation.required' => 'تکرار رمز جدید را وارد کنید.',
            'password_confirmation.same' => 'رمز جدید و تکرار آن یکسان نیستند.',
        ], ['password' => 'رمز جدید', 'password_confirmation' => 'تکرار رمز جدید']);

        if ($validator->fails()) {
            return redirect()->to(OtpPasswordSetup::destination($request))
                ->withErrors($validator, 'otpPasswordSetup');
        }

        // Lock the account and recheck the proof against the current password version.
        // Even a concurrent request with a stale session cannot reuse the proof.
        $updated = DB::transaction(function () use ($request, $user, $validator): User {
            $locked = User::query()->lockForUpdate()->findOrFail($user->getKey());
            abort_unless(OtpPasswordSetup::recent($request, $locked), 403,
                'برای تنظیم رمز، دوباره با کد پیامکی وارد شوید.');
            $locked->forceFill([
                'password' => Hash::make($validator->validated()['password']), // The hashed cast recognizes this hash.
                'remember_token' => Str::random(60),
            ])->save();
            // Revoke persisted sessions on the configured database session store.
            // The current session is destroyed and re-created after the transaction.
            if (config('session.driver') === 'database') {
                DB::connection(config('session.connection'))->table(config('session.table', 'sessions'))
                    ->where('user_id', $locked->getKey())
                    ->where('id', '!=', $request->session()->getId())->delete();
            }
            ActivityLogger::logForActor($locked->getKey(), 'otp_password_setup', $locked, 'تنظیم رمز پس از ورود پیامکی', ['method' => 'otp']);
            return $locked;
        });

        OtpPasswordSetup::clear($request);
        $request->session()->regenerate(true);

        return redirect()->to($resolver->destination($updated, $request))
            ->with('success', 'رمز عبور با موفقیت ذخیره شد.');
    }
}
