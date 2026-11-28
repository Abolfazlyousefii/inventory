<?php

use App\Http\Controllers\MessengerController;
use App\Http\Middleware\ProtectPersonnelCsrf;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:web', 'permission:messenger.use', ProtectPersonnelCsrf::class, 'throttle:120,1,messenger'])->prefix('messenger')->name('messenger.')->controller(MessengerController::class)->group(function () {
    Route::get('/sync', 'sync')->name('sync');
    Route::get('/people', 'people')->name('people');
    Route::post('/{peer}/send', 'send')->whereNumber('peer')->name('send');
    Route::post('/{peer}/read', 'read')->whereNumber('peer')->name('read');
});

// Image reads share the same authorization, with an independent limit for history thumbnails.
Route::middleware(['auth:web', 'permission:messenger.use', 'throttle:240,1,messenger-images'])
    ->get('/messenger/image/{message}', [MessengerController::class, 'image'])->whereNumber('message')->name('messenger.image');
