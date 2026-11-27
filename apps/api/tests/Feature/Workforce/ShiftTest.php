<?php

namespace Tests\Feature\Workforce;

use App\Models\ShiftAssignment;
use App\Models\ShiftInstance;
use App\Support\Tz;

/** Shift templates, team assignments and holidays (specification section 8). */
class ShiftTest extends WorkforceTestCase
{
    private function body(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Early studio', 'timezone' => 'Asia/Karachi', 'localStart' => '07:00', 'localEnd' => '15:00', 'weekdays' => [1, 2, 3, 4, 5],
            'paidBreakMinutes' => 0, 'unpaidBreakMinutes' => 30, 'graceMinutes' => 5, 'effectiveFrom' => $this->today(), 'effectiveTo' => '', 'assignedTeamIds' => [],
        ];
    }

    public function test_shifts_and_holidays_are_listed(): void
    {
        $r = $this->as('sana')->getApi('/shifts')->assertOk();
        $this->assertSame(['Standard day', 'Video late shift', 'Overnight render support'], array_column($r->json('templates'), 'name'));
        $r->assertJsonPath('templates.0.assignedTeamIds', fn ($ids) => count($ids) === 2 && in_array($this->id('team-design'), $ids, true))
            ->assertJsonPath('templates.0.localStart', '09:00')->assertJsonPath('templates.0.weekdays', [1, 2, 3, 4, 5])->assertJsonPath('templates.0.version', 1)
            ->assertJsonPath('templates.2.assignedTeamIds', [])->assertJsonMissingPath('templates.0.effectiveTo');
        $dates = array_column($r->json('holidays'), 'date');
        $sorted = $dates;
        sort($sorted);
        $this->assertSame($sorted, $dates);
        $this->assertCount(3, $dates);
        $this->assertSame(['id', 'date', 'name'], array_keys($r->json('holidays.0')));

        $this->as('ali')->getApi('/shifts')->assertOk();
        $this->assertCount(3, $this->getApi('/holidays')->assertOk()->json());
        $this->as('nadia')->getApi('/holidays')->assertOk();
    }

    public function test_only_shift_managers_can_change_shifts_and_holidays(): void
    {
        foreach (['ali', 'hamza', 'omar', 'ayesha', 'bilal'] as $persona) {
            $this->as($persona);
            $this->assertApiError($this->postApi('/shifts', $this->body()), 403, 'FORBIDDEN');
            $this->assertApiError($this->patchApi('/shifts/'.$this->id('shift-day'), ['graceMinutes' => 30]), 403, 'FORBIDDEN');
            $this->assertApiError($this->postApi('/holidays', ['date' => $this->d(40), 'name' => 'Nope']), 403, 'FORBIDDEN');
        }
    }

    public function test_create_validates_and_assigns_teams(): void
    {
        $this->as('sana');
        $bad = $this->assertApiError($this->postApi('/shifts', $this->body([
            'name' => ' ', 'timezone' => 'Mars/Olympus', 'localStart' => '9am', 'localEnd' => '25:00', 'weekdays' => [], 'graceMinutes' => 500, 'effectiveFrom' => '', 'assignedTeamIds' => ['00000000-0000-0000-0000-000000000000'],
        ])), 400, 'VALIDATION_ERROR');
        foreach (['name', 'timezone', 'localStart', 'localEnd', 'weekdays', 'graceMinutes', 'effectiveFrom', 'assignedTeamIds'] as $field) {
            $this->assertArrayHasKey($field, $bad->json('fieldErrors'));
        }
        $this->assertApiError($this->postApi('/shifts', $this->body(['localEnd' => '07:00'])), 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.localEnd', 'End must differ from start.');
        $this->assertApiError($this->postApi('/shifts', $this->body(['effectiveTo' => $this->d(-1)])), 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.effectiveTo', 'Must be after the effective-from date.');
        $this->assertApiError($this->postApi('/shifts', $this->body(['organizationId' => 'x'])), 400, 'VALIDATION_ERROR');

        $created = $this->postApi('/shifts', $this->body(['assignedTeamIds' => [$this->id('team-video')]]))->assertOk();
        $created->assertJsonPath('name', 'Early studio')->assertJsonPath('version', 1)->assertJsonPath('policyVersion', 2)->assertJsonPath('assignedTeamIds', [$this->id('team-video')])
            ->assertJsonPath('effectiveFrom', $this->today())->assertJsonMissingPath('effectiveTo')->assertJsonPath('unpaidBreakMinutes', 30);
        $this->assertCount(4, $this->getApi('/shifts')->json('templates'));
        $this->assertDatabaseHas('audit_events', ['action' => 'shift.create', 'target_id' => $created->json('id')]);

        // The newest team assignment wins from its effective date; history before it is unchanged.
        $monday = $this->quietMonday();
        $day = $this->day('usman', $monday);
        $this->assertSame(['Early studio', 450], [$day['shiftName'], $day['scheduledMinutes']]);
        $this->assertSame($this->local($monday, '07:00'), $day['scheduledStart']);
    }

    public function test_update_uses_optimistic_concurrency_and_end_dates_removed_teams(): void
    {
        $id = $this->id('shift-late');
        $this->as('sana');
        $stale = $this->assertApiError($this->patchApi("/shifts/$id", ['graceMinutes' => 20], $this->ifMatch(7)), 409, 'VERSION_CONFLICT');
        $stale->assertJsonPath('latest.id', $id)->assertJsonPath('latest.version', 1);
        $this->assertApiError($this->patchApi("/shifts/$id", ['localStart' => 'noon'], $this->ifMatch(1)), 400, 'VALIDATION_ERROR');
        $this->assertApiError($this->patchApi('/shifts/00000000-0000-0000-0000-000000000000', ['graceMinutes' => 20]), 404, 'NOT_FOUND');

        $updated = $this->patchApi("/shifts/$id", ['localStart' => '13:00', 'localEnd' => '22:00', 'graceMinutes' => 20, 'effectiveTo' => '', 'assignedTeamIds' => []], $this->ifMatch(1))->assertOk();
        $updated->assertJsonPath('version', 2)->assertJsonPath('localStart', '13:00')->assertJsonPath('graceMinutes', 20)->assertJsonPath('assignedTeamIds', [])
            ->assertJsonPath('name', 'Video late shift')->assertJsonPath('weekdays', [1, 2, 3, 4, 5]);
        $this->assertDatabaseHas('audit_events', ['action' => 'shift.update', 'target_id' => $id]);

        // The removed team assignment is end-dated, not deleted.
        $assignment = $this->inOrg(fn () => ShiftAssignment::query()->where('shift_template_id', $id)->where('team_id', $this->id('team-video'))->sole());
        $this->assertNotNull($assignment->effective_to);
        $this->assertLessThan($this->today(), $assignment->effective_to->toDateString());

        // Unassigned from today: the video team has no shift on a future weekday, while a past day
        // already materialized keeps the schedule it was resolved with.
        $this->assertSame('OFF', $this->day('usman', $this->quietMonday())['status']);
        $past = $this->inOrg(fn () => ShiftInstance::query()->where('employee_id', $this->emp('usman'))->whereDate('business_date', '<', $this->today())->orderByDesc('business_date')->firstOrFail());
        $frozen = $this->day('usman', $past->business_date->toDateString());
        $this->assertSame('Video late shift', $frozen['shiftName']);
        $this->assertSame($this->local($past->business_date->toDateString(), '12:00'), $frozen['scheduledStart']);

        // Reassign: effective from today.
        $this->patchApi("/shifts/$id", ['assignedTeamIds' => [$this->id('team-video')]], $this->ifMatch(2))->assertOk()->assertJsonPath('version', 3)->assertJsonPath('assignedTeamIds', [$this->id('team-video')]);
        $this->assertSame($this->local($this->quietMonday(), '13:00'), $this->day('usman', $this->quietMonday())['scheduledStart']);
    }

    public function test_holidays_are_unique_per_date(): void
    {
        $this->as('sana');
        $this->assertApiError($this->postApi('/holidays', ['date' => '', 'name' => ' ']), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.date', 'Pick a date.')->assertJsonPath('fieldErrors.name', 'Name the holiday.');
        $this->assertApiError($this->postApi('/holidays', ['date' => '2026-12-25', 'name' => 'Duplicate']), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.date', 'A holiday already exists on this date.');

        $date = $this->d(60);
        $created = $this->postApi('/holidays', ['date' => $date, 'name' => ' Studio day '])->assertOk();
        $this->assertSame([$date, 'Studio day'], [$created->json('date'), $created->json('name')]);
        $this->assertApiError($this->postApi('/holidays', ['date' => $date, 'name' => 'Again']), 400, 'VALIDATION_ERROR');
        $this->assertCount(4, $this->getApi('/holidays')->json());
        $this->assertDatabaseHas('audit_events', ['action' => 'holiday.create', 'target_id' => $created->json('id')]);
    }

    public function test_a_holiday_on_a_past_day_refreshes_the_materialized_rows(): void
    {
        $date = $this->d(-1);
        while (! in_array(Tz::weekday($date), [1, 2, 3, 4, 5], true)) {
            $date = Tz::addDays($date, -1);
        }
        $this->as('sana')->postApi('/holidays', ['date' => $date, 'name' => 'Declared after the fact'])->assertOk();
        $statuses = $this->inOrg(fn () => \App\Models\DailyAttendance::query()->whereDate('business_date', $date)->pluck('status')->unique()->values()->all());
        $this->assertSame(['HOLIDAY'], $statuses);
    }
}
