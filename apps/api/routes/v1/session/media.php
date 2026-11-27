<?php

use App\Http\Controllers\V1\Media\MediaContentController;
use App\Http\Controllers\V1\Media\UploadController;
use Illuminate\Support\Facades\Route;

// Upload intents and chunked uploads to the application broker (specification section 18).
Route::post('/uploads', [UploadController::class, 'store']);
Route::put('/uploads/{id}/chunks', [UploadController::class, 'chunk']);
Route::post('/uploads/{id}/complete', [UploadController::class, 'complete']);
Route::get('/uploads/{id}', [UploadController::class, 'show']);

// Metadata + short-lived ticket, or the bytes themselves with ?ticket= / ?download=1.
Route::get('/media/{id}/content', [MediaContentController::class, 'show']);
