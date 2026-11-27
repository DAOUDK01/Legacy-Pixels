<?php

namespace Tests;

use App\Models\AuthSession;
use App\Models\User;
use App\Support\Ctx;
use App\Support\Sessions;
use Database\Seeders\Demo;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Testing\TestResponse;

/**
 * Base test case. The demo organization (database/seeders/DemoSeeder.php) is seeded once per test
 * process; every test then runs inside a transaction that is rolled back, so tests can freely mutate
 * the demo data.
 *
 *   $this->as('ali')->getApi('/tasks?mine=1')->assertOk();
 *   $this->as('zara')->postApi("/submissions/{$id}/reviews", [...], $this->ifMatch(4));
 *
 * Personas: ayesha (owner), bilal (admin), sana (HR), omar (payroll), hamza (manager),
 * zara (reviewer), ali / fatima / usman / hira (employees), nadia (auditor), kamran (suspended).
 */
abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    /** Seed the demo dataset once, before the per-test transaction. */
    protected bool $seed = true;

    protected string $seeder = DemoSeeder::class;

    protected ?AuthSession $authSession = null;

    protected function setUp(): void
    {
        parent::setUp();
        Ctx::get()->reset();
    }

    /** Sign in as a demo persona (real session cookie + CSRF token, exercised through the middleware). */
    protected function as(string $persona): static
    {
        $user = User::query()->withoutGlobalScopes()->findOrFail(Demo::usr($persona));
        [$session, $token, $csrf] = Sessions::start($user, request());
        $this->authSession = $session;
        $this->withCredentials(); // JSON test requests only send cookies when credentials are enabled
        $this->withUnencryptedCookies([
            config('portal.session.cookie') => $token,
            config('portal.session.csrf_cookie') => $csrf,
        ]);
        $this->withHeader('X-CSRF-Token', $csrf);

        return $this;
    }

    protected function asGuest(): static
    {
        $this->authSession = null;
        $this->withUnencryptedCookies([config('portal.session.cookie') => '', config('portal.session.csrf_cookie') => '']);
        $this->withHeader('X-CSRF-Token', '');

        return $this;
    }

    /** Make the current session's authentication older than the re-authentication window. */
    protected function expireReauth(int $minutesAgo = 30): static
    {
        $this->authSession?->forceFill(['auth_time' => now()->subMinutes($minutesAgo)])->save();

        return $this;
    }

    protected function reauthenticate(): static
    {
        $this->authSession?->forceFill(['auth_time' => now()])->save();

        return $this;
    }

    /* ------------------------------------------------------------ API helpers (paths are relative to /v1) */

    protected function api(string $method, string $uri, array $data = [], array $headers = []): TestResponse
    {
        return $this->json($method, '/v1'.$uri, $data, $headers);
    }

    protected function getApi(string $uri, array $headers = []): TestResponse
    {
        return $this->api('GET', $uri, [], $headers);
    }

    protected function postApi(string $uri, array $data = [], array $headers = []): TestResponse
    {
        return $this->api('POST', $uri, $data, $headers);
    }

    protected function patchApi(string $uri, array $data = [], array $headers = []): TestResponse
    {
        return $this->api('PATCH', $uri, $data, $headers);
    }

    protected function putApi(string $uri, array $data = [], array $headers = []): TestResponse
    {
        return $this->api('PUT', $uri, $data, $headers);
    }

    protected function deleteApi(string $uri, array $data = [], array $headers = []): TestResponse
    {
        return $this->api('DELETE', $uri, $data, $headers);
    }

    /** If-Match header for optimistic concurrency. */
    protected function ifMatch(int $version): array
    {
        return ['If-Match' => '"'.$version.'"'];
    }

    /** Deterministic demo id, e.g. $this->id('tsk-home'). */
    protected function id(string $key): string
    {
        return Demo::id($key);
    }

    protected function emp(string $persona): string
    {
        return Demo::emp($persona);
    }

    protected function usr(string $persona): string
    {
        return Demo::usr($persona);
    }

    /** Assert the specification's error envelope. */
    protected function assertApiError(TestResponse $response, int $status, string $code): TestResponse
    {
        $response->assertStatus($status);
        $response->assertJsonPath('code', $code);
        $response->assertJsonStructure(['code', 'message', 'requestId', 'retryable']);

        return $response;
    }
}
