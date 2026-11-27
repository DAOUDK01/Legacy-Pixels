<?php

namespace App\Http\Controllers\V1\Admin;

use App\Domain\Admin\Lookup;
use App\Domain\Admin\MediaHealth;
use App\Domain\Admin\ReleaseChecklist;
use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Support\Api;
use App\Support\Authz;
use Illuminate\Http\JsonResponse;

/** Operational health for administrators: storage, agent fleet and release readiness (sections 15, 19, 29, 30). */
class HealthController extends Controller
{
    public function mediaHealth(): JsonResponse
    {
        if (! Authz::can('media.health.read') && ! Authz::can('admin.settings')) {
            Api::forbidden('Media health is visible to administrators.');
        }

        return response()->json(MediaHealth::dto());
    }

    /** Agent versions in the field and the device inventory. Credential material is never serialized. */
    public function agentVersions(): JsonResponse
    {
        Authz::require('device.read');
        $devices = Device::query()->orderBy('hostname')->orderBy('id')->get();
        $names = Lookup::employeeNames();
        $latest = (string) config('portal.agent.latest_version');

        $versions = $latest !== '' ? [$latest => ['version' => $latest, 'active' => 0, 'pending' => 0, 'revoked' => 0]] : [];
        foreach ($devices as $device) {
            $version = (string) $device->agent_version;
            $versions[$version] ??= ['version' => $version, 'active' => 0, 'pending' => 0, 'revoked' => 0];
            $bucket = match ($device->status) {
                'ACTIVE' => 'active',
                'PENDING' => 'pending',
                default => 'revoked',
            };
            $versions[$version][$bucket]++;
        }
        $versions = array_values($versions);
        usort($versions, static fn (array $a, array $b) => version_compare($b['version'], $a['version']));

        return response()->json([
            'latestVersion' => $latest,
            'versions' => $versions,
            'devices' => $devices->map(static fn (Device $d) => array_filter([
                'id' => $d->id,
                'employeeId' => $d->employee_id,
                'employeeName' => $names[$d->employee_id] ?? 'Unknown',
                'hostname' => $d->hostname,
                'agentVersion' => (string) $d->agent_version,
                'status' => $d->status,
                'lastSeen' => Api::ts($d->last_seen),
            ], static fn ($v) => $v !== null))->all(),
        ]);
    }

    public function releaseChecklist(): JsonResponse
    {
        Authz::require('admin.settings', 'Administration access required.');

        return response()->json(ReleaseChecklist::build());
    }
}
