<?php

namespace App\Http\Controllers\V1\Performance;

use App\Domain\Performance\ScoreReview;
use App\Domain\Performance\ScoreSnapshots;
use App\Http\Controllers\Controller;
use App\Models\ScoreSnapshot;
use App\Support\Api;
use App\Support\Authz;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Productivity score snapshots (specification section 13). Employees see their own inputs, managers
 * their team, the owner everyone. Scores support coaching and review only — no route here creates or
 * changes pay.
 */
class ScoreController extends Controller
{
    public function __construct(private readonly ScoreReview $review) {}

    /** GET /scores?period=current|previous&employeeId= */
    public function index(Request $request): JsonResponse
    {
        Authz::require('score.read');
        $currentStart = ScoreSnapshots::currentPeriodStart();

        $query = Authz::scopeToEmployees(ScoreSnapshot::query(), 'score.read');
        $period = $request->query('period');
        if ($period === 'current') {
            $query->whereDate('period_start', '>=', $currentStart);
        } elseif ($period === 'previous') {
            $query->whereDate('period_start', '<', $currentStart);
        }
        $employeeId = $request->query('employeeId');
        if (is_string($employeeId) && $employeeId !== '') {
            Str::isUuid($employeeId) ? $query->where('employee_id', $employeeId) : $query->whereRaw('1 = 0');
        }

        // Newest period first, then the highest score; snapshots without a score go last.
        $items = $query->get()->sort(static function (ScoreSnapshot $a, ScoreSnapshot $b) {
            return [$b->period_start->toDateString(), $b->weighted_score ?? -1.0, $a->id]
                <=> [$a->period_start->toDateString(), $a->weighted_score ?? -1.0, $b->id];
        })->values();

        $scope = Authz::scopeOf('score.read');

        return response()->json([
            'items' => Api::list($items),
            'currentPeriodStart' => $currentStart,
            'scope' => in_array($scope, ['organization', 'team'], true) ? $scope : 'self',
        ]);
    }

    /** GET /scores/{id} — components, disputes, override and dispute-window information. */
    public function show(string $id): JsonResponse
    {
        return response()->json(ScoreReview::detail(ScoreReview::visibleSnapshot($id)));
    }

    /** POST /scores/{id}/disputes { component?, reason } */
    public function dispute(Request $request, string $id): JsonResponse
    {
        $snapshot = ScoreReview::visibleSnapshot($id);
        $detail = ScoreReview::detail($snapshot);
        if (! $detail['canDispute']) {
            Api::policyBlocked($detail['disputeBlockedReason'] ?? 'Dispute not allowed.');
        }

        $data = Api::input($request, ['reason' => 'nullable', 'component' => 'nullable']);
        $reason = is_scalar($data['reason'] ?? null) ? trim((string) $data['reason']) : '';
        $component = $data['component'] ?? null;
        $errors = [];
        if (mb_strlen($reason) < 10) {
            $errors['reason'] = 'Describe what looks wrong (at least 10 characters).';
        } elseif (mb_strlen($reason) > 2000) {
            $errors['reason'] = 'Keep the description under 2000 characters.';
        }
        if ($component !== null && $component !== '' && ! in_array($component, ScoreReview::COMPONENTS, true)) {
            $errors['component'] = 'Unknown component.';
        }
        if ($errors) {
            Api::validation($errors);
        }

        $dispute = $this->review->raiseDispute($snapshot->id, $component ?: null, $reason);

        return response()->json($dispute->toApi(), 201);
    }

    /** POST /scores/{id}/override { score, reason, evidence } — owner only, never on their own score. */
    public function override(Request $request, string $id): JsonResponse
    {
        Authz::require('score.override');
        $snapshot = ScoreReview::visibleSnapshot($id);
        if (Authz::isSelf($snapshot->employee_id)) {
            Api::forbidden('You cannot override your own score.');
        }

        $data = Api::input($request, ['score' => 'nullable', 'reason' => 'nullable', 'evidence' => 'nullable']);
        $score = $data['score'] ?? null;
        $reason = is_scalar($data['reason'] ?? null) ? trim((string) $data['reason']) : '';
        $evidence = is_scalar($data['evidence'] ?? null) ? trim((string) $data['evidence']) : '';
        $errors = [];
        if (is_bool($score) || ! is_numeric($score) || (float) $score < 0 || (float) $score > 100) {
            $errors['score'] = 'Enter a score between 0 and 100.';
        }
        if (mb_strlen($reason) < 5) {
            $errors['reason'] = 'A reason is required.';
        }
        if (mb_strlen($evidence) < 3) {
            $errors['evidence'] = 'Reference the evidence for this override.';
        }
        if ($errors) {
            Api::validation($errors);
        }

        return response()->json(ScoreReview::detail($this->review->override($snapshot->id, (float) $score, $reason, $evidence)));
    }
}
