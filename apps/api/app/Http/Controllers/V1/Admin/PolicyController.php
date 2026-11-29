<?php

namespace App\Http\Controllers\V1\Admin;

use App\Domain\Admin\Lookup;
use App\Domain\Admin\Policies;
use App\Http\Controllers\Controller;
use App\Models\PolicyVersion;
use App\Support\Api;
use App\Support\Authz;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Versioned policies (specification sections 15, 28): draft -> submit -> owner approval. Sensitive
 * changes come back with an impact preview; approval records the rationale and effective date and
 * supersedes the previous approved version of the type.
 */
class PolicyController extends Controller
{
    public function index(): JsonResponse
    {
        Authz::require('policy.read');
        $names = Lookup::employeeNames();
        $items = PolicyVersion::query()->orderBy('type')->orderByDesc('version')->get()
            ->map(static fn (PolicyVersion $p) => Policies::dto($p, $names))->all();

        return response()->json(['items' => $items]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->requireDrafter("You can't draft policies.");
        $data = Api::input($request, [
            'type' => ['required', 'string', Rule::in(Policies::TYPES)],
            'title' => 'required|string|max:200',
            'summary' => 'required|string|max:4000',
            'config' => 'nullable|array',
            'effectiveFrom' => 'required|date_format:Y-m-d',
        ], [
            'type.required' => 'Choose a policy type.',
            'type.string' => 'Choose a policy type.',
            'type.in' => 'Choose a policy type.',
            'title.required' => 'Title is required.',
            'summary.required' => 'Summary is required.',
            'effectiveFrom.required' => 'Effective date is required.',
            'effectiveFrom.date_format' => 'Use a date like 2026-01-31.',
        ]);

        $config = $data['config'] ?? null;
        if (is_array($config)) {
            // Blank inputs arrive as null (empty strings are normalized); a setting may legitimately be empty text.
            $config = array_map(static fn ($v) => $v === null ? '' : $v, $config);
        }
        if ($errors = Policies::configErrors($config)) {
            Api::validation($errors);
        }

        $policy = Policies::draft([
            'type' => $data['type'],
            'title' => trim($data['title']),
            'summary' => trim($data['summary']),
            'config' => $config,
            'effectiveFrom' => $data['effectiveFrom'],
        ]);

        return response()->json(Policies::dto($policy));
    }

    /**
     * PATCH /policies/{id} — edit a DRAFT version's title, summary, config or effective date. Submitted
     * and approved versions are immutable (an approved policy changes through a new version).
     */
    public function update(Request $request, string $id): JsonResponse
    {
        $this->requireDrafter("You can't edit policies.");
        $data = Api::input($request, [
            'title' => 'sometimes|required|string|max:200',
            'summary' => 'sometimes|required|string|max:4000',
            'config' => 'nullable|array',
            'effectiveFrom' => 'sometimes|required|date_format:Y-m-d',
        ], [
            'title.required' => 'Title is required.',
            'summary.required' => 'Summary is required.',
            'effectiveFrom.required' => 'Effective date is required.',
            'effectiveFrom.date_format' => 'Use a date like 2026-01-31.',
        ]);
        if ($request->json()->all() === []) {
            Api::validation([], 'No changes were provided.');
        }
        $changes = [];
        if (array_key_exists('title', $data)) {
            $changes['title'] = trim($data['title']);
        }
        if (array_key_exists('summary', $data)) {
            $changes['summary'] = trim($data['summary']);
        }
        if (array_key_exists('effectiveFrom', $data)) {
            $changes['effectiveFrom'] = $data['effectiveFrom'];
        }
        if (array_key_exists('config', $data)) {
            $config = is_array($data['config']) ? array_map(static fn ($v) => $v === null ? '' : $v, $data['config']) : [];
            if ($errors = Policies::configErrors($config)) {
                Api::validation($errors);
            }
            $changes['config'] = $config;
        }
        foreach (['title', 'summary'] as $key) {
            if (array_key_exists($key, $changes) && $changes[$key] === '') {
                Api::validation([$key => ucfirst($key).' is required.']);
            }
        }

        return response()->json(Policies::dto(Policies::update($id, $changes), Lookup::employeeNames()));
    }

    /**
     * DELETE /policies/{id} {reason?} — soft-delete a DRAFT or PENDING_APPROVAL version. Approved and
     * superseded versions are history: they are replaced by approving a new version, never deleted.
     */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $this->requireDrafter("You can't delete policies.");
        $data = Api::input($request, ['reason' => 'nullable|string|max:1000']);
        $reason = trim((string) ($data['reason'] ?? ''));
        Policies::delete($id, $reason !== '' ? $reason : null);

        return response()->json(['ok' => true]);
    }

    public function submit(Request $request, string $id): JsonResponse
    {
        $this->requireDrafter("You can't submit policies.");
        Api::input($request, []);
        $policy = Policies::submit($id);

        return response()->json($policy->toApi());
    }

    /** Owner only. The rationale is mandatory; the effective date may be confirmed or changed at approval. */
    public function approve(Request $request, string $id): JsonResponse
    {
        Authz::require('policy.approve');
        $policy = (Lookup::uuid($id) ? PolicyVersion::query()->find($id) : null) ?? Api::notFound('Policy not found.');
        if (! in_array($policy->status, ['PENDING_APPROVAL', 'DRAFT'], true)) {
            Api::invalidTransition("This policy version can't be approved.");
        }
        $data = Api::input($request, [
            'reason' => 'nullable|string|max:2000',
            'effectiveFrom' => 'nullable|date_format:Y-m-d',
        ], ['effectiveFrom.date_format' => 'Use a date like 2026-01-31.']);
        $reason = trim((string) ($data['reason'] ?? ''));
        if (mb_strlen($reason) < 3) {
            Api::validation(['reason' => 'Record the approval rationale.']);
        }

        $policy = Policies::approve($id, $reason, $data['effectiveFrom'] ?? null);

        return response()->json(Policies::dto($policy));
    }

    private function requireDrafter(string $message): void
    {
        if (! Authz::can('policy.draft') && ! Authz::can('policy.approve')) {
            Api::forbidden($message);
        }
    }
}
