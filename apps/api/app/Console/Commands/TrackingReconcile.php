<?php

namespace App\Console\Commands;

use App\Domain\Monitoring\Reconciler;
use Illuminate\Console\Command;

/**
 * Supervises running tracking sessions: silent agents become unknown coverage (never idle) and a
 * session whose lease and offline allowance ran out is stopped visibly. Scheduled every minute.
 */
class TrackingReconcile extends Command
{
    protected $signature = 'tracking:reconcile';

    protected $description = 'Flag heartbeat/lease gaps as unknown coverage and stop tracking sessions whose offline allowance expired';

    public function handle(): int
    {
        $stats = Reconciler::run();
        $this->info("Checked {$stats['sessions']} session(s): {$stats['gaps']} new coverage gap(s), {$stats['stopped']} stopped.");

        return self::SUCCESS;
    }
}
