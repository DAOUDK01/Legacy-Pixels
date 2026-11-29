<?php

namespace App\Http\Controllers\V1\Work;

use App\Domain\Work\Presenter;
use App\Domain\Work\ProjectService;
use App\Domain\Work\WorkAccess;
use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Support\Api;
use App\Support\Authz;
use App\Support\Versioning;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Projects (specification section 5): list, creation, workspace, settings and lifecycle transitions.
 * Visibility comes from Authz::visibleProjectIds(); management needs organization scope or being the
 * manager of the project.
 */
class ProjectController extends Controller
{
    private const FIELDS = [
        'name' => 'nullable|string|max:255',
        'brief' => 'nullable|string|max:20000',
        'externalReference' => 'nullable|string|max:255',
        'managerId' => 'nullable|string|max:64',
        'plannedStart' => 'nullable|date_format:Y-m-d',
        'plannedEnd' => 'nullable|date_format:Y-m-d',
        'memberIds' => 'nullable|array|max:500',
        'memberIds.*' => 'string|max:64',
    ];

    public function index(Request $request): JsonResponse
    {
        Authz::require('project.read');
        $visible = Authz::visibleProjectIds();
        $query = Project::query()->when($visible !== 'all', fn ($q) => $q->whereIn('id', $visible));

        if ($state = $request->query('state')) {
            $query->where('state', (string) $state);
        }
        if ($managerId = $request->query('managerId')) {
            WorkAccess::isUuid($managerId) ? $query->where('manager_id', $managerId) : $query->whereRaw('1 = 0');
        }
        $search = trim((string) $request->query('q', ''));
        if ($search !== '') {
            $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($search)).'%';
            $query->where(fn ($q) => $q->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("LOWER(code) LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("LOWER(COALESCE(external_reference, '')) LIKE ? ESCAPE '!'", [$like]));
        }

        // Keyset page ordered by the unique project code; rows are presented in bulk afterwards.
        $page = [];
        $response = Api::page($query, $request, 'code', 'asc', function (Project $project) use (&$page) {
            $page[] = $project;

            return $project->id;
        });
        $payload = $response->getData(true);
        $payload['items'] = Presenter::projects($page);

        return $response->setData($payload);
    }

    public function store(Request $request): JsonResponse
    {
        $data = Api::input($request, ['code' => 'nullable|string|max:64'] + self::FIELDS);
        $project = DB::transaction(fn () => ProjectService::create($data));

        return response()->json($project->toApi(), 201);
    }

    public function show(string $id): JsonResponse
    {
        return response()->json(Presenter::projectDetail(WorkAccess::project($id)));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $data = Api::input($request, self::FIELDS);
        $project = DB::transaction(fn () => ProjectService::update($id, $data, Versioning::ifMatch($request)));

        return response()->json($project->toApi());
    }

    /** DELETE /projects/{id} {reason?} — soft delete; the project's tasks go with it. */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $data = Api::input($request, ['reason' => 'nullable|string|max:2000']);
        $reason = trim((string) ($data['reason'] ?? ''));
        DB::transaction(fn () => ProjectService::delete($id, $reason !== '' ? $reason : null, Versioning::ifMatch($request)));

        return response()->json(['ok' => true]);
    }

    public function transition(Request $request, string $id): JsonResponse
    {
        $data = Api::input($request, ['action' => 'nullable|string|max:40', 'reason' => 'nullable|string|max:2000']);
        $project = DB::transaction(fn () => ProjectService::transition($id, (string) ($data['action'] ?? ''), trim((string) ($data['reason'] ?? '')), Versioning::ifMatch($request)));

        return response()->json($project->toApi());
    }
}
