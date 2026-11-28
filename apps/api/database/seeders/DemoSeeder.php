<?php

namespace Database\Seeders;

use App\Models\EmployeePrivateProfile;
use App\Support\Ctx;
use App\Support\Money;
use App\Support\PayrollHash;
use App\Support\Rbac;
use App\Support\Tz;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Deterministic demo organization (same people, projects and scenarios as the portal's mock data).
 * Dates are relative to "now" so the dataset stays current. All people and values are fictional test
 * data; monetary values are calculation examples, not wage commitments. Never run in production.
 */
class DemoSeeder extends Seeder
{
    private const TZ = 'Asia/Karachi';

    private const NO_TIMESTAMPS = ['project_events', 'task_events', 'activity_events', 'asset_events', 'audit_events'];

    private string $org;

    private string $today;

    private Carbon $now;

    private Carbon $base;

    private int $prng = 42;

    private int $nowLocalMinutes;

    /** @var array<string,list<array<string,mixed>>> */
    private array $rows = [];

    /** @var array<string,array{name:string,team:?string}> */
    private array $peopleByKey = [];

    private array $holidayDates = [];

    private array $taskDue = [];

    public function run(): void
    {
        if (app()->environment('production') && ! config('portal.allow_demo_seed')) {
            $this->command?->error('The demo seeder must not run in production.');

            return;
        }

        Rbac::sync();
        $this->now = now()->utc();
        $this->today = Tz::businessDate($this->now, self::TZ);
        $this->org = Demo::org();
        $this->base = $this->at(-120, '09:00');
        $this->nowLocalMinutes = Tz::localMinutes($this->now, self::TZ);

        DB::transaction(function (): void {
            Ctx::forOrganization($this->org, function (): void {
                $this->organization();
                $this->people();
                $this->policies();
                $this->work();
                $this->workforce();
                $this->monitoring();
                $this->performance();
                $this->payroll();
                $this->assets();
                $this->notificationsAndAudit();
                $this->flush();
                $this->privateProfiles();
                $this->finalizePayroll();
                $this->materializeAttendance();
            });
        });
    }

    /* ------------------------------------------------------------------ helpers */

    private function at(int $dayOffset, string $hhmm): Carbon
    {
        return Tz::zonedToUtc(Tz::addDays($this->today, $dayOffset), $hhmm, self::TZ);
    }

    private function d(int $dayOffset): string
    {
        return Tz::addDays($this->today, $dayOffset);
    }

    /** Deterministic pseudo-random number in [0, 1). */
    private function rand(): float
    {
        $this->prng = ($this->prng * 1664525 + 1013904223) % 4294967296;

        return $this->prng / 4294967296;
    }

    private function add(string $table, array $row, ?string $key = null): string
    {
        $row['id'] ??= $key !== null ? Demo::id($key) : (string) Str::uuid7();
        if ($table !== 'organizations' && ! array_key_exists('organization_id', $row)) {
            $row['organization_id'] = $this->org;
        }
        if (! in_array($table, self::NO_TIMESTAMPS, true)) {
            $row['created_at'] ??= $this->base;
            $row['updated_at'] ??= $row['created_at'];
        }
        foreach ($row as $k => $v) {
            if ($v instanceof Carbon) {
                $row[$k] = $v->copy()->utc()->format('Y-m-d H:i:s');
            } elseif (is_array($v)) {
                $row[$k] = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }
        $this->rows[$table][] = $row;

        return $row['id'];
    }

    private function flush(): void
    {
        foreach ($this->rows as $table => $rows) {
            $columns = [];
            foreach ($rows as $row) {
                $columns += array_fill_keys(array_keys($row), null);
            }
            $normalized = array_map(static fn (array $row) => array_merge($columns, $row), $rows);
            foreach (array_chunk($normalized, 40) as $chunk) {
                DB::table($table)->insert($chunk);
            }
        }
        $this->rows = [];
    }

    private function emp(string $key): string
    {
        return Demo::emp($key);
    }

    /* ------------------------------------------------------------------ organization & people */

    private function organization(): void
    {
        $this->add('organizations', [
            'id' => $this->org, 'name' => 'Legacy Pixels', 'timezone' => self::TZ, 'payroll_currency' => 'PKR', 'status' => 'ACTIVE',
            'active_policy_version' => 3, 'settings' => ['agentKillSwitch' => false, 'driveUnavailable' => false],
        ]);
    }

    private function people(): void
    {
        // key, name, title, team, manager, roles, status, colour, has employee record, start date
        $people = [
            ['ayesha', 'Ayesha Raza', 'Founder & Owner', 'ops', null, ['OWNER', 'EMPLOYEE'], 'ACTIVE', '#7c3aed', true, '2019-03-01'],
            ['bilal', 'Bilal Ahmed', 'Systems Administrator', 'ops', 'ayesha', ['ADMIN', 'EMPLOYEE'], 'ACTIVE', '#0891b2', true, '2021-06-14'],
            ['sana', 'Sana Malik', 'HR Lead', 'ops', 'ayesha', ['HR', 'EMPLOYEE'], 'ACTIVE', '#db2777', true, '2020-09-01'],
            ['omar', 'Omar Farooq', 'Payroll Officer', 'ops', 'ayesha', ['PAYROLL', 'EMPLOYEE'], 'ACTIVE', '#ca8a04', true, '2022-01-10'],
            ['hamza', 'Hamza Qureshi', 'Creative Manager', 'design', 'ayesha', ['MANAGER', 'EMPLOYEE'], 'ACTIVE', '#2563eb', true, '2020-02-03'],
            ['zara', 'Zara Khan', 'Design Lead', 'design', 'hamza', ['REVIEWER', 'EMPLOYEE'], 'ACTIVE', '#059669', true, '2021-04-19'],
            ['ali', 'Ali Hassan', 'Graphic Designer', 'design', 'hamza', ['EMPLOYEE'], 'ACTIVE', '#ea580c', true, '2023-07-03'],
            ['fatima', 'Fatima Noor', 'UI Designer', 'design', 'hamza', ['EMPLOYEE'], 'ACTIVE', '#9333ea', true, '2022-11-21'],
            ['usman', 'Usman Tariq', 'Video Editor', 'video', 'hamza', ['EMPLOYEE'], 'ACTIVE', '#dc2626', true, '2023-02-13'],
            ['hira', 'Hira Aslam', 'Motion Designer', 'video', 'hamza', ['EMPLOYEE'], 'ACTIVE', '#0d9488', true, '2024-05-06'],
            ['kamran', 'Kamran Shah', 'Junior Designer', 'design', 'hamza', ['EMPLOYEE'], 'SUSPENDED', '#64748b', true, '2024-09-02'],
            ['nadia', 'Nadia Iqbal', 'External Auditor', null, null, ['AUDITOR'], 'ACTIVE', '#475569', false, '2026-10-01'],
        ];

        $i = 0;
        foreach ($people as [$key, $name, $title, $team, $manager, $roles, $status, $color, $hasEmployee, $start]) {
            $this->peopleByKey[$key] = ['name' => $name, 'team' => $team];
            $privileged = (bool) array_intersect($roles, ['OWNER', 'ADMIN', 'HR', 'PAYROLL']);
            $this->add('users', [
                'email' => "$key@legacypixels.test", 'display_name' => $name, 'status' => $status === 'SUSPENDED' ? 'SUSPENDED' : 'ACTIVE',
                'last_login' => $this->at(-1, '09:02'), 'mfa_enrolled' => $privileged,
            ], "usr-$key");
            if ($hasEmployee) {
                $this->add('employees', [
                    'user_id' => Demo::usr($key), 'employee_code' => sprintf('LP-%03d', $i + 1), 'display_name' => $name, 'title' => $title,
                    'team_id' => $team ? Demo::id("team-$team") : null, 'manager_id' => $manager ? $this->emp($manager) : null,
                    'work_email' => "$key@legacypixels.test",
                    'work_phone' => sprintf('+92 300 55%02d %s', 10 + $i, substr((string) (100 + $i * 7), -3)),
                    'start_date' => $start, 'employment_status' => $status, 'timezone' => self::TZ, 'avatar_color' => $color,
                    'version' => 1, 'updated_at' => $this->at(-1, '09:00'),
                ], "emp-$key");
                $i++;
            }
            foreach ($roles as $role) {
                $this->add('role_assignments', [
                    'user_id' => Demo::usr($key), 'role' => $role,
                    'scope_type' => match ($role) { 'MANAGER' => 'team', 'REVIEWER' => 'project', 'EMPLOYEE' => 'self', default => 'organization' },
                    'scope_id' => $role === 'MANAGER' ? Demo::id('team-design') : null,
                    'valid_from' => $role === 'AUDITOR' ? $this->d(-10) : $start,
                    'valid_to' => $role === 'AUDITOR' ? $this->d(50) : null,
                    'approved_by' => Demo::usr('ayesha'), 'version' => 1,
                ], 'ra-'.$key.'-'.strtolower($role));
            }
        }

        // Invited, not yet active.
        $this->peopleByKey['maryam'] = ['name' => 'Maryam Siddiqui', 'team' => 'design'];
        $this->add('users', ['email' => 'maryam@legacypixels.test', 'display_name' => 'Maryam Siddiqui', 'status' => 'INVITED', 'mfa_enrolled' => false], 'usr-maryam');
        $this->add('employees', [
            'user_id' => Demo::usr('maryam'), 'employee_code' => 'LP-012', 'display_name' => 'Maryam Siddiqui', 'title' => 'Illustrator',
            'team_id' => Demo::id('team-design'), 'manager_id' => $this->emp('hamza'), 'work_email' => 'maryam@legacypixels.test',
            'start_date' => $this->d(7), 'employment_status' => 'INVITED', 'timezone' => self::TZ, 'avatar_color' => '#be185d', 'version' => 1,
        ], 'emp-maryam');

        $teams = [
            'design' => ['Design', 'hamza', ['zara', 'ali', 'fatima', 'kamran', 'maryam']],
            'video' => ['Video & Motion', 'hamza', ['usman', 'hira']],
            'ops' => ['Operations', 'ayesha', ['bilal', 'sana', 'omar', 'hamza']],
        ];
        foreach ($teams as $key => [$name, $manager, $members]) {
            $this->add('teams', ['name' => $name, 'manager_employee_id' => $this->emp($manager), 'version' => 1], "team-$key");
            foreach ($members as $n => $member) {
                $this->add('team_memberships', [
                    'team_id' => Demo::id("team-$key"), 'employee_id' => $this->emp($member), 'effective_from' => '2019-03-01',
                    'created_at' => $this->base->copy()->addSeconds($n),
                ], "tm-$key-$member");
            }
        }

        $this->add('invitations', ['email' => 'maryam@legacypixels.test', 'role' => 'EMPLOYEE', 'team_id' => Demo::id('team-design'), 'employee_id' => $this->emp('maryam'),
            'expires_at' => $this->at(5, '23:59'), 'status' => 'PENDING', 'created_by' => Demo::usr('sana'), 'created_at' => $this->at(-2, '11:00')], 'inv-maryam');
        $this->add('invitations', ['email' => 'contractor@legacypixels.test', 'role' => 'EMPLOYEE', 'expires_at' => $this->at(-3, '23:59'), 'status' => 'EXPIRED',
            'created_by' => Demo::usr('sana'), 'created_at' => $this->at(-10, '11:00')], 'inv-old');

        $n = 0;
        foreach ($this->employeeKeys(true) as $key) {
            $this->add('employee_documents', ['employee_id' => $this->emp($key), 'name' => 'Employment agreement.pdf', 'category' => 'Contract', 'uploaded_at' => $this->at(-200, '10:00')], "doc-$key-1");
            $this->add('employee_documents', ['employee_id' => $this->emp($key), 'name' => 'Monitoring notice acknowledgement.pdf', 'category' => 'Policy', 'uploaded_at' => $this->at(-40, '10:00')], "doc-$key-2");
            $this->add('policy_acknowledgements', ['employee_id' => $this->emp($key), 'policy_type' => 'MONITORING', 'version' => 3, 'acknowledged_at' => $this->at(-40, '10:12')], "ack-$key-mon");
            $this->add('policy_acknowledgements', ['employee_id' => $this->emp($key), 'policy_type' => 'ATTENDANCE', 'version' => 2, 'acknowledged_at' => $this->at(-90, '09:30')], "ack-$key-att");
            $n++;
        }
    }

    /** @return list<string> persona keys that have an employee record */
    private function employeeKeys(bool $includeInvited = false): array
    {
        $keys = ['ayesha', 'bilal', 'sana', 'omar', 'hamza', 'zara', 'ali', 'fatima', 'usman', 'hira', 'kamran'];

        return $includeInvited ? [...$keys, 'maryam'] : $keys;
    }

    /** Encrypted private HR fields are written through the model so the cast applies. */
    private function privateProfiles(): void
    {
        $first = ['Rashid', 'Amna', 'Tariq', 'Saima', 'Imran', 'Nida'];
        foreach ($this->employeeKeys(true) as $i => $key) {
            $name = $this->peopleByKey[$key]['name'];
            EmployeePrivateProfile::query()->create([
                'employee_id' => $this->emp($key), 'organization_id' => $this->org, 'legal_name' => $name,
                'emergency_contact_name' => $first[$i % 6].' '.explode(' ', $name)[1],
                'emergency_contact_phone' => sprintf('+92 321 40%d %s', 10 + $i, substr((string) (300 + $i * 11), -3)),
                'payment_reference' => 'PK36LPBK00000000'.substr((string) (1000 + $i * 137), -4),
            ]);
        }
    }

    /* ------------------------------------------------------------------ policies */

    private function policies(): void
    {
        $approved = ['approved_by' => $this->emp('ayesha'), 'approved_at' => Carbon::parse('2025-12-20T07:00:00Z'), 'status' => 'APPROVED'];
        $policies = [
            ['pol-mon-3', 'MONITORING', 3, 'Authorized activity tracking v3', 'Screenshots every 10 minutes during active sessions; idle threshold 5 minutes; offline continuation 15 minutes; domain-only URLs.',
                ['screenshotCadenceMinutes' => 10, 'idleThresholdMinutes' => 5, 'offlineAllowanceMinutes' => 15, 'leaseMinutes' => 5, 'domainOnly' => true, 'screenshotsEnabled' => true],
                $this->d(-45), ['approved_by' => $this->emp('ayesha'), 'approved_at' => $this->at(-46, '12:00'), 'status' => 'APPROVED']],
            ['pol-mon-4', 'MONITORING', 4, 'Authorized activity tracking v4 (proposed)', 'Reduce screenshot cadence to every 15 minutes and add Slack to the exclusion list. Requires new employee acknowledgement.',
                ['screenshotCadenceMinutes' => 15, 'idleThresholdMinutes' => 5, 'offlineAllowanceMinutes' => 15, 'leaseMinutes' => 5, 'domainOnly' => true, 'screenshotsEnabled' => true],
                $this->d(14), ['status' => 'PENDING_APPROVAL']],
            ['pol-att-2', 'ATTENDANCE', 2, 'Attendance & shifts v2', 'Explicit check-in/out; grace 10 minutes; auto-close at shift end + 2h creates provisional end for review.',
                ['graceMinutes' => 10, 'autoCloseHours' => 2, 'webCheckInAllowed' => true], '2026-01-01', $approved],
            ['pol-leave-1', 'LEAVE', 1, 'Leave policy v1', '20 days annual, 8 days sick, carryover up to 5 days; negative balances not permitted except unpaid leave.',
                ['annualDays' => 20, 'sickDays' => 8, 'maxCarryoverDays' => 5], '2026-01-01', $approved],
            ['pol-ot-1', 'OVERTIME', 1, 'Overtime v1 (test-only example)', 'Manager recommendation, payroll validation, owner approves final payroll. Multiplier is an organization-configured example, not a statutory rate.',
                ['multiplier' => '1.5', 'requiresPreApproval' => true], '2026-01-01', $approved],
            ['pol-comp-1', 'COMPENSATION', 1, 'Compensation & payroll v1', 'Calendar-day proration for monthly basis; half-up rounding to minor units; OT stored as full-rate.',
                ['proration' => 'CALENDAR_DAY', 'rounding' => 'HALF_UP', 'currency' => 'PKR'], '2026-01-01', $approved],
            ['pol-score-1', 'SCORING', 1, 'Productivity scoring v1', 'P = 0.25A + 0.30O + 0.20Q + 0.15D + 0.10L; dispute window 7 days; coaching use only.',
                ['disputeWindowDays' => 7], '2026-01-01', $approved],
            ['pol-ret-1', 'RETENTION', 1, 'Records retention v1 (draft)', 'Screenshots 30 days; raw activity 90 days; temporary exports 24 hours. Production release is blocked until approved.',
                ['screenshotsDays' => 30, 'rawEventsDays' => 90, 'exportsHours' => 24], $this->d(30), ['status' => 'DRAFT']],
        ];
        foreach ($policies as [$key, $type, $version, $title, $summary, $config, $effective, $state]) {
            $this->add('policy_versions', ['type' => $type, 'version' => $version, 'title' => $title, 'summary' => $summary, 'config' => $config,
                'effective_from' => $effective, 'created_by' => $this->emp('sana')] + $state, $key);
        }
    }

    /* ------------------------------------------------------------------ projects, tasks, submissions */

    private function work(): void
    {
        $hamza = $this->emp('hamza');
        $projects = [
            ['prj-brand', 'BRAND-REFRESH', 'Brand Refresh 2026', 'Refresh the Legacy Pixels visual identity: logo, palette, guidelines and stationery.', 'Brief BR-118', 'ACTIVE', -30, 25, ['zara', 'ali', 'fatima']],
            ['prj-web', 'WEB-2026', 'Website Redesign', 'Responsive marketing website with new design system.', null, 'ACTIVE', -20, 40, ['zara', 'ali', 'fatima']],
            ['prj-video', 'VID-Q4', 'Q4 Explainer Series', 'Three 90-second explainer videos with motion graphics.', 'Ref VX-31', 'ON_HOLD', -25, 35, ['usman', 'hira', 'zara']],
            ['prj-social', 'SOC-DEC', 'December Social Pack', 'Seasonal social media templates.', null, 'DRAFT', 10, 30, ['ali', 'hira']],
            ['prj-catalog', 'CAT-2026', 'Product Catalog 2026', 'Print and digital product catalogue.', null, 'COMPLETED', -90, -35, ['fatima', 'ali', 'zara']],
        ];
        foreach ($projects as [$key, $code, $name, $brief, $ref, $state, $start, $end, $members]) {
            $this->add('projects', ['code' => $code, 'name' => $name, 'brief' => $brief, 'external_reference' => $ref, 'manager_id' => $hamza, 'state' => $state,
                'planned_start' => $this->d($start), 'planned_end' => $this->d($end), 'version' => 1, 'created_by' => $hamza, 'updated_at' => $this->at(-1, '09:00')], $key);
            foreach ($members as $n => $member) {
                $this->add('project_members', ['project_id' => Demo::id($key), 'employee_id' => $this->emp($member), 'project_role' => 'MEMBER',
                    'effective_from' => $this->d($start), 'created_at' => $this->base->copy()->addSeconds($n)], "pm-$key-$member");
            }
        }

        $cl = static fn (string ...$labels) => array_map(static fn ($label, $i) => ['id' => 'c'.($i + 1), 'label' => $label], $labels, array_keys($labels));
        // key, project, title, state, assignee, due offset, points, priority, estimate, brief, checklist, extras
        $tasks = [
            ['tsk-logo', 'prj-brand', 'Primary logo refinement', 'APPROVED', 'ali', -5, '8.00', 'HIGH', 960, 'Refine the primary wordmark and symbol for small sizes and single-colour use.', $cl('Source AI file with outlined type', 'SVG + PNG exports at 3 sizes', 'Single-colour variant'), []],
            ['tsk-palette', 'prj-brand', 'Colour palette & tokens', 'SUBMITTED', 'fatima', 2, '5.00', 'MEDIUM', 480, 'Define primary, secondary and neutral palettes with accessible contrast pairs and design tokens.', $cl('Palette swatches', 'Contrast table (WCAG AA)', 'Token JSON'), []],
            ['tsk-guidelines', 'prj-brand', 'Brand guidelines PDF', 'IN_PROGRESS', 'ali', 6, '13.00', 'HIGH', 1920, 'Compile a 24-page brand guideline document covering logo usage, colour, typography and imagery.', $cl('InDesign source package', 'Print-ready PDF', 'Web PDF under 20 MB'), ['deps' => ['tsk-logo']]],
            ['tsk-stationery', 'prj-brand', 'Stationery set', 'ASSIGNED', 'ali', 10, '5.00', 'LOW', 600, 'Business card, letterhead and email signature using the refreshed identity.', $cl('Print-ready business card', 'Letterhead DOCX + PDF', 'HTML email signature'), ['deps' => ['tsk-guidelines']]],
            ['tsk-icons', 'prj-brand', 'Icon set (48 icons)', 'REVISION_REQUESTED', 'fatima', 1, '8.00', 'MEDIUM', 960, 'Line icon set on a 24px grid matching the new brand stroke weight.', $cl('48 icons on 24px grid', 'SVG sprite', 'Figma component library'), []],
            ['tsk-wire', 'prj-web', 'Homepage wireframes', 'COMPLETED', 'fatima', -12, '5.00', 'MEDIUM', 480, 'Low-fidelity wireframes for the homepage at desktop and mobile breakpoints.', $cl('Desktop wireframe', 'Mobile wireframe'), []],
            ['tsk-home', 'prj-web', 'Homepage design', 'SUBMITTED', 'ali', -1, '8.00', 'URGENT', 240, 'Deliver desktop and mobile layouts', $cl('Source file', 'Approved export'), ['deps' => ['tsk-wire']]],
            ['tsk-mobile', 'prj-web', 'Mobile layouts for inner pages', 'BLOCKED', 'ali', 4, '8.00', 'MEDIUM', 960, 'Mobile layouts for About, Services and Contact pages.', $cl('Three mobile layouts', 'Annotated spacing'), ['resume_state' => 'IN_PROGRESS', 'blocker' => ['reason' => 'Waiting for final page copy', 'responsibleParty' => 'Content (Hamza Qureshi)']]],
            ['tsk-hero', 'prj-web', 'Hero illustration', 'ASSIGNED', 'ali', -1, '5.00', 'HIGH', 720, 'Custom hero illustration in brand style, 2 colour variants.', $cl('Layered source', 'Desktop + mobile crops'), []],
            ['tsk-a11y', 'prj-web', 'Accessibility review of components', 'DRAFT', null, 14, '3.00', 'LOW', null, 'Review component designs against WCAG 2.2 AA.', $cl('Checklist per component', 'Issue list'), ['no_estimate_reason' => 'Scope depends on component count']],
            ['tsk-storyboard', 'prj-video', 'Episode 1 storyboard', 'COMPLETED', 'usman', -15, '5.00', 'MEDIUM', 600, 'Storyboard for episode 1 (90s).', $cl('Storyboard PDF', 'Shot list'), []],
            ['tsk-ep1', 'prj-video', 'Episode 1 edit', 'IN_PROGRESS', 'usman', 3, '13.00', 'HIGH', 1440, 'Rough cut and final edit for episode 1 with captions.', $cl('Project file', '1080p master', 'SRT captions'), ['deps' => ['tsk-storyboard']]],
            ['tsk-motion', 'prj-video', 'Motion graphics kit', 'IN_PROGRESS', 'hira', 8, '8.00', 'MEDIUM', 1200, 'Reusable lower thirds, transitions and title cards.', $cl('AE project', 'MOGRT exports'), []],
            ['tsk-social-1', 'prj-social', 'Template set: Instagram', 'DRAFT', null, 18, '5.00', 'MEDIUM', 600, 'Seasonal Instagram post and story templates.', $cl('6 post templates', '4 story templates'), []],
            ['tsk-cat-layout', 'prj-catalog', 'Catalogue page layouts', 'COMPLETED', 'fatima', -40, '13.00', 'HIGH', 1800, '48-page catalogue layout.', $cl('InDesign package', 'Print PDF'), []],
            ['tsk-cat-cover', 'prj-catalog', 'Catalogue cover', 'COMPLETED', 'ali', -42, '3.00', 'MEDIUM', 360, 'Front and back cover.', $cl('Cover PDF'), []],
        ];
        $versionByState = ['DRAFT' => 1, 'ASSIGNED' => 2, 'IN_PROGRESS' => 3, 'BLOCKED' => 4, 'SUBMITTED' => 4, 'REVISION_REQUESTED' => 5, 'APPROVED' => 7, 'COMPLETED' => 8, 'CANCELLED' => 3];
        $chain = [
            'DRAFT' => [], 'ASSIGNED' => ['ASSIGNED'], 'IN_PROGRESS' => ['ASSIGNED', 'IN_PROGRESS'],
            'BLOCKED' => ['ASSIGNED', 'IN_PROGRESS', 'BLOCKED'], 'SUBMITTED' => ['ASSIGNED', 'IN_PROGRESS', 'SUBMITTED'],
            'REVISION_REQUESTED' => ['ASSIGNED', 'IN_PROGRESS', 'SUBMITTED', 'REVISION_REQUESTED'],
            'APPROVED' => ['ASSIGNED', 'IN_PROGRESS', 'SUBMITTED', 'REVISION_REQUESTED', 'SUBMITTED', 'APPROVED'],
            'COMPLETED' => ['ASSIGNED', 'IN_PROGRESS', 'SUBMITTED', 'APPROVED', 'COMPLETED'], 'CANCELLED' => ['CANCELLED'],
        ];
        $checklists = [];
        foreach ($tasks as [$key, $project, $title, $state, $assignee, $due, $points, $priority, $estimate, $brief, $checklist, $extra]) {
            $this->taskDue[$key] = $due;
            $checklists[$key] = $checklist;
            $hasReviewer = $project === 'prj-video' || ! ($state === 'DRAFT' && $assignee === null);
            $reviewer = $hasReviewer ? $this->emp('zara') : null;
            $this->add('tasks', [
                'project_id' => Demo::id($project), 'title' => $title, 'brief' => $brief, 'acceptance_checklist' => $checklist,
                'assignee_id' => $assignee ? $this->emp($assignee) : null, 'reviewer_id' => $reviewer, 'state' => $state,
                'resume_state' => $extra['resume_state'] ?? null, 'blocker' => $extra['blocker'] ?? null, 'priority' => $priority,
                'baseline_points' => $points, 'estimate_minutes' => $estimate, 'no_estimate_reason' => $extra['no_estimate_reason'] ?? null,
                'baseline_due_at' => $this->at($due, '18:00'), 'due_at' => $this->at($due, '18:00'), 'baseline_version' => 1, 'rubric_version' => 1,
                'actual_start_at' => in_array($state, ['DRAFT', 'ASSIGNED'], true) ? null : $this->at($due - 6, '10:00'),
                'version' => $versionByState[$state], 'created_by' => $hamza, 'updated_at' => $this->at(-1, '09:00'),
            ], $key);
            foreach ($extra['deps'] ?? [] as $dep) {
                $this->add('task_dependencies', ['predecessor_id' => Demo::id($dep), 'successor_id' => Demo::id($key), 'type' => 'BLOCKS'], "dep-$dep-$key");
            }

            // Event history consistent with the current state.
            $this->add('task_events', ['task_id' => Demo::id($key), 'transition' => 'create', 'actor_id' => $hamza, 'to_state' => 'DRAFT',
                'occurred_at' => $this->at($due - 12, '10:00'), 'resulting_version' => 1], "te-$key-0");
            $prev = 'DRAFT';
            foreach ($chain[$state] as $n => $step) {
                $actor = in_array($step, ['IN_PROGRESS', 'SUBMITTED', 'BLOCKED'], true) ? $this->emp($assignee)
                    : (in_array($step, ['APPROVED', 'REVISION_REQUESTED'], true) ? $reviewer : $hamza);
                $this->add('task_events', [
                    'task_id' => Demo::id($key), 'transition' => strtolower($step), 'actor_id' => $actor, 'from_state' => $prev, 'to_state' => $step,
                    'reason' => $step === 'BLOCKED' ? ($extra['blocker']['reason'] ?? null) : ($step === 'REVISION_REQUESTED' ? 'Checklist items not met' : null),
                    'occurred_at' => $this->at($due - 10 + $n * 2 - ($state === 'SUBMITTED' && $step === 'SUBMITTED' ? 1 : 0), '11:30'),
                    'resulting_version' => $n + 2,
                ], 'te-'.$key.'-'.($n + 1));
                $prev = $step;
            }
        }

        // Media (bytes are not part of the demo dataset; only metadata exists).
        $MB = 1024 * 1024;
        $media = function (string $key, string $name, string $mime, int $size, string $uploader, int $day, string $state = 'AVAILABLE', string $category = 'PROJECT_OUTPUT', ?string $error = null): string {
            return $this->add('media_assets', [
                'category' => $category, 'name' => $name, 'mime_type' => $mime, 'size_bytes' => $size,
                'actual_size' => $state === 'AVAILABLE' ? $size : null, 'sha256' => $state === 'AVAILABLE' ? hash('sha256', $key) : null,
                'state' => $state, 'scan_result' => match ($state) { 'AVAILABLE' => 'CLEAN', 'QUARANTINED' => 'INFECTED', default => 'PENDING' },
                'drive_id' => $state === 'AVAILABLE' ? 'demo' : null, 'uploader_id' => $this->emp($uploader), 'last_error' => $error,
                'created_at' => $this->at($day, '15:00'),
            ], $key);
        };
        // key, task, sequence, author, summary, state, submitted (day, time) | null, files
        $submissions = [
            ['sub-logo-1', 'tsk-logo', 1, 'ali', 'First pass at the refined wordmark with tightened kerning and a simplified symbol.', 'SUPERSEDED', [-9, '16:40'],
                [$media('med-logo-1a', 'logo-v1.ai', 'application/postscript', 18 * $MB, 'ali', -10), $media('med-logo-1b', 'logo-v1-exports.zip', 'application/zip', 6 * $MB, 'ali', -10)]],
            ['sub-logo-2', 'tsk-logo', 2, 'ali', 'Addressed feedback: added single-colour variant, exported SVG/PNG at 3 sizes, outlined type.', 'SUBMITTED', [-6, '17:10'],
                [Demo::id('med-logo-1a'), $media('med-logo-2b', 'logo-v2-exports.zip', 'application/zip', 7 * $MB, 'ali', -6), $media('med-logo-2c', 'logo-mono.svg', 'image/svg+xml', 48 * 1024, 'ali', -6)]],
            ['sub-palette-1', 'tsk-palette', 1, 'fatima', 'Palette with 6 primaries, 4 neutrals, contrast table and tokens exported as JSON.', 'SUBMITTED', [-1, '15:20'],
                [$media('med-pal-1', 'palette.fig', 'application/octet-stream', 12 * $MB, 'fatima', -1), $media('med-pal-2', 'contrast-table.pdf', 'application/pdf', 900 * 1024, 'fatima', -1), $media('med-pal-3', 'tokens.json', 'application/json', 14 * 1024, 'fatima', -1)]],
            ['sub-icons-1', 'tsk-icons', 1, 'fatima', 'Initial 48-icon set on 24px grid.', 'SUBMITTED', [-3, '17:00'],
                [$media('med-ico-1', 'icons-v1.svg', 'image/svg+xml', 320 * 1024, 'fatima', -3)]],
            ['sub-icons-2', 'tsk-icons', 2, 'fatima', '', 'DRAFT', null,
                [$media('med-ico-2', 'icons-v2.svg', 'image/svg+xml', 340 * 1024, 'fatima', 0)]],
            ['sub-home-1', 'tsk-home', 1, 'ali', 'Desktop and mobile homepage layouts with component annotations. Exports attached.', 'SUBMITTED', [-2, '16:05'],
                [$media('med-home-1', 'layout.zip', 'application/zip', 8 * $MB, 'ali', -2), $media('med-home-2', 'homepage-desktop.png', 'image/png', 3 * $MB, 'ali', -2), $media('med-home-3', 'homepage-mobile.png', 'image/png', 2 * $MB, 'ali', -2)]],
            ['sub-wire-1', 'tsk-wire', 1, 'fatima', 'Wireframes for desktop and mobile.', 'SUBMITTED', [-13, '14:00'], [$media('med-wire-1', 'wireframes.pdf', 'application/pdf', 2 * $MB, 'fatima', -13)]],
            ['sub-story-1', 'tsk-storyboard', 1, 'usman', 'Storyboard and shot list.', 'SUBMITTED', [-16, '12:00'], [$media('med-story-1', 'ep1-storyboard.pdf', 'application/pdf', 5 * $MB, 'usman', -16)]],
            ['sub-cat-1', 'tsk-cat-layout', 1, 'fatima', 'Full layout package.', 'SUBMITTED', [-41, '12:00'], [$media('med-cat-1', 'catalog-package.zip', 'application/zip', (int) (1.2 * 1024 * $MB), 'fatima', -41)]],
            ['sub-cov-1', 'tsk-cat-cover', 1, 'ali', 'Cover PDF.', 'SUBMITTED', [-43, '12:00'], [$media('med-cov-1', 'cover.pdf', 'application/pdf', 22 * $MB, 'ali', -43)]],
            ['sub-ep1-draft', 'tsk-ep1', 1, 'usman', '', 'DRAFT', null,
                [$media('med-ep1-draft', 'ep1-roughcut.mp4', 'video/mp4', (int) (2.4 * 1024 * $MB), 'usman', 0, 'FAILED', 'PROJECT_OUTPUT', 'Transfer interrupted. Remove this file and upload it again.')]],
        ];
        $media('med-bad', 'plugin-installer.exe', 'application/x-msdownload', 4 * $MB, 'hira', -4, 'QUARANTINED');
        foreach ($submissions as [$key, $task, $sequence, $author, $summary, $state, $submitted, $files]) {
            $at = $submitted ? $this->at($submitted[0], $submitted[1]) : null;
            $this->add('submissions', ['task_id' => Demo::id($task), 'sequence' => $sequence, 'author_id' => $this->emp($author), 'summary' => $summary,
                'state' => $state, 'work_log_ids' => [], 'submitted_at' => $at, 'frozen_at' => $at, 'created_at' => $at ?? $this->at(0, '08:30')], $key);
            foreach ($files as $order => $mediaId) {
                $this->add('submission_files', ['submission_id' => Demo::id($key), 'media_id' => $mediaId, 'purpose' => 'OUTPUT', 'display_order' => $order]);
            }
        }

        $all = static fn (array $checklist, bool $v) => array_fill_keys(array_column($checklist, 'id'), $v);
        $zara = $this->emp('zara');
        // key, submission, task, decision, checklist, scores, quality, feedback, decided (day, time)
        $reviews = [
            ['rev-logo-1', 'sub-logo-1', 'tsk-logo', 'REQUEST_REVISION', ['c1' => true, 'c2' => false, 'c3' => false], null, null, 'Good direction. Please add the single-colour variant and export SVG/PNG at 16, 32 and 512px. Type must be outlined in the source.', [-8, '11:20']],
            ['rev-logo-2', 'sub-logo-2', 'tsk-logo', 'APPROVE', $all($checklists['tsk-logo'], true), ['brief' => 90, 'technical' => 85, 'presentation' => 80, 'organization' => 100], '87.50', 'Acceptance checklist satisfied', [-5, '10:45']],
            ['rev-icons-1', 'sub-icons-1', 'tsk-icons', 'REQUEST_REVISION', ['c1' => true, 'c2' => false, 'c3' => false], null, null, 'Stroke weight is inconsistent on 9 icons (list in comments). SVG sprite and Figma library are missing.', [-2, '12:10']],
            ['rev-wire-1', 'sub-wire-1', 'tsk-wire', 'APPROVE', $all($checklists['tsk-wire'], true), ['brief' => 85, 'technical' => 90, 'presentation' => 80, 'organization' => 90], '86.00', 'Clear and complete.', [-12, '10:00']],
            ['rev-story-1', 'sub-story-1', 'tsk-storyboard', 'APPROVE', $all($checklists['tsk-storyboard'], true), ['brief' => 90, 'technical' => 80, 'presentation' => 85, 'organization' => 80], '85.00', 'Approved.', [-15, '10:00']],
            ['rev-cat-1', 'sub-cat-1', 'tsk-cat-layout', 'APPROVE', $all($checklists['tsk-cat-layout'], true), ['brief' => 95, 'technical' => 90, 'presentation' => 90, 'organization' => 85], '91.50', 'Excellent.', [-40, '10:00']],
            ['rev-cov-1', 'sub-cov-1', 'tsk-cat-cover', 'APPROVE', $all($checklists['tsk-cat-cover'], true), ['brief' => 80, 'technical' => 85, 'presentation' => 90, 'organization' => 70], '82.50', 'Approved.', [-42, '10:00']],
        ];
        $taskMeta = [];
        foreach ($tasks as $t) {
            $taskMeta[$t[0]] = ['assignee' => $t[4], 'points' => $t[6]];
        }
        foreach ($reviews as [$key, $submission, $task, $decision, $checklist, $scores, $quality, $feedback, $decided]) {
            $at = $this->at($decided[0], $decided[1]);
            $this->add('review_decisions', ['submission_id' => Demo::id($submission), 'task_id' => Demo::id($task), 'reviewer_id' => $zara, 'decision' => $decision,
                'rejected' => false, 'checklist' => $checklist, 'rubric_scores' => $scores, 'rubric_comments' => $scores ? [] : null, 'rubric_version' => 1,
                'weighted_quality' => $quality, 'feedback' => $feedback, 'decided_at' => $at, 'created_at' => $at], $key);
            if ($decision === 'APPROVE') {
                $this->add('approval_credits', ['task_id' => Demo::id($task), 'baseline_version' => 1, 'submission_id' => Demo::id($submission),
                    'credited_employee_id' => $this->emp($taskMeta[$task]['assignee']), 'points' => $taskMeta[$task]['points'], 'credited_at' => $at, 'created_at' => $at], "credit-$task");
            }
        }

        $comments = [
            ['cm-1', 'tsk-home', 'hamza', 'Please make sure the hero CTA matches the new button tokens.', [-4, '10:15'], null, null],
            ['cm-2', 'tsk-home', 'ali', 'Done — using the primary/600 token. Mobile export attached in the submission.', [-2, '16:10'], null, null],
            ['cm-3', 'tsk-icons', 'zara', 'Inconsistent stroke: calendar, cart, chat, cloud, flag, gift, home, lock, user.', [-2, '12:12'], 'sub-icons-1', 'med-ico-1'],
            ['cm-4', 'tsk-mobile', 'ali', 'Blocked until the final About/Services copy is approved.', [-1, '11:00'], null, null],
            ['cm-5', 'tsk-guidelines', 'zara', 'Use the approved logo v2 exports from the logo task.', [-3, '09:40'], null, null],
        ];
        foreach ($comments as [$key, $task, $author, $body, $when, $anchorSubmission, $anchorMedia]) {
            $this->add('task_comments', ['task_id' => Demo::id($task), 'author_id' => $this->emp($author), 'body' => $body,
                'anchor_submission_id' => $anchorSubmission ? Demo::id($anchorSubmission) : null, 'anchor_media_id' => $anchorMedia ? Demo::id($anchorMedia) : null,
                'created_at' => $this->at($when[0], $when[1])], $key);
        }

        // Work logs for the last working days.
        $logTasks = ['ali' => ['tsk-guidelines', 'tsk-home', 'tsk-logo'], 'fatima' => ['tsk-palette', 'tsk-icons'], 'usman' => ['tsk-ep1'], 'hira' => ['tsk-motion']];
        for ($off = -9; $off <= -1; $off++) {
            if (in_array(Tz::weekday($this->d($off)), [0, 6], true)) {
                continue;
            }
            foreach ($logTasks as $emp => $taskKeys) {
                foreach (array_slice($taskKeys, 0, 2) as $n => $taskKey) {
                    $minutes = $n === 0 ? 240 + (int) round($this->rand() * 6) * 10 : 150 + (int) round($this->rand() * 6) * 10;
                    $approved = $off < -2;
                    $this->add('work_logs', [
                        'employee_id' => $this->emp($emp), 'task_id' => Demo::id($taskKey), 'business_date' => $this->d($off), 'duration_minutes' => $minutes,
                        'description' => $n === 0 ? 'Production work on deliverable' : 'Revisions and exports', 'source' => 'MANUAL',
                        'status' => $approved ? 'APPROVED' : 'SUBMITTED', 'approved_minutes' => $approved ? $minutes : null, 'reviewer_id' => $approved ? $hamza : null,
                        'created_at' => $this->at($off, '18:05'),
                    ], "wl-$emp-$off-$n");
                }
            }
        }
    }

    /* ------------------------------------------------------------------ shifts, attendance, leave, overtime */

    private function shiftFor(string $personaKey): array
    {
        $team = $this->peopleByKey[$personaKey]['team'] ?? null;

        return $team === 'video'
            ? ['key' => 'shift-late', 'start' => '12:00', 'end' => '21:00', 'unpaid' => 45]
            : ['key' => 'shift-day', 'start' => '09:00', 'end' => '18:00', 'unpaid' => 60];
    }

    private function workforce(): void
    {
        $shifts = [
            ['shift-day', 'Standard day', '09:00', '18:00', [1, 2, 3, 4, 5], 0, 60, 10, '2026-01-01', ['design', 'ops']],
            ['shift-late', 'Video late shift', '12:00', '21:00', [1, 2, 3, 4, 5], 15, 45, 10, '2026-01-01', ['video']],
            ['shift-night', 'Overnight render support', '22:00', '06:00', [5], 30, 0, 15, '2026-06-01', []],
        ];
        foreach ($shifts as [$key, $name, $start, $end, $weekdays, $paid, $unpaid, $grace, $from, $teams]) {
            $this->add('shift_templates', ['name' => $name, 'timezone' => self::TZ, 'local_start' => $start, 'local_end' => $end, 'weekdays' => $weekdays,
                'paid_break_minutes' => $paid, 'unpaid_break_minutes' => $unpaid, 'grace_minutes' => $grace, 'policy_version' => 2, 'effective_from' => $from, 'version' => 1], $key);
            foreach ($teams as $n => $team) {
                $this->add('shift_assignments', ['shift_template_id' => Demo::id($key), 'team_id' => Demo::id("team-$team"), 'effective_from' => $from,
                    'created_at' => $this->base->copy()->addSeconds($n)], "sa-$key-$team");
            }
        }

        $wellbeing = $this->d(-11 - ((Tz::weekday($this->d(-11)) + 6) % 7) + 2);
        $holidays = ['hol-1' => ['2026-08-14', 'Independence Day'], 'hol-2' => ['2026-12-25', 'Quaid-e-Azam Day'], 'hol-3' => [$wellbeing, 'Company wellbeing day']];
        foreach ($holidays as $key => [$date, $name]) {
            $this->add('holidays', ['date' => $date, 'name' => $name], $key);
            $this->holidayDates[] = $date;
        }

        // Attendance events for the last three weeks (append-only).
        $workers = ['ayesha', 'bilal', 'sana', 'omar', 'hamza', 'zara', 'ali', 'fatima', 'usman', 'hira'];
        $leaveDay = ['usman' => $this->d(-6)];
        $toMin = static function (string $hhmm): int {
            [$h, $m] = array_map('intval', explode(':', $hhmm));

            return $h * 60 + $m;
        };
        for ($off = -20; $off <= 0; $off++) {
            $date = $this->d($off);
            if (! in_array(Tz::weekday($date), [1, 2, 3, 4, 5], true) || in_array($date, $this->holidayDates, true)) {
                continue;
            }
            foreach ($workers as $k) {
                if (($leaveDay[$k] ?? null) === $date || ($k === 'hira' && $off === -4)) {
                    continue;
                }
                $sh = $this->shiftFor($k);
                $lateBy = ($k === 'fatima' && $off % 5 === 0) ? 22 : (int) round($this->rand() * 12) - 4;
                $in = Tz::addMinutesToClock($sh['start'], $lateBy);
                $breakStart = Tz::addMinutesToClock($sh['start'], 240);
                $breakEnd = Tz::addMinutesToClock($breakStart, $sh['unpaid']);
                $out = Tz::addMinutesToClock($sh['end'], (int) round($this->rand() * 25) + ($k === 'ali' && $off === -7 ? 120 : 0));
                $source = in_array($k, ['ali', 'fatima', 'usman'], true) ? 'AGENT' : 'WEB';
                $event = function (string $kind, string $hhmm) use ($k, $off, $date, $source): void {
                    $occurred = Tz::zonedToUtc($date, $hhmm, self::TZ);
                    $this->add('attendance_events', ['employee_id' => $this->emp($k), 'kind' => $kind, 'occurred_at' => $occurred, 'received_at' => $occurred,
                        'source' => $source, 'device_id' => $source === 'AGENT' ? Demo::id("dev-$k") : null, 'flags' => [], 'created_at' => $occurred], "ae-$k-$off-$kind");
                };
                if ($off === 0 && $this->nowLocalMinutes < $toMin($in)) {
                    continue;
                }
                $event('CHECK_IN', $in);
                if ($off === 0 && $this->nowLocalMinutes < $toMin($breakStart)) {
                    continue;
                }
                $event('BREAK_START', $breakStart);
                if ($off === 0 && $this->nowLocalMinutes < $toMin($breakEnd)) {
                    continue;
                }
                $event('BREAK_END', $breakEnd);
                if ($off === 0 || ($k === 'ali' && $off === -3)) {
                    continue; // still working today / Ali's missing checkout -> incomplete day
                }
                $event('CHECK_OUT', $out);
            }
        }

        $this->add('attendance_corrections', ['employee_id' => $this->emp('ali'), 'business_date' => $this->d(-3), 'proposed_check_out' => $this->at(-3, '18:12'),
            'reason' => 'Forgot to check out; was working on guideline exports until 18:10 (see work log).', 'status' => 'PROPOSED',
            'affects_locked_payroll' => false, 'created_at' => $this->at(-2, '09:15')], 'cor-1');
        $this->add('attendance_corrections', ['employee_id' => $this->emp('fatima'), 'business_date' => $this->d(-5), 'proposed_check_in' => $this->at(-5, '09:02'),
            'reason' => 'Check-in delayed by network outage at office; arrived 09:00.', 'status' => 'MANAGER_VALIDATED',
            'manager_decision_by' => $this->emp('hamza'), 'manager_decision_at' => $this->at(-4, '11:00'), 'affects_locked_payroll' => false, 'created_at' => $this->at(-4, '10:00')], 'cor-2');

        foreach ([['lt-annual', 'Annual leave', false, false, true], ['lt-sick', 'Sick leave', false, true, true], ['lt-unpaid', 'Unpaid leave', true, false, false], ['lt-comp', 'Compassionate leave', false, false, true]] as [$key, $name, $negative, $document, $paid]) {
            $this->add('leave_types', ['name' => $name, 'allow_negative' => $negative, 'requires_document' => $document, 'paid' => $paid], $key);
        }

        $hamza = $this->emp('hamza');
        $sana = $this->emp('sana');
        $this->add('leave_requests', ['employee_id' => $this->emp('usman'), 'type_id' => Demo::id('lt-annual'), 'start_date' => $this->d(-6), 'end_date' => $this->d(-6), 'requested_minutes' => 480,
            'note' => 'Family event', 'has_document' => false, 'status' => 'APPROVED', 'manager_decision_by' => $hamza, 'manager_decision' => 'RECOMMEND', 'manager_decision_at' => $this->at(-12, '10:00'),
            'hr_decision_by' => $sana, 'hr_decision' => 'APPROVED', 'hr_decision_at' => $this->at(-11, '10:00'), 'created_at' => $this->at(-13, '10:00')], 'lv-1');
        $this->add('leave_requests', ['employee_id' => $this->emp('ali'), 'type_id' => Demo::id('lt-annual'), 'start_date' => $this->d(8), 'end_date' => $this->d(9), 'requested_minutes' => 960,
            'note' => 'Travel', 'has_document' => false, 'status' => 'PENDING', 'created_at' => $this->at(-1, '12:00')], 'lv-2');
        $this->add('leave_requests', ['employee_id' => $this->emp('fatima'), 'type_id' => Demo::id('lt-annual'), 'start_date' => $this->d(15), 'end_date' => $this->d(19), 'requested_minutes' => 2400,
            'has_document' => false, 'status' => 'APPROVED', 'manager_decision_by' => $hamza, 'manager_decision' => 'RECOMMEND', 'manager_decision_at' => $this->at(-5, '10:00'),
            'hr_decision_by' => $sana, 'hr_decision' => 'APPROVED', 'hr_decision_at' => $this->at(-4, '10:00'), 'created_at' => $this->at(-6, '10:00')], 'lv-3');
        $this->add('leave_requests', ['employee_id' => $this->emp('hira'), 'type_id' => Demo::id('lt-sick'), 'start_date' => $this->d(-4), 'end_date' => $this->d(-4), 'requested_minutes' => 480,
            'note' => 'Medical appointment (certificate attached)', 'has_document' => true, 'status' => 'PENDING',
            'manager_decision_by' => $hamza, 'manager_decision' => 'RECOMMEND', 'manager_decision_at' => $this->at(-3, '10:00'), 'created_at' => $this->at(-3, '09:00')], 'lv-4');
        $this->add('leave_requests', ['employee_id' => $this->emp('zara'), 'type_id' => Demo::id('lt-annual'), 'start_date' => $this->d(22), 'end_date' => $this->d(22), 'partial_minutes' => 240,
            'requested_minutes' => 240, 'has_document' => false, 'status' => 'DRAFT', 'created_at' => $this->at(0, '08:00')], 'lv-5');

        foreach ($workers as $k) { // active employees
            $e = $this->emp($k);
            $this->add('leave_ledger', ['employee_id' => $e, 'type_id' => Demo::id('lt-annual'), 'delta_minutes' => 20 * 480, 'entry_type' => 'ENTITLEMENT', 'effective_date' => '2026-01-01', 'policy_version' => 1, 'note' => '2026 annual entitlement'], "ll-$k-ent");
            $this->add('leave_ledger', ['employee_id' => $e, 'type_id' => Demo::id('lt-annual'), 'delta_minutes' => 2 * 480, 'entry_type' => 'CARRYOVER', 'effective_date' => '2026-01-01', 'policy_version' => 1, 'note' => 'Carryover from 2025'], "ll-$k-co");
            $this->add('leave_ledger', ['employee_id' => $e, 'type_id' => Demo::id('lt-sick'), 'delta_minutes' => 8 * 480, 'entry_type' => 'ENTITLEMENT', 'effective_date' => '2026-01-01', 'policy_version' => 1], "ll-$k-sick");
            $this->add('leave_ledger', ['employee_id' => $e, 'type_id' => Demo::id('lt-annual'), 'delta_minutes' => -((int) round(3 + $this->rand() * 6)) * 480, 'entry_type' => 'USE', 'effective_date' => '2026-06-15', 'policy_version' => 1, 'note' => 'Leave taken earlier this year'], "ll-$k-used");
        }
        $this->add('leave_ledger', ['employee_id' => $this->emp('usman'), 'type_id' => Demo::id('lt-annual'), 'request_id' => Demo::id('lv-1'), 'delta_minutes' => -480, 'entry_type' => 'USE', 'effective_date' => $this->d(-6), 'policy_version' => 1], 'll-usman-lv1');
        $this->add('leave_ledger', ['employee_id' => $this->emp('fatima'), 'type_id' => Demo::id('lt-annual'), 'request_id' => Demo::id('lv-3'), 'delta_minutes' => -2400, 'entry_type' => 'RESERVE', 'effective_date' => $this->d(15), 'policy_version' => 1], 'll-fatima-lv3');

        $this->add('overtime_requests', ['employee_id' => $this->emp('ali'), 'date' => $this->d(-7), 'task_id' => Demo::id('tsk-logo'), 'requested_minutes' => 120, 'actual_minutes' => 125, 'approved_minutes' => 120,
            'reason' => 'Logo revision deadline', 'status' => 'PAYROLL_VALIDATED', 'approval_to_work' => true, 'rate_basis' => 'FULL_RATE', 'multiplier' => '1.5', 'unscheduled' => false,
            'manager_decision_by' => $hamza, 'payroll_decision_by' => $this->emp('omar'), 'policy_version' => 1, 'created_at' => $this->at(-8, '15:00')], 'ot-1');
        $this->add('overtime_requests', ['employee_id' => $this->emp('usman'), 'date' => $this->d(-2), 'task_id' => Demo::id('tsk-ep1'), 'requested_minutes' => 0, 'actual_minutes' => 95,
            'reason' => 'Render queue ran late; stayed to verify export.', 'status' => 'FLAGGED', 'unscheduled' => true, 'created_at' => $this->at(-1, '09:00')], 'ot-2');
        $this->add('overtime_requests', ['employee_id' => $this->emp('fatima'), 'date' => $this->d(-4), 'task_id' => Demo::id('tsk-palette'), 'requested_minutes' => 90, 'actual_minutes' => 90,
            'reason' => 'Contrast table rework', 'status' => 'MANAGER_RECOMMENDED', 'approval_to_work' => true, 'unscheduled' => false, 'manager_decision_by' => $hamza, 'created_at' => $this->at(-5, '14:00')], 'ot-3');
        $this->add('overtime_requests', ['employee_id' => $this->emp('ali'), 'date' => $this->d(2), 'task_id' => Demo::id('tsk-guidelines'), 'requested_minutes' => 180,
            'reason' => 'Guidelines print deadline', 'status' => 'PENDING', 'unscheduled' => false, 'created_at' => $this->at(0, '10:00')], 'ot-4');
    }

    /* ------------------------------------------------------------------ devices & tracking */

    private function monitoring(): void
    {
        $devices = [
            ['ali', 'LP-WS-07', '1.0.3', 'ACTIVE', $this->at(-40, '10:05'), null, $this->now, 3],
            ['fatima', 'LP-WS-08', '1.0.3', 'ACTIVE', $this->at(-40, '10:30'), null, $this->at(-1, '18:05'), 3],
            ['usman', 'LP-EDIT-02', '1.0.2', 'ACTIVE', $this->at(-38, '12:30'), null, $this->at(0, '12:10'), 3],
            ['kamran', 'LP-WS-11', '1.0.2', 'REVOKED', $this->at(-60, '10:00'), $this->at(-14, '17:00'), $this->at(-14, '16:58'), 2],
            ['hira', 'LP-MO-01', '1.0.3', 'PENDING', null, null, null, 3],
        ];
        foreach ($devices as [$k, $host, $version, $status, $enrolled, $revoked, $seen, $policy]) {
            $this->add('devices', ['employee_id' => $this->emp($k), 'hostname' => $host, 'agent_version' => $version, 'status' => $status, 'enrolled_at' => $enrolled,
                'revoked_at' => $revoked, 'revoked_reason' => $revoked ? 'Employee suspended' : null, 'last_seen' => $seen, 'policy_version' => $policy, 'next_seq' => 1], "dev-$k");
        }

        $apps = [
            'ali' => ['Illustrator.exe', 'InDesign.exe', 'Photoshop.exe', 'figma.exe', 'explorer.exe'],
            'fatima' => ['figma.exe', 'Illustrator.exe', 'chrome.exe'],
            'usman' => ['Premiere Pro.exe', 'AfterFX.exe', 'Media Encoder.exe'],
        ];
        $domains = ['figma.com', 'drive.google.com', 'fonts.google.com', 'unsplash.com', 'portal.legacypixels.test'];
        $usmanLeave = $this->d(-6);
        $seq = 0;
        foreach ($apps as $k => $appList) {
            for ($off = -6; $off <= 0; $off++) {
                $date = $this->d($off);
                if (! in_array(Tz::weekday($date), [1, 2, 3, 4, 5], true) || in_array($date, $this->holidayDates, true) || ($k === 'usman' && $date === $usmanLeave)) {
                    continue;
                }
                $live = $off === 0;
                if ($live && ($k !== 'ali' || $this->nowLocalMinutes < 9 * 60 + 15)) {
                    continue;
                }
                $key = "ses-emp-$k-$off";
                $sh = $this->shiftFor($k);
                $start = Tz::zonedToUtc($date, Tz::addMinutesToClock($sh['start'], 6), self::TZ);
                $span = $live ? max(20, min($this->nowLocalMinutes - (9 * 60 + 6), 540)) : 470 + (int) round($this->rand() * 30);
                $idle = (int) round($span * (0.06 + $this->rand() * 0.06));
                $paused = $live ? 0 : 60;
                $unknown = ($k === 'ali' && $off === -1) ? 18 : 0;
                $active = $span - $idle - $paused - $unknown;
                $this->add('tracking_sessions', [
                    'employee_id' => $this->emp($k), 'device_id' => Demo::id("dev-$k"), 'task_id' => $live ? Demo::id('tsk-guidelines') : null,
                    'state' => $live ? 'ACTIVE' : 'STOPPED', 'offline' => false, 'simulated' => $live, 'started_at' => $start,
                    'ended_at' => $live ? null : $start->copy()->addMinutes($span), 'stop_reason' => $live ? null : 'EMPLOYEE_STOP',
                    'authorization_expires_at' => $live ? $this->now->copy()->addMinutes(5) : $start, 'last_heartbeat_at' => $live ? $this->now : $start->copy()->addMinutes($span),
                    'policy_version' => 3, 'active_minutes' => $active, 'idle_minutes' => $idle, 'paused_minutes' => $paused, 'unknown_minutes' => $unknown,
                    'screenshot_count' => intdiv($active + $idle, 10), 'pending_uploads' => $live ? 1 : 0, 'created_at' => $start,
                ], $key);

                $remaining = $active;
                $last = count($appList) - 1;
                foreach ($appList as $i => $app) {
                    $share = $i === $last ? $remaining : (int) round($remaining * (0.45 - $i * 0.07));
                    $remaining -= $share;
                    $this->add('activity_events', ['device_id' => Demo::id("dev-$k"), 'session_id' => Demo::id($key), 'event_id' => "seed-$key-app-$i", 'seq' => ++$seq,
                        'kind' => 'APP_INTERVAL', 'start_at' => $start, 'duration_ms' => max($share, 0) * 60000, 'app' => $app, 'received_at' => $start, 'reconciliation_status' => 'ACCEPTED']);
                }
                foreach (array_slice($domains, 0, 3 + ($off % 2 === 0 ? 1 : 0)) as $i => $domain) {
                    $this->add('activity_events', ['device_id' => Demo::id("dev-$k"), 'session_id' => Demo::id($key), 'event_id' => "seed-$key-dom-$i", 'seq' => ++$seq,
                        'kind' => 'DOMAIN_INTERVAL', 'start_at' => $start, 'duration_ms' => (int) round($active * (0.18 - $i * 0.04)) * 60000, 'domain' => $domain, 'received_at' => $start, 'reconciliation_status' => 'ACCEPTED']);
                }

                if ($k === 'ali' && $off >= -1) {
                    $count = min(intdiv($span, 10), $live ? 40 : 14);
                    for ($i = 0; $i < $count; $i++) {
                        $capture = $start->copy()->addMinutes(($i + 1) * 10);
                        $suppressed = $i === 4;
                        $mediaId = null;
                        if (! $suppressed) {
                            $mediaId = $this->add('media_assets', ['category' => 'SCREENSHOT', 'name' => 'capture.png', 'mime_type' => 'image/png', 'size_bytes' => 180 * 1024,
                                'actual_size' => 180 * 1024, 'sha256' => hash('sha256', "shot-$key-$i"), 'state' => 'AVAILABLE', 'scan_result' => 'CLEAN', 'drive_id' => 'demo',
                                'uploader_id' => $this->emp($k), 'owner_type' => 'session', 'owner_id' => Demo::id($key), 'retention_until' => $capture->copy()->addDays(30), 'created_at' => $capture], "med-shot-$key-$i");
                        }
                        $this->add('screenshots', ['session_id' => Demo::id($key), 'employee_id' => $this->emp($k), 'capture_at' => $capture, 'media_id' => $mediaId,
                            'suppression_reason' => $suppressed ? 'Excluded application in foreground (password manager)' : null, 'monitor' => 'Display 1 (2560x1440)',
                            'restricted' => $off === -1 && $i === 7, 'retention_until' => $capture->copy()->addDays(30), 'created_at' => $capture], "shot-$key-$i");
                    }
                }
                if ($k === 'ali' && $off === -1) {
                    $this->add('coverage_gaps', ['session_id' => Demo::id($key), 'start_at' => Tz::zonedToUtc($date, '15:12', self::TZ), 'end_at' => Tz::zonedToUtc($date, '15:30', self::TZ), 'reason' => 'HEARTBEAT_TIMEOUT'], 'gap-1');
                    $this->add('idle_labels', ['session_id' => Demo::id($key), 'start_at' => $this->at(-1, '11:00'), 'end_at' => $this->at(-1, '11:32'), 'label' => 'MEETING', 'note' => 'Design review with Zara', 'labelled_by' => $this->emp('ali')], 'idle-1');
                    $this->add('idle_labels', ['session_id' => Demo::id($key), 'start_at' => $this->at(-1, '16:40'), 'end_at' => $this->at(-1, '16:52')], 'idle-2');
                }
            }
        }
    }

    /* ------------------------------------------------------------------ scores */

    private function performance(): void
    {
        $prevStart = Tz::monthStart($this->today, -1);
        $prevEnd = Tz::addDays(Tz::monthStart($this->today), -1);
        $curStart = Tz::monthStart($this->today);
        $explain = [
            'A' => 'Credited eligible presence minutes over eligible scheduled minutes, excluding approved leave and holidays.',
            'O' => 'Accepted baseline output points over committed points.',
            'Q' => 'Points-weighted average rubric score of accepted work.',
            'D' => 'On-time accepted points over all due points.',
            'L' => 'Accepted reconciled logged minutes over submitted logged minutes.',
        ];
        $na = ['O' => 'No committed output points in this period.', 'Q' => 'No accepted tasks with output points.', 'D' => 'No output points were due.'];
        $labels = ['A' => 'Attendance', 'O' => 'Approved output', 'Q' => 'Quality', 'D' => 'Deadlines', 'L' => 'Work-log accuracy'];
        $weights = ['A' => 0.25, 'O' => 0.3, 'Q' => 0.2, 'D' => 0.15, 'L' => 0.1];
        // employee, values [A,O,Q,D,L], period, status, [numerator, denominator] per component
        $scores = [
            ['ali', [90, 80, 85, 100, 95], 'prev', 'FINAL', [[9072, 10080], [16, 20], [1360, 16], [16, 16], [8550, 9000]]],
            ['fatima', [96, 100, 88.5, 81.25, 92], 'prev', 'DISPUTED', [[9677, 10080], [21, 21], [1858.5, 21], [13, 16], [8280, 9000]]],
            ['usman', [93, 72, 85, 100, 88], 'prev', 'FINAL', [[8928, 9600], [13, 18], [425, 5], [5, 5], [7920, 9000]]],
            ['hira', [91, null, null, null, 97], 'prev', 'FINAL', [[8736, 9600], [0, 0], [0, 0], [0, 0], [8730, 9000]]],
            ['zara', [98, 100, 90, 100, 99], 'prev', 'FINAL', [[9878, 10080], [10, 10], [900, 10], [10, 10], [8910, 9000]]],
            ['ali', [94, 62, 87.5, 100, 90], 'cur', 'PROVISIONAL', [[2256, 2400], [8, 13], [700, 8], [8, 8], [2160, 2400]]],
            ['fatima', [91, 50, 86, 100, 94], 'cur', 'PROVISIONAL', [[2184, 2400], [5, 10], [430, 5], [5, 5], [2256, 2400]]],
            ['usman', [88, null, null, null, 92], 'cur', 'PROVISIONAL', [[2112, 2400], [0, 0], [0, 0], [0, 0], [2208, 2400]]],
        ];
        foreach ($scores as [$k, $values, $period, $status, $nd]) {
            $components = [];
            $weighted = 0;
            $coverage = 0;
            foreach (array_keys($labels) as $i => $c) {
                $value = $values[$i];
                if ($value !== null) {
                    $weighted += $value * (int) round($weights[$c] * 100);
                    $coverage += (int) round($weights[$c] * 100);
                }
                $sources = [];
                if ($k === 'ali' && $period === 'prev' && $c === 'O') {
                    $sources = [
                        ['type' => 'task', 'id' => Demo::id('tsk-logo'), 'label' => 'Primary logo refinement (8 pts)'],
                        ['type' => 'task', 'id' => Demo::id('tsk-cat-cover'), 'label' => 'Catalogue cover (3 pts)'],
                    ];
                }
                $components[] = [
                    'key' => $c, 'label' => $labels[$c], 'weight' => $weights[$c],
                    'numerator' => $value === null ? null : $nd[$i][0], 'denominator' => $value === null ? null : $nd[$i][1], 'value' => $value,
                    'provisional' => $period === 'cur', 'explanation' => $value === null ? ($na[$c] ?? $explain[$c]) : $explain[$c], 'sources' => $sources,
                ];
            }
            $this->add('score_snapshots', [
                'employee_id' => $this->emp($k), 'period_start' => $period === 'prev' ? $prevStart : $curStart, 'period_end' => $period === 'prev' ? $prevEnd : $this->today,
                'components' => $components, 'coverage_weight' => $coverage / 100, 'weighted_score' => $coverage ? round($weighted / $coverage, 1) : null,
                'status' => $status, 'formula_version' => 1, 'policy_version' => 1, 'computed_at' => $period === 'prev' ? $this->at(-8, '02:00') : $this->at(0, '02:00'),
            ], "score-emp-$k-$period");
        }
        $this->add('score_disputes', ['snapshot_id' => Demo::id('score-emp-fatima-prev'), 'employee_id' => $this->emp('fatima'), 'component' => 'D',
            'reason' => 'Icon set due date moved by the manager after the client changed scope; the late flag should use the revised baseline.', 'status' => 'OPEN', 'created_at' => $this->at(-5, '11:00')], 'dsp-1');
    }

    /* ------------------------------------------------------------------ compensation & payroll */

    private const RATES = [
        'ayesha' => ['MONTHLY', '300000'], 'bilal' => ['MONTHLY', '170000'], 'sana' => ['MONTHLY', '160000'], 'omar' => ['MONTHLY', '140000'],
        'hamza' => ['MONTHLY', '220000'], 'zara' => ['MONTHLY', '150000'], 'ali' => ['MONTHLY', '100000'], 'fatima' => ['MONTHLY', '110000'],
        'usman' => ['MONTHLY', '95000'], 'hira' => ['HOURLY', '600'], 'kamran' => ['MONTHLY', '70000'],
    ];

    private array $periodLabels = [];

    private function payroll(): void
    {
        foreach (self::RATES as $k => [$basis, $rate]) {
            $this->add('compensation_profiles', ['employee_id' => $this->emp($k), 'effective_from' => '2026-01-01', 'basis' => $basis, 'base_rate' => $rate,
                'currency' => 'PKR', 'proration' => 'CALENDAR_DAY', 'policy_version' => 1, 'approved_by' => $this->emp('ayesha')], "cp-emp-$k");
        }
        $this->add('compensation_profiles', ['employee_id' => $this->emp('ali'), 'effective_from' => '2025-07-01', 'effective_to' => '2025-12-31', 'basis' => 'MONTHLY',
            'base_rate' => '90000', 'currency' => 'PKR', 'proration' => 'CALENDAR_DAY', 'policy_version' => 1, 'approved_by' => $this->emp('ayesha')], 'cp-emp-ali-old');

        $cur = Tz::monthStart($this->today);
        $prev = Tz::monthStart($this->today, -1);
        $twoAgo = Tz::monthStart($this->today, -2);
        $label = static fn (string $start) => Carbon::parse($start, 'UTC')->format('F Y');
        $periods = [
            'pp-2' => [$twoAgo, Tz::addDays($prev, -1), 'CLOSED'],
            'pp-1' => [$prev, Tz::addDays($cur, -1), 'OPEN'],
            'pp-0' => [$cur, Tz::monthEnd($cur), 'OPEN'],
        ];
        foreach ($periods as $key => [$start, $end, $state]) {
            $this->periodLabels[$key] = $label($start);
            $this->add('payroll_periods', ['label' => $label($start), 'start_date' => $start, 'end_date' => $end, 'timezone' => self::TZ, 'currency' => 'PKR', 'state' => $state], $key);
        }

        $this->buildRun('run-2', 'pp-2', 'PAID', false);
        $this->buildRun('run-1', 'pp-1', 'UNDER_REVIEW', true);
    }

    private array $runLines = [];

    private function buildRun(string $runKey, string $periodKey, string $state, bool $current): void
    {
        $omar = $this->emp('omar');
        $ayesha = $this->emp('ayesha');
        $paid = $state === 'PAID';
        $this->add('payroll_runs', [
            'period_id' => Demo::id($periodKey), 'revision' => 1, 'state' => $state, 'prepared_by' => $omar, 'input_hash' => 'pending',
            'totals' => ['gross' => '0.00', 'deductions' => '0.00', 'net' => '0.00', 'currency' => 'PKR', 'employees' => 0],
            'locked_at' => $paid ? $this->at(-38, '16:00') : null, 'exported_at' => $paid ? $this->at(-37, '10:00') : null, 'paid_at' => $paid ? $this->at(-36, '12:00') : null,
            'payment_reference' => $paid ? 'BANK-BATCH-0925' : null, 'version' => $paid ? 6 : 3, 'created_at' => $current ? $this->at(-6, '10:00') : $this->at(-40, '10:00'),
            'updated_at' => $current ? $this->at(-1, '16:00') : $this->at(-36, '12:00'),
        ], $runKey);

        foreach (self::RATES as $k => [$basis, $rate]) {
            if ($k === 'kamran') {
                continue;
            }
            $lineKey = "$runKey-emp-$k";
            $components = [];
            $c = function (string $category, string $description, string $amount, array $extra = []) use (&$components, $omar, $ayesha): void {
                $components[] = $extra + ['category' => $category, 'description' => $description, 'amount' => $amount, 'status' => 'APPROVED', 'proposed_by' => $omar, 'approved_by' => $ayesha];
            };
            if ($basis === 'HOURLY') {
                $c('BASE', 'Approved payable minutes x hourly rate', Money::fixed(Money::mul($rate, '160')), ['quantity' => '9600 min', 'unit_rate' => $rate]);
            } else {
                $c('BASE', 'Monthly base (calendar-day proration, full period)', $rate);
            }
            if ($current && $k === 'ali') {
                $c('BONUS', 'Spot bonus — brand logo delivery', '5000', ['evidence' => 'Owner memo BON-14']);
                $c('OVERTIME', 'Approved overtime 120 min (OT-1, full rate x1.5)', '2500', ['evidence' => 'ot-1', 'ot_rate_basis' => 'FULL_RATE']);
                $c('DEDUCTION', 'Salary advance recovery (signed authorization ADV-22)', '1000', ['evidence' => 'ADV-22 signed by employee']);
            }
            if ($current && $k === 'fatima') {
                $c('OVERTIME', 'Overtime 90 min (OT-3) — pending payroll validation', '1600', ['status' => 'PROPOSED', 'approved_by' => null, 'evidence' => 'ot-3', 'ot_rate_basis' => 'FULL_RATE']);
            }
            if ($current && $k === 'usman') {
                $c('ADJUSTMENT', 'Prior-period attendance correction (linked to previous run)', '1200', ['status' => 'PROPOSED', 'approved_by' => null, 'correction_of' => Demo::id('run-2-emp-usman-c0')]);
            }
            $totals = Money::line($components);
            $exceptions = [];
            if ($current) {
                if (array_filter($components, static fn ($x) => $x['status'] === 'PROPOSED')) {
                    $exceptions[] = 'Unapproved component pending';
                }
                if ($k === 'ayesha') {
                    $exceptions[] = "Owner's own payroll line requires a recorded exception";
                }
                if ($totals['negative']) {
                    $exceptions[] = 'Negative net payable';
                }
            }
            $this->add('payroll_lines', [
                'run_id' => Demo::id($runKey), 'employee_id' => $this->emp($k), 'compensation_profile_id' => Demo::id("cp-emp-$k"),
                'wage_snapshot' => ['basis' => $basis, 'baseRate' => $rate, 'currency' => 'PKR', 'proration' => 'CALENDAR_DAY'],
                'scheduled_minutes' => 10080, 'payable_minutes' => $basis === 'HOURLY' ? 9600 : 10080,
                'gross' => $totals['gross'], 'deductions' => $totals['deductions'], 'net' => $totals['net'], 'exceptions' => $exceptions,
            ], $lineKey);
            foreach ($components as $n => $component) {
                $this->add('pay_components', ['line_id' => Demo::id($lineKey), 'created_at' => $this->base->copy()->addSeconds($n)] + $component, "$lineKey-c$n");
            }
            $this->runLines[$runKey][$k] = ['components' => $components, 'totals' => $totals];
        }
    }

    /** Hashes, totals, approvals and payslips need the inserted lines. */
    private function finalizePayroll(): void
    {
        foreach (['run-2' => 'pp-2', 'run-1' => 'pp-1'] as $runKey => $periodKey) {
            $runId = Demo::id($runKey);
            $hash = PayrollHash::forRun($runId);
            $totals = PayrollHash::totals($runId, 'PKR');
            DB::table('payroll_runs')->where('id', $runId)->update(['input_hash' => $hash, 'totals' => json_encode($totals)]);

            if ($runKey !== 'run-2') {
                continue;
            }
            $approvedAt = $this->at(-38, '16:00')->format('Y-m-d H:i:s');
            DB::table('payroll_approvals')->insert([
                'id' => Demo::id('appr-2'), 'organization_id' => $this->org, 'run_id' => $runId, 'owner_id' => $this->emp('ayesha'), 'input_hash' => $hash,
                'totals' => json_encode($totals), 'auth_time' => $approvedAt, 'approved_at' => $approvedAt, 'reason' => 'Reviewed register and exceptions',
                'created_at' => $approvedAt, 'updated_at' => $approvedAt,
            ]);
            $exportedAt = $this->at(-37, '10:00');
            DB::table('payroll_exports')->insert([
                'id' => Demo::id('exp-2'), 'organization_id' => $this->org, 'run_id' => $runId, 'exported_by' => $this->emp('omar'), 'format' => 'CSV',
                'exported_at' => $exportedAt->format('Y-m-d H:i:s'), 'expires_at' => $exportedAt->copy()->addDay()->format('Y-m-d H:i:s'),
                'created_at' => $exportedAt->format('Y-m-d H:i:s'), 'updated_at' => $exportedAt->format('Y-m-d H:i:s'),
            ]);
            foreach ($this->runLines[$runKey] as $k => $line) {
                DB::table('payslips')->insert([
                    'id' => Demo::id("ps-$runKey-emp-$k"), 'organization_id' => $this->org, 'run_id' => $runId, 'employee_id' => $this->emp($k),
                    'period_label' => $this->periodLabels[$periodKey], 'currency' => 'PKR',
                    'lines' => json_encode(array_map(static fn ($c) => ['category' => $c['category'], 'description' => $c['description'], 'amount' => Money::fixed($c['amount'])], $line['components'])),
                    'gross' => $line['totals']['gross'], 'deductions' => $line['totals']['deductions'], 'net' => $line['totals']['net'], 'approval_id' => Demo::id('appr-2'),
                    'published_at' => $exportedAt->format('Y-m-d H:i:s'), 'created_at' => $exportedAt->format('Y-m-d H:i:s'), 'updated_at' => $exportedAt->format('Y-m-d H:i:s'),
                ]);
            }
        }
    }

    /* ------------------------------------------------------------------ assets */

    private function assets(): void
    {
        $assets = [
            ['LP-LAP-001', 'C02XK1', 'Laptop', 'MacBook Pro 14 M3', 'GOOD', 'ASSIGNED', 'ali'],
            ['LP-LAP-002', 'C02XK2', 'Laptop', 'MacBook Pro 14 M3', 'GOOD', 'ASSIGNED', 'fatima'],
            ['LP-LAP-003', '5CG31A', 'Laptop', 'HP ZBook Studio G10', 'GOOD', 'ASSIGNED', 'usman'],
            ['LP-LAP-004', '5CG31B', 'Laptop', 'HP ZBook Studio G10', 'FAIR', 'RETURN_REQUESTED', 'kamran'],
            ['LP-MON-010', 'CN0K7X', 'Monitor', 'Dell U2723QE 27"', 'GOOD', 'ASSIGNED', 'ali'],
            ['LP-MON-011', 'CN0K7Y', 'Monitor', 'Dell U2723QE 27"', 'NEW', 'AVAILABLE', null],
            ['LP-TAB-020', '8QA1120', 'Pen tablet', 'Wacom Intuos Pro M', 'GOOD', 'ASSIGNED', 'zara'],
            ['LP-TAB-021', '8QA1121', 'Pen tablet', 'Wacom Intuos Pro M', 'DAMAGED', 'MAINTENANCE', null],
            ['LP-CAM-030', 'SN77812', 'Camera', 'Sony A7 IV', 'GOOD', 'AVAILABLE', null],
            ['LP-LAP-000', 'OLD0001', 'Laptop', 'Dell Latitude 5490', 'FAIR', 'RETIRED', null],
        ];
        $n = 0;
        foreach ($assets as $i => [$tag, $serial, $type, $model, $condition, $state, $holder]) {
            $key = 'ast-'.($i + 1);
            $this->add('assets', ['asset_tag' => $tag, 'serial' => $serial, 'type' => $type, 'model' => $model, 'reference_date' => '2025-01-15', 'condition' => $condition,
                'state' => $state, 'assigned_employee_id' => $holder ? $this->emp($holder) : null, 'version' => 1], $key);
            if ($holder) {
                $issued = $this->at(-100 + $n * 3, '10:00');
                $this->add('asset_assignments', ['asset_id' => Demo::id($key), 'employee_id' => $this->emp($holder), 'issued_at' => $issued, 'issue_condition' => 'Good, no visible marks',
                    'acknowledged_at' => $holder === 'usman' ? null : $this->at(-100 + $n * 3, '10:30'), 'issued_by' => $this->emp('sana'), 'created_at' => $issued], 'aa-'.($n + 1));
                $this->add('asset_events', ['asset_id' => Demo::id($key), 'kind' => 'ASSIGNED', 'actor_id' => $this->emp('sana'), 'employee_id' => $this->emp($holder),
                    'note' => 'Issued in good condition', 'occurred_at' => $issued]);
                if ($state === 'RETURN_REQUESTED') {
                    $this->add('asset_events', ['asset_id' => Demo::id($key), 'kind' => 'RETURN_REQUESTED', 'actor_id' => $this->emp('sana'), 'employee_id' => $this->emp($holder),
                        'note' => 'Requested during suspension', 'occurred_at' => $this->at(-14, '17:10')]);
                }
                $n++;
            }
        }
    }

    /* ------------------------------------------------------------------ notifications & audit */

    private function notificationsAndAudit(): void
    {
        $prevLabel = Carbon::parse(Tz::monthStart($this->today, -1), 'UTC')->format('F Y');
        $n = 0;
        $notify = function (string $user, string $kind, string $title, string $body, string $href, int $day, bool $read = false, bool $mandatory = false) use (&$n): void {
            $n++;
            $this->add('notifications', ['user_id' => Demo::usr($user), 'kind' => $kind, 'title' => $title, 'body' => $body, 'href' => $href, 'mandatory' => $mandatory,
                'read_at' => $read ? $this->at($day, '12:00') : null, 'event_key' => "seed-$n", 'created_at' => $this->at($day, '10:00')->addSeconds($n)], "ntf-$n");
        };
        $notify('ali', 'REVIEW_APPROVED', 'Primary logo refinement approved', 'Zara Khan approved submission v2 (quality 87.50).', '/tasks/'.Demo::id('tsk-logo'), -5, true);
        $notify('ali', 'ASSIGNMENT', 'New task: Hero illustration', 'Hamza Qureshi assigned you a task due soon.', '/tasks/'.Demo::id('tsk-hero'), -3);
        $notify('ali', 'DUE_REMINDER', 'Hero illustration is overdue', 'The agreed due date has passed. Submit or ask your manager about the deadline.', '/tasks/'.Demo::id('tsk-hero'), 0);
        $notify('ali', 'CORRECTION', 'Attendance correction received', 'Your correction for a missing checkout is awaiting manager validation.', '/attendance', -2, true);
        $notify('ali', 'POLICY_ACK', 'Monitoring policy v4 proposed', 'A new monitoring policy may require your acknowledgement once approved.', '/tracking', -1, false, true);
        $notify('fatima', 'REVISION', 'Revision requested: Icon set', 'Zara Khan requested changes on submission v1.', '/tasks/'.Demo::id('tsk-icons'), -2);
        $notify('zara', 'ASSIGNMENT', 'Review waiting: Homepage design', 'Ali Hassan submitted v1.', '/reviews', -2);
        $notify('zara', 'ASSIGNMENT', 'Review waiting: Colour palette & tokens', 'Fatima Noor submitted v1.', '/reviews', -1);
        $notify('hamza', 'CORRECTION', 'Correction to validate', 'Ali Hassan proposed an attendance correction.', '/attendance/approvals', -2);
        $notify('hamza', 'SYNC_FAILURE', 'Agent heartbeat gap', 'LP-WS-07 had an 18-minute heartbeat gap yesterday (unknown coverage).', '/tracking/team', -1);
        $notify('sana', 'LEAVE_DECISION', 'Leave awaiting HR', "Hira Aslam's sick leave was recommended by her manager.", '/leave/approvals', -3);
        $notify('sana', 'CORRECTION', 'Correction awaiting HR approval', "Fatima Noor's check-in correction was validated by her manager.", '/attendance/approvals', -3);
        $notify('omar', 'PAYROLL_PUBLISHED', 'Run under review', "$prevLabel payroll run is under review with 3 exceptions.", '/payroll', -1);
        $notify('ayesha', 'PAYROLL_PUBLISHED', 'Payroll approval pending', "$prevLabel payroll is ready for owner review.", '/payroll', -1);
        $notify('ayesha', 'POLICY_ACK', 'Policy awaiting approval', 'Monitoring policy v4 requires owner approval.', '/admin?tab=policies', -2, false, true);
        $notify('bilal', 'SECURITY', 'Device revoked', 'LP-WS-11 credential revoked during offboarding.', '/admin?tab=devices', -14, true, true);

        $a = 0;
        $audit = function (string $actor, string $action, string $targetType, string $targetKey, int $day, string $hhmm, ?string $reason = null, string $result = 'SUCCESS') use (&$a): void {
            $a++;
            $this->add('audit_events', ['actor_type' => 'USER', 'actor_id' => Demo::usr($actor), 'actor_label' => $this->peopleByKey[$actor]['name'], 'action' => $action,
                'target_type' => $targetType, 'target_id' => Demo::id($targetKey), 'occurred_at' => $this->at($day, $hhmm),
                'request_id' => 'req_seed'.str_pad((string) $a, 4, '0', STR_PAD_LEFT), 'reason' => $reason, 'result' => $result], "aud-$a");
        };
        $audit('zara', 'submission.review.approve', 'Submission', 'sub-logo-2', -5, '10:45');
        $audit('zara', 'submission.review.request_revision', 'Submission', 'sub-icons-1', -2, '12:10');
        $audit('hamza', 'task.transition.assign', 'Task', 'tsk-hero', -3, '10:00');
        $audit('sana', 'leave.approve', 'LeaveRequest', 'lv-3', -4, '10:00');
        $audit('ayesha', 'monitoring.evidence.read', 'Screenshot', 'shot-ses-emp-ali--1-3', -1, '17:20', 'Investigating heartbeat gap report');
        $audit('bilal', 'device.revoke', 'Device', 'dev-kamran', -14, '17:00', 'Employee suspended');
        $audit('bilal', 'user.suspend', 'User', 'usr-kamran', -14, '16:55', 'HR instruction #HR-31');
        $audit('omar', 'payroll.run.submit_review', 'PayrollRun', 'run-1', -1, '16:00');
        $audit('ali', 'auth.login', 'Session', 'usr-ali', 0, '09:01');
        $audit('kamran', 'auth.login', 'Session', 'usr-kamran', -2, '09:03', 'Account suspended', 'DENIED');
        $audit('hamza', 'attendance.correction.validate', 'AttendanceCorrection', 'cor-2', -4, '11:00');
        $audit('ayesha', 'policy.approve', 'PolicyVersion', 'pol-mon-3', -46, '12:00');
        $audit('ayesha', 'payroll.run.approve', 'PayrollRun', 'run-2', -38, '16:00');
        $audit('omar', 'payroll.export', 'PayrollRun', 'run-2', -37, '10:00');
        $audit('sana', 'asset.assign', 'Asset', 'ast-3', -90, '10:00');
    }

    /**
     * Materialize daily attendance summaries for the seeded range once the workforce domain is present.
     */
    private function materializeAttendance(): void
    {
        $service = 'App\\Domain\\Workforce\\AttendanceSummaries';
        if (class_exists($service) && method_exists($service, 'recomputeRange')) {
            app($service)->recomputeRange(null, $this->d(-45), $this->today);
        }
    }
}
