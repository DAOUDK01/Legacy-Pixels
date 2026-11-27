<?php

namespace App\Http\Controllers\V1\Performance;

use App\Domain\Performance\ScoreReview;
use App\Domain\Performance\ScoreSnapshots;
use App\Http\Controllers\Controller;
use App\Models\ScoreDispute;
use App\Models\ScoreSnapshot;
use App\Support\Api;
use App\Support\Authz;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Score disputes (specification section 13): the queue and the resolver's decision. */
class DisputeController extends Controller
{
    public function __construct(private readonly ScoreReview $review) {}

    /** GET /disputes?status=open|OPEN|UNDER_REVIEW|UPHELD|REJECTED */
    public function index(Request $request): JsonResponse
    {
        Authz::require('score.read');
        $query = Authz::scopeToEmployees(ScoreDispute::query(), 'score.read');
        $status = $request->query('status');
        if ($status === 'open') {
            $query->whereIn('status', ScoreSnapshots::OPEN_DISPUTE);
        } elseif (is_string($status) && $status !== '') {
            $query->where('status', $status);
        }
        $disputes = $query->orderByDesc('created_at')->orderByDesc('id')->get();
        $snapshots = ScoreSnapshot::query()->whereIn('id', $disputes->pluck('snapshot_id')->unique())->get()->keyBy('id');

        return response()->json([
            'items' => $disputes->map(function (ScoreDispute $d) use ($snapshots) {
                $snapshot = $snapshots->get($d->snapshot_id);

                return Api::compact($d->toApi() + [
                    'periodStart' => $snapshot?->period_start?->toDateString(),
                    'periodEnd' => $snapshot?->period_end?->toDateString(),
                ]);
            })->values()->all(),
        ]);
    }

    /** POST /disputes/{id}/decision { status: UNDER_REVIEW | UPHELD | REJECTED, resolution } */
    public function decide(Request $request, string $id): JsonResponse
    {
        Authz::require('score.dispute.resolve');
        ScoreReview::decidableDispute($id); // 404, own dispute (403), already resolved (409)

        $data = Api::input($request, ['status' => 'nullable', 'resolution' => 'nullable']);
        $status = $data['status'] ?? null;
        $resolution = is_scalar($data['resolution'] ?? null) ? trim((string) $data['resolution']) : '';
        if (! in_array($status, ScoreReview::DECISIONS, true)) {
            Api::validation(['status' => 'Choose under review, upheld or rejected.']);
        }
        if ($status !== 'UNDER_REVIEW' && mb_strlen($resolution) < 5) {
            Api::validation(['resolution' => 'Record the outcome and evidence considered.']);
        }
        if (mb_strlen($resolution) > 2000) {
            Api::validation(['resolution' => 'Keep the resolution under 2000 characters.']);
        }

        return response()->json($this->review->decide($id, $status, $resolution)->toApi());
    }
}
