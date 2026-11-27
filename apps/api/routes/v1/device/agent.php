<?php

use App\Http\Controllers\V1\Monitoring\AgentController;
use Illuminate\Support\Facades\Route;

// Windows agent (device principal): configuration, session lease and telemetry ingestion only.
Route::get('/agent/config', [AgentController::class, 'config']);
Route::post('/agent/sessions', [AgentController::class, 'startSession']);
Route::post('/agent/sessions/{id}/lease', [AgentController::class, 'lease']);
Route::post('/agent/sessions/{id}/stop', [AgentController::class, 'stopSession']);
Route::post('/agent/batches', [AgentController::class, 'batches']);
Route::post('/agent/screenshots', [AgentController::class, 'screenshot']);
