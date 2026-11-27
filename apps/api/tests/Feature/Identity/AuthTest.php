<?php

namespace Tests\Feature\Identity;

use App\Models\AuditEvent;
use App\Models\AuthSession;
use App\Models\Employee;
use App\Models\User;
use App\Support\Sessions;
use Tests\TestCase;

/** Authentication, sessions and CSRF (specification sections 3, 4; AC01). */
class AuthTest extends TestCase
{
    public function test_protected_routes_require_a_session(): void
    {
        $this->assertApiError($this->getApi('/me'), 401, 'AUTH_REQUIRED');
    }

    public function test_dev_login_sets_cookies_and_returns_me(): void
    {
        $response = $this->postApi('/auth/login', ['userId' => $this->usr('ali')])->assertOk();
        $response->assertJsonPath('user.email', 'ali@legacypixels.test')
            ->assertJsonPath('employee.displayName', 'Ali Hassan')
            ->assertJsonPath('roles', ['EMPLOYEE'])
            ->assertJsonPath('organization.timezone', 'Asia/Karachi');
        $response->assertCookie(config('portal.session.cookie'));
        $response->assertCookie(config('portal.session.csrf_cookie'));
        $this->assertContains('task.work:self', $response->json('permissions'));
        $this->assertNotContains('payroll.read:organization', $response->json('permissions'));
        $this->assertTrue(AuditEvent::query()->where('action', 'auth.login')->where('actor_id', $this->usr('ali'))->where('result', 'SUCCESS')->exists());
    }

    public function test_suspended_account_cannot_sign_in_and_the_attempt_is_audited(): void
    {
        $this->assertApiError($this->postApi('/auth/login', ['userId' => $this->usr('kamran')]), 403, 'FORBIDDEN');
        $this->assertTrue(AuditEvent::query()->where('action', 'auth.login')->where('actor_id', $this->usr('kamran'))->where('result', 'DENIED')->exists());
    }

    public function test_dev_login_does_not_exist_when_disabled(): void
    {
        config(['portal.dev_login' => false]);
        $this->assertApiError($this->getApi('/auth/personas'), 404, 'NOT_FOUND');
        $this->assertApiError($this->postApi('/auth/login', ['userId' => $this->usr('ali')]), 404, 'NOT_FOUND');
    }

    public function test_personas_list_excludes_invited_users(): void
    {
        $names = collect($this->getApi('/auth/personas')->assertOk()->json())->pluck('name');
        $this->assertContains('Ayesha Raza', $names);
        $this->assertContains('Nadia Iqbal', $names);
        $this->assertNotContains('Maryam Siddiqui', $names);
    }

    public function test_unknown_properties_are_rejected(): void
    {
        $response = $this->postApi('/auth/login', ['userId' => $this->usr('ali'), 'role' => 'OWNER']);
        $this->assertApiError($response, 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.role', 'Unknown property.');
    }

    public function test_mutations_require_the_csrf_token(): void
    {
        $this->as('ali');
        $this->withHeader('X-CSRF-Token', 'wrong');
        $this->assertApiError($this->postApi('/notifications/read-all'), 403, 'FORBIDDEN');
        $this->getApi('/me')->assertOk(); // safe methods do not need it
    }

    public function test_logout_revokes_the_session_server_side(): void
    {
        $this->as('ali')->postApi('/auth/logout')->assertOk();
        $this->assertNotNull($this->authSession->fresh()->revoked_at);
        $this->assertApiError($this->getApi('/me'), 401, 'AUTH_REQUIRED');
    }

    public function test_idle_and_absolute_timeouts_end_the_session(): void
    {
        $this->as('ali');
        $this->authSession->forceFill(['last_activity_at' => now()->subMinutes(31)])->save();
        $this->assertApiError($this->getApi('/me'), 401, 'AUTH_REQUIRED');

        $this->as('ali');
        $this->authSession->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->assertApiError($this->getApi('/me'), 401, 'AUTH_REQUIRED');
    }

    public function test_deactivation_denies_access_even_with_an_unexpired_token(): void
    {
        $this->as('ali')->getApi('/me')->assertOk();
        Employee::query()->whereKey($this->emp('ali'))->update(['employment_status' => 'SUSPENDED']);
        $this->assertApiError($this->getApi('/me'), 401, 'AUTH_REQUIRED');

        $this->as('fatima')->getApi('/me')->assertOk();
        $this->assertSame(1, Sessions::revokeAllForUser($this->usr('fatima')));
        $this->assertApiError($this->getApi('/me'), 401, 'AUTH_REQUIRED');
    }

    public function test_reauthentication_refreshes_auth_time(): void
    {
        $this->as('ayesha')->expireReauth();
        $before = $this->authSession->fresh()->auth_time;
        $this->postApi('/auth/reauth', ['confirm' => true])->assertOk()->assertJsonStructure(['authTime', 'proof']);
        $this->assertTrue($this->authSession->fresh()->auth_time->gt($before));
    }

    public function test_only_the_session_token_hash_is_stored(): void
    {
        $response = $this->postApi('/auth/login', ['userId' => $this->usr('zara')])->assertOk();
        $token = $response->getCookie(config('portal.session.cookie'), false)->getValue();
        $this->assertFalse(AuthSession::query()->where('token_hash', $token)->exists());
        $this->assertTrue(AuthSession::query()->where('token_hash', Sessions::hash($token))->exists());
        $this->assertTrue($response->getCookie(config('portal.session.cookie'), false)->isHttpOnly());
        $this->assertSame(1, User::query()->withoutGlobalScopes()->whereKey($this->usr('zara'))->whereNotNull('last_login')->count());
    }

    public function test_error_envelope_never_leaks_internals(): void
    {
        $response = $this->as('ali')->getApi('/no-such-route');
        $this->assertApiError($response, 404, 'NOT_FOUND');
        $response->assertHeader('X-Request-Id');
        $this->assertStringStartsWith('req_', $response->json('requestId'));
        $response->assertJsonMissingPath('exception');
    }
}
