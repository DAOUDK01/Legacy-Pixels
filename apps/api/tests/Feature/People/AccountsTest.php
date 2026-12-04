<?php

namespace Tests\Feature\People;

use App\Models\AuditEvent;
use App\Models\AuthSession;
use App\Models\Employee;
use App\Models\IdempotencyKey;
use App\Models\Invitation;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Support\Authz;
use App\Support\Sessions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Logins created directly by an administrator, and administrator password resets. */
class AccountsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['portal.password_login' => true, 'portal.portal_url' => 'https://legacypixels.net/portal']);
    }

    private function signIn(string $email, string $password): TestResponse
    {
        return $this->asGuest()->postApi('/auth/password-login', ['email' => $email, 'password' => $password]);
    }

    /** Continue as the session a sign-in response started. */
    private function useSessionFrom(TestResponse $login): void
    {
        $token = $login->getCookie(config('portal.session.cookie'), false)->getValue();
        $csrf = $login->getCookie(config('portal.session.csrf_cookie'), false)->getValue();
        $this->withCredentials()->withUnencryptedCookies([config('portal.session.cookie') => $token, config('portal.session.csrf_cookie') => $csrf]);
        $this->withHeader('X-CSRF-Token', $csrf);
    }

    private function assertNoAuditMentions(string $secret): void
    {
        foreach (AuditEvent::query()->withoutGlobalScopes()->get() as $event) {
            $this->assertStringNotContainsString($secret, json_encode($event->getAttributes()));
        }
    }

    /* ------------------------------------------------------------ create */

    public function test_creating_a_login_with_a_generated_password(): void
    {
        $r = $this->as('sana')->postApi('/accounts', [
            'email' => 'Noor.Fatima@LegacyPixels.test', 'displayName' => 'Noor Fatima', 'role' => 'EMPLOYEE',
            'teamId' => $this->id('team-video'), 'title' => 'Video Editor',
        ])->assertCreated();

        $password = $r->json('password');
        $this->assertMatchesRegularExpression('/^[a-hjkmnp-z2-9]{4}-[a-hjkmnp-z2-9]{5}-[a-hjkmnp-z2-9]{5}$/', $password);
        $r->assertJsonPath('signInUrl', 'https://legacypixels.net/portal/login/')
            ->assertJsonPath('user.email', 'noor.fatima@legacypixels.test')->assertJsonPath('user.displayName', 'Noor Fatima')
            ->assertJsonPath('user.status', 'ACTIVE')->assertJsonPath('user.roles', ['EMPLOYEE'])
            ->assertJsonPath('employee.displayName', 'Noor Fatima')->assertJsonPath('employee.title', 'Video Editor')
            ->assertJsonPath('employee.teamId', $this->id('team-video'))->assertJsonPath('employee.employmentStatus', 'ACTIVE');

        $user = User::query()->withoutGlobalScopes()->where('email', 'noor.fatima@legacypixels.test')->firstOrFail();
        $this->assertTrue(Hash::check($password, $user->password));
        $this->assertTrue($user->must_change_password);
        $this->assertTrue(AuditEvent::query()->where('action', 'account.create')->where('target_id', $user->id)->exists());
        $this->assertNoAuditMentions($password);

        // The employee signs in with it, is asked to change it, and the flag clears once they do.
        $login = $this->signIn('noor.fatima@legacypixels.test', $password)->assertOk()->assertJsonPath('mustChangePassword', true);
        $login->assertJsonMissingPath('user.mustChangePassword');
        $this->useSessionFrom($login);
        $this->getApi('/me')->assertOk()->assertJsonPath('mustChangePassword', true);
        $this->postApi('/auth/password', ['currentPassword' => $password, 'newPassword' => 'my own secret phrase'])->assertOk();
        $this->getApi('/me')->assertOk()->assertJsonPath('mustChangePassword', false);
        $this->signIn('noor.fatima@legacypixels.test', 'my own secret phrase')->assertOk()->assertJsonPath('mustChangePassword', false);
    }

    public function test_creating_a_login_with_a_chosen_password_is_not_kept_for_replay(): void
    {
        $this->as('bilal')->postApi('/accounts', ['email' => 'dev@legacypixels.test', 'displayName' => 'Dev Person', 'role' => 'MANAGER', 'password' => 'chosen-password-1234'],
            ['Idempotency-Key' => 'create-dev-1'])->assertCreated()->assertJsonPath('password', 'chosen-password-1234');
        $this->assertSame(0, IdempotencyKey::query()->count());
        $this->assertNoAuditMentions('chosen-password-1234');
        $user = User::query()->withoutGlobalScopes()->where('email', 'dev@legacypixels.test')->firstOrFail();
        $this->assertEqualsCanonicalizing(['MANAGER', 'EMPLOYEE'], Authz::rolesForUser($user));
        $this->signIn('dev@legacypixels.test', 'chosen-password-1234')->assertOk()->assertJsonPath('employee.displayName', 'Dev Person');
    }

    public function test_an_invited_placeholder_is_converted_and_its_invitation_revoked(): void
    {
        $r = $this->as('sana')->postApi('/accounts', ['email' => 'maryam@legacypixels.test', 'displayName' => 'Maryam Siddiqui', 'role' => 'EMPLOYEE'])->assertCreated();
        $this->assertSame('REVOKED', Invitation::query()->find($this->id('inv-maryam'))->status);
        $user = User::query()->withoutGlobalScopes()->where('email', 'maryam@legacypixels.test')->firstOrFail();
        $this->assertSame('ACTIVE', $user->status);
        $this->assertSame(1, Employee::query()->withoutGlobalScopes()->where('user_id', $user->id)->count());
        $this->assertSame('ACTIVE', Employee::query()->withoutGlobalScopes()->where('user_id', $user->id)->value('employment_status'));
        $this->assertSame(['EMPLOYEE'], Authz::rolesForUser($user));
        $this->signIn('maryam@legacypixels.test', $r->json('password'))->assertOk();
    }

    public function test_validation(): void
    {
        $this->as('sana');
        $ok = ['email' => 'new@legacypixels.test', 'displayName' => 'New Person', 'role' => 'EMPLOYEE'];
        $this->assertApiError($this->postApi('/accounts', ['email' => 'ALI@legacypixels.test'] + $ok), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.email', 'This person already has an account.');
        $this->assertApiError($this->postApi('/accounts', ['email' => 'not-an-email'] + $ok), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.email', 'Enter a valid work email.');
        $this->assertApiError($this->postApi('/accounts', ['password' => 'too-short'] + $ok), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.password', 'Use at least 12 characters, or leave it empty to generate one.');
        $this->assertApiError($this->postApi('/accounts', ['role' => 'SUPERUSER'] + $ok), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.role', 'Choose a role.');
        $this->assertApiError($this->postApi('/accounts', ['displayName' => ' '] + $ok), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.displayName', 'Enter the full name.');
        $this->assertApiError($this->postApi('/accounts', ['teamId' => $this->id('no-team')] + $ok), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.teamId', 'Choose a team.');
        $this->assertApiError($this->postApi('/accounts', ['organizationId' => $this->id('other-org')] + $ok), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.organizationId', 'Unknown property.');
        $this->assertFalse(User::query()->withoutGlobalScopes()->where('email', 'new@legacypixels.test')->exists());

        foreach (['ali', 'hamza', 'omar', 'nadia'] as $persona) {
            $this->assertApiError($this->as($persona)->postApi('/accounts', $ok), 403, 'FORBIDDEN');
        }
    }

    public function test_only_the_owner_creates_privileged_roles(): void
    {
        foreach (['OWNER', 'ADMIN', 'HR', 'PAYROLL'] as $role) {
            $body = ['email' => 'priv@legacypixels.test', 'displayName' => 'Priv Person', 'role' => $role];
            $this->assertApiError($this->as('sana')->postApi('/accounts', $body), 403, 'FORBIDDEN');
            $this->assertApiError($this->as('bilal')->postApi('/accounts', $body), 403, 'FORBIDDEN');
        }
        $this->assertFalse(User::query()->withoutGlobalScopes()->where('email', 'priv@legacypixels.test')->exists());

        $this->as('ayesha')->postApi('/accounts', ['email' => 'priv@legacypixels.test', 'displayName' => 'Priv Person', 'role' => 'ADMIN'])
            ->assertCreated()->assertJsonPath('user.roles', ['ADMIN', 'EMPLOYEE']);
    }

    public function test_auditor_has_no_employee_record(): void
    {
        $r = $this->as('bilal')->postApi('/accounts', ['email' => 'auditor@firm.test', 'displayName' => 'Audit Firm', 'role' => 'AUDITOR'])->assertCreated();
        $r->assertJsonPath('employee', null)->assertJsonPath('user.roles', ['AUDITOR'])->assertJsonPath('user.displayName', 'Audit Firm');
        $user = User::query()->withoutGlobalScopes()->where('email', 'auditor@firm.test')->firstOrFail();
        $this->assertFalse(Employee::query()->withoutGlobalScopes()->where('user_id', $user->id)->exists());
        $this->assertNotNull(RoleAssignment::query()->withoutGlobalScopes()->where('user_id', $user->id)->where('role', 'AUDITOR')->value('valid_to'));
        $this->signIn('auditor@firm.test', $r->json('password'))->assertOk()->assertJsonPath('mustChangePassword', true);
    }

    /* ------------------------------------------------------------ reset */

    public function test_resetting_a_password(): void
    {
        $ali = $this->usr('ali');
        User::query()->withoutGlobalScopes()->whereKey($ali)->update(['password' => Hash::make('old password for ali'), 'failed_logins' => 3, 'locked_until' => now()->addMinutes(10)]);
        Sessions::start(User::query()->withoutGlobalScopes()->findOrFail($ali), request());

        $r = $this->as('sana')->postApi("/users/$ali/password")->assertOk();
        $password = $r->json('password');
        $this->assertSame(16, strlen($password));
        $r->assertJsonPath('signInUrl', 'https://legacypixels.net/portal/login/')->assertJsonPath('email', 'ali@legacypixels.test');

        $this->assertSame(0, AuthSession::query()->where('user_id', $ali)->whereNull('revoked_at')->count());
        $user = User::query()->withoutGlobalScopes()->find($ali);
        $this->assertTrue($user->must_change_password);
        $this->assertSame(0, (int) $user->failed_logins);
        $this->assertNull($user->locked_until);
        $this->assertTrue(AuditEvent::query()->where('action', 'account.password.reset')->where('target_id', $ali)->exists());
        $this->assertNoAuditMentions($password);

        $this->assertApiError($this->signIn('ali@legacypixels.test', 'old password for ali'), 401, 'AUTH_REQUIRED');
        $this->signIn('ali@legacypixels.test', $password)->assertOk()->assertJsonPath('mustChangePassword', true);

        // A chosen password works too, and must be long enough.
        $this->assertApiError($this->as('bilal')->postApi("/users/$ali/password", ['password' => 'short']), 400, 'VALIDATION_ERROR');
        $this->postApi("/users/$ali/password", ['password' => 'a chosen new password'])->assertOk()->assertJsonPath('password', 'a chosen new password');
        $this->signIn('ali@legacypixels.test', 'a chosen new password')->assertOk();
    }

    public function test_reset_rules(): void
    {
        foreach (['ali', 'hamza', 'omar', 'nadia'] as $persona) {
            $this->assertApiError($this->as($persona)->postApi('/users/'.$this->usr('fatima').'/password'), 403, 'FORBIDDEN');
        }
        // Privileged targets: only the owner.
        $this->assertApiError($this->as('sana')->postApi('/users/'.$this->usr('bilal').'/password'), 403, 'FORBIDDEN');
        $this->assertApiError($this->as('bilal')->postApi('/users/'.$this->usr('ayesha').'/password'), 403, 'FORBIDDEN');
        $this->as('ayesha')->postApi('/users/'.$this->usr('bilal').'/password')->assertOk();
        // Not your own (use /auth/password), not unknown users, not invited placeholders.
        $this->assertApiError($this->as('ayesha')->postApi('/users/'.$this->usr('ayesha').'/password'), 422, 'POLICY_BLOCKED');
        $this->assertApiError($this->as('sana')->postApi('/users/'.$this->id('usr-nobody').'/password'), 404, 'NOT_FOUND');
        $maryam = User::query()->withoutGlobalScopes()->where('email', 'maryam@legacypixels.test')->value('id');
        $this->assertApiError($this->postApi("/users/$maryam/password"), 409, 'INVALID_TRANSITION');
    }
}
