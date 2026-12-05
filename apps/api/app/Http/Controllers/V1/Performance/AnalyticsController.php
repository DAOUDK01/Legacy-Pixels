<?php

namespace App\Http\Controllers\V1\Performance;

use App\Domain\Performance\Analytics;
use App\Http\Controllers\Controller;
use App\Support\Authz;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Owner analytics (organization-wide performance per employee). Requires `analytics.read`, which the
 * owner holds and may grant to others as an explicit capability. Read-only.
 */
class AnalyticsController extends Controller
{
    public function overview(Request $request): JsonResponse
    {
        Authz::require('analytics.read', 'Analytics are available to the owner and people they grant access to.');

        return response()->json((new Analytics)->overview(Analytics::period($request->query())));
    }

    public function employee(Request $request, string $id): JsonResponse
    {
        Authz::require('analytics.read', 'Analytics are available to the owner and people they grant access to.');

        return response()->json((new Analytics)->employee($id, Analytics::period($request->query())));
    }
}
