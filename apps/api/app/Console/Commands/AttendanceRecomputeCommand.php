<?php

namespace App\Console\Commands;

use App\Domain\Workforce\AttendanceSummaries;
use App\Domain\Workforce\Overtime;
use App\Models\Organization;
use App\Support\Ctx;
use App\Support\Tz;
use Illuminate\Console\Command;

/**
 * Nightly materialization of daily attendance (specification section 8): yesterday and today for every
 * employee of every active organization, so missing checkouts become provisional auto-closed days and
 * the Performance, Payroll and report domains read current rows. Idempotent; safe to re-run.
 *
 *   php artisan attendance:recompute
 *   php artisan attendance:recompute --from=2026-11-01 --to=2026-11-30 --employee=<uuid>
 */
class AttendanceRecomputeCommand extends Command
{
    protected $signature = 'attendance:recompute {--from= : First business date (default: yesterday)} {--to= : Last business date (default: today)} {--employee= : Limit to one employee id}';

    protected $description = 'Recompute and materialize daily attendance summaries (default: yesterday and today for everyone)';

    public function handle(AttendanceSummaries $summaries, Overtime $overtime): int
    {
        $isDate = static fn ($value) => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1;
        foreach (['from', 'to'] as $option) {
            if ($this->option($option) !== null && ! $isDate($this->option($option))) {
                $this->error("--$option must be a YYYY-MM-DD date.");

                return self::FAILURE;
            }
        }
        $employee = $this->option('employee') ?: null;

        $total = 0;
        foreach (Organization::query()->where('status', 'ACTIVE')->orderBy('id')->get() as $organization) {
            $total += Ctx::forOrganization($organization, function () use ($summaries, $overtime, $employee) {
                $today = Tz::today();
                $from = $this->option('from') ?? Tz::addDays($today, -1);
                $to = $this->option('to') ?? max($today, $from);
                if ($to < $from) {
                    return 0;
                }
                $ids = $employee ? [$employee] : null;
                $rows = $summaries->recomputeRange($ids, $from, $to);
                $overtime->syncEvidence($ids, $from, $to);

                return $rows;
            });
        }
        $this->info("Recomputed $total daily attendance row(s).");

        return self::SUCCESS;
    }
}
