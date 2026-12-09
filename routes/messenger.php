<?php

use App\Http\Controllers\MessengerController;
use App\Http\Middleware\ProtectPersonnelCsrf;
use App\Http\Middleware\EnsureMessengerEnabled;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:web', EnsureMessengerEnabled::class, 'permission:messenger.use', ProtectPersonnelCsrf::class, 'throttle:120,1,messenger'])->prefix('messenger')->name('messenger.')->controller(MessengerController::class)->group(function () {
    Route::get('/sync', 'sync')->name('sync');
    Route::get('/people', 'people')->name('people');
    Route::post('/{peer}/send', 'send')->where('peer', '-?[0-9]+')->name('send');
    Route::post('/messages/{message}/edit', 'editMessage')->whereNumber('message')->name('edit');
    Route::post('/messages/{message}/delete', 'deleteMessage')->whereNumber('message')->name('delete');
    Route::post('/messages/{message}/forward', 'forwardMessage')->whereNumber('message')->name('forward');
    Route::post('/messages/{message}/pin', 'pinMessage')->whereNumber('message')->name('pin');
    Route::post('/groups', 'createGroup')->name('groups.create');
    Route::get('/groups/{group}', 'groupInfo')->whereNumber('group')->name('groups.info');
    Route::post('/groups/{group}/image', 'updateGroupImage')->whereNumber('group')->name('groups.image.update');
    Route::post('/groups/{group}', 'manageGroup')->whereNumber('group')->name('groups.manage');
    Route::get('/profile', 'profile')->name('profile');
    Route::post('/profile', 'updateProfile')->name('profile.update');
    Route::post('/{peer}/delete-chat', 'deleteConversation')->where('peer', '-?[0-9]+')->name('conversation.delete');
    Route::post('/{peer}/read', 'read')->where('peer', '-?[0-9]+')->name('read');
});

// Image reads share the same authorization, with an independent limit for history thumbnails.
Route::middleware(['auth:web', EnsureMessengerEnabled::class, 'permission:messenger.use', 'throttle:240,1,messenger-images'])
    ->get('/messenger/image/{message}', [MessengerController::class, 'image'])->whereNumber('message')->name('messenger.image');

Route::middleware(['auth:web', EnsureMessengerEnabled::class, 'permission:messenger.use', 'throttle:240,1,messenger-profiles'])
    ->get('/messenger/profile/{user}/image', [MessengerController::class, 'profileImage'])->whereNumber('user')->name('messenger.profile.image');

Route::middleware(['auth:web', EnsureMessengerEnabled::class, 'permission:messenger.use', 'throttle:240,1,messenger-group-images'])
    ->get('/messenger/groups/{group}/image', [MessengerController::class, 'groupImage'])->whereNumber('group')->name('messenger.groups.image');


// General account photo remains available independently of the retired chat.
Route::middleware(['auth:web', ProtectPersonnelCsrf::class, 'throttle:120,1,profile-photo'])
    ->post('/profile/photo', [MessengerController::class, 'updateProfile'])->name('profile.photo.update');

Route::middleware(['auth:web', 'throttle:240,1,profile-photo-images'])
    ->get('/profile/photo/{user}/image', [MessengerController::class, 'profileImage'])->whereNumber('user')->name('profile.photo.image');
