<?php
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\PersonnelAttendanceDemoController;
Route::middleware(['auth','throttle:60,1'])->group(function(){
    Route::get('/personnel/attendance-demo',PersonnelAttendanceDemoController::class)->name('personnel.attendance-demo');
    Route::get('/personnel/attendance-demo/clock',PersonnelAttendanceDemoController::class)->name('personnel.attendance-demo.clock');
});
