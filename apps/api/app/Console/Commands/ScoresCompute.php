<?php

namespace App\Console\Commands;

use App\Domain\Performance\ScoreSnapshots;
use App\Models\Employee;
use App\Models\Organization;
use App\Models\ScoreSnapshot;
use App\Support\Ctx;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Nightly productivity score run (specification sections 13 and 16).
 *
 *   php artisan scores:compute                     # finalize ended months, then refresh the running month
 *   php artisan scores:compute --period=current    # only the running month (PROVISIONAL, period to date)
 *   php artisan scores:compute --period=previous   # only the finalization of ended months
 *   php artisan scores:compute --employee=<uuid>   # one employee
 *
 * Idempotent. The running month is upserted as PROVISIONAL for every active employee. A month that
 * has ended is calculated one last time and becomes FINAL — exactly once. FINAL, DISPUTED and
 * OVERRIDDEN snapshots are frozen: they are never recomputed; if their inputs changed since, the new
 * provisional calculation is recorded for comparison and the row is left as it was.
 */
class ScoresCompute extends Command
{
    protected $signature = 'scores:compute
        {--period= : current or previous (default: both)}
        {--employee= : limit the run to one employee id}';

    protected $description = 'Compute provisional productivity score snapshots and finalize the previous month once';

    public function handle(ScoreSnapshots $snapshots): int
    {
        $period = $this->option('period');
        if ($period !== null && ! in_array($period, ['current', 'previous'], true)) {
            $this->error('--period must be "current" or "previous".');

            return self::INVALID;
        }
        $employeeId = $this->option('employee');
        if ($employeeId !== null && ! Str::isUuid($employeeId)) {
            $this->error('--employee must be an employee id.');

            return self::INVALID;
        }

        $finalized = 0;
        $frozen = 0;
        $provisional = 0;
        foreach (Organization::query()->orderBy('id')->get() as $organization) {
            Ctx::forOrganization($organization, function () use ($snapshots, $period, $employeeId, &$finalized, &$frozen, &$provisional) {
                $active = Employee::query()->where('employment_status', 'ACTIVE')
                    ->when($employeeId !== null, fn ($q) => $q->where('id', $employeeId))
                    ->orderBy('id')->pluck('id');

                if ($period !== 'current') {
                    [$f, $z] = $this->finalizeEnded($snapshots, $active->all(), $employeeId);
                    $finalized += $f;
                    $frozen += $z;
                }
                if ($period !== 'previous') {
                    foreach ($active as $id) {
                        $snapshot = $snapshots->refreshCurrent($id);
                        $provisional += $snapshot !== null && $snapshot->status === 'PROVISIONAL' ? 1 : 0;
                    }
                }
            });
        }

        $this->info("Scores: $provisional provisional snapshot(s) refreshed, $finalized finalized, $frozen frozen snapshot(s) left untouched.");

        return self::SUCCESS;
    }

    /**
     * Finalize every month that has ended and is not final yet: provisional snapshots left over from
     * earlier months (whoever they belong to), plus the previous month of each active employee.
     *
     * @param  list<string>  $activeEmployeeIds
     * @return array{0:int,1:int} finalized, frozen
     */
    private function finalizeEnded(ScoreSnapshots $snapshots, array $activeEmployeeIds, ?string $employeeId): array
    {
        $currentStart = ScoreSnapshots::currentPeriodStart();
        $previousStart = ScoreSnapshots::previousPeriodStart();

        $targets = [];
        $stale = ScoreSnapshot::query()->where('status', 'PROVISIONAL')->whereDate('period_start', '<', $currentStart)
            ->when($employeeId !== null, fn ($q) => $q->where('employee_id', $employeeId))
            ->orderBy('period_start')->orderBy('id')->get();
        foreach ($stale as $snapshot) {
            $targets[$snapshot->employee_id.'|'.$snapshot->period_start->toDateString()] = [$snapshot->employee_id, $snapshot->period_start->toDateString()];
        }
        foreach ($activeEmployeeIds as $id) {
            $targets["$id|$previousStart"] ??= [$id, $previousStart];
        }

        $finalized = 0;
        $frozen = 0;
        foreach ($targets as [$id, $start]) {
            $before = ScoreSnapshot::query()->where('employee_id', $id)->whereDate('period_start', $start)->orderByDesc('period_end')->first();
            if ($before !== null && ScoreSnapshots::isFrozen($before)) {
                $frozen++;
            }
            $after = $snapshots->finalize($id, $start);
            if ($after !== null && $after->status === 'FINAL' && ($before === null || ! ScoreSnapshots::isFrozen($before))) {
                $finalized++;
            }
        }

        return [$finalized, $frozen];
    }
}
