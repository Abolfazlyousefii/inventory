<?php

use App\Http\Controllers\CorrespondenceController;
use App\Http\Controllers\PersonnelWorkflowController;
use App\Http\Middleware\ProtectPersonnelCsrf;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', ProtectPersonnelCsrf::class])->prefix('correspondence')->name('correspondence.')->controller(CorrespondenceController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::get('/new', 'chooseType')->name('choose-type');
    Route::get('/create', 'create')->name('create');
    Route::post('/', 'store')->name('store');
    Route::get('/{letter}', 'show')->whereNumber('letter')->name('show');
    Route::get('/{letter}/edit', 'edit')->whereNumber('letter')->name('edit');
    Route::put('/{letter}', 'update')->whereNumber('letter')->name('update');
    Route::put('/{letter}/recipients', 'updateRecipients')->whereNumber('letter')->name('recipients.update');
    Route::delete('/{letter}', 'destroy')->whereNumber('letter')->name('destroy');
    Route::post('/{letter}/archive', 'archive')->whereNumber('letter')->name('archive');
    Route::post('/{letter}/restore', 'restore')->whereNumber('letter')->name('restore');
    Route::post('/{letter}/refer', 'refer')->whereNumber('letter')->name('refer');
    Route::post('/{letter}/referrals/{referral}', 'referralStatus')->whereNumber(['letter','referral'])->name('referral-status');
    Route::post('/{letter}/reply', 'reply')->whereNumber('letter')->name('reply');
    Route::post('/{letter}/discussion', 'discuss')->whereNumber('letter')->name('discussion.store');
    Route::post('/{letter}/status', 'status')->whereNumber('letter')->name('status');
    Route::post('/{letter}/close', 'close')->whereNumber('letter')->name('close');
    Route::get('/{letter}/attachments/{attachment}', 'download')->whereNumber(['letter','attachment'])->name('download');
});

Route::middleware(['auth', ProtectPersonnelCsrf::class])->prefix('correspondence')->name('correspondence.')->group(function () {
    foreach (['advances' => 'advance', 'expenses' => 'expense'] as $path => $kind) {
        Route::prefix($path)->name($path.'.')->controller(PersonnelWorkflowController::class)->group(function () use ($kind) {
            Route::get('/', 'index')->defaults('kind', $kind)->name('index');
            Route::get('/create', 'create')->defaults('kind', $kind)->name('create');
            Route::post('/', 'store')->defaults('kind', $kind)->name('store');
            Route::get('/{entry}', 'show')->whereNumber('entry')->defaults('kind', $kind)->name('show');
            Route::post('/{entry}/decision', 'decision')->whereNumber('entry')->defaults('kind', $kind)->name('decision');
            Route::get('/{entry}/print', 'printPaymentRequest')->whereNumber('entry')->defaults('kind', $kind)->name('print');
        });
    }
});
