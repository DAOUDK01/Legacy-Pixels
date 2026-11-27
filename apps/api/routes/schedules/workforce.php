<?php

use Illuminate\Support\Facades\Schedule;

// Nightly: materialize yesterday and today for every employee (auto-closes missing checkouts as provisional days).
Schedule::command('attendance:recompute')->dailyAt('01:15')->withoutOverlapping();
