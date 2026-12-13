<?php

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\ConfirmablePasswordController;
use App\Http\Controllers\Auth\EmailVerificationNotificationController;
use App\Http\Controllers\Auth\EmailVerificationPromptController;
use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\Auth\PasswordController;
use App\Http\Controllers\Auth\OtpPasswordSetupController;
use App\Http\Middleware\ProtectAuthenticationCsrf;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Http\Controllers\Auth\PhoneTokenLoginController;
use App\Http\Controllers\Auth\UserOtpLoginController;
use App\Http\Controllers\Auth\VerifyEmailController;
use Illuminate\Support\Facades\Route;


Route::get('auth/phone/verify', PhoneTokenLoginController::class)
    ->name('auth.phone.verify');

Route::middleware('guest')->group(function () {
    Route::get('login/otp', [UserOtpLoginController::class, 'create'])->name('login.otp');
    Route::post('login/otp/request', [UserOtpLoginController::class, 'request'])->middleware([ProtectAuthenticationCsrf::class, 'throttle:10,1'])->block(60, 10)->name('login.otp.request');
    Route::post('login/otp/verify', [UserOtpLoginController::class, 'verify'])->middleware([ProtectAuthenticationCsrf::class, 'throttle:15,1'])->block(60, 10)->name('login.otp.verify');

    Route::post('login/otp/edit', [UserOtpLoginController::class, 'edit'])->middleware(ProtectAuthenticationCsrf::class)->block(60, 10)->name('login.otp.edit');

    Route::get('login', [AuthenticatedSessionController::class, 'create'])
        ->name('login');

    Route::post('login', [AuthenticatedSessionController::class, 'store'])->middleware(ProtectAuthenticationCsrf::class)->block(60, 10);

    Route::get('forgot-password', [PasswordResetLinkController::class, 'create'])
        ->name('password.request');

    Route::post('forgot-password', [PasswordResetLinkController::class, 'store'])
        ->name('password.email');

    Route::get('reset-password/{token}', [NewPasswordController::class, 'create'])
        ->name('password.reset');

    Route::post('reset-password', [NewPasswordController::class, 'store'])
        ->name('password.store');
});

Route::middleware('auth')->group(function () {
    Route::get('verify-email', EmailVerificationPromptController::class)
        ->name('verification.notice');

    Route::get('verify-email/{id}/{hash}', VerifyEmailController::class)
        ->middleware(['signed', 'throttle:6,1'])
        ->name('verification.verify');

    Route::post('email/verification-notification', [EmailVerificationNotificationController::class, 'store'])
        ->middleware('throttle:6,1')
        ->name('verification.send');

    Route::get('confirm-password', [ConfirmablePasswordController::class, 'show'])
        ->name('password.confirm');

    Route::post('confirm-password', [ConfirmablePasswordController::class, 'store']);

    Route::put('password', [PasswordController::class, 'update'])->name('password.update');

    Route::put('password/otp-setup', OtpPasswordSetupController::class)
        ->middleware([ProtectAuthenticationCsrf::class, 'throttle:6,1,otp-password-setup'])->block(60, 10)->name('password.otp-setup');

    Route::post('logout', [AuthenticatedSessionController::class, 'destroy'])
        ->middleware(ProtectAuthenticationCsrf::class)->block(60, 10)->name('logout');
});
