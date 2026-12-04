<?php

use App\Http\Controllers\V1\People\AccountController;
use App\Http\Controllers\V1\People\AssetController;
use App\Http\Controllers\V1\People\CapabilityGrantController;
use App\Http\Controllers\V1\People\EmployeeController;
use App\Http\Controllers\V1\People\InvitationController;
use App\Http\Controllers\V1\People\RoleAssignmentController;
use App\Http\Controllers\V1\People\TeamController;
use App\Http\Controllers\V1\People\UserController;
use Illuminate\Support\Facades\Route;

/*
| People: directory and HR profiles, status changes and offboarding, invitations, accounts, teams,
| role assignments, capability grants and the asset register (specification sections 3, 4, 15).
| Ids are constrained to UUIDs so literal routes of other domains are never shadowed.
*/

Route::get('/employees', [EmployeeController::class, 'index']);
Route::get('/employees/{id}', [EmployeeController::class, 'show'])->whereUuid('id');
Route::get('/employees/{id}/private', [EmployeeController::class, 'privateProfile'])->whereUuid('id');
Route::patch('/employees/{id}', [EmployeeController::class, 'update'])->whereUuid('id');
Route::delete('/employees/{id}', [EmployeeController::class, 'destroy'])->whereUuid('id');
Route::post('/employees/{id}/status', [EmployeeController::class, 'status'])->whereUuid('id');
Route::get('/employees/{id}/offboarding', [EmployeeController::class, 'offboarding'])->whereUuid('id');

Route::get('/invitations', [InvitationController::class, 'index']);
Route::post('/invitations', [InvitationController::class, 'store']);
Route::post('/invitations/{id}/revoke', [InvitationController::class, 'revoke'])->whereUuid('id');

Route::get('/users', [UserController::class, 'index']);
Route::post('/users/{id}/deactivate', [UserController::class, 'deactivate'])->whereUuid('id');
Route::post('/users/{id}/password', [AccountController::class, 'resetPassword'])->whereUuid('id');

// Logins created directly by an administrator (email + password handed to the employee).
Route::post('/accounts', [AccountController::class, 'store']);

Route::get('/teams', [TeamController::class, 'index']);
Route::post('/teams', [TeamController::class, 'store']);
Route::patch('/teams/{id}', [TeamController::class, 'update'])->whereUuid('id');
Route::delete('/teams/{id}', [TeamController::class, 'destroy'])->whereUuid('id');

Route::get('/role-assignments', [RoleAssignmentController::class, 'index']);
Route::post('/role-assignments', [RoleAssignmentController::class, 'store']);
Route::post('/role-assignments/{id}/end', [RoleAssignmentController::class, 'end'])->whereUuid('id');

Route::get('/capability-grants', [CapabilityGrantController::class, 'index']);
Route::post('/capability-grants', [CapabilityGrantController::class, 'store']);
Route::post('/capability-grants/{id}/revoke', [CapabilityGrantController::class, 'revoke'])->whereUuid('id');

Route::get('/assets', [AssetController::class, 'index']);
Route::post('/assets', [AssetController::class, 'store']);
Route::patch('/assets/{id}', [AssetController::class, 'update'])->whereUuid('id');
Route::delete('/assets/{id}', [AssetController::class, 'destroy'])->whereUuid('id');
Route::post('/assets/{id}/assignments', [AssetController::class, 'assign'])->whereUuid('id');
Route::post('/assets/{id}/return-request', [AssetController::class, 'returnRequest'])->whereUuid('id');
Route::post('/assets/{id}/return', [AssetController::class, 'recordReturn'])->whereUuid('id');
Route::post('/assets/{id}/acknowledge', [AssetController::class, 'acknowledge'])->whereUuid('id');
Route::post('/assets/{id}/state', [AssetController::class, 'state'])->whereUuid('id');
Route::post('/assets/{id}/damage-case', [AssetController::class, 'damageCase'])->whereUuid('id');
Route::get('/assets/{id}/history', [AssetController::class, 'history'])->whereUuid('id');
