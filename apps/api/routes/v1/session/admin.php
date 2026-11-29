<?php

use App\Http\Controllers\V1\Admin\AuditController;
use App\Http\Controllers\V1\Admin\HealthController;
use App\Http\Controllers\V1\Admin\OperationsController;
use App\Http\Controllers\V1\Admin\OrganizationController;
use App\Http\Controllers\V1\Admin\PolicyController;
use App\Http\Controllers\V1\Admin\ReportController;
use App\Http\Controllers\V1\Admin\RetentionController;
use Illuminate\Support\Facades\Route;

// Policies (versioned per type; owner approval).
Route::get('/policies', [PolicyController::class, 'index']);
Route::post('/policies', [PolicyController::class, 'store']);
Route::patch('/policies/{id}', [PolicyController::class, 'update']);
Route::delete('/policies/{id}', [PolicyController::class, 'destroy']);
Route::post('/policies/{id}/submit', [PolicyController::class, 'submit']);
Route::post('/policies/{id}/approve', [PolicyController::class, 'approve']);

// Organization settings and operator switches.
Route::get('/admin/organization', [OrganizationController::class, 'show']);
Route::patch('/admin/organization', [OrganizationController::class, 'update']);
Route::get('/admin/operations', [OperationsController::class, 'show']);
Route::post('/admin/operations', [OperationsController::class, 'update']);

// Operational health.
Route::get('/admin/media-health', [HealthController::class, 'mediaHealth']);
Route::get('/admin/agent-versions', [HealthController::class, 'agentVersions']);
Route::get('/admin/release-checklist', [HealthController::class, 'releaseChecklist']);

// Retention and legal/policy holds.
Route::get('/admin/retention', [RetentionController::class, 'show']);
Route::get('/admin/retention/holds', [RetentionController::class, 'holds']);
Route::post('/admin/retention/holds', [RetentionController::class, 'placeHold']);
Route::post('/admin/retention/holds/{id}/release', [RetentionController::class, 'releaseHold']);

// Audit search.
Route::get('/audit', [AuditController::class, 'index']);

// Reports and exports (exports are rate limited separately, section 4).
Route::get('/reports', [ReportController::class, 'index']);
Route::post('/reports/exports', [ReportController::class, 'export'])->middleware('throttle:exports');
Route::get('/reports/{key}', [ReportController::class, 'show']);
