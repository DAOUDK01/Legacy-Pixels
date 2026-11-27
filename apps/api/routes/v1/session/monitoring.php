<?php

use App\Http\Controllers\V1\Monitoring\DeviceController;
use App\Http\Controllers\V1\Monitoring\EvidenceController;
use App\Http\Controllers\V1\Monitoring\TrackingController;
use Illuminate\Support\Facades\Route;

// Authorized tracking as seen in the portal (specification sections 10-12).
Route::get('/tracking/me', [TrackingController::class, 'me']);
Route::post('/tracking/me/acknowledge', [TrackingController::class, 'acknowledge']);
Route::get('/tracking/team', [TrackingController::class, 'team']);
Route::get('/tracking/sessions', [TrackingController::class, 'sessions']);
Route::get('/tracking/sessions/{id}', [TrackingController::class, 'session']);
Route::post('/tracking/sessions/{id}/control', [TrackingController::class, 'control']); // id "new" + action "start"
Route::post('/tracking/idle/{id}/label', [TrackingController::class, 'labelIdle']);

// Screenshot evidence: audited, reason-bound reads; request-to-restrict.
Route::get('/tracking/screenshots/{id}', [EvidenceController::class, 'show']);
Route::post('/tracking/screenshots/{id}/restrict-request', [EvidenceController::class, 'restrictRequest']);

// Devices, enrollment code and the privacy notice.
Route::post('/agent/enroll-code', [DeviceController::class, 'enrollCode']);
Route::get('/privacy/notice', [DeviceController::class, 'privacyNotice']);
Route::get('/devices', [DeviceController::class, 'index']);
Route::post('/devices/{id}/revoke', [DeviceController::class, 'revoke']);
