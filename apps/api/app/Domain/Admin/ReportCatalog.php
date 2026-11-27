<?php

namespace App\Domain\Admin;

use App\Support\Authz;

/**
 * The fourteen operational reports of specification section 16 (same keys, titles and groups as the
 * portal's REPORT_CATALOG). Explicitly excluded by the specification and therefore absent: sales
 * conversion, pipeline, client revenue, project profitability, margins and revenue contribution.
 */
final class ReportCatalog
{
    public const REPORTS = [
        ['key' => 'task-status-aging', 'title' => 'Task status & aging', 'description' => 'Open tasks by state with days in state and overdue flags.', 'group' => 'Delivery'],
        ['key' => 'project-progress', 'title' => 'Project progress', 'description' => 'Completion counts and planned dates per project.', 'group' => 'Delivery'],
        ['key' => 'output-accepted', 'title' => 'Output accepted by period', 'description' => 'Accepted baseline points per employee in the period.', 'group' => 'Delivery'],
        ['key' => 'review-turnaround', 'title' => 'Review turnaround', 'description' => 'Hours from submission to decision per reviewer.', 'group' => 'Delivery'],
        ['key' => 'revision-reasons', 'title' => 'Revision reasons', 'description' => 'Revision requests with failed checklist items (diagnostic, not a pay penalty).', 'group' => 'Delivery'],
        ['key' => 'workload', 'title' => 'Employee workload', 'description' => 'Open tasks, points and blocked work per employee.', 'group' => 'Delivery'],
        ['key' => 'attendance-summary', 'title' => 'Attendance, late & incomplete days', 'description' => 'Present, late, incomplete and unknown days per employee.', 'group' => 'Workforce'],
        ['key' => 'leave-ledger', 'title' => 'Leave ledger', 'description' => 'Entitlement, carryover, use and balance per employee and type.', 'group' => 'Workforce'],
        ['key' => 'overtime-vs-actual', 'title' => 'Overtime requested vs actual', 'description' => 'Requested, actual and approved minutes.', 'group' => 'Workforce'],
        ['key' => 'monitoring-coverage', 'title' => 'Monitoring coverage & gaps', 'description' => 'Active, idle, paused and unknown minutes per session.', 'group' => 'Tracking'],
        ['key' => 'score-components', 'title' => 'Score components & coverage', 'description' => 'A/O/Q/D/L with coverage weight and status.', 'group' => 'Performance'],
        ['key' => 'payroll-register', 'title' => 'Payroll register & adjustments', 'description' => 'Lines per run with approved adjustments.', 'group' => 'Payroll', 'requires' => 'payroll.read'],
        ['key' => 'asset-custody', 'title' => 'Asset custody', 'description' => 'Who holds which asset and acknowledgement status.', 'group' => 'People'],
        ['key' => 'storage-utilization', 'title' => 'Storage utilization', 'description' => 'Media bytes by category and state.', 'group' => 'Platform'],
    ];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_column(self::REPORTS, 'key');
    }

    public static function find(string $key): ?array
    {
        foreach (self::REPORTS as $report) {
            if ($report['key'] === $key) {
                return $report;
            }
        }

        return null;
    }

    /** Reports the caller may open: entries with `requires` are listed only to holders of that permission. */
    public static function visible(): array
    {
        return array_values(array_filter(self::REPORTS, static fn (array $r) => ! isset($r['requires']) || Authz::can($r['requires'])));
    }
}
