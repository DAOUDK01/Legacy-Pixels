<?php

use Illuminate\Support\Facades\Schedule;

// Media housekeeping (specification sections 18, 19 and 29).
Schedule::command('media:expire-uploads')->hourly()->withoutOverlapping();
Schedule::command('media:resume-transfers')->everyTenMinutes()->withoutOverlapping();
Schedule::command('media:cleanup-orphans')->dailyAt('03:30')->withoutOverlapping();
