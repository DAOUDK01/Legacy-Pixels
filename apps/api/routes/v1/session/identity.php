<?php

use App\Http\Controllers\V1\Identity\AuthController;
use App\Http\Controllers\V1\Identity\DashboardController;
use App\Http\Controllers\V1\Identity\MeController;
use App\Http\Controllers\V1\Identity\NotificationController;
use Illuminate\Support\Facades\Route;

Route::post('/auth/logout', [AuthController::class, 'logout']);
Route::post('/auth/reauth', [AuthController::class, 'reauth']);
Route::post('/auth/password', [AuthController::class, 'changePassword']);

Route::get('/me', [MeController::class, 'me']);
Route::get('/me/permissions', [MeController::class, 'permissions']);
Route::get('/lookups', [MeController::class, 'lookups']);
Route::get('/search', [MeController::class, 'search']);
Route::get('/dashboard', [DashboardController::class, 'show']);

Route::get('/notifications', [NotificationController::class, 'index']);
Route::post('/notifications/read-all', [NotificationController::class, 'readAll']);
Route::post('/notifications/{id}/read', [NotificationController::class, 'read']);
Route::get('/me/notification-preferences', [NotificationController::class, 'preferences']);
Route::put('/me/notification-preferences', [NotificationController::class, 'updatePreferences']);
