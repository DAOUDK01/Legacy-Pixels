<?php

namespace Tests\Feature\People;

use App\Models\Asset;
use App\Models\AssetEvent;
use App\Models\AuditEvent;
use App\Models\AuthSession;
use App\Models\Device;
use App\Models\Employee;
use App\Models\EmployeePrivateProfile;
use App\Models\Notification;
use App\Models\PayrollLine;
use App\Models\RoleAssignment;
use App\Models\Submission;
use App\Models\Task;
use App\Models\TeamMembership;
use App\Models\TrackingSession;
use App\Models\User;
use App\Support\Sessions;
use App\Support\Tz;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Profile edits, suspension, reactivation, offboarding and the checklist (sections 4, 15, 29). */
class ProfileAndStatusTest extends TestCase
{
    /** Start a real session and keep its token so the same browser can be replayed later. */
    private function openSession(string $persona): array
    {
        return Sessions::start(User::query()->withoutGlobalScopes()->findOrFail($this->usr($persona)), request());
    }

    private function resume(array $session): static
    {
        [$model, $token, $csrf] = $session;
        $this->authSession = $model;
        $this->withCredentials();
        $this->withUnencryptedCookies([config('portal.session.cookie') => $token, config('portal.session.csrf_cookie') => $csrf]);
        $this->withHeader('X-CSRF-Token', $csrf);

        return $this;
    }

    private function employee(string $persona): Employee
    {
        return Employee::query()->withoutGlobalScopes()->findOrFail($this->emp($persona));
    }

    private function notified(string $persona, string $title): bool
    {
        return Notification::query()->withoutGlobalScopes()->where('user_id', $this->usr($persona))->where('title', $title)->exists();
    }

    /* ------------------------------------------------------------ profile edits */

    public function test_employee_edits_own_work_phone_and_nothing_else(): void
    {
        $ali = $this->emp('ali');
        $this->as('ali')->patchApi("/employees/$ali", ['workPhone' => '+92 300 1234567'], $this->ifMatch(1))
            ->assertOk()->assertJsonPath('workPhone', '+92 300 1234567')->assertJsonPath('version', 2)->assertJsonPath('teamName', 'Design');
        $this->assertTrue(AuditEvent::query()->where('action', 'employee.update')->where('target_id', $ali)->where('actor_id', $this->usr('ali'))->exists());

        $controlled = $this->patchApi("/employees/$ali", ['title' => 'Art Director', 'workPhone' => '+92 300 7654321'], $this->ifMatch(2));
        $this->assertApiError($controlled, 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.title', "This field can't be changed here.")
            ->assertJsonPath('message', 'Some fields are controlled and need HR approval.');
        $this->assertSame('+92 300 1234567', $this->employee('ali')->work_phone);
        $this->assertSame('Graphic Designer', $this->employee('ali')->title);

        $this->assertApiError($this->patchApi("/employees/$ali", ['workPhone' => 'call me'], $this->ifMatch(2)), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.workPhone', 'Enter a valid phone number.');
        $this->assertApiError($this->patchApi("/employees/$ali", ['employmentStatus' => 'OFFBOARDED', 'paymentReference' => 'PK00MINE'], $this->ifMatch(2)), 400, 'VALIDATION_ERROR');
    }

    public function test_only_the_employee_or_hr_can_edit_a_profile(): void
    {
        $ali = $this->emp('ali');
        $this->assertApiError($this->as('fatima')->patchApi("/employees/$ali", ['workPhone' => '+92 300 1234567']), 404, 'NOT_FOUND');
        $this->assertApiError($this->as('hamza')->patchApi("/employees/$ali", ['workPhone' => '+92 300 1234567']), 403, 'FORBIDDEN');
        $this->assertApiError($this->as('bilal')->patchApi("/employees/$ali", ['title' => 'Lead']), 403, 'FORBIDDEN');
        $this->assertSame(1, $this->employee('ali')->version);
    }

    public function test_stale_profile_edit_returns_409_with_the_latest_record(): void
    {
        $ali = $this->emp('ali');
        $this->as('sana')->patchApi("/employees/$ali", ['title' => 'Senior Graphic Designer'], $this->ifMatch(1))->assertOk();
        $conflict = $this->as('ali')->patchApi("/employees/$ali", ['workPhone' => '+92 300 1234567'], $this->ifMatch(1));
        $this->assertApiError($conflict, 409, 'VERSION_CONFLICT')
            ->assertJsonPath('latest.version', 2)->assertJsonPath('latest.title', 'Senior Graphic Designer')->assertJsonPath('latest.id', $ali);
    }

    public function test_hr_edits_controlled_fields_and_a_team_change_maintains_memberships(): void
    {
        $ali = $this->emp('ali');
        $design = $this->id('team-design');
        $video = $this->id('team-video');

        $this->as('sana')->patchApi("/employees/$ali", [
            'title' => 'Motion Designer', 'teamId' => $video, 'managerId' => $this->emp('zara'), 'displayName' => 'Ali H. Hassan',
            'workEmail' => 'Ali.Hassan@legacypixels.test', 'startDate' => '2023-07-10',
        ], $this->ifMatch(1))->assertOk()
            ->assertJsonPath('teamId', $video)->assertJsonPath('teamName', 'Video & Motion')
            ->assertJsonPath('managerName', 'Zara Khan')->assertJsonPath('displayName', 'Ali H. Hassan')
            ->assertJsonPath('workEmail', 'ali.hassan@legacypixels.test')->assertJsonPath('startDate', '2023-07-10')->assertJsonPath('version', 2);

        // The old membership row is closed (kept as history) and a new one is opened.
        $old = TeamMembership::query()->withoutGlobalScopes()->where('team_id', $design)->where('employee_id', $ali)->first();
        $this->assertNotNull($old->effective_to);
        $this->assertTrue(TeamMembership::query()->withoutGlobalScopes()->where('team_id', $video)->where('employee_id', $ali)->whereNull('effective_to')->exists());

        $teams = collect($this->as('ayesha')->getApi('/teams')->json('items'))->keyBy('id');
        $this->assertContains($ali, $teams[$video]['memberIds']);
        $this->assertNotContains($ali, $teams[$design]['memberIds']);

        $audit = AuditEvent::query()->where('action', 'employee.update')->where('target_id', $ali)->latest('occurred_at')->first();
        $this->assertSame('Graphic Designer', $audit->change['before']['title']);
        $this->assertSame($design, $audit->change['before']['teamId']);
    }

    public function test_hr_field_validation(): void
    {
        $ali = $this->emp('ali');
        $this->as('sana');
        $this->assertApiError($this->patchApi("/employees/$ali", ['managerId' => $ali]), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.managerId', "An employee can't manage themselves.");
        // Hamza manages Ali, so Hamza cannot report to Ali.
        $this->assertApiError($this->patchApi('/employees/'.$this->emp('hamza'), ['managerId' => $ali]), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.managerId', 'This would create a reporting loop.');
        $this->assertApiError($this->patchApi("/employees/$ali", ['teamId' => $this->id('no-team')]), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.teamId', 'Choose a team.');
        $this->assertApiError($this->patchApi("/employees/$ali", ['endDate' => '2020-01-01']), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.endDate', 'The end date must be on or after the start date.');
        $this->assertApiError($this->patchApi("/employees/$ali", ['employmentStatus' => 'SUSPENDED']), 400, 'VALIDATION_ERROR');
        $this->assertApiError($this->patchApi("/employees/$ali", []), 400, 'VALIDATION_ERROR');
    }

    public function test_hr_changes_the_payment_reference_which_is_stored_encrypted_and_only_shown_masked(): void
    {
        $ali = $this->emp('ali');
        $response = $this->as('sana')->patchApi("/employees/$ali", ['paymentReference' => 'PK99NEWB0000000012345678', 'legalName' => 'Ali Hassan Khan', 'emergencyContactPhone' => '+92 321 5550000'], $this->ifMatch(1))->assertOk();
        $this->assertStringNotContainsString('PK99NEWB0000000012345678', $response->getContent());
        $response->assertJsonMissingPath('paymentReference')->assertJsonMissingPath('legalName');

        $stored = DB::table('employee_private_profiles')->where('employee_id', $ali)->value('payment_reference');
        $this->assertStringNotContainsString('PK99NEWB', $stored);
        $this->assertSame('PK99NEWB0000000012345678', EmployeePrivateProfile::query()->withoutGlobalScopes()->find($ali)->payment_reference);

        $private = $this->getApi("/employees/$ali/private")->assertOk()->assertJsonPath('legalName', 'Ali Hassan Khan')->assertJsonPath('emergencyContactPhone', '+92 321 5550000');
        $this->assertStringEndsWith('5678', $private->json('paymentReferenceMasked'));
        $this->assertStringNotContainsString('PK99NEWB0000000012345678', $private->getContent());

        // The audit trail records that it changed, never the value.
        $audit = AuditEvent::query()->where('action', 'employee.update')->where('target_id', $ali)->latest('occurred_at')->first();
        $this->assertSame('[redacted]', $audit->change['after']['paymentReference']);
        $this->assertSame('[redacted]', $audit->change['before']['paymentReference']);
        $this->assertStringNotContainsString('PK99NEWB', json_encode($audit->change));

        // HR cannot approve a payment reference on their own record; an administrator cannot touch private fields.
        $sana = $this->emp('sana');
        $this->assertApiError($this->patchApi("/employees/$sana", ['paymentReference' => 'PK00SELF000000001111']), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.paymentReference', 'Another HR user must change this on your own record.');
        $this->assertApiError($this->as('bilal')->patchApi("/employees/$ali", ['paymentReference' => 'PK00ADMIN00000002222']), 403, 'FORBIDDEN');
    }

    /* ------------------------------------------------------------ suspension */

    public function test_suspension_revokes_sessions_devices_and_tracking_in_one_step(): void
    {
        $fatima = $this->emp('fatima');
        $browser = $this->openSession('fatima');
        $this->resume($browser)->getApi('/me')->assertOk();
        $tracking = TrackingSession::query()->create([
            'organization_id' => $this->id('org-legacy-pixels'), 'employee_id' => $fatima, 'device_id' => $this->id('dev-fatima'),
            'state' => 'ACTIVE', 'started_at' => now()->subMinutes(30), 'authorization_expires_at' => now()->addMinutes(5), 'policy_version' => 3,
        ]);
        $this->assertSame('ACTIVE', Device::query()->withoutGlobalScopes()->find($this->id('dev-fatima'))->status);

        $this->as('sana')->postApi("/employees/$fatima/status", ['action' => 'SUSPEND', 'reason' => 'HR investigation #41'], $this->ifMatch(1))
            ->assertOk()->assertJsonPath('employmentStatus', 'SUSPENDED')->assertJsonPath('version', 2);

        $this->assertSame('SUSPENDED', User::query()->withoutGlobalScopes()->find($this->usr('fatima'))->status);
        $this->assertNotNull($browser[0]->fresh()->revoked_at);
        $this->assertSame(0, AuthSession::query()->where('user_id', $this->usr('fatima'))->whereNull('revoked_at')->count());

        $device = Device::query()->withoutGlobalScopes()->find($this->id('dev-fatima'));
        $this->assertSame('REVOKED', $device->status);
        $this->assertNotNull($device->revoked_at);
        $this->assertSame('HR investigation #41', $device->revoked_reason);

        $tracking->refresh();
        $this->assertSame('STOPPED', $tracking->state);
        $this->assertNotNull($tracking->ended_at);
        $this->assertFalse($tracking->authorization_expires_at->isFuture());

        // The suspended user's very next request is rejected, and a fresh sign-in is refused too.
        $this->assertApiError($this->resume($browser)->getApi('/me'), 401, 'AUTH_REQUIRED');
        $this->assertApiError($this->asGuest()->postApi('/auth/login', ['userId' => $this->usr('fatima')]), 403, 'FORBIDDEN');

        $audit = AuditEvent::query()->where('action', 'employee.suspend')->where('target_id', $fatima)->first();
        $this->assertSame('HR investigation #41', $audit->reason);
        $this->assertSame('ACTIVE', $audit->change['before']['employmentStatus']);
        $this->assertSame('SUSPENDED', $audit->change['after']['employmentStatus']);
        $this->assertSame(1, $audit->change['after']['devicesRevoked']);
        $this->assertTrue(AuditEvent::query()->where('action', 'device.revoke')->where('target_id', $this->id('dev-fatima'))->exists());

        $this->assertTrue($this->notified('omar', 'Employee suspended: Fatima Noor'));
        $this->assertTrue($this->notified('hamza', 'Fatima Noor was suspended'));

        // Nothing is deleted: the record, her tasks and her submissions keep their attribution.
        $this->assertTrue(Task::query()->withoutGlobalScopes()->where('assignee_id', $fatima)->exists());
        $this->assertTrue(Submission::query()->withoutGlobalScopes()->where('author_id', $fatima)->exists());
    }

    public function test_status_change_rules(): void
    {
        $ali = $this->emp('ali');
        // Permission boundary: employees and managers cannot change status; HR and administrators can.
        $this->assertApiError($this->as('ali')->postApi('/employees/'.$this->emp('fatima').'/status', ['action' => 'SUSPEND', 'reason' => 'No reason']), 403, 'FORBIDDEN');
        $this->assertApiError($this->as('hamza')->postApi("/employees/$ali/status", ['action' => 'SUSPEND', 'reason' => 'Team decision']), 403, 'FORBIDDEN');
        $this->assertApiError($this->as('ayesha')->postApi("/employees/$ali/status", ['action' => 'SUSPEND', 'reason' => 'Owner has no HR capability']), 403, 'FORBIDDEN');

        $this->as('sana');
        $this->assertApiError($this->postApi("/employees/$ali/status", ['action' => 'SUSPEND']), 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.reason', 'A reason is required.');
        $this->assertApiError($this->postApi("/employees/$ali/status", ['action' => 'SUSPEND', 'reason' => 'x']), 400, 'VALIDATION_ERROR');
        $this->assertApiError($this->postApi("/employees/$ali/status", ['action' => 'DELETE', 'reason' => 'Remove them']), 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.action', 'Unknown action.');
        $this->assertApiError($this->postApi("/employees/$ali/status", ['action' => 'SUSPEND', 'reason' => 'Valid reason', 'userStatus' => 'OFFBOARDED']), 400, 'VALIDATION_ERROR');
        $this->assertApiError($this->postApi('/employees/'.$this->emp('sana').'/status', ['action' => 'SUSPEND', 'reason' => 'Suspending myself']), 422, 'POLICY_BLOCKED');
        $this->assertApiError($this->postApi("/employees/$ali/status", ['action' => 'REACTIVATE', 'reason' => 'Not suspended']), 409, 'INVALID_TRANSITION');
        $this->assertApiError($this->postApi('/employees/'.$this->emp('kamran').'/status', ['action' => 'SUSPEND', 'reason' => 'Again']), 409, 'INVALID_TRANSITION');
        $this->assertApiError($this->postApi('/employees/'.$this->emp('maryam').'/status', ['action' => 'OFFBOARD', 'reason' => 'Never joined']), 409, 'INVALID_TRANSITION');
        $this->assertApiError($this->postApi('/employees/'.$this->id('missing').'/status', ['action' => 'SUSPEND', 'reason' => 'Unknown id']), 404, 'NOT_FOUND');
        $this->assertSame('ACTIVE', $this->employee('ali')->employment_status);

        // An administrator (user.deactivate) may suspend as well.
        $this->as('bilal')->postApi("/employees/$ali/status", ['action' => 'SUSPEND', 'reason' => 'Security incident'])->assertOk()->assertJsonPath('employmentStatus', 'SUSPENDED');
    }

    public function test_stale_status_change_returns_409_with_the_latest_record(): void
    {
        $ali = $this->emp('ali');
        $this->as('sana')->patchApi("/employees/$ali", ['title' => 'Senior Graphic Designer'], $this->ifMatch(1))->assertOk();
        $conflict = $this->postApi("/employees/$ali/status", ['action' => 'SUSPEND', 'reason' => 'Stale view'], $this->ifMatch(1));
        $this->assertApiError($conflict, 409, 'VERSION_CONFLICT')->assertJsonPath('latest.version', 2)->assertJsonPath('latest.employmentStatus', 'ACTIVE');
        $this->assertSame('ACTIVE', $this->employee('ali')->employment_status);
    }

    public function test_reactivation_restores_portal_access_but_not_revoked_devices(): void
    {
        $kamran = $this->emp('kamran');
        $this->as('sana')->postApi("/employees/$kamran/status", ['action' => 'REACTIVATE', 'reason' => 'Investigation closed'], $this->ifMatch(1))
            ->assertOk()->assertJsonPath('employmentStatus', 'ACTIVE');
        $this->assertSame('ACTIVE', User::query()->withoutGlobalScopes()->find($this->usr('kamran'))->status);
        $this->assertSame('REVOKED', Device::query()->withoutGlobalScopes()->find($this->id('dev-kamran'))->status);
        $this->as('kamran')->getApi('/me')->assertOk()->assertJsonPath('employee.employmentStatus', 'ACTIVE');
        $this->assertTrue(AuditEvent::query()->where('action', 'employee.reactivate')->where('target_id', $kamran)->exists());
    }

    public function test_the_last_active_owner_cannot_be_suspended_or_offboarded(): void
    {
        $ayesha = $this->emp('ayesha');
        $this->as('sana');
        $this->assertApiError($this->postApi("/employees/$ayesha/status", ['action' => 'SUSPEND', 'reason' => 'Attempted takeover']), 422, 'POLICY_BLOCKED');
        $this->assertApiError($this->postApi("/employees/$ayesha/status", ['action' => 'OFFBOARD', 'reason' => 'Attempted takeover']), 422, 'POLICY_BLOCKED');
        $this->assertApiError($this->as('bilal')->postApi('/users/'.$this->usr('ayesha').'/deactivate', ['reason' => 'Attempted takeover']), 422, 'POLICY_BLOCKED');
        $this->assertSame('ACTIVE', $this->employee('ayesha')->employment_status);
        $this->as('ayesha')->getApi('/me')->assertOk();

        // With a second active owner the organization stays governed, so the change is allowed.
        RoleAssignment::query()->create(['organization_id' => $this->id('org-legacy-pixels'), 'user_id' => $this->usr('omar'), 'role' => 'OWNER', 'scope_type' => 'organization', 'valid_from' => now()->subDay()->toDateString(), 'approved_by' => $this->usr('ayesha')]);
        $this->as('sana')->postApi("/employees/$ayesha/status", ['action' => 'SUSPEND', 'reason' => 'Agreed leave of absence'])->assertOk()->assertJsonPath('employmentStatus', 'SUSPENDED');
        // ...and now Omar is the last one.
        $this->assertApiError($this->postApi('/employees/'.$this->emp('omar').'/status', ['action' => 'SUSPEND', 'reason' => 'Would leave no owner']), 422, 'POLICY_BLOCKED');
    }

    /* ------------------------------------------------------------ offboarding */

    public function test_offboarding_checklist_is_computed_live(): void
    {
        $ali = $this->emp('ali');
        $this->assertApiError($this->as('hamza')->getApi("/employees/$ali/offboarding"), 403, 'FORBIDDEN');
        $this->assertApiError($this->as('ali')->getApi("/employees/$ali/offboarding"), 403, 'FORBIDDEN');

        $list = $this->as('sana')->getApi("/employees/$ali/offboarding")->assertOk()
            ->assertJsonPath('employeeId', $ali)->assertJsonPath('employmentStatus', 'ACTIVE');
        $items = collect($list->json('items'))->keyBy('key');
        $this->assertSame(['tasks', 'reviews', 'attendance', 'payroll', 'assets', 'access', 'drive', 'retention'], collect($list->json('items'))->pluck('key')->all());
        $this->assertSame('PENDING', $items['tasks']['status']);
        $this->assertStringContainsString('Hero illustration', $items['tasks']['detail']);
        $this->assertSame('DONE', $items['reviews']['status']);
        $this->assertSame('PENDING', $items['payroll']['status']);
        $this->assertSame('PENDING', $items['assets']['status']);
        $this->assertStringContainsString('LP-LAP-001', $items['assets']['detail']);
        $this->assertSame('PENDING', $items['access']['status']);
        $this->assertSame('N/A', $items['drive']['status']);
        $this->assertSame('N/A', $items['retention']['status']);
        $this->assertSame('/tasks', $items['tasks']['href']);

        // Zara reviews two submitted tasks.
        $zara = collect($this->getApi('/employees/'.$this->emp('zara').'/offboarding')->json('items'))->keyBy('key');
        $this->assertSame('PENDING', $zara['reviews']['status']);
        $this->assertStringStartsWith('2 submission(s)', $zara['reviews']['detail']);

        // Reassigning the work is reflected immediately.
        Task::query()->withoutGlobalScopes()->where('assignee_id', $ali)->update(['assignee_id' => $this->emp('fatima')]);
        $after = collect($this->getApi("/employees/$ali/offboarding")->json('items'))->keyBy('key');
        $this->assertSame('DONE', $after['tasks']['status']);
    }

    public function test_offboarding_revokes_access_requests_asset_returns_and_preserves_history(): void
    {
        $ali = $this->emp('ali');
        $browser = $this->openSession('ali');
        $tasks = Task::query()->withoutGlobalScopes()->where('assignee_id', $ali)->count();
        $submissions = Submission::query()->withoutGlobalScopes()->where('author_id', $ali)->count();
        $lines = PayrollLine::query()->withoutGlobalScopes()->where('employee_id', $ali)->count();
        $attendance = DB::table('attendance_events')->where('employee_id', $ali)->count();
        $audits = DB::table('audit_events')->count();
        $this->assertGreaterThan(0, $tasks);
        $this->assertGreaterThan(0, $submissions);
        $this->assertGreaterThan(0, $lines);

        $this->as('sana')->postApi("/employees/$ali/status", ['action' => 'OFFBOARD', 'reason' => 'Resignation accepted'], $this->ifMatch(1))
            ->assertOk()->assertJsonPath('employmentStatus', 'OFFBOARDED')->assertJsonPath('endDate', Tz::today('Asia/Karachi'));

        $this->assertSame('OFFBOARDED', User::query()->withoutGlobalScopes()->find($this->usr('ali'))->status);
        $this->assertApiError($this->resume($browser)->getApi('/me'), 401, 'AUTH_REQUIRED');
        $this->assertSame('REVOKED', Device::query()->withoutGlobalScopes()->find($this->id('dev-ali'))->status);
        $this->assertSame(0, TrackingSession::query()->withoutGlobalScopes()->where('employee_id', $ali)->whereNull('ended_at')->count());

        // Asset recovery is initiated; custody is unchanged until the return is recorded.
        foreach (['ast-1', 'ast-5'] as $key) {
            $asset = Asset::query()->withoutGlobalScopes()->find($this->id($key));
            $this->assertSame('RETURN_REQUESTED', $asset->state);
            $this->assertSame($ali, $asset->assigned_employee_id);
            $this->assertSame(2, $asset->version);
            $this->assertTrue(AssetEvent::query()->withoutGlobalScopes()->where('asset_id', $asset->id)->where('kind', 'RETURN_REQUESTED')->exists());
        }

        // Roles end (rows are kept); nothing historical is deleted or re-attributed.
        $this->assertSame([], \App\Support\Authz::rolesForUser(User::query()->withoutGlobalScopes()->find($this->usr('ali'))));
        $this->assertTrue(RoleAssignment::query()->withoutGlobalScopes()->where('user_id', $this->usr('ali'))->exists());
        $this->assertSame($tasks, Task::query()->withoutGlobalScopes()->where('assignee_id', $ali)->count());
        $this->assertSame($submissions, Submission::query()->withoutGlobalScopes()->where('author_id', $ali)->count());
        $this->assertSame($lines, PayrollLine::query()->withoutGlobalScopes()->where('employee_id', $ali)->count());
        $this->assertSame($attendance, DB::table('attendance_events')->where('employee_id', $ali)->count());
        $this->assertGreaterThan($audits, DB::table('audit_events')->count());
        $this->assertNotNull($this->employee('ali'));

        $this->assertTrue($this->notified('omar', 'Final payroll review: Ali Hassan'));
        $this->assertTrue($this->notified('hamza', 'Ali Hassan was offboarded'));
        $this->assertTrue($this->notified('sana', 'Asset recovery: Ali Hassan'));
        $this->assertTrue($this->notified('ayesha', 'Ali Hassan was offboarded'));

        $audit = AuditEvent::query()->where('action', 'employee.offboard')->where('target_id', $ali)->first();
        $this->assertSame('Resignation accepted', $audit->reason);
        $this->assertSame(2, $audit->change['after']['assetsToReturn']);

        $items = collect($this->as('sana')->getApi("/employees/$ali/offboarding")->assertOk()->json('items'))->keyBy('key');
        $this->assertSame('DONE', $items['access']['status']);
        $this->assertSame('PENDING', $items['assets']['status']);
        $this->assertSame('PENDING', $items['tasks']['status']);
        $this->assertSame('PENDING', $items['retention']['status']);

        // Offboarding is final in the portal; the profile is still readable by HR.
        $this->assertApiError($this->postApi("/employees/$ali/status", ['action' => 'REACTIVATE', 'reason' => 'Changed our mind']), 409, 'INVALID_TRANSITION');
        $this->getApi("/employees/$ali")->assertOk()->assertJsonPath('employmentStatus', 'OFFBOARDED');
    }
}
