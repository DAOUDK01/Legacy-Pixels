<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Legacy Pixels Workforce API — /v1 (specification section 23)
|--------------------------------------------------------------------------
| Routes are split by principal. Each domain owns one file per folder:
|
|   routes/v1/public/*.php   no principal yet (sign-in, OIDC callback, agent enrollment)
|   routes/v1/session/*.php  authenticated portal user (cookie session + CSRF)
|   routes/v1/device/*.php   authenticated device principal (Windows agent)
|
| There is deliberately no generic unrestricted entity-update endpoint.
*/

Route::get('/health', fn () => response()->json(['status' => 'ok', 'time' => now()->toIso8601String()]));

Route::middleware(['throttle:auth', 'idempotent'])->group(function () {
    foreach (glob(__DIR__.'/v1/public/*.php') ?: [] as $file) {
        require $file;
    }
});

Route::middleware(['auth.session', 'throttle:api', 'idempotent', 'paginate'])->group(function () {
    foreach (glob(__DIR__.'/v1/session/*.php') ?: [] as $file) {
        require $file;
    }
});

Route::middleware(['auth.device', 'throttle:ingest', 'idempotent'])->group(function () {
    foreach (glob(__DIR__.'/v1/device/*.php') ?: [] as $file) {
        require $file;
    }
});
