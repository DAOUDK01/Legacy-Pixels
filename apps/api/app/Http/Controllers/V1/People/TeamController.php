<?php

namespace App\Http\Controllers\V1\People;

use App\Domain\People\Directory;
use App\Domain\People\Teams;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\Team;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Authz;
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
