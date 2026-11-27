<?php

use Illuminate\Support\Facades\Schedule;

// Nightly score run: finalizes the month that ended (once) and refreshes the running month's
// provisional snapshots. The command resolves each organization's own business date, so the
// server-time slot only decides when the run happens, not which period it covers.
Schedule::command('scores:compute')->dailyAt('02:00')->withoutOverlapping();
