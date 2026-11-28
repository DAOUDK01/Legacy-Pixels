<?php

namespace Tests\Feature\Identity;

use App\Models\AuditEvent;
use App\Models\Employee;
use App\Models\Invitation;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Accepting an invitation link by choosing a password (password sign-in deployments). */
class InvitationAcceptTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['portal.password_login' => true, 'portal.portal_url' => 'https://legacypixels.net/portal']);
        Mail::fake();
    }

    /** Invite someone as HR and return the raw token from the link shown to the inviter. */
    private function inviteToken(string $email = 'new.hire@legacypixels.test'): string
    {
        $url = $this->as('sana')->postApi('/invitations', ['email' => $email, 'role' => 'EMPLOYEE', 'teamId' => $this->id('team-design')])
            ->assertOk()->json('inviteUrl');
        $this->assertStringStartsWith('https://legacypixels.net/portal/login/?invite=', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

        return $q['invite'];
    }

    public function test_the_inviter_gets_a_shareable_link_that_is_not_listed_later(): void
    {
        $this->inviteToken();
        $items = $this->as('sana')->getApi('/invitations')->assertOk()->json('items');
        foreach ($items as $item) {
            $this->assertArrayNotHasKey('inviteUrl', $item);
        }
    }

    public function test_link_preview_shows_who_it_is_for(): void
    {
        $token = $this->inviteToken();
        $this->getApi('/auth/invitation?token='.urlencode($token))->assertOk()
            ->assertJsonPath('email', 'new.hire@legacypixels.test')->assertJsonPath('role', 'EMPLOYEE')->assertJsonPath('displayName', 'New Hire');
    }

    public function test_accepting_sets_the_password_activates_and_signs_in(): void
    {
        $token = $this->inviteToken();
        $r = $this->postApi('/auth/accept-invitation', ['token' => $token, 'password' => 'a long enough password', 'displayName' => 'Maha Javed'])->assertOk();
        $r->assertCookie(config('portal.session.cookie'))->assertJsonPath('employee.displayName', 'Maha Javed');

        $user = User::query()->withoutGlobalScopes()->where('email', 'new.hire@legacypixels.test')->firstOrFail();
        $this->assertSame('ACTIVE', $user->status);
        $this->assertSame('ACTIVE', Employee::query()->withoutGlobalScopes()->where('user_id', $user->id)->value('employment_status'));
        $this->assertSame('ACCEPTED', Invitation::query()->withoutGlobalScopes()->where('email', 'new.hire@legacypixels.test')->value('status'));
        $this->assertTrue(AuditEvent::query()->withoutGlobalScopes()->where('action', 'invitation.accept')->exists());

        // The new password works for later sign-ins.
        $this->postApi('/auth/password-login', ['email' => 'new.hire@legacypixels.test', 'password' => 'a long enough password'])->assertOk();
    }

    public function test_links_are_single_use(): void
    {
        $token = $this->inviteToken();
        $this->postApi('/auth/accept-invitation', ['token' => $token, 'password' => 'a long enough password'])->assertOk();
        $this->assertApiError($this->postApi('/auth/accept-invitation', ['token' => $token, 'password' => 'another long password']), 409, 'INVALID_TRANSITION');
        $this->assertApiError($this->getApi('/auth/invitation?token='.urlencode($token)), 409, 'INVALID_TRANSITION');
    }

    public function test_expired_revoked_and_unknown_links_fail(): void
    {
        $expired = $this->inviteToken('late@legacypixels.test');
        Invitation::query()->withoutGlobalScopes()->where('email', 'late@legacypixels.test')->update(['expires_at' => now()->subMinute()]);
        $this->assertApiError($this->postApi('/auth/accept-invitation', ['token' => $expired, 'password' => 'a long enough password']), 409, 'INVALID_TRANSITION');

        $revoked = $this->inviteToken('gone@legacypixels.test');
        $id = Invitation::query()->withoutGlobalScopes()->where('email', 'gone@legacypixels.test')->value('id');
        $this->as('sana')->postApi("/invitations/$id/revoke", [])->assertOk();
        $this->assertApiError($this->postApi('/auth/accept-invitation', ['token' => $revoked, 'password' => 'a long enough password']), 409, 'INVALID_TRANSITION');

        $this->assertApiError($this->postApi('/auth/accept-invitation', ['token' => 'not-a-real-token', 'password' => 'a long enough password']), 409, 'INVALID_TRANSITION');
    }

    public function test_short_passwords_are_rejected_without_using_the_link(): void
    {
        $token = $this->inviteToken();
        $this->assertApiError($this->postApi('/auth/accept-invitation', ['token' => $token, 'password' => 'short']), 400, 'VALIDATION_ERROR');
        $this->getApi('/auth/invitation?token='.urlencode($token))->assertOk();
    }

    public function test_disabled_password_login_hides_the_endpoints(): void
    {
        $token = $this->inviteToken();
        config(['portal.password_login' => false]);
        $this->assertApiError($this->getApi('/auth/invitation?token='.urlencode($token)), 404, 'NOT_FOUND');
        $this->assertApiError($this->postApi('/auth/accept-invitation', ['token' => $token, 'password' => 'a long enough password']), 404, 'NOT_FOUND');
    }
}
