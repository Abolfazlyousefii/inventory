<?php
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\PersonnelAttendanceDemoController;
Route::middleware(['auth','throttle:60,1'])->group(function(){
    Route::get('/personnel/attendance-demo',PersonnelAttendanceDemoController::class)->name('personnel.attendance-demo');
    Route::get('/personnel/attendance-demo/clock',PersonnelAttendanceDemoController::class)->name('personnel.attendance-demo.clock');
});
Route::middleware(['auth', \App\Http\Middleware\ProtectPersonnelCsrf::class, 'throttle:12,1'])->prefix('personnel/attendance-demo')->group(function () {
    Route::get('/state', [\App\Http\Controllers\PersonnelFaceDemoController::class,'state']);
    Route::get('/challenge', [\App\Http\Controllers\PersonnelFaceDemoController::class,'challenge']);
    Route::post('/enroll', [\App\Http\Controllers\PersonnelFaceDemoController::class,'enroll']);
    Route::post('/verify', [\App\Http\Controllers\PersonnelFaceDemoController::class,'verify']);
    Route::delete('/reference', [\App\Http\Controllers\PersonnelFaceDemoController::class,'forget']);
});
