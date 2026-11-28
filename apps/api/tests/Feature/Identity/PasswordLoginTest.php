<?php

namespace Tests\Feature\Identity;

use App\Models\AuditEvent;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Email + password sign-in (used where no identity provider is configured). */
class PasswordLoginTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['portal.password_login' => true]);
        User::query()->withoutGlobalScopes()->whereKey($this->usr('ali'))->update(['password' => Hash::make('correct horse battery staple')]);
    }

    public function test_correct_password_signs_in(): void
    {
        $r = $this->postApi('/auth/password-login', ['email' => 'ALI@legacypixels.test', 'password' => 'correct horse battery staple'])->assertOk();
        $r->assertJsonPath('employee.displayName', 'Ali Hassan')->assertCookie(config('portal.session.cookie'));
        $r->assertJsonMissingPath('user.password');
    }

    public function test_wrong_password_and_unknown_email_get_the_same_error(): void
    {
        $a = $this->postApi('/auth/password-login', ['email' => 'ali@legacypixels.test', 'password' => 'nope']);
        $b = $this->postApi('/auth/password-login', ['email' => 'nobody@legacypixels.test', 'password' => 'nope']);
        $this->assertApiError($a, 401, 'AUTH_REQUIRED');
        $this->assertApiError($b, 401, 'AUTH_REQUIRED');
        $this->assertSame($a->json('message'), $b->json('message'));
        $this->assertTrue(AuditEvent::query()->where('action', 'auth.login')->where('actor_id', $this->usr('ali'))->where('result', 'DENIED')->exists());
    }

    public function test_repeated_failures_lock_the_account(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postApi('/auth/password-login', ['email' => 'ali@legacypixels.test', 'password' => 'wrong']);
        }
        $locked = $this->postApi('/auth/password-login', ['email' => 'ali@legacypixels.test', 'password' => 'correct horse battery staple']);
        $this->assertApiError($locked, 429, 'RATE_LIMITED');
    }

    public function test_suspended_accounts_cannot_sign_in_even_with_the_right_password(): void
    {
        User::query()->withoutGlobalScopes()->whereKey($this->usr('kamran'))->update(['password' => Hash::make('kamran-password-123')]);
        $this->assertApiError($this->postApi('/auth/password-login', ['email' => 'kamran@legacypixels.test', 'password' => 'kamran-password-123']), 403, 'FORBIDDEN');
    }

    public function test_disabled_password_login_is_not_found(): void
    {
        config(['portal.password_login' => false]);
        $this->assertApiError($this->postApi('/auth/password-login', ['email' => 'ali@legacypixels.test', 'password' => 'correct horse battery staple']), 404, 'NOT_FOUND');
    }

    public function test_change_password_requires_the_current_one(): void
    {
        $this->as('ali');
        $this->assertApiError($this->postApi('/auth/password', ['currentPassword' => 'bad', 'newPassword' => 'a-brand-new-password']), 400, 'VALIDATION_ERROR');
        $this->postApi('/auth/password', ['currentPassword' => 'correct horse battery staple', 'newPassword' => 'a-brand-new-password'])->assertOk();
        $this->assertTrue(Hash::check('a-brand-new-password', User::query()->withoutGlobalScopes()->find($this->usr('ali'))->password));
    }

    public function test_seed_demo_command_sets_hashes_from_a_file(): void
    {
        $path = storage_path('app/test-demo-accounts.json');
        file_put_contents($path, json_encode(['zara@legacypixels.test' => Hash::make('zara-demo-password'), 'ali@legacypixels.test' => 'plain-text-not-allowed']));
        Artisan::call('portal:seed-demo', ['--passwords' => $path]);
        $this->assertFileDoesNotExist($path);
        $this->assertTrue(Hash::check('zara-demo-password', User::query()->withoutGlobalScopes()->find($this->usr('zara'))->password));
        $this->assertTrue(Hash::check('correct horse battery staple', User::query()->withoutGlobalScopes()->find($this->usr('ali'))->password));
    }
}
