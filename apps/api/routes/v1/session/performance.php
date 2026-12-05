<?php

use App\Http\Controllers\V1\Performance\AnalyticsController;
use App\Http\Controllers\V1\Performance\DisputeController;
use App\Http\Controllers\V1\Performance\ScoreController;
use Illuminate\Support\Facades\Route;

Route::get('/scores', [ScoreController::class, 'index']);
Route::get('/scores/{id}', [ScoreController::class, 'show']);
Route::post('/scores/{id}/disputes', [ScoreController::class, 'dispute']);
Route::post('/scores/{id}/override', [ScoreController::class, 'override']);

Route::get('/disputes', [DisputeController::class, 'index']);
Route::post('/disputes/{id}/decision', [DisputeController::class, 'decide']);

// Owner analytics: per-employee performance over a date range.
Route::get('/analytics/overview', [AnalyticsController::class, 'overview']);
Route::get('/analytics/employees/{id}', [AnalyticsController::class, 'employee']);
