<?php

use App\Http\Controllers\V1\Work\ProjectController;
use App\Http\Controllers\V1\Work\SubmissionController;
use App\Http\Controllers\V1\Work\TaskController;
use App\Http\Controllers\V1\Work\WorkLogController;
use Illuminate\Support\Facades\Route;

// Projects
Route::get('/projects', [ProjectController::class, 'index']);
Route::post('/projects', [ProjectController::class, 'store']);
Route::get('/projects/{id}', [ProjectController::class, 'show']);
Route::patch('/projects/{id}', [ProjectController::class, 'update']);
Route::delete('/projects/{id}', [ProjectController::class, 'destroy']);
Route::post('/projects/{id}/transitions', [ProjectController::class, 'transition']);

// Tasks
Route::get('/tasks', [TaskController::class, 'index']);
Route::post('/tasks', [TaskController::class, 'store']);
Route::get('/tasks/{id}', [TaskController::class, 'show']);
Route::patch('/tasks/{id}', [TaskController::class, 'update']);
Route::delete('/tasks/{id}', [TaskController::class, 'destroy']);
Route::post('/tasks/{id}/transitions', [TaskController::class, 'transition']);
Route::post('/tasks/{id}/dependencies', [TaskController::class, 'addDependency']);
Route::delete('/tasks/{id}/dependencies/{predecessorId}', [TaskController::class, 'removeDependency']);
Route::post('/tasks/{id}/comments', [TaskController::class, 'comment']);
Route::patch('/tasks/{id}/comments/{commentId}', [TaskController::class, 'editComment']);
Route::post('/tasks/{id}/attachments', [TaskController::class, 'attach']);
Route::delete('/tasks/{id}/attachments/{attachmentId}', [TaskController::class, 'detach']);

// Submissions and reviews
Route::post('/tasks/{taskId}/submissions', [SubmissionController::class, 'draft']);
Route::patch('/submissions/{id}', [SubmissionController::class, 'update']);
Route::post('/submissions/{id}/submit', [SubmissionController::class, 'submit']);
Route::post('/submissions/{id}/reviews', [SubmissionController::class, 'review']);
Route::get('/reviews', [SubmissionController::class, 'queue']);

// Work logs
Route::get('/tasks/{taskId}/work-logs', [WorkLogController::class, 'forTask']);
Route::post('/tasks/{taskId}/work-logs', [WorkLogController::class, 'store']);
Route::get('/worklogs', [WorkLogController::class, 'index']);
Route::post('/worklogs/{id}/decision', [WorkLogController::class, 'decide']);
