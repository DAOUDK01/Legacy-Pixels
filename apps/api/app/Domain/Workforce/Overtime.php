<?php

namespace App\Domain\Workforce;

use App\Models\Employee;
use App\Models\OvertimeRequest;
use App\Models\PolicyVersion;
use App\Models\Task;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Authz;
use App\Support\Ctx;
use App\Support\Money;
use App\Support\Notifier;
use App\Support\Tz;
use Illuminate\Support\Facades\DB;

/**
 * Overtime (specification section 9). Approval to work and approval of payable minutes are separate
 * fields: the manager recommends (approval to work), the payroll officer validates payable minutes,
 * rate basis and the multiplier of the approved OVERTIME policy — never a hardcoded statutory rate.
 * Actual minutes derive from verified attendance beyond the schedule (split across midnight), never
 * from screenshot counts. Overtime worked without a prior request is FLAGGED for human review; the
 * system never declares it unpaid by itself.
 */
final class Overtime
{
    private const OPEN = ['PENDING', 'MANAGER_RECOMMENDED', 'FLAGGED'];

    public function __construct(private readonly AttendanceSummaries $summaries) {}

    /* ------------------------------------------------------------------ presentation & access */

    public function mayRecommend(OvertimeRequest $request): bool
    {
        $me = Ctx::employeeId();

        return $me !== null && $request->employee_id !== $me && Authz::can('overtime.recommend') && Access::isManagerOf($me, $request->employee_id);
    }

    public function mayValidate(OvertimeRequest $request): bool
    {
        return $request->employee_id !== Ctx::employeeId() && Authz::can('overtime.validate');
    }

    public function visible(OvertimeRequest $request): bool
    {
        $me = Ctx::employeeId();

        return ($me !== null && $request->employee_id === $me)
            || (Authz::can('overtime.read') && Authz::canSeeEmployee('overtime.read', $request->employee_id))
            || $this->mayRecommend($request);
    }

    /**
     * @param  array<string,string>  $names  employee id => display name
     * @param  array<string,string>  $taskTitles  task id => title
     */
    public function row(OvertimeRequest $request, array $names = [], ?array $taskTitles = null): array
    {
        $title = $request->task_id === null ? null
            : ($taskTitles !== null ? ($taskTitles[$request->task_id] ?? null) : Task::withTrashed()->whereKey($request->task_id)->value('title'));

        return $request->toApi() + array_filter([
            'employeeName' => $names[$request->employee_id] ?? Access::name($request->employee_id),
            'taskTitle' => $title,
            'canRecommend' => in_array($request->status, ['PENDING', 'FLAGGED'], true) && $this->mayRecommend($request),
            'canValidate' => $request->status === 'MANAGER_RECOMMENDED' && $this->mayValidate($request),
        ], static fn ($value) => $value !== null);
    }

    /* ------------------------------------------------------------------ request */

    /** @param array{date?:mixed,taskId?:mixed,requestedMinutes?:mixed,reason?:mixed} $data */
    public function create(string $employeeId, array $data): OvertimeRequest
    {
        $date = is_string($data['date'] ?? null) ? $data['date'] : '';
        $minutes = $data['requestedMinutes'] ?? null;
        $reason = trim((string) ($data['reason'] ?? ''));
        $taskId = is_string($data['taskId'] ?? null) && $data['taskId'] !== '' ? $data['taskId'] : null;

        $errors = [];
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || strtotime($date) === false) {
            $errors['date'] = 'Choose the date.';
        }
        if (! is_numeric($minutes) || (int) $minutes < 15 || (int) $minutes > 720) {
            $errors['requestedMinutes'] = 'Estimate between 15 and 720 minutes.';
        }
        if (mb_strlen($reason) < 5) {
            $errors['reason'] = 'Explain why overtime is needed.';
        }
        if ($taskId !== null) {
            $task = Task::query()->find($taskId);
            if ($task === null || $task->assignee_id !== $employeeId) {
                $errors['taskId'] = 'Choose one of your assigned tasks.';
            }
        }
        if ($errors) {
            Api::validation($errors);
        }

        return DB::transaction(function () use ($employeeId, $date, $minutes, $reason, $taskId) {
            $employee = Employee::query()->findOrFail($employeeId);
            // Asked after the day: the time was worked without prior approval, so it goes to human review.
            $retroactive = $date < Tz::today();
            $evidence = $retroactive ? $this->summaries->overtimeEvidence($employeeId, $date) : null;

            $request = OvertimeRequest::query()->create([
                'employee_id' => $employeeId,
                'date' => $date,
                'task_id' => $taskId,
                'requested_minutes' => (int) $minutes,
                'actual_minutes' => $evidence['minutes'] ?? null,
                'reason' => $reason,
                'status' => $retroactive ? 'FLAGGED' : 'PENDING',
                'unscheduled' => $retroactive,
                'policy_version' => PolicyVersion::approved('OVERTIME')?->version,
                'evidence' => $evidence ? self::evidence($evidence) : null,
            ]);
            Notifier::employee($employee->manager_id, 'ASSIGNMENT', 'Overtime request',
                "{$employee->display_name} requested {$request->requested_minutes} minutes on {$date}.", '/overtime');
            Audit::log('overtime.request', 'OvertimeRequest', $request->id, ['after' => ['date' => $date, 'requestedMinutes' => (int) $minutes, 'status' => $request->status]]);

            return $request->refresh();
        });
    }

    /* ------------------------------------------------------------------ decide */

    /** @param array{action?:mixed,approvedMinutes?:mixed,rateBasis?:mixed,multiplier?:mixed,reason?:mixed,approvalToWork?:mixed} $data */
    public function decide(string $id, array $data): OvertimeRequest
    {
        $action = (string) ($data['action'] ?? '');
        $reason = trim((string) ($data['reason'] ?? ''));
        $reason = $reason === '' ? null : $reason;

        return DB::transaction(function () use ($id, $data, $action, $reason) {
            $request = OvertimeRequest::query()->whereKey($id)->lockForUpdate()->first();
            if ($request === null || ! $this->visible($request)) {
                Api::notFound('Overtime request not found.');
            }
            $me = Ctx::employeeId();
            $name = Access::name($request->employee_id);
            $date = $request->date->toDateString();
            $recompute = false;

            switch ($action) {
                case 'RECOMMEND':
                    if (! $this->mayRecommend($request)) {
                        Api::forbidden("Only the employee's manager can recommend overtime.");
                    }
                    if (! in_array($request->status, ['PENDING', 'FLAGGED'], true)) {
                        Api::invalidTransition('This request is no longer awaiting a manager recommendation.');
                    }
                    $approval = $data['approvalToWork'] ?? null;
                    $request->forceFill([
                        'status' => 'MANAGER_RECOMMENDED',
                        'approval_to_work' => $approval === null ? true : filter_var($approval, FILTER_VALIDATE_BOOL),
                        'manager_decision_by' => $me,
                    ]);
                    Notifier::role('PAYROLL', 'ASSIGNMENT', 'Overtime to validate', "{$name} — {$date}", '/overtime');
                    break;

                case 'VALIDATE':
                    if (! $this->mayValidate($request)) {
                        Api::forbidden('Only payroll can validate recommended overtime.');
                    }
                    if ($request->status !== 'MANAGER_RECOMMENDED') {
                        Api::invalidTransition('Only manager-recommended overtime can be validated.');
                    }
                    $this->validatePayable($request, $data, $me, $date);
                    Notifier::employee($request->employee_id, 'ASSIGNMENT', 'Overtime validated',
                        "{$request->approved_minutes} minutes on {$date} will appear in the next payroll draft for owner approval.", '/overtime');
                    $recompute = true;
                    break;

                case 'REJECT':
                    $asManager = $this->mayRecommend($request);
                    $asPayroll = $this->mayValidate($request);
                    if (! $asManager && ! $asPayroll) {
                        Api::forbidden("You can't decide on this request.");
                    }
                    if ($reason === null || mb_strlen($reason) < 3) {
                        Api::validation(['reason' => 'A reason is required.']);
                    }
                    $managerStage = in_array($request->status, ['PENDING', 'FLAGGED'], true) && $asManager;
                    $payrollStage = $request->status === 'MANAGER_RECOMMENDED' && $asPayroll;
                    if (! $managerStage && ! $payrollStage) {
                        Api::invalidTransition('This request cannot be rejected at its current stage.');
                    }
                    // A human decision on this request only; it does not classify the worked time as unpaid.
                    $request->forceFill(['status' => 'REJECTED'] + ($managerStage ? ['manager_decision_by' => $me] : ['payroll_decision_by' => $me]));
                    Notifier::employee($request->employee_id, 'ASSIGNMENT', 'Overtime not approved', $reason, '/overtime');
                    break;

                default:
                    Api::validation(['action' => 'Unknown action.']);
            }

            if ($reason !== null) {
                $request->decision_reason = $reason;
            }
            $request->save();
            Audit::log('overtime.'.strtolower($action), 'OvertimeRequest', $request->id, ['reason' => $reason, 'after' => ['status' => $request->status]]);

            if ($recompute && $date <= Tz::today()) {
                $this->summaries->recompute($request->employee_id, $date); // approved overtime is kept separately on the day
            }

            return $request;
        });
    }

    private function validatePayable(OvertimeRequest $request, array $data, ?string $me, string $date): void
    {
        // Verified actual minutes come from attendance; a value derived earlier is kept until new evidence arrives.
        if ($request->actual_minutes === null && $date <= Tz::today()) {
            $evidence = $this->summaries->overtimeEvidence($request->employee_id, $date);
            if ($evidence !== null) {
                $request->actual_minutes = $evidence['minutes'];
                $request->evidence = self::evidence($evidence);
            }
        }
        if ($request->actual_minutes === null) {
            Api::policyBlocked("Payable minutes can be validated only after the overtime has been worked and the day's attendance is verified.");
        }
        $actual = (int) $request->actual_minutes;

        $policy = PolicyVersion::approved('OVERTIME');
        $multiplier = $policy?->config['multiplier'] ?? null;
        if ($multiplier === null || ! Money::isValid((string) $multiplier) || Money::cmp((string) $multiplier, '0') <= 0) {
            Api::policyBlocked('No approved overtime policy defines a multiplier. Approve an overtime policy before validating payable minutes.');
        }
        $multiplier = (string) $multiplier;

        $errors = [];
        $approved = $data['approvedMinutes'] ?? null;
        if ($approved === null || ! is_numeric($approved) || (int) $approved < 0) {
            $errors['approvedMinutes'] = 'Enter approved payable minutes.';
        } elseif ((int) $approved > $actual) {
            $errors['approvedMinutes'] = "Approved minutes can't exceed verified actual minutes ({$actual}).";
        }
        $basis = $data['rateBasis'] ?? null;
        if (! in_array($basis, ['FULL_RATE', 'PREMIUM_ONLY'], true)) {
            $errors['rateBasis'] = 'Choose whether the amount is full rate or premium only.';
        }
        $supplied = $data['multiplier'] ?? null;
        if ($supplied !== null && $supplied !== '' && (! Money::isValid((string) $supplied) || Money::cmp((string) $supplied, $multiplier) !== 0)) {
            $errors['multiplier'] = "The multiplier is set by the approved overtime policy ({$multiplier}).";
        }
        if ($errors) {
            Api::validation($errors);
        }

        $request->forceFill([
            'status' => 'PAYROLL_VALIDATED',
            'approved_minutes' => (int) $approved,
            'rate_basis' => $basis,
            'multiplier' => $multiplier,
            'payroll_decision_by' => $me,
            'policy_version' => $policy->version,
            'rule_reference' => (string) ($policy->config['ruleReference'] ?? "OVERTIME policy v{$policy->version}"),
        ]);
    }

    /* ------------------------------------------------------------------ evidence from attendance */

    /**
     * Refresh open requests from newly verified attendance and flag unscheduled overtime for review.
     * Called after attendance is recomputed (outbox handler, nightly command) — never while seeding.
     *
     * @param  list<string>|null  $employeeIds  null = every active employee
     * @return int requests created or updated
     */
    public function syncEvidence(?array $employeeIds, string $from, string $to): int
    {
        $to = min($to, Tz::today());
        if ($from > $to) {
            return 0;
        }
        $ids = $employeeIds ?? Employee::query()->where('employment_status', 'ACTIVE')->orderBy('id')->pluck('id')->all();
        $threshold = PolicyVersion::value('OVERTIME', 'flagAfterMinutes', 30);
        $threshold = is_numeric($threshold) && (int) $threshold > 0 ? (int) $threshold : 30;
        $policyVersion = PolicyVersion::approved('OVERTIME')?->version;

        $changed = 0;
        foreach (array_chunk($ids, 50) as $chunk) {
            $evaluated = $this->summaries->evaluate($chunk, $from, $to);
            if ($evaluated === []) {
                continue;
            }
            $changed += (int) DB::transaction(function () use ($evaluated, $from, $to, $threshold, $policyVersion) {
                $existing = [];
                $requests = OvertimeRequest::query()->whereIn('employee_id', array_keys($evaluated))
                    ->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)->lockForUpdate()->get();
                foreach ($requests as $request) {
                    $existing[$request->employee_id.'|'.$request->date->toDateString()][] = $request;
                }

                $count = 0;
                foreach ($evaluated as $employeeId => $days) {
                    foreach ($days as $date => $result) {
                        $evidence = $result['meta']['overtime'];
                        if ($evidence === null) {
                            continue; // not verified yet: nothing is assumed
                        }
                        $known = $existing[$employeeId.'|'.$date] ?? [];
                        foreach ($known as $request) {
                            if (in_array($request->status, self::OPEN, true) && $request->actual_minutes !== $evidence['minutes']) {
                                $request->forceFill(['actual_minutes' => $evidence['minutes'], 'evidence' => self::evidence($evidence)])->save();
                                $count++;
                            }
                        }
                        if ($known === [] && $evidence['minutes'] >= $threshold) {
                            $this->flagUnscheduled($employeeId, $date, $evidence, $policyVersion);
                            $count++;
                        }
                    }
                }

                return $count;
            });
        }

        return $changed;
    }

    private function flagUnscheduled(string $employeeId, string $date, array $evidence, ?int $policyVersion): void
    {
        $request = OvertimeRequest::query()->create([
            'employee_id' => $employeeId,
            'date' => $date,
            'requested_minutes' => 0,
            'actual_minutes' => $evidence['minutes'],
            'reason' => 'Attendance was recorded beyond the scheduled shift without an overtime request.',
            'status' => 'FLAGGED',
            'unscheduled' => true,
            'policy_version' => $policyVersion,
            'evidence' => self::evidence($evidence),
        ]);
        $employee = Employee::query()->find($employeeId);
        Notifier::employee($employee?->manager_id, 'ASSIGNMENT', 'Unscheduled overtime to review',
            ($employee?->display_name ?? 'An employee')." worked {$evidence['minutes']} minutes beyond the schedule on {$date} without a request.", '/overtime');
        Audit::log('overtime.flag', 'OvertimeRequest', $request->id, [
            'actorType' => 'SERVICE', 'actorId' => 'attendance', 'actorLabel' => 'Attendance reconciliation',
            'reason' => 'Unscheduled overtime detected from verified attendance',
            'after' => ['date' => $date, 'actualMinutes' => $evidence['minutes']],
        ]);
    }

    private static function evidence(array $evidence): array
    {
        return ['source' => 'ATTENDANCE', 'derivedAt' => Api::ts(now())] + $evidence;
    }
}
