<?php

use App\Http\Controllers\V1\Workforce\AttendanceController;
use App\Http\Controllers\V1\Workforce\CorrectionController;
use App\Http\Controllers\V1\Workforce\LeaveController;
use App\Http\Controllers\V1\Workforce\OvertimeController;
use App\Http\Controllers\V1\Workforce\ShiftController;
use Illuminate\Support\Facades\Route;

// Attendance
Route::get('/me/attendance', [AttendanceController::class, 'mine']);
Route::get('/attendance/corrections', [CorrectionController::class, 'index']);
Route::post('/attendance/corrections', [CorrectionController::class, 'store']);
Route::post('/attendance/corrections/{id}/decision', [CorrectionController::class, 'decide']);
Route::post('/attendance/events', [AttendanceController::class, 'storeEvent']);
Route::get('/attendance', [AttendanceController::class, 'index']);

// Shifts and holidays
Route::get('/shifts', [ShiftController::class, 'index']);
Route::post('/shifts', [ShiftController::class, 'store']);
Route::patch('/shifts/{id}', [ShiftController::class, 'update']);
Route::delete('/shifts/{id}', [ShiftController::class, 'destroy']);
Route::get('/holidays', [ShiftController::class, 'holidays']);
Route::post('/holidays', [ShiftController::class, 'storeHoliday']);
Route::patch('/holidays/{id}', [ShiftController::class, 'updateHoliday']);
Route::delete('/holidays/{id}', [ShiftController::class, 'destroyHoliday']);

// Leave
Route::get('/leave/balances', [LeaveController::class, 'balances']);
Route::get('/leave/ledger', [LeaveController::class, 'ledger']);
Route::get('/leave-requests', [LeaveController::class, 'index']);
Route::post('/leave-requests', [LeaveController::class, 'store']);
Route::post('/leave-requests/{id}/decision', [LeaveController::class, 'decide']);

// Overtime
Route::get('/overtime-requests', [OvertimeController::class, 'index']);
Route::post('/overtime-requests', [OvertimeController::class, 'store']);
Route::post('/overtime-requests/{id}/decision', [OvertimeController::class, 'decide']);
