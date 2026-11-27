<?php

use App\Http\Controllers\V1\Payroll\CompensationController;
use App\Http\Controllers\V1\Payroll\PayrollLineController;
use App\Http\Controllers\V1\Payroll\PayrollRunController;
use App\Http\Controllers\V1\Payroll\PayslipController;
use Illuminate\Support\Facades\Route;

// Periods and runs: Open period -> Draft -> Under review -> Locked -> Exported -> Marked paid.
Route::get('/payroll/periods', [PayrollRunController::class, 'periods']);
Route::get('/payroll-runs', [PayrollRunController::class, 'index']);
Route::post('/payroll-runs', [PayrollRunController::class, 'store']);
Route::get('/payroll-runs/{id}', [PayrollRunController::class, 'show']);
Route::post('/payroll-runs/{id}/submit-review', [PayrollRunController::class, 'submitReview']);
Route::post('/payroll-runs/{id}/owner-exception', [PayrollRunController::class, 'ownerException']);
Route::post('/payroll-runs/{id}/approve', [PayrollRunController::class, 'approve']);
Route::post('/payroll-runs/{id}/exports', [PayrollRunController::class, 'export'])->middleware('throttle:exports');
Route::post('/payroll-runs/{id}/mark-paid', [PayrollRunController::class, 'markPaid']);
Route::post('/payroll-runs/{id}/reopen', [PayrollRunController::class, 'reopen']);

// Lines and components.
Route::get('/payroll-lines/{id}', [PayrollLineController::class, 'show']);
Route::post('/payroll-lines/{id}/components', [PayrollLineController::class, 'addComponent']);
Route::post('/payroll-components/{id}/decision', [PayrollLineController::class, 'decide']);

// Compensation profiles and payslips.
Route::get('/compensation', [CompensationController::class, 'index']);
Route::get('/me/payslips', [PayslipController::class, 'mine']);
Route::get('/payslips/{id}', [PayslipController::class, 'show']);
