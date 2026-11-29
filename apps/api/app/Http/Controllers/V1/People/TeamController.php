<?php

namespace App\Http\Controllers\V1\People;

use App\Domain\People\AccessControl;
use App\Domain\People\Directory;
use App\Domain\People\Teams;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\Invitation;
use App\Models\RoleAssignment;
use App\Models\ShiftAssignment;
use App\Models\Team;
use App\Models\TeamMembership;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Authz;
use App\Support\Ctx;
use App\Support\Versioning;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Teams. A team's manager and its membership rows decide what a manager may see, so every change is
 * audited and membership history is kept.
 */
class TeamController extends Controller
{
    public function index(): JsonResponse
    {
        Authz::require('employee.read');
        $teams = Team::query()->orderBy('name')->get();
        $names = Directory::employeeNames($teams->pluck('manager_employee_id'));

        return response()->json(['items' => $teams->map(fn (Team $t) => Teams::dto($t, $names))->all()]);
    }

    public function store(Request $request): JsonResponse
    {
        Authz::require('team.manage');
        $data = Api::input($request, ['name' => 'nullable|string|max:120', 'managerEmployeeId' => 'nullable|string']);

        $team = DB::transaction(function () use ($data): Team {
            $name = trim((string) ($data['name'] ?? ''));
            if ($name === '') {
                Api::validation(['name' => 'Team name is required.']);
            }
            if ($this->nameTaken($name)) {
                Api::validation(['name' => 'A team with this name exists.']);
            }
            $manager = $this->manager($data['managerEmployeeId'] ?? null);
            $team = Team::query()->create(['name' => $name, 'manager_employee_id' => $manager?->id]);
            Audit::log('team.create', 'Team', $team->id, ['after' => ['name' => $name, 'managerEmployeeId' => $manager?->id]]);

            return $team;
        });

        return response()->json(Teams::dto($team->refresh()));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        Authz::require('team.manage');
        $data = Api::input($request, [
            'name' => 'nullable|string|max:120',
            'managerEmployeeId' => 'nullable|string',
            'memberIds' => 'nullable|array',
            'memberIds.*' => 'string',
        ]);
        $body = $request->json()->all();

        $team = DB::transaction(function () use ($request, $id, $data, $body): Team {
            $team = Team::query()->lockForUpdate()->find($id);
            if ($team === null) {
                Api::notFound('Team not found.');
            }
            Versioning::check($request, $team);
            $before = ['name' => $team->name, 'managerEmployeeId' => $team->manager_employee_id, 'memberIds' => $team->memberIds()];

            if (array_key_exists('name', $body)) {
                $name = trim((string) ($data['name'] ?? ''));
                if ($name === '') {
                    Api::validation(['name' => 'Team name is required.']);
                }
                if ($this->nameTaken($name, $team->id)) {
                    Api::validation(['name' => 'A team with this name exists.']);
                }
                $team->name = $name;
            }
            if (array_key_exists('managerEmployeeId', $body)) {
                $team->manager_employee_id = $this->manager($data['managerEmployeeId'] ?? null)?->id;
            }
            $membership = null;
            if (is_array($data['memberIds'] ?? null)) {
                $wanted = array_values(array_unique($data['memberIds']));
                $known = Employee::query()->whereIn('id', $wanted)->pluck('employment_status', 'id');
                if (count($known) !== count($wanted)) {
                    Api::validation(['memberIds' => 'Choose employees of this organization.']);
                }
                $added = array_diff($wanted, $before['memberIds']);
                foreach ($added as $employeeId) {
                    if ($known[$employeeId] === 'OFFBOARDED') {
                        Api::validation(['memberIds' => "Offboarded employees can't be added to a team."]);
                    }
                }
                $membership = Teams::syncMembers($team, $wanted);
            }
            Versioning::bump($team);
            $team->save();

            Audit::log('team.update', 'Team', $team->id, [
                'before' => $before,
                'after' => ['name' => $team->name, 'managerEmployeeId' => $team->manager_employee_id, 'memberIds' => $team->memberIds()] + ($membership ?? []),
            ]);

            return $team;
        });

        return response()->json(Teams::dto($team->refresh()));
    }

    /**
     * DELETE /teams/{id} {reason?} — soft delete. Members move to no team (their primary team is cleared
     * and memberships end), team-scoped role assignments and the team's shift assignments end, and the
     * team's manager loses the visibility it gave. History keeps resolving the team by id.
     */
    public function destroy(Request $request, string $id): JsonResponse
    {
        Authz::require('team.manage');
        $data = Api::input($request, ['reason' => 'nullable|string|max:1000']);
        $reason = trim((string) ($data['reason'] ?? ''));

        DB::transaction(function () use ($request, $id, $reason): void {
            $team = Team::query()->lockForUpdate()->find($id);
            if ($team === null) {
                Api::notFound('Team not found.');
            }
            Versioning::check($request, $team);
            $today = now()->toDateString();
            $yesterday = now()->subDay()->toDateString();
            $memberIds = $team->memberIds();

            $membershipsEnded = TeamMembership::query()->where('team_id', $team->id)
                ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $today))
                ->update(['effective_to' => $yesterday, 'updated_at' => now()]);
            $moved = Employee::query()->where('team_id', $team->id)->lockForUpdate()->get();
            foreach ($moved as $employee) {
                $employee->team_id = null;
                Versioning::bump($employee);
                $employee->save();
            }
            $rolesEnded = 0;
            RoleAssignment::query()->where('scope_type', 'team')->where('scope_id', $team->id)
                ->where(fn ($q) => $q->whereNull('valid_to')->orWhereDate('valid_to', '>=', $today))
                ->lockForUpdate()->get()
                ->each(function (RoleAssignment $assignment) use (&$rolesEnded): void {
                    AccessControl::endNow($assignment);
                    $rolesEnded++;
                });
            // Future team shift assignments are removed; current ones end yesterday (past days keep their schedule).
            ShiftAssignment::query()->where('team_id', $team->id)->whereDate('effective_from', '>', $today)->delete();
            $shiftsEnded = ShiftAssignment::query()->where('team_id', $team->id)
                ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $today))
                ->update(['effective_to' => $yesterday, 'updated_at' => now()]);
            Invitation::query()->where('team_id', $team->id)->where('status', 'PENDING')->update(['team_id' => null, 'updated_at' => now()]);

            $team->delete();
            Audit::log('team.delete', 'Team', $team->id, [
                'reason' => $reason !== '' ? $reason : null,
                'before' => ['name' => $team->name, 'managerEmployeeId' => $team->manager_employee_id, 'memberIds' => $memberIds],
                'after' => [
                    'deleted' => true, 'membershipsEnded' => $membershipsEnded, 'employeesMoved' => $moved->count(),
                    'roleAssignmentsEnded' => $rolesEnded, 'shiftAssignmentsEnded' => $shiftsEnded,
                ],
            ]);
            // Visibility derived from team management was memoized for this request.
            Ctx::get()->memo = [];
        });

        return response()->json(['ok' => true]);
    }

    private function nameTaken(string $name, ?string $exceptId = null): bool
    {
        return Team::query()->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->when($exceptId !== null, fn ($q) => $q->where('id', '!=', $exceptId))->exists();
    }

    /** The portal sends an empty string for "no manager". */
    private function manager(?string $employeeId): ?Employee
    {
        if ($employeeId === null || $employeeId === '') {
            return null;
        }
        $manager = Employee::query()->find($employeeId);
        if ($manager === null || $manager->employment_status === 'OFFBOARDED') {
            Api::validation(['managerEmployeeId' => 'Choose an active employee.']);
        }

        return $manager;
    }
}
