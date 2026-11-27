<?php

use Illuminate\Support\Facades\Schedule;

// Retention is blocked (and recorded as BLOCKED) until a RETENTION policy is approved.
Schedule::command('retention:run')->dailyAt('02:30')->withoutOverlapping();

// Temporary exports expire after portal.exports.ttl_hours.
Schedule::command('exports:prune')->hourly()->withoutOverlapping();
