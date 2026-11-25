<?php

use App\Http\Controllers\CorrespondenceController;
use App\Http\Middleware\ProtectPersonnelCsrf;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', ProtectPersonnelCsrf::class])->prefix('correspondence')->name('correspondence.')->controller(CorrespondenceController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::get('/create', 'create')->name('create');
    Route::post('/', 'store')->name('store');
    Route::get('/{letter}', 'show')->whereNumber('letter')->name('show');
    Route::get('/{letter}/edit', 'edit')->whereNumber('letter')->name('edit');
    Route::put('/{letter}', 'update')->whereNumber('letter')->name('update');
    Route::delete('/{letter}', 'destroy')->whereNumber('letter')->name('destroy');
    Route::post('/{letter}/archive', 'archive')->whereNumber('letter')->name('archive');
    Route::post('/{letter}/restore', 'restore')->whereNumber('letter')->name('restore');
    Route::post('/{letter}/refer', 'refer')->whereNumber('letter')->name('refer');
    Route::post('/{letter}/referrals/{referral}', 'referralStatus')->whereNumber(['letter','referral'])->name('referral-status');
    Route::post('/{letter}/reply', 'reply')->whereNumber('letter')->name('reply');
    Route::post('/{letter}/status', 'status')->whereNumber('letter')->name('status');
    Route::post('/{letter}/close', 'close')->whereNumber('letter')->name('close');
    Route::get('/{letter}/attachments/{attachment}', 'download')->whereNumber(['letter','attachment'])->name('download');
});
