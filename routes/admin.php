<?php

use Digitalku\Modules\Attendance\Attendance;
use Digitalku\Modules\Attendance\Http\CheckInController;
use Illuminate\Support\Facades\Route;

// Participants: /admin/attendance (code form), /admin/attendance/c/{code} (QR link), POST check-in.
Route::middleware('can:'.Attendance::PERMISSION_CHECKIN)->group(function () {
    Route::get('/', [CheckInController::class, 'index'])->name('index');
    Route::get('c/{code}', [CheckInController::class, 'show'])->where('code', '[A-Za-z0-9-]{1,20}')->name('code');
    Route::post('/', [CheckInController::class, 'store'])->middleware('throttle:dk-attendance-checkin')->name('store');
});
