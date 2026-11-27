<?php

use App\Http\Controllers\V1\Monitoring\AgentController;
use Illuminate\Support\Facades\Route;

// Enrollment only: authenticated by the employee's single-use, short-lived enrollment code.
Route::post('/agent/enroll', [AgentController::class, 'enroll']);
