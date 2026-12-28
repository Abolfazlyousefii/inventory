<?php

use App\Http\Controllers\CustomerSatisfactionController;
use App\Http\Controllers\CustomerSurveyDeskController;
use App\Http\Middleware\ProtectPersonnelCsrf;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth', ProtectPersonnelCsrf::class])->prefix('commercial/satisfaction')->name('commercial.satisfaction.')->group(function () {
    Route::get('/', [CustomerSatisfactionController::class, 'index'])->name('index');
    Route::get('/archive', [CustomerSatisfactionController::class, 'archive'])->name('archive');
    Route::post('/desk/plan', [CustomerSurveyDeskController::class, 'plan'])->middleware('throttle:30,1')->name('desk.plan');
    Route::get('/desk/queue', [CustomerSurveyDeskController::class, 'queue'])->name('desk.queue');
    Route::get('/desk/context/{customer}', [CustomerSurveyDeskController::class, 'context'])->whereNumber('customer')->name('desk.context');
    Route::get('/desk/records', [CustomerSurveyDeskController::class, 'records'])->name('desk.records');
    Route::get('/desk/reports', [CustomerSurveyDeskController::class, 'reports'])->name('desk.reports');
    Route::post('/desk/calls/{call}/close', [CustomerSurveyDeskController::class, 'close'])->whereNumber('call')->middleware('throttle:30,1')->name('desk.close');
    Route::post('/desk/calls', [CustomerSurveyDeskController::class, 'store'])->middleware('throttle:30,1')->name('desk.store');
    Route::get('/customers', [CustomerSatisfactionController::class, 'customers'])->name('customers');
    Route::get('/create', [CustomerSatisfactionController::class, 'create'])->name('create');
    Route::post('/', [CustomerSatisfactionController::class, 'store'])->middleware('throttle:30,1')->name('store');
    Route::post('/{satisfaction}/followup', [CustomerSatisfactionController::class, 'closeFollowup'])->whereNumber('satisfaction')->middleware('throttle:30,1')->name('followup.close');
    Route::get('/{satisfaction}', [CustomerSatisfactionController::class, 'show'])->whereNumber('satisfaction')->name('show');
});
