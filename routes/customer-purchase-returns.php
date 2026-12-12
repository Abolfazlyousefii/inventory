<?php
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\CustomerPurchaseReturnController;
Route::middleware(['web','auth',\App\Http\Middleware\ProtectPersonnelCsrf::class])->prefix('sales-return-purchases/{customer}')->whereNumber('customer')->name('customer-purchase-returns.')->group(function(){
    Route::get('/',[CustomerPurchaseReturnController::class,'index'])->name('index');
    Route::patch('/{document}', [CustomerPurchaseReturnController::class, 'update'])->whereNumber('document')->middleware('throttle:30,1')->name('update');
});
