<?php

namespace App\Support;

use App\Models\AuthSession;
use App\Models\Device;
use App\Models\Employee;
use App\Models\Organization;
use App\Models\User;

/**
 * Per-request security context: who is calling, for which organization, with which permissions.
 * Populated by the AuthenticateSession / AuthenticateDevice middleware and reset on every request.
 */
final class Ctx
{
    public ?User $user = null;

    public ?Employee $employee = null;

    public ?Organization $org = null;

    public ?AuthSession $session = null;

    /** Device principal for agent ingestion routes (never has portal permissions). */
    public ?Device $device = null;

    /** @var list<string> */
    public array $roles = [];

    /** @var list<string> "action.resource:scope" */
    public array $permissions = [];

    public string $requestId = '';

    /** Per-request memo for derived authorization sets (visible employees/projects). */
    public array $memo = [];

    /** Organization override for console commands, jobs and seeders. */
    private ?string $forcedOrgId = null;

    public static function get(): self
    {
        return app(self::class);
    }

    public function reset(): void
    {
        $this->user = null;
        $this->employee = null;
        $this->org = null;
        $this->session = null;
        $this->device = null;
        $this->roles = [];
        $this->permissions = [];
        $this->memo = [];
        $this->forcedOrgId = null;
    }

    /** Authenticate the context as a user (used by the session middleware and by tests/jobs). */
    public function actAs(User $user, ?AuthSession $session = null): void
    {
        $this->user = $user;
        $this->session = $session;
        $this->device = null;
        $this->memo = [];
        $this->org = Organization::query()->find($user->organization_id);
        $this->forcedOrgId = $user->organization_id;
        $this->employee = Employee::query()->where('user_id', $user->id)->first();
        $this->roles = Authz::rolesForUser($user);
        $this->permissions = Authz::permissionsFor($user, $this->roles);
    }

    public static function user(): ?User
    {
        return self::get()->user;
    }

    public static function userId(): ?string
    {
        return self::get()->user?->id;
    }

    public static function employee(): ?Employee
    {
        return self::get()->employee;
    }

    /** Employee id of the caller, or null for users without an employee record (e.g. external auditor). */
    public static function employeeId(): ?string
    {
        return self::get()->employee?->id;
    }

    public static function org(): ?Organization
    {
        $ctx = self::get();
        if ($ctx->org === null && $ctx->forcedOrgId !== null) {
            $ctx->org = Organization::query()->find($ctx->forcedOrgId);
        }

        return $ctx->org;
    }

    public static function orgId(): ?string
    {
        $ctx = self::get();

        return $ctx->org?->id ?? $ctx->forcedOrgId;
    }

    public static function timezone(): string
    {
        return self::org()?->timezone ?? 'Asia/Karachi';
    }

    public static function requestId(): string
    {
        return self::get()->requestId;
    }

    /** Run a callback scoped to an organization (jobs, commands, seeders, tests). */
    public static function forOrganization(Organization|string $org, callable $callback): mixed
    {
        $ctx = self::get();
        [$prevOrg, $prevForced] = [$ctx->org, $ctx->forcedOrgId];
        $ctx->org = $org instanceof Organization ? $org : null;
        $ctx->forcedOrgId = $org instanceof Organization ? $org->id : $org;
        try {
            return $callback();
        } finally {
            $ctx->org = $prevOrg;
            $ctx->forcedOrgId = $prevForced;
        }
    }

    public static function setOrganization(Organization|string|null $org): void
    {
        $ctx = self::get();
        $ctx->org = $org instanceof Organization ? $org : null;
        $ctx->forcedOrgId = $org instanceof Organization ? $org->id : $org;
    }
}
