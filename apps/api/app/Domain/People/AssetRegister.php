<?php

namespace App\Domain\People;

use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\AssetCase;
use App\Models\AssetEvent;
use App\Models\Employee;
use App\Models\User;
use App\Support\Api;
use App\Support\Authz;
use App\Support\Ctx;
use Illuminate\Support\Collection;

/**
 * Asset register and custody (specification section 15).
 * Available -> Assigned -> Return requested -> Returned -> Available, Maintenance or Retired.
 * An asset has at most one active custodian; loss or damage opens a review case and never touches payroll.
 */
final class AssetRegister
{
    public const CONDITIONS = ['NEW', 'GOOD', 'FAIR', 'DAMAGED'];

    /** Manual state changes allowed through POST /assets/{id}/state. */
    public const STATE_TRANSITIONS = [
        'RETURNED' => ['AVAILABLE', 'MAINTENANCE', 'RETIRED'],
        'AVAILABLE' => ['MAINTENANCE', 'RETIRED'],
        'MAINTENANCE' => ['AVAILABLE', 'RETIRED'],
    ];

    /** Kinds rendered from the event log; issue / acknowledgement / return come from the assignment rows. */
    private const HISTORY_EVENT_KINDS = ['STATE', 'RETURN_REQUESTED', 'DAMAGE_CASE'];

    public static function canManage(): bool
    {
        return Authz::can('asset.manage');
    }

    /** @return 'all'|list<string> employee ids whose assets the caller may see */
    public static function visibleCustodians(): string|array
    {
        return self::canManage() ? 'all' : Authz::visibleEmployees('asset.read');
    }

    public static function canSee(Asset $asset): bool
    {
        $visible = self::visibleCustodians();

        return $visible === 'all' || ($asset->assigned_employee_id !== null && in_array($asset->assigned_employee_id, $visible, true));
    }

    /** Resolve an asset the caller may see; absent and invisible assets are both 404. */
    public static function find(string $id, bool $lock = false): Asset
    {
        $asset = Asset::query()->when($lock, fn ($q) => $q->lockForUpdate())->find($id);
        if ($asset === null || ! self::canSee($asset)) {
            Api::notFound('Asset not found.');
        }

        return $asset;
    }

    public static function activeAssignment(string $assetId, bool $lock = false): ?AssetAssignment
    {
        return AssetAssignment::query()->where('asset_id', $assetId)->whereNull('returned_at')
            ->when($lock, fn ($q) => $q->lockForUpdate())->first();
    }

    public static function row(Asset $asset): array
    {
        return self::rows(collect([$asset]))[0];
    }

    /**
     * @param  Collection<int,Asset>  $assets
     * @return list<array<string,mixed>>
     */
    public static function rows(Collection $assets): array
    {
        if ($assets->isEmpty()) {
            return [];
        }
        $active = AssetAssignment::query()->whereIn('asset_id', $assets->pluck('id'))->whereNull('returned_at')->get()->keyBy('asset_id');
        $names = Directory::employeeNames($assets->pluck('assigned_employee_id'));
        $canManage = self::canManage();
        $me = Ctx::employeeId();

        $out = [];
        foreach ($assets as $asset) {
            $row = $asset->toApi();
            /** @var AssetAssignment|null $assignment */
            $assignment = $active->get($asset->id);
            if ($asset->assigned_employee_id !== null) {
                $row['assignedName'] = $names[$asset->assigned_employee_id] ?? 'Unknown';
            }
            if ($assignment !== null) {
                $row['activeAssignment'] = $assignment->toApi();
            }
            $row['canManage'] = $canManage;
            $row['canAcknowledge'] = $assignment !== null && $me !== null && $assignment->employee_id === $me && $assignment->acknowledged_at === null;
            $out[] = $row;
        }

        return $out;
    }

    /** Append a custody event (the log is never edited). */
    public static function event(Asset $asset, string $kind, ?string $note = null, ?string $employeeId = null): AssetEvent
    {
        return AssetEvent::query()->create([
            'asset_id' => $asset->id,
            'kind' => $kind,
            'actor_id' => Ctx::employeeId(),
            'employee_id' => $employeeId,
            'note' => $note,
            'occurred_at' => now(),
        ]);
    }

    /**
     * Custody timeline, newest first: issue / acknowledgement / return from the assignment rows,
     * return requests, state changes and review cases from the event log.
     *
     * @return list<array{id:string,at:string,kind:string,text:string}>
     */
    public static function history(Asset $asset): array
    {
        $assignments = AssetAssignment::query()->where('asset_id', $asset->id)->orderBy('issued_at')->get();
        $events = AssetEvent::query()->where('asset_id', $asset->id)->whereIn('kind', self::HISTORY_EVENT_KINDS)->get();
        $names = Directory::employeeNames($assignments->pluck('employee_id')->merge($events->pluck('actor_id')));
        $name = static fn (?string $id): string => $id !== null ? ($names[$id] ?? 'Unknown') : 'Unknown';

        $entries = [];
        foreach ($assignments as $a) {
            $entries[] = ['id' => "{$a->id}-i", 'at' => Api::ts($a->issued_at), 'kind' => 'ISSUED', 'text' => 'Issued to '.$name($a->employee_id).' — '.$a->issue_condition];
            if ($a->acknowledged_at !== null) {
                $entries[] = ['id' => "{$a->id}-a", 'at' => Api::ts($a->acknowledged_at), 'kind' => 'ACKNOWLEDGED', 'text' => 'Receipt acknowledged by '.$name($a->employee_id)];
            }
            if ($a->returned_at !== null) {
                $entries[] = ['id' => "{$a->id}-r", 'at' => Api::ts($a->returned_at), 'kind' => 'RETURNED', 'text' => 'Returned — '.($a->return_condition ?? '')];
            }
        }
        foreach ($events as $event) {
            $text = match ($event->kind) {
                'RETURN_REQUESTED' => 'Return requested by '.($event->actor_id !== null ? $name($event->actor_id) : 'the portal').($event->note ? ': '.$event->note : ''),
                default => (string) ($event->note ?? ''),
            };
            $entries[] = ['id' => $event->id, 'at' => Api::ts($event->occurred_at), 'kind' => $event->kind, 'text' => $text];
        }
        usort($entries, static fn (array $x, array $y) => strcmp($y['at'], $x['at']));

        return $entries;
    }

    /** Review case as the portal shows it: `openedBy` is a display name. */
    public static function caseDto(AssetCase $case): array
    {
        $openedBy = 'Unknown';
        if ($case->opened_by !== null) {
            $openedBy = Employee::withTrashed()->whereKey($case->opened_by)->value('display_name')
                ?? User::query()->whereKey($case->opened_by)->get()->map(fn (User $u) => $u->display_name ?? $u->email)->first()
                ?? 'Unknown';
        }

        return Api::compact([
            'id' => $case->id,
            'assetId' => $case->asset_id,
            'employeeId' => $case->employee_id,
            'description' => $case->description,
            'openedBy' => $openedBy,
            'openedAt' => Api::ts($case->opened_at),
            'status' => $case->status,
        ]);
    }

    /** @return list<array<string,mixed>> open review cases of an asset */
    public static function openCases(Asset $asset): array
    {
        return AssetCase::query()->where('asset_id', $asset->id)->where('status', 'OPEN')->orderBy('opened_at')->get()
            ->map(fn (AssetCase $c) => self::caseDto($c))->all();
    }
}
