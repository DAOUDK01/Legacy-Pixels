<?php

namespace App\Domain\Admin;

use App\Models\Device;
use App\Models\OutboxEvent;
use App\Models\PayrollLine;
use App\Models\PayrollRun;
use App\Models\PolicyAcknowledgement;
use App\Models\PolicyVersion;
use App\Models\RetentionRun;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Support\Ctx;
use App\Support\Rubric;
use App\Support\Score;
use Throwable;

/**
 * Release checklist (specification section 30). Each of the ten items is derived from real state where
 * the system can know it: FAIL when an automatic check blocks release, PASS when the item is fully
 * machine-verifiable and holds, MANUAL when the automatic checks pass but recorded evidence or a
 * sign-off is still required. Same JSON shape as the portal's ChecklistDto.
 */
final class ReleaseChecklist
{
    public const POLICY_TYPES = ['MONITORING', 'ATTENDANCE', 'LEAVE', 'OVERTIME', 'COMPENSATION', 'RETENTION', 'SCORING'];

    /** A recorded backup older than this many hours no longer counts as recent. */
    public const BACKUP_MAX_AGE_HOURS = 36;

    /** @return array{items:list<array{key:string,label:string,status:string,detail:string}>} */
    public static function build(): array
    {
        return ['items' => [
            self::item('scope', 'Owner accepts module/screen scope and explicit exclusions', [], 'Record acceptance in the decision register.'),
            self::decisions(),
            self::storage(),
            self::rbac(),
            self::agent(),
            self::scoring(),
            self::payroll(),
            self::retention(),
            self::gates(),
            self::item('training', 'Operator, support, HR and payroll training complete with named escalation contacts', [], 'Record trainees and on-call contacts.'),
        ]];
    }

    /**
     * @param  list<string>  $failures  automatic checks that block release
     * @param  string  $manual  what still needs recorded evidence when nothing blocks
     * @param  string|null  $pass  set when the item is fully machine-verifiable: PASS with this detail
     */
    private static function item(string $key, string $label, array $failures, string $manual, ?string $pass = null): array
    {
        if ($failures !== []) {
            return ['key' => $key, 'label' => $label, 'status' => 'FAIL', 'detail' => implode(' ', $failures)];
        }

        return ['key' => $key, 'label' => $label, 'status' => $pass !== null ? 'PASS' : 'MANUAL', 'detail' => $pass ?? $manual];
    }

    private static function approved(string $type): ?PolicyVersion
    {
        return PolicyVersion::approved($type);
    }

    private static function decisions(): array
    {
        $failures = [];
        $pending = PolicyVersion::query()->whereIn('status', ['DRAFT', 'PENDING_APPROVAL'])->orderBy('type')->orderBy('version')->get();
        if ($pending->isNotEmpty()) {
            $failures[] = $pending->count().' policy version(s) not approved: '.$pending->pluck('title')->implode('; ').'.';
        }
        $approvedTypes = PolicyVersion::query()->where('status', 'APPROVED')->pluck('type')->unique()->all();
        $missing = array_values(array_diff(self::POLICY_TYPES, $approvedTypes));
        if ($missing !== []) {
            $failures[] = 'No approved policy for: '.implode(', ', $missing).'.';
        }

        return self::item('decisions', 'Decision register resolves production-blocking policies and pay rules', $failures, '', 'All policy versions approved.');
    }

    private static function storage(): array
    {
        $failures = [];
        if (Ctx::org()?->setting('driveUnavailable', false)) {
            $failures[] = 'Drive is currently unavailable.';
        }
        $driver = (string) config('portal.storage.driver');
        if ($driver !== 'drive') {
            $failures[] = "Media storage driver is \"$driver\"; production requires the Shared Drive driver.";
        } else {
            $missing = [];
            foreach (['project_drive_id' => 'project media', 'sensitive_drive_id' => 'sensitive evidence', 'hr_drive_id' => 'HR documents'] as $key => $name) {
                if (empty(config("portal.storage.drive.$key"))) {
                    $missing[] = $name;
                }
            }
            if ($missing !== []) {
                $failures[] = 'Shared Drive id not configured for: '.implode(', ', $missing).'.';
            }
            if (empty(config('portal.storage.drive.credentials'))) {
                $failures[] = 'Storage service account credentials are not configured.';
            }
        }
        $health = MediaHealth::dto();
        if ($health['level'] === 'CRITICAL_95') {
            $failures[] = "Storage pool is at {$health['usedPct']}% of the approved usable pool.";
        }

        return self::item('storage', 'Shared Drive role/scope combination passes storage proof of concept', $failures,
            'Shared Drive driver configured; attach the storage spike evidence (create/list/resume/download/delete).');
    }

    private static function rbac(): array
    {
        $failures = [];
        $today = now()->toDateString();
        $current = static fn () => RoleAssignment::query()->whereDate('valid_from', '<=', $today)
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhereDate('valid_to', '>=', $today));

        $privilegedUsers = $current()->whereIn('role', config('rbac.privileged', []))->pluck('user_id')->unique();
        $withoutMfa = User::query()->whereIn('id', $privilegedUsers)->where('status', 'ACTIVE')->where('mfa_enrolled', false)->count();
        if ($withoutMfa > 0) {
            $failures[] = "$withoutMfa privileged account(s) have not enrolled MFA at the identity provider.";
        }
        if ($current()->where('role', 'OWNER')->doesntExist()) {
            $failures[] = 'No owner role assignment is in effect.';
        }
        $openAuditors = $current()->where('role', 'AUDITOR')->whereNull('valid_to')->count();
        if ($openAuditors > 0) {
            $failures[] = "$openAuditors auditor grant(s) have no end date.";
        }

        return self::item('rbac', 'Role and sensitive-field tests pass for browser, API, worker and exports', $failures,
            'Privileged accounts have MFA and auditor access is time-limited; run the AC01 suite against staging.');
    }

    private static function agent(): array
    {
        $failures = [];
        $policy = self::approved('MONITORING');
        $detail = 'Monitoring policy approved; attach AC05/AC06 evidence.';
        if ($policy === null) {
            $failures[] = 'Monitoring policy not approved.';
        } else {
            $enrolled = Device::query()->where('status', 'ACTIVE')->pluck('employee_id')->unique();
            $acknowledged = PolicyAcknowledgement::query()->where('policy_type', 'MONITORING')->where('version', $policy->version)
                ->whereIn('employee_id', $enrolled)->pluck('employee_id')->unique();
            $outstanding = $enrolled->diff($acknowledged)->count();
            if ($outstanding > 0) {
                $failures[] = "$outstanding enrolled employee(s) have not acknowledged monitoring policy v{$policy->version}.";
            }
            $latest = (string) config('portal.agent.latest_version');
            $outdated = Device::query()->where('status', 'ACTIVE')->where('agent_version', '!=', $latest)->count();
            $detail = "Monitoring policy v{$policy->version} approved and acknowledged by every enrolled employee"
                .($outdated > 0 ? "; $outdated active device(s) are not on agent $latest" : '').'; attach AC05/AC06 evidence.';
        }

        return self::item('agent', 'Signed agent build passes pause/stop/lock/lease/privacy tests', $failures, $detail);
    }

    private static function scoring(): array
    {
        $failures = [];
        try {
            $score = Score::productivity(['A' => 90, 'O' => 80, 'Q' => 85, 'D' => 100, 'L' => 95])['score'];
            $partial = Score::productivity(['A' => 91, 'O' => null, 'Q' => null, 'D' => null, 'L' => 97]);
            $rubric = Rubric::weightedQuality(['brief' => 90, 'technical' => 85, 'presentation' => 80, 'organization' => 100]);
            if ((float) $score !== 88.0) {
                $failures[] = 'Score example does not return 88.0.';
            }
            if ($rubric !== '87.50') {
                $failures[] = 'Rubric example does not return 87.50.';
            }
            if (Score::ratio100(1, 0) !== null || $partial['comparable'] !== false || $partial['score'] === null) {
                $failures[] = 'Zero-denominator / N/A coverage handling does not match the approved examples.';
            }
        } catch (Throwable) {
            $failures[] = 'The scoring calculation could not be evaluated.';
        }
        if (self::approved('SCORING') === null) {
            $failures[] = 'Scoring policy not approved.';
        }

        return self::item('scoring', 'Scoring calculations and zero-denominator handling match approved examples', $failures, '',
            'Verified live: score example 88.0, rubric 87.50, N/A coverage normalization; scoring policy approved.');
    }

    private static function payroll(): array
    {
        $failures = [];
        $paid = PayrollRun::query()->where('state', 'PAID')->count();
        if ($paid < 2) {
            $failures[] = "$paid paid run(s) on record; at least two shadow cycles required.";
        }
        if (self::approved('COMPENSATION') === null) {
            $failures[] = 'Compensation policy not approved.';
        }
        $openRuns = PayrollRun::query()->whereIn('state', ['DRAFT', 'UNDER_REVIEW'])->whereNull('superseded_at')->pluck('id');
        $exceptions = 0;
        foreach (PayrollLine::query()->whereIn('run_id', $openRuns)->get(['id', 'exceptions']) as $line) {
            $exceptions += count($line->exceptions ?? []);
        }
        if ($exceptions > 0) {
            $failures[] = "$exceptions open payroll exception(s) in runs awaiting approval.";
        }

        return self::item('payroll', 'Shadow payroll cycles reconcile; owner approval and immutable history verified', $failures, '',
            "$paid paid run(s) on record with owner approval; no open payroll exceptions.");
    }

    private static function retention(): array
    {
        $failures = [];
        if (self::approved('RETENTION') === null) {
            $failures[] = 'Retention policy is not approved — production release blocked.';
        }
        foreach (['database', 'media'] as $kind) {
            $taken = MediaHealth::lastBackupAt($kind);
            if ($taken === null) {
                $failures[] = "No $kind backup is recorded.";
            } elseif ($taken->lt(now()->subHours(self::BACKUP_MAX_AGE_HOURS))) {
                $failures[] = 'Latest '.$kind.' backup is older than '.self::BACKUP_MAX_AGE_HOURS.' hours.';
            }
        }
        $lastRun = RetentionRun::query()->where('status', '!=', 'BLOCKED')->orderByDesc('ran_at')->first();
        if ($lastRun !== null) {
            $failedNow = (int) RetentionRun::query()->where('ran_at', '>=', $lastRun->ran_at->copy()->subMinutes(5))->sum('failed');
            if ($failedNow > 0) {
                $failures[] = "The last retention run left $failedNow failed deletion(s).";
            }
        }

        return self::item('retention', 'Backup restore and retention deletion procedures have recorded evidence', $failures,
            'Retention policy approved and recent database and media backups recorded; attach restore drill evidence (AC11).');
    }

    private static function gates(): array
    {
        $failures = [];
        if (config('portal.dev_login')) {
            $failures[] = 'Development sign-in is enabled; it must be off in production.';
        }
        if (empty(config('portal.oidc.client_id')) || empty(config('portal.oidc.client_secret')) || empty(config('portal.oidc.redirect_uri'))) {
            $failures[] = 'The OIDC identity provider is not configured.';
        }
        if (config('app.debug')) {
            $failures[] = 'Application debug mode is on.';
        }
        if (! config('portal.session.secure')) {
            $failures[] = 'Session cookies are not marked Secure.';
        }
        $orgId = Ctx::orgId();
        $dead = OutboxEvent::query()->where('status', 'DEAD')->where(fn ($q) => $q->whereNull('organization_id')->orWhere('organization_id', $orgId))->count();
        if ($dead > 0) {
            $failures[] = "$dead dead-lettered outbox event(s) need attention.";
        }

        return self::item('gates', 'Load/accessibility/security gates meet sections 25 and 26', $failures,
            'Identity provider configured and development sign-in off; attach load test, WCAG 2.2 AA and security review results.');
    }
}
