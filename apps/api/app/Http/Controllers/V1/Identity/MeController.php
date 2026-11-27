<?php

namespace App\Http\Controllers\V1\Identity;

use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\LeaveType;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Task;
use App\Models\Team;
use App\Support\Api;
use App\Support\Authz;
use App\Support\Ctx;
use App\Support\Me;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Current user, picker data and global search — all limited to what the caller may see. */
class MeController extends Controller
{
    public function me(): JsonResponse
    {
        return response()->json(Me::dto());
    }

    public function permissions(): JsonResponse
    {
        $ctx = Ctx::get();

        return response()->json(['roles' => $ctx->roles, 'permissions' => $ctx->permissions]);
    }

    /** Picker data, filtered to what the caller may see. */
    public function lookups(): JsonResponse
    {
        $visibleEmployees = Authz::visibleEmployees('employee.read');
        $projectIds = Authz::visibleProjectIds();

        $projects = Project::query()->when($projectIds !== 'all', fn ($q) => $q->whereIn('id', $projectIds))->orderBy('code')->get();
        $today = now()->toDateString();
        $projectMemberIds = ProjectMember::query()->whereIn('project_id', $projects->pluck('id'))
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $today))->pluck('employee_id')->unique()->all();

        $employees = Employee::query()->orderBy('employee_code')->get()
            ->filter(fn (Employee $e) => $visibleEmployees === 'all' || in_array($e->id, $visibleEmployees, true) || in_array($e->id, $projectMemberIds, true))
            ->map(fn (Employee $e) => array_filter([
                'id' => $e->id, 'displayName' => $e->display_name, 'title' => $e->title, 'teamId' => $e->team_id,
                'employmentStatus' => $e->employment_status, 'avatarColor' => $e->avatar_color, 'employeeCode' => $e->employee_code,
            ], static fn ($v) => $v !== null))->values();

        return response()->json([
            'employees' => $employees,
            'teams' => Team::query()->orderBy('name')->get()->map(fn (Team $t) => ['id' => $t->id, 'name' => $t->name])->values(),
            'projects' => $projects->map(fn (Project $p) => ['id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'state' => $p->state])->values(),
            'leaveTypes' => Api::list(LeaveType::query()->orderBy('name')->get()),
            'holidays' => Api::list(Holiday::query()->orderBy('date')->get()),
        ]);
    }

    /** Global search limited to visible objects (specification section 4). */
    public function search(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2) {
            return response()->json(['results' => []]);
        }
        $like = '%'.str_replace(['%', '_'], ['\%', '\_'], mb_strtolower($q)).'%';
        $results = [];

        $projectIds = Authz::visibleProjectIds();
        $projects = Project::query()->when($projectIds !== 'all', fn ($b) => $b->whereIn('id', $projectIds))
            ->where(fn ($b) => $b->whereRaw('LOWER(name) LIKE ?', [$like])->orWhereRaw('LOWER(code) LIKE ?', [$like]))->limit(8)->get();
        foreach ($projects as $p) {
            $results[] = ['type' => 'Project', 'id' => $p->id, 'title' => $p->name, 'subtitle' => $p->code, 'href' => "/projects/{$p->id}"];
        }

        $tasks = Authz::scopeToVisibleTasks(Task::query())->whereRaw('LOWER(title) LIKE ?', [$like])->limit(8)->get();
        $codes = Project::query()->whereIn('id', $tasks->pluck('project_id'))->pluck('code', 'id');
        foreach ($tasks as $t) {
            $results[] = ['type' => 'Task', 'id' => $t->id, 'title' => $t->title, 'subtitle' => $codes[$t->project_id] ?? '', 'href' => "/tasks/{$t->id}"];
        }

        $visible = Authz::visibleEmployees('employee.read');
        $people = Employee::query()->when($visible !== 'all', fn ($b) => $b->whereIn('id', $visible))
            ->where(fn ($b) => $b->whereRaw('LOWER(display_name) LIKE ?', [$like])->orWhereRaw('LOWER(employee_code) LIKE ?', [$like])->orWhereRaw('LOWER(title) LIKE ?', [$like]))
            ->limit(8)->get();
        foreach ($people as $e) {
            $results[] = ['type' => 'Person', 'id' => $e->id, 'title' => $e->display_name, 'subtitle' => "{$e->employee_code} · {$e->title}", 'href' => "/people/{$e->id}"];
        }

        if (Authz::can('asset.read:organization')) {
            $assets = Asset::query()->where(fn ($b) => $b->whereRaw('LOWER(asset_tag) LIKE ?', [$like])->orWhereRaw('LOWER(model) LIKE ?', [$like])->orWhereRaw('LOWER(serial) LIKE ?', [$like]))->limit(5)->get();
            foreach ($assets as $a) {
                $results[] = ['type' => 'Asset', 'id' => $a->id, 'title' => "{$a->asset_tag} {$a->model}", 'subtitle' => $a->state, 'href' => '/assets'];
            }
        }

        return response()->json(['results' => array_slice($results, 0, 20)]);
    }
}
