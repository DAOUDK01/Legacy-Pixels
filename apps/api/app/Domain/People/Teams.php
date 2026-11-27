<?php

namespace App\Domain\People;

use App\Models\Employee;
use App\Models\Team;
use App\Models\TeamMembership;
use App\Support\Authz;

/**
 * Team membership maintenance. Effective-dated `team_memberships` rows are the source of a team's
 * `memberIds` and of its manager's visibility (Authz::managedEmployeeIds), so every change closes the
 * old row and opens a new one — rows are never deleted.
 */
final class Teams
{
    /** Active membership rows are those without an end date or ending today or later. */
    private static function active(): \Illuminate\Database\Eloquent\Builder
    {
        $today = now()->toDateString();

        return TeamMembership::query()->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $today));
    }

    /** Close a membership with immediate effect (its last effective day is yesterday). */
    private static function close(TeamMembership $membership): void
    {
        $membership->effective_to = now()->subDay()->toDateString();
        $membership->save();
    }

    private static function open(string $teamId, string $employeeId): void
    {
        TeamMembership::query()->create([
            'team_id' => $teamId,
            'employee_id' => $employeeId,
            'effective_from' => now()->toDateString(),
        ]);
    }

    /** Move an employee to a new primary team: close every other active membership, open the new one. */
    public static function moveEmployee(Employee $employee, string $teamId): void
    {
        $alreadyMember = false;
        self::active()->where('employee_id', $employee->id)->lockForUpdate()->get()
            ->each(function (TeamMembership $membership) use ($teamId, &$alreadyMember): void {
                if ($membership->team_id === $teamId) {
                    $alreadyMember = true;
                } else {
                    self::close($membership);
                }
            });
        if (! $alreadyMember) {
            self::open($teamId, $employee->id);
        }
    }

    /**
     * Replace a team's member list.
     *
     * @param  list<string>  $memberIds
     * @return array{added:list<string>,removed:list<string>}
     */
    public static function syncMembers(Team $team, array $memberIds): array
    {
        $wanted = array_values(array_unique($memberIds));
        $current = self::active()->where('team_id', $team->id)->lockForUpdate()->get();
        $removed = [];
        foreach ($current as $membership) {
            if (! in_array($membership->employee_id, $wanted, true)) {
                self::close($membership);
                $removed[$membership->employee_id] = true;
            }
        }
        $have = $current->pluck('employee_id')->all();
        $added = [];
        foreach ($wanted as $employeeId) {
            if (! in_array($employeeId, $have, true)) {
                self::open($team->id, $employeeId);
                $added[] = $employeeId;
            }
        }

        return ['added' => $added, 'removed' => array_keys($removed)];
    }

    /** Team as the portal shows it; member ids are limited to employees the caller may see. */
    public static function dto(Team $team, ?array $managerNames = null): array
    {
        $row = $team->toApi();
        $visible = Authz::visibleEmployees('employee.read');
        if ($visible !== 'all') {
            $row['memberIds'] = array_values(array_intersect($row['memberIds'], $visible));
        }
        if ($team->manager_employee_id !== null) {
            $managerNames ??= Directory::employeeNames([$team->manager_employee_id]);
            $row['managerName'] = $managerNames[$team->manager_employee_id] ?? 'Unknown';
        }

        return $row;
    }
}
