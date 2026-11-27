<?php

use Illuminate\Support\Facades\Schedule;

// Heartbeat / lease supervision of running tracking sessions (specification sections 10, 12).
Schedule::command('tracking:reconcile')->everyMinute()->withoutOverlapping();
