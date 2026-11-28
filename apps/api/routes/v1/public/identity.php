<?php

use App\Http\Controllers\V1\Identity\AuthController;
use Illuminate\Support\Facades\Route;

// Development sign-in (404 unless portal.dev_login is enabled; never in production).
Route::get('/auth/methods', [AuthController::class, 'methods']);
Route::get('/auth/personas', [AuthController::class, 'personas']);
Route::post('/auth/login', [AuthController::class, 'login']);
Route::post('/auth/password-login', [AuthController::class, 'passwordLogin']);

// OpenID Connect (Google Workspace).
Route::get('/auth/oidc/start', [AuthController::class, 'oidcStart']);
Route::get('/auth/oidc/callback', [AuthController::class, 'oidcCallback']);
