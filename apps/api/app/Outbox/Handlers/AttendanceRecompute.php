<?php

namespace App\Outbox\Handlers;

use App\Domain\Workforce\AttendanceSummaries;
use App\Domain\Workforce\Overtime;
use App\Models\OutboxEvent;
use App\Support\Tz;

/**
 * Outbox handler for "attendance.recompute": materializes the affected daily_attendance rows after an
 * attendance event, an approved correction or a leave decision, then reconciles overtime evidence.
 *
 * Payload: { employeeId?: string, employeeIds?: string[], from?: date, to?: date, date?: date }.
 * Without an employee the whole organization is recomputed; without dates, today.
 */
class AttendanceRecompute
{
    private const MAX_DAYS = 93;

    public function __construct(private readonly AttendanceSummaries $summaries, private readonly Overtime $overtime) {}

    public function handle(array $payload, OutboxEvent $event): void
    {
        $isDate = static fn ($value) => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1;
        $from = $payload['from'] ?? $payload['date'] ?? null;
        $from = $isDate($from) ? $from : Tz::today();
        $to = $payload['to'] ?? null;
        $to = $isDate($to) ? $to : $from;
        if ($to < $from) {
            [$from, $to] = [$to, $from];
        }
        $to = min($to, Tz::addDays($from, self::MAX_DAYS - 1));

        $ids = null;
        if (! empty($payload['employeeId']) && is_string($payload['employeeId'])) {
            $ids = [$payload['employeeId']];
        } elseif (! empty($payload['employeeIds']) && is_array($payload['employeeIds'])) {
            $ids = array_values(array_filter($payload['employeeIds'], 'is_string'));
        }

        $this->summaries->recomputeRange($ids, $from, $to);
        $this->overtime->syncEvidence($ids, $from, $to);
    }
}
