<?php

namespace App\Domain\Workforce;

use App\Models\ShiftAssignment;
use App\Models\ShiftTemplate;
use App\Support\Tz;

/**
 * Shift resolution (specification section 8). Templates are effective-dated and reach employees through
 * effective-dated shift_assignments rows; on any business date an employee-level assignment takes
 * precedence over the team's. A template's local start/end is resolved to UTC with its IANA timezone.
 * Overnight shifts end on the next local day but belong to the scheduled start date, and the span is
 * the real elapsed time between the two instants (never an assumed 24-hour day).
 *
 * Instances cache the organization's templates and assignments, so create one per unit of work.
 */
final class Shifts
{
    /** @var array<string,ShiftTemplate>|null */
    private ?array $templates = null;

    /** @var list<array{template:string,team:?string,employee:?string,from:string,to:?string}>|null */
    private ?array $assignments = null;

    private function boot(): void
    {
        if ($this->templates !== null) {
            return;
        }
        $this->templates = ShiftTemplate::withTrashed()->get()->keyBy('id')->all();
        $this->assignments = ShiftAssignment::query()->orderBy('created_at')->orderBy('id')->get()
            ->map(static fn (ShiftAssignment $a) => [
                'template' => $a->shift_template_id,
                'team' => $a->team_id,
                'employee' => $a->employee_id,
                'from' => $a->effective_from->toDateString(),
                'to' => $a->effective_to?->toDateString(),
            ])->all();
    }

    /**
     * Template scheduled for an employee on a business date, or null when the day is unscheduled.
     * Candidates must be effective (assignment and template) and include the weekday. Precedence:
     * employee assignment over team assignment, then the most recent effective-from, then the newest row.
     */
    public function templateFor(string $employeeId, ?string $teamId, string $date): ?ShiftTemplate
    {
        $this->boot();
        $weekday = Tz::weekday($date);
        $best = null;
        $bestRank = null;
        foreach ($this->assignments as $i => $a) {
            $own = $a['employee'] !== null && $a['employee'] === $employeeId;
            $team = $a['employee'] === null && $teamId !== null && $a['team'] === $teamId;
            if (! $own && ! $team) {
                continue;
            }
            if ($a['from'] > $date || ($a['to'] !== null && $a['to'] < $date)) {
                continue;
            }
            $template = $this->templates[$a['template']] ?? null;
            if ($template === null || ! self::effectiveOn($template, $date)) {
                continue;
            }
            if (! in_array($weekday, array_map('intval', $template->weekdays ?? []), true)) {
                continue;
            }
            $rank = [$own ? 1 : 0, $a['from'], $i];
            if ($bestRank === null || $rank > $bestRank) {
                $best = $template;
                $bestRank = $rank;
            }
        }

        return $best;
    }

    /** Any template currently assigned to the employee or their team, regardless of weekday (display fallback). */
    public function assignedTemplate(string $employeeId, ?string $teamId, string $date): ?ShiftTemplate
    {
        $this->boot();
        $best = null;
        $bestRank = null;
        foreach ($this->assignments as $i => $a) {
            $own = $a['employee'] !== null && $a['employee'] === $employeeId;
            $team = $a['employee'] === null && $teamId !== null && $a['team'] === $teamId;
            if ((! $own && ! $team) || $a['from'] > $date || ($a['to'] !== null && $a['to'] < $date)) {
                continue;
            }
            $template = $this->templates[$a['template']] ?? null;
            if ($template === null || ! self::effectiveOn($template, $date)) {
                continue;
            }
            $rank = [$own ? 1 : 0, $a['from'], -$i];
            if ($bestRank === null || $rank > $bestRank) {
                $best = $template;
                $bestRank = $rank;
            }
        }

        return $best;
    }

    /**
     * Resolved schedule for an employee on a date.
     *
     * @return array{templateId:string,name:string,timezone:string,localStart:string,localEnd:string,start:int,end:int,span:int,unpaid:int,paid:int,grace:int,version:int}|null
     */
    public function scheduleFor(string $employeeId, ?string $teamId, string $date): ?array
    {
        $template = $this->templateFor($employeeId, $teamId, $date);

        return $template ? self::schedule($template, $date) : null;
    }

    public static function effectiveOn(ShiftTemplate $template, string $date): bool
    {
        $from = $template->effective_from?->toDateString();
        $to = $template->effective_to?->toDateString();

        return ($from === null || $from <= $date) && ($to === null || $to >= $date);
    }

    /**
     * Resolve a template on a business date to UTC bounds.
     *
     * @return array{templateId:string,name:string,timezone:string,localStart:string,localEnd:string,start:int,end:int,span:int,unpaid:int,paid:int,grace:int,version:int}
     */
    public static function schedule(ShiftTemplate $template, string $date): array
    {
        return self::resolve($date, [
            'templateId' => $template->id,
            'name' => $template->name,
            'timezone' => $template->timezone,
            'localStart' => $template->local_start,
            'localEnd' => $template->local_end,
            'unpaid' => (int) $template->unpaid_break_minutes,
            'paid' => (int) $template->paid_break_minutes,
            'grace' => (int) $template->grace_minutes,
            'version' => (int) $template->version,
        ]);
    }

    /** Add the UTC bounds and real span to a schedule definition (also used for frozen shift instances). */
    public static function resolve(string $date, array $definition): array
    {
        $start = Tz::zonedToUtc($date, $definition['localStart'], $definition['timezone']);
        // An end at or before the start crosses midnight: it ends on the next local day.
        $endDate = $definition['localEnd'] <= $definition['localStart'] ? Tz::addDays($date, 1) : $date;
        $end = Tz::zonedToUtc($endDate, $definition['localEnd'], $definition['timezone']);

        return $definition + [
            'start' => $start->getTimestamp(),
            'end' => $end->getTimestamp(),
            'span' => max(0, intdiv($end->getTimestamp() - $start->getTimestamp(), 60)),
        ];
    }

    /** Scheduled paid minutes of a resolved schedule: the span minus the unpaid break. */
    public static function paidMinutes(array $schedule): int
    {
        return max(0, $schedule['span'] - $schedule['unpaid']);
    }
}
