<?php

namespace Tests\Feature\People;

use App\Domain\People\InvitationMail;
use App\Domain\People\Invitations;
use App\Models\AuditEvent;
use App\Models\AuthSession;
use App\Models\Device;
use App\Models\Employee;
use App\Models\Invitation;
use App\Models\Notification;
use App\Models\RoleAssignment;
use App\Models\TeamMembership;
use App\Models\User;
use App\Support\ApiException;
use App\Support\Authz;
use App\Support\Sessions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Invitations and portal accounts (specification section 4). */
class InvitationsAndUsersTest extends TestCase
{
    /** Create an invitation and return [response json, raw token from the e-mail]. */
    private function invite(string $as, array $body): array
    {
        Mail::fake();
        $json = $this->as($as)->postApi('/invitations', $body)->assertOk()->json();
        $token = null;
        Mail::assertSent(InvitationMail::class, function (InvitationMail $mail) use (&$token, $body): bool {
            $token = $mail->token;

            return $mail->hasTo(strtolower($body['email']));
        });

        return [$json, $token];
    }

    private function assertConsumeFails(string $token): void
    {
        try {
            Invitations::consume($token);
            $this->fail('The invitation token should have been rejected.');
        } catch (ApiException $e) {
            $this->assertSame(409, $e->status);
            $this->assertSame('INVALID_TRANSITION', $e->errorCode);
        }
    }

    /* ------------------------------------------------------------ invitations */

    public function test_invitations_are_listed_for_inviters_only_without_token_material(): void
    {
        $list = $this->as('sana')->getApi('/invitations')->assertOk();
        $this->assertSame(['maryam@legacypixels.test', 'contractor@legacypixels.test'], collect($list->json('items'))->pluck('email')->all());
        $list->assertJsonPath('items.0.status', 'PENDING')->assertJsonPath('items.0.role', 'EMPLOYEE')
            ->assertJsonPath('items.0.teamId', $this->id('team-design'))->assertJsonPath('items.1.status', 'EXPIRED');
        $this->assertSame(['id', 'email', 'role', 'teamId', 'expiresAt', 'status', 'createdAt'], array_keys($list->json('items.0')));

        $this->as('bilal')->getApi('/invitations')->assertOk();
        $this->as('ayesha')->getApi('/invitations')->assertOk(); // the owner may always invite
        foreach (['ali', 'hamza', 'omar', 'nadia'] as $persona) {
            $this->assertApiError($this->as($persona)->getApi('/invitations'), 403, 'FORBIDDEN');
            $this->assertApiError($this->postApi('/invitations', ['email' => 'x@legacypixels.test', 'role' => 'EMPLOYEE']), 403, 'FORBIDDEN');
        }
    }

    public function test_creating_an_invitation_prepares_the_account_and_stores_only_a_token_hash(): void
    {
        [$json, $token] = $this->invite('sana', ['email' => 'Noor.Fatima@LegacyPixels.test', 'role' => 'EMPLOYEE', 'teamId' => $this->id('team-video')]);
        $this->assertSame('noor.fatima@legacypixels.test', $json['email']);
        $this->assertSame('PENDING', $json['status']);
        $this->assertSame('EMPLOYEE', $json['role']);
        $this->assertSame($this->id('team-video'), $json['teamId']);
        $this->assertArrayNotHasKey('tokenHash', $json);
        $this->assertEqualsWithDelta(now()->addDays(config('portal.invitation_days'))->getTimestamp(), strtotime($json['expiresAt']), 5);

        // Only the hash is at rest: the raw token appears in no invitation, outbox or job row.
        $this->assertSame(64, strlen($token));
        $row = DB::table('invitations')->where('id', $json['id'])->first();
        $this->assertSame(hash('sha256', $token), $row->token_hash);
        $this->assertStringNotContainsString($token, json_encode($row));
        $this->assertSame(0, DB::table('outbox_events')->where('payload', 'like', "%$token%")->count());
        $this->assertSame(0, DB::table('jobs')->where('payload', 'like', "%$token%")->count());
        $this->assertSame($this->usr('sana'), $row->created_by);

        // INVITED user + employee placeholder, team membership and the approved role.
        $user = User::query()->withoutGlobalScopes()->where('email', 'noor.fatima@legacypixels.test')->firstOrFail();
        $this->assertSame('INVITED', $user->status);
        $employee = Employee::query()->withoutGlobalScopes()->where('user_id', $user->id)->firstOrFail();
        $this->assertSame('INVITED', $employee->employment_status);
        $this->assertSame('LP-013', $employee->employee_code);
        $this->assertSame('Noor Fatima', $employee->display_name);
        $this->assertSame($this->id('team-video'), $employee->team_id);
        $this->assertSame($this->emp('hamza'), $employee->manager_id);
        $this->assertSame($employee->id, $row->employee_id);
        $this->assertTrue(TeamMembership::query()->withoutGlobalScopes()->where('team_id', $this->id('team-video'))->where('employee_id', $employee->id)->exists());
        $this->assertSame(['EMPLOYEE'], Authz::rolesForUser($user));
        $this->assertTrue(AuditEvent::query()->where('action', 'invitation.create')->where('target_id', $json['id'])->exists());

        // The invited person cannot sign in before accepting, and shows up as invited in the directory.
        $this->assertApiError($this->asGuest()->postApi('/auth/login', ['userId' => $user->id]), 403, 'FORBIDDEN');
        $this->as('sana')->getApi('/employees?status=INVITED')->assertOk()->assertJsonCount(2, 'items');
    }

    public function test_invitation_validation(): void
    {
        $this->as('sana');
        $this->assertApiError($this->postApi('/invitations', ['email' => 'not-an-email', 'role' => 'EMPLOYEE']), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.email', 'Enter a valid work email.');
        $this->assertApiError($this->postApi('/invitations', ['email' => 'ALI@legacypixels.test', 'role' => 'EMPLOYEE']), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.email', 'This person already has an account.');
        $this->assertApiError($this->postApi('/invitations', ['email' => 'maryam@legacypixels.test', 'role' => 'EMPLOYEE']), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.email', 'A pending invitation already exists.');
        $this->assertApiError($this->postApi('/invitations', ['email' => 'new@legacypixels.test', 'role' => 'SUPERUSER']), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.role', 'Choose a role.');
        $this->assertApiError($this->postApi('/invitations', ['email' => 'new@legacypixels.test', 'role' => 'EMPLOYEE', 'teamId' => $this->id('no-team')]), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.teamId', 'Choose a team.');
        $this->assertApiError($this->postApi('/invitations', ['email' => 'new@legacypixels.test', 'role' => 'EMPLOYEE', 'organizationId' => $this->id('other-org')]), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.organizationId', 'Unknown property.');
        $this->assertFalse(User::query()->withoutGlobalScopes()->where('email', 'new@legacypixels.test')->exists());
    }

    public function test_only_the_owner_invites_into_privileged_roles(): void
    {
        foreach (['OWNER', 'ADMIN', 'HR', 'PAYROLL'] as $role) {
            $this->assertApiError($this->as('sana')->postApi('/invitations', ['email' => 'priv@legacypixels.test', 'role' => $role]), 403, 'FORBIDDEN');
            $this->assertApiError($this->as('bilal')->postApi('/invitations', ['email' => 'priv@legacypixels.test', 'role' => $role]), 403, 'FORBIDDEN');
        }
        $this->assertFalse(User::query()->withoutGlobalScopes()->where('email', 'priv@legacypixels.test')->exists());

        [$json] = $this->invite('ayesha', ['email' => 'priv@legacypixels.test', 'role' => 'HR']);
        $this->assertSame('HR', $json['role']);
        $user = User::query()->withoutGlobalScopes()->where('email', 'priv@legacypixels.test')->firstOrFail();
        $this->assertEqualsCanonicalizing(['HR', 'EMPLOYEE'], Authz::rolesForUser($user));
        // Prepared roles are inert until the account is active.
        $this->assertNotContains($user->id, Authz::usersWithRole('HR')->pluck('id')->all());
    }

    public function test_auditor_invitation_is_time_boxed_and_has_no_employee_record(): void
    {
        [$json] = $this->invite('bilal', ['email' => 'auditor@firm.test', 'role' => 'AUDITOR']);
        $user = User::query()->withoutGlobalScopes()->where('email', 'auditor@firm.test')->firstOrFail();
        $this->assertFalse(Employee::query()->withoutGlobalScopes()->where('user_id', $user->id)->exists());
        $assignment = RoleAssignment::query()->withoutGlobalScopes()->where('user_id', $user->id)->where('role', 'AUDITOR')->firstOrFail();
        $this->assertSame(now()->addDays(Invitations::AUDITOR_DEFAULT_DAYS)->toDateString(), $assignment->valid_to->toDateString());
        $this->assertSame('PENDING', $json['status']);
    }

    public function test_revoking_an_invitation(): void
    {
        $id = $this->id('inv-maryam');
        $this->assertApiError($this->as('ali')->postApi("/invitations/$id/revoke", ['reason' => 'Not mine to revoke']), 403, 'FORBIDDEN');
        $this->as('sana')->postApi("/invitations/$id/revoke", ['reason' => 'Offer withdrawn'])->assertOk()->assertJsonPath('status', 'REVOKED')->assertJsonPath('id', $id);
        $this->assertSame('Offer withdrawn', AuditEvent::query()->where('action', 'invitation.revoke')->where('target_id', $id)->value('reason'));

        $this->assertApiError($this->postApi("/invitations/$id/revoke", ['reason' => 'Twice']), 409, 'INVALID_TRANSITION');
        $this->assertApiError($this->postApi('/invitations/'.$this->id('inv-old').'/revoke', ['reason' => 'Already expired']), 409, 'INVALID_TRANSITION');
        $this->assertApiError($this->postApi('/invitations/'.$this->id('inv-none').'/revoke', ['reason' => 'Unknown']), 404, 'NOT_FOUND');

        // The person can be invited again; the prepared account is reused, not duplicated.
        [$json] = $this->invite('sana', ['email' => 'maryam@legacypixels.test', 'role' => 'EMPLOYEE', 'teamId' => $this->id('team-design')]);
        $this->assertSame('PENDING', $json['status']);
        $this->assertSame(1, User::query()->withoutGlobalScopes()->where('email', 'maryam@legacypixels.test')->count());
        $this->assertSame($this->emp('maryam'), Invitation::query()->withoutGlobalScopes()->find($json['id'])->employee_id);
        $this->assertSame(1, Employee::query()->withoutGlobalScopes()->where('user_id', $this->usr('maryam'))->count());
    }

    public function test_revoked_invitation_link_fails(): void
    {
        [$json, $token] = $this->invite('sana', ['email' => 'revoked@legacypixels.test', 'role' => 'EMPLOYEE']);
        $this->postApi("/invitations/{$json['id']}/revoke", ['reason' => 'Sent to the wrong address'])->assertOk();
        $this->assertConsumeFails($token);
        $user = User::query()->withoutGlobalScopes()->where('email', 'revoked@legacypixels.test')->firstOrFail();
        $this->assertSame('INVITED', $user->status);
        $this->assertSame([], Authz::rolesForUser($user)); // the approved role is withdrawn with the invitation
    }

    public function test_expired_invitation_link_fails(): void
    {
        [$json, $token] = $this->invite('sana', ['email' => 'late@legacypixels.test', 'role' => 'EMPLOYEE']);
        $this->travelTo(now()->addDays(config('portal.invitation_days'))->addHour());

        $this->assertConsumeFails($token);
        $this->assertSame('INVITED', User::query()->withoutGlobalScopes()->where('email', 'late@legacypixels.test')->value('status'));
        $row = collect($this->as('sana')->getApi('/invitations')->assertOk()->json('items'))->firstWhere('id', $json['id']);
        $this->assertSame('EXPIRED', $row['status']);
        $this->assertApiError($this->postApi("/invitations/{$json['id']}/revoke", ['reason' => 'Too late']), 409, 'INVALID_TRANSITION');
        $this->assertConsumeFails('unknown-token');
    }

    public function test_invitation_link_is_single_use(): void
    {
        [$json, $token] = $this->invite('sana', ['email' => 'once@legacypixels.test', 'role' => 'EMPLOYEE', 'teamId' => $this->id('team-design')]);
        $accepted = Invitations::consume($token);
        $this->assertSame('ACCEPTED', $accepted->status);
        $this->assertNotNull($accepted->accepted_at);
        $user = User::query()->withoutGlobalScopes()->where('email', 'once@legacypixels.test')->firstOrFail();
        $this->assertSame('ACTIVE', $user->status);
        $this->assertSame('ACTIVE', Employee::query()->withoutGlobalScopes()->where('user_id', $user->id)->value('employment_status'));

        $this->assertConsumeFails($token); // reuse
        $this->assertApiError($this->as('sana')->postApi("/invitations/{$json['id']}/revoke", ['reason' => 'Already used']), 409, 'INVALID_TRANSITION');
        $this->assertApiError($this->postApi('/invitations', ['email' => 'once@legacypixels.test', 'role' => 'EMPLOYEE']), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.email', 'This person already has an account.');
    }

    /* ------------------------------------------------------------ users */

    public function test_accounts_list_shows_roles_status_last_login_and_mfa(): void
    {
        $list = $this->as('bilal')->getApi('/users')->assertOk();
        $this->assertCount(13, $list->json('items'));
        $users = collect($list->json('items'))->keyBy('email');
        $sana = $users['sana@legacypixels.test'];
        $this->assertSame('Sana Malik', $sana['name']);
        $this->assertSame(['HR', 'EMPLOYEE'], $sana['roles']);
        $this->assertTrue($sana['mfaEnrolled']);
        $this->assertSame('ACTIVE', $sana['status']);
        $this->assertSame($this->emp('sana'), $sana['employeeId']);
        $this->assertArrayHasKey('lastLogin', $sana);
        $this->assertSame('SUSPENDED', $users['kamran@legacypixels.test']['status']);
        $this->assertSame('INVITED', $users['maryam@legacypixels.test']['status']);
        $this->assertArrayNotHasKey('lastLogin', $users['maryam@legacypixels.test']);
        $nadia = $users['nadia@legacypixels.test'];
        $this->assertSame('Nadia Iqbal', $nadia['name']);
        $this->assertSame(['AUDITOR'], $nadia['roles']);
        $this->assertArrayNotHasKey('employeeId', $nadia);
        $this->assertFalse($nadia['mfaEnrolled']);
        foreach (['providerSubject', 'providerIssuer'] as $hidden) {
            $this->assertArrayNotHasKey($hidden, $sana);
        }

        $this->as('ayesha')->getApi('/users')->assertOk();
        foreach (['sana', 'omar', 'hamza', 'ali', 'nadia'] as $persona) {
            $this->assertApiError($this->as($persona)->getApi('/users'), 403, 'FORBIDDEN');
        }
    }

    public function test_deactivation_has_suspension_semantics(): void
    {
        $ali = $this->usr('ali');
        $browser = Sessions::start(User::query()->withoutGlobalScopes()->findOrFail($ali), request());

        $this->as('bilal')->postApi("/users/$ali/deactivate", ['reason' => 'Credential compromise'])->assertOk()->assertExactJson(['ok' => true]);

        $this->assertSame('SUSPENDED', User::query()->withoutGlobalScopes()->find($ali)->status);
        $employee = Employee::query()->withoutGlobalScopes()->find($this->emp('ali'));
        $this->assertSame('SUSPENDED', $employee->employment_status);
        $this->assertSame(2, $employee->version);
        $this->assertSame(0, AuthSession::query()->where('user_id', $ali)->whereNull('revoked_at')->count());
        $this->assertSame('REVOKED', Device::query()->withoutGlobalScopes()->find($this->id('dev-ali'))->status);

        // The deactivated user's next request is rejected.
        $this->withCredentials()->withUnencryptedCookies([config('portal.session.cookie') => $browser[1], config('portal.session.csrf_cookie') => $browser[2]]);
        $this->assertApiError($this->getApi('/me'), 401, 'AUTH_REQUIRED');

        $audit = AuditEvent::query()->where('action', 'user.deactivate')->where('target_id', $ali)->first();
        $this->assertSame('Credential compromise', $audit->reason);
        $this->assertSame($this->usr('bilal'), $audit->actor_id);
        $notice = Notification::query()->withoutGlobalScopes()->where('user_id', $this->usr('ayesha'))->where('title', 'Account deactivated')->first();
        $this->assertNotNull($notice);
        $this->assertSame('SECURITY', $notice->kind);
        $this->assertTrue((bool) $notice->mandatory);

        // HR can bring the employee back; the account follows.
        $this->as('sana')->postApi('/employees/'.$this->emp('ali').'/status', ['action' => 'REACTIVATE', 'reason' => 'Password reset completed'])->assertOk();
        $this->as('ali')->getApi('/me')->assertOk();
    }

    public function test_deactivation_rules(): void
    {
        $ali = $this->usr('ali');
        foreach (['sana', 'ayesha', 'hamza', 'ali'] as $persona) {
            $this->assertApiError($this->as($persona)->postApi('/users/'.$this->usr('fatima').'/deactivate', ['reason' => 'No capability']), 403, 'FORBIDDEN');
        }
        $this->as('bilal');
        $this->assertApiError($this->postApi("/users/$ali/deactivate", []), 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.reason', 'A reason is required.');
        $this->assertApiError($this->postApi('/users/'.$this->usr('bilal').'/deactivate', ['reason' => 'Myself']), 422, 'POLICY_BLOCKED');
        $this->assertApiError($this->postApi('/users/'.$this->usr('ayesha').'/deactivate', ['reason' => 'Last owner']), 422, 'POLICY_BLOCKED');
        $this->assertApiError($this->postApi('/users/'.$this->usr('kamran').'/deactivate', ['reason' => 'Already suspended']), 409, 'INVALID_TRANSITION');
        $this->assertApiError($this->postApi('/users/'.$this->id('usr-nobody').'/deactivate', ['reason' => 'Unknown']), 404, 'NOT_FOUND');
        $this->assertSame('ACTIVE', User::query()->withoutGlobalScopes()->find($ali)->status);

        // An account without an employee record (external auditor) can be deactivated too.
        $this->postApi('/users/'.$this->usr('nadia').'/deactivate', ['reason' => 'Audit engagement ended'])->assertOk();
        $this->assertSame('SUSPENDED', User::query()->withoutGlobalScopes()->find($this->usr('nadia'))->status);
        $this->assertApiError($this->as('nadia')->getApi('/me'), 401, 'AUTH_REQUIRED');
    }
}
