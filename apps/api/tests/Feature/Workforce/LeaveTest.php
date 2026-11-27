<?php

namespace Tests\Feature\Workforce;

use App\Models\DailyAttendance;
use App\Models\LeaveLedgerEntry;
use App\Models\LeaveRequest;
use App\Models\Notification;
use App\Support\Tz;

/** Leave balances, ledger, requests and decisions (specification section 9, AC01, AC10). */
class LeaveTest extends WorkforceTestCase
{
    private function available(string $persona, string $type = 'lt-annual'): int
    {
        return (int) $this->inOrg(fn () => LeaveLedgerEntry::query()->where('employee_id', $this->emp($persona))->where('type_id', $this->id($type))->sum('delta_minutes'));
    }

    private function request(string $persona, string $start, ?string $end = null, array $extra = []): string
    {
        return $this->as($persona)->postApi('/leave-requests', $extra + ['typeId' => $this->id('lt-annual'), 'startDate' => $start, 'endDate' => $end ?? $start, 'submit' => true])
            ->assertOk()->json('id');
    }

    public function test_balances_are_the_sum_of_ledger_deltas(): void
    {
        $r = $this->as('fatima')->getApi('/leave/balances')->assertOk()->assertJsonPath('employeeId', $this->emp('fatima'));
        $annual = collect($r->json('balances'))->firstWhere('type.id', $this->id('lt-annual'));
        $this->assertSame(22 * 480, $annual['entitledMinutes']);
        $this->assertSame(2400, $annual['reservedMinutes']);
        $this->assertSame($this->available('fatima'), $annual['availableMinutes']);
        $this->assertSame($annual['entitledMinutes'] - $annual['usedMinutes'] - $annual['reservedMinutes'] + $annual['adjustmentMinutes'], $annual['availableMinutes']);
        $this->assertSame(['id', 'name', 'allowNegative', 'requiresDocument', 'paid'], array_keys($annual['type']));
        $this->assertCount(4, $r->json('balances'));

        $ali = collect($this->as('ali')->getApi('/leave/balances')->json('balances'))->firstWhere('type.id', $this->id('lt-annual'));
        $this->assertSame(960, $ali['pendingMinutes']); // pending requests do not reduce the balance
    }

    public function test_balances_and_ledger_are_not_readable_for_a_colleague(): void
    {
        $this->as('ali');
        $this->assertApiError($this->getApi('/leave/balances?employeeId='.$this->emp('fatima')), 404, 'NOT_FOUND');
        $this->assertApiError($this->getApi('/leave/ledger?employeeId='.$this->emp('fatima')), 404, 'NOT_FOUND');
        $this->as('hamza')->getApi('/leave/balances?employeeId='.$this->emp('fatima'))->assertOk();
        $this->assertApiError($this->getApi('/leave/balances?employeeId='.$this->emp('sana')), 404, 'NOT_FOUND'); // not in his teams
        $this->as('sana')->getApi('/leave/balances?employeeId='.$this->emp('ali'))->assertOk()->assertJsonPath('employeeId', $this->emp('ali'));
        $this->assertApiError($this->as('nadia')->getApi('/leave/balances'), 404, 'NOT_FOUND');

        $ledger = $this->as('fatima')->getApi('/leave/ledger?typeId='.$this->id('lt-annual'))->assertOk()->json('entries');
        $this->assertSame('RESERVE', $ledger[0]['entryType']); // newest effective date first
        $this->assertCount(4, $ledger);
        $this->assertSame('Annual leave', $ledger[0]['typeName']);
        $this->assertSame($this->id('lv-3'), $ledger[0]['requestId']);
        $this->assertSame($this->available('fatima'), array_sum(array_column($ledger, 'deltaMinutes')));
    }

    public function test_create_validates_and_resolves_minutes_against_shifts_and_holidays(): void
    {
        $monday = $this->quietMonday();
        $this->travelToLocal(Tz::addDays($monday, -3), '10:00');
        $this->as('usman');
        $bad = $this->assertApiError($this->postApi('/leave-requests', ['typeId' => 'nope', 'startDate' => $monday, 'endDate' => Tz::addDays($monday, -1)]), 400, 'VALIDATION_ERROR');
        $bad->assertJsonPath('fieldErrors.typeId', 'Choose a leave type.')->assertJsonPath('fieldErrors.endDate', 'End date must be on or after the start date.');
        $this->assertApiError($this->postApi('/leave-requests', ['typeId' => $this->id('lt-annual'), 'startDate' => $monday, 'endDate' => Tz::addDays($monday, 1), 'partialMinutes' => 120]), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.partialMinutes', 'Partial-day leave must be a single day.');
        $this->assertApiError($this->postApi('/leave-requests', ['typeId' => $this->id('lt-annual'), 'startDate' => $monday, 'endDate' => $monday, 'partialMinutes' => 10]), 400, 'VALIDATION_ERROR');
        $this->assertApiError($this->postApi('/leave-requests', ['typeId' => $this->id('lt-sick'), 'startDate' => $monday, 'endDate' => $monday, 'submit' => true]), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.hasDocument', 'Sick leave requires a supporting document.');
        $weekend = Tz::addDays($monday, 5);
        $this->assertApiError($this->postApi('/leave-requests', ['typeId' => $this->id('lt-annual'), 'startDate' => $weekend, 'endDate' => Tz::addDays($weekend, 1)]), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.startDate', 'The selected dates contain no scheduled working time (weekends or holidays).');
        $this->assertApiError($this->postApi('/leave-requests', ['typeId' => $this->id('lt-annual'), 'startDate' => $monday, 'endDate' => $monday, 'status' => 'APPROVED']), 400, 'VALIDATION_ERROR');

        // Friday to the next Monday on the video late shift (12:00-21:00, 45 unpaid): two working days of 495 minutes.
        $draft = $this->postApi('/leave-requests', ['typeId' => $this->id('lt-annual'), 'startDate' => Tz::addDays($monday, 4), 'endDate' => Tz::addDays($monday, 7), 'note' => ' Family trip ', 'hasDocument' => false])->assertOk();
        $draft->assertJsonPath('status', 'DRAFT')->assertJsonPath('requestedMinutes', 990)->assertJsonPath('note', 'Family trip')->assertJsonPath('typeName', 'Annual leave')
            ->assertJsonPath('employeeName', 'Usman Tariq')->assertJsonPath('canWithdraw', true)->assertJsonPath('canDecide', false)->assertJsonPath('noteHidden', false);

        // A holiday inside the range contributes nothing.
        $this->as('sana')->postApi('/holidays', ['date' => Tz::addDays($monday, 1), 'name' => 'Extra day'])->assertOk();
        $this->as('ali')->postApi('/leave-requests', ['typeId' => $this->id('lt-annual'), 'startDate' => $monday, 'endDate' => Tz::addDays($monday, 2), 'submit' => true])->assertOk()
            ->assertJsonPath('status', 'PENDING')->assertJsonPath('requestedMinutes', 960);
        $this->assertTrue(Notification::query()->where('user_id', $this->usr('hamza'))->where('title', 'Leave request to review')->where('body', 'like', 'Ali Hassan requested Annual leave%')->exists());
        $this->assertApiError($this->postApi('/leave-requests', ['typeId' => $this->id('lt-annual'), 'startDate' => Tz::addDays($monday, 2), 'endDate' => Tz::addDays($monday, 3)]), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.startDate', 'Overlaps an existing pending request ('.$monday.' – '.Tz::addDays($monday, 2).').');
        $this->assertApiError($this->as('nadia')->postApi('/leave-requests', ['typeId' => $this->id('lt-annual'), 'startDate' => $monday, 'endDate' => $monday]), 403, 'FORBIDDEN');
    }

    public function test_draft_submit_withdraw_and_reject(): void
    {
        $draft = $this->id('lv-5'); // Zara's draft
        $this->assertApiError($this->as('ali')->postApi("/leave-requests/$draft/decision", ['action' => 'SUBMIT']), 404, 'NOT_FOUND');
        $this->assertApiError($this->as('hamza')->postApi("/leave-requests/$draft/decision", ['action' => 'SUBMIT']), 403, 'FORBIDDEN');
        $this->as('zara')->postApi("/leave-requests/$draft/decision", ['action' => 'SUBMIT'])->assertOk()->assertJsonPath('status', 'PENDING');
        $this->assertApiError($this->postApi("/leave-requests/$draft/decision", ['action' => 'SUBMIT']), 409, 'INVALID_TRANSITION');
        $this->assertApiError($this->postApi("/leave-requests/$draft/decision", ['action' => 'FLY']), 400, 'VALIDATION_ERROR');
        $this->postApi("/leave-requests/$draft/decision", ['action' => 'WITHDRAW'])->assertOk()->assertJsonPath('status', 'WITHDRAWN')->assertJsonPath('canWithdraw', false);
        $this->assertApiError($this->postApi("/leave-requests/$draft/decision", ['action' => 'WITHDRAW']), 409, 'INVALID_TRANSITION');

        $pending = $this->id('lv-2'); // Ali's pending request
        $this->as('sana');
        $this->assertApiError($this->postApi("/leave-requests/$pending/decision", ['action' => 'REJECT']), 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.reason', 'A reason is required.');
        $this->assertApiError($this->postApi("/leave-requests/$pending/decision", ['action' => 'WITHDRAW']), 403, 'FORBIDDEN');
        $before = $this->available('ali');
        $this->postApi("/leave-requests/$pending/decision", ['action' => 'REJECT', 'reason' => 'Launch week coverage'])->assertOk()
            ->assertJsonPath('status', 'REJECTED')->assertJsonPath('hrDecision.decision', 'REJECTED')->assertJsonPath('hrDecision.reason', 'Launch week coverage')->assertJsonPath('hrDecision.by', $this->emp('sana'));
        $this->assertSame($before, $this->available('ali'));
        $this->assertApiError($this->postApi("/leave-requests/$pending/decision", ['action' => 'APPROVE']), 409, 'INVALID_TRANSITION');
    }

    public function test_manager_recommends_and_only_hr_approves_with_a_ledger_entry(): void
    {
        $id = $this->id('lv-2'); // Ali, 960 minutes, starts in 8 days
        $before = $this->available('ali');

        // Permission boundaries: not the employee, not a colleague, not the manager, not payroll.
        $this->assertApiError($this->as('ali')->postApi("/leave-requests/$id/decision", ['action' => 'APPROVE']), 403, 'FORBIDDEN');
        $this->assertApiError($this->postApi("/leave-requests/$id/decision", ['action' => 'RECOMMEND']), 403, 'FORBIDDEN');
        $this->assertApiError($this->as('fatima')->postApi("/leave-requests/$id/decision", ['action' => 'APPROVE']), 404, 'NOT_FOUND');
        $this->assertApiError($this->as('hamza')->postApi("/leave-requests/$id/decision", ['action' => 'APPROVE']), 403, 'FORBIDDEN');
        $this->assertApiError($this->as('omar')->postApi("/leave-requests/$id/decision", ['action' => 'APPROVE']), 404, 'NOT_FOUND');
        $this->assertApiError($this->as('ayesha')->postApi("/leave-requests/$id/decision", ['action' => 'APPROVE']), 403, 'FORBIDDEN');
        $this->assertSame($before, $this->available('ali'));

        $this->assertApiError($this->as('hamza')->postApi("/leave-requests/$id/decision", ['action' => 'NOT_RECOMMENDED']), 400, 'VALIDATION_ERROR');
        $this->postApi("/leave-requests/$id/decision", ['action' => 'RECOMMEND'])->assertOk()
            ->assertJsonPath('status', 'PENDING')->assertJsonPath('managerDecision.decision', 'RECOMMEND')->assertJsonPath('managerDecision.by', $this->emp('hamza'))
            ->assertJsonPath('canRecommend', false)->assertJsonMissingPath('note')->assertJsonPath('noteHidden', true);
        $this->assertApiError($this->postApi("/leave-requests/$id/decision", ['action' => 'RECOMMEND']), 409, 'INVALID_TRANSITION');
        $this->assertTrue(Notification::query()->where('user_id', $this->usr('sana'))->where('title', 'Leave awaiting HR')->where('body', 'like', "Ali Hassan's Annual leave was recommended%")->exists());

        $approved = $this->as('sana')->postApi("/leave-requests/$id/decision", ['action' => 'APPROVE'])->assertOk();
        $approved->assertJsonPath('status', 'APPROVED')->assertJsonPath('hrDecision.decision', 'APPROVED')->assertJsonPath('note', 'Travel')
            ->assertJsonPath('canCancel', true)->assertJsonPath('canDecide', false);
        $this->assertSame($before - 960, $this->available('ali'));
        $entry = $this->inOrg(fn () => LeaveLedgerEntry::query()->where('request_id', $id)->sole());
        $this->assertSame(['RESERVE', -960, $this->d(8)], [$entry->entry_type, $entry->delta_minutes, $entry->effective_date->toDateString()]);
        $this->assertApiError($this->postApi("/leave-requests/$id/decision", ['action' => 'APPROVE']), 409, 'INVALID_TRANSITION');
        $this->assertSame($before - 960, $this->available('ali')); // approving twice never consumes twice
        $this->assertDatabaseHas('audit_events', ['action' => 'leave.approve', 'target_id' => $id]);
    }

    public function test_hr_cancels_approved_future_leave_with_a_ledger_reversal(): void
    {
        $id = $this->id('lv-3'); // Fatima, approved, starts in 15 days, 2400 reserved
        $before = $this->available('fatima');
        $this->assertApiError($this->as('fatima')->postApi("/leave-requests/$id/decision", ['action' => 'CANCEL', 'reason' => 'Changed my mind']), 403, 'FORBIDDEN');
        $this->assertApiError($this->as('hamza')->postApi("/leave-requests/$id/decision", ['action' => 'CANCEL', 'reason' => 'Coverage']), 403, 'FORBIDDEN');
        $this->as('sana');
        $this->assertApiError($this->postApi("/leave-requests/$id/decision", ['action' => 'CANCEL']), 400, 'VALIDATION_ERROR');
        $this->postApi("/leave-requests/$id/decision", ['action' => 'CANCEL', 'reason' => 'Client launch moved'])->assertOk()
            ->assertJsonPath('status', 'CANCELLED')->assertJsonPath('hrDecision.decision', 'CANCELLED')->assertJsonPath('canCancel', false);
        $this->assertSame($before + 2400, $this->available('fatima'));

        $entries = $this->inOrg(fn () => LeaveLedgerEntry::query()->where('request_id', $id)->orderBy('created_at')->orderBy('id')->get());
        $this->assertCount(2, $entries); // the reserve entry stays; a reversal is appended
        $reversal = $entries->firstWhere('entry_type', 'REVERSAL');
        $this->assertSame(2400, $reversal->delta_minutes);
        $this->assertSame($this->id('ll-fatima-lv3'), $reversal->reversal_of);
        $this->assertStringContainsString('Client launch moved', $reversal->note);
        $this->assertApiError($this->postApi("/leave-requests/$id/decision", ['action' => 'CANCEL', 'reason' => 'Again']), 409, 'INVALID_TRANSITION');
        // Leave that has already started cannot be cancelled this way.
        $this->assertApiError($this->postApi('/leave-requests/'.$this->id('lv-1').'/decision', ['action' => 'CANCEL', 'reason' => 'Too late']), 409, 'INVALID_TRANSITION');
    }

    public function test_competing_requests_cannot_overspend_the_remaining_balance(): void
    {
        // AC10: leave exactly two days of annual balance, then ask for two days twice.
        $monday = $this->quietMonday();
        $this->travelToLocal(Tz::addDays($monday, -7), '10:00');
        $this->inOrg(function () {
            LeaveRequest::query()->where('employee_id', $this->emp('hira'))->whereIn('status', ['PENDING', 'DRAFT'])->update(['status' => 'WITHDRAWN']);
            LeaveLedgerEntry::query()->create([
                'employee_id' => $this->emp('hira'), 'type_id' => $this->id('lt-annual'), 'delta_minutes' => 990 - $this->available('hira'),
                'entry_type' => 'ADJUSTMENT', 'effective_date' => $this->today(), 'policy_version' => 1, 'note' => 'Test: leave two days',
            ]);
        });
        $this->assertSame(990, $this->available('hira'));

        $first = $this->request('hira', $monday, Tz::addDays($monday, 1));               // 2 x 495
        $second = $this->request('hira', Tz::addDays($monday, 2), Tz::addDays($monday, 3)); // 2 x 495
        $pending = collect($this->as('hira')->getApi('/leave/balances')->json('balances'))->firstWhere('type.id', $this->id('lt-annual'));
        $this->assertSame([990, 1980], [$pending['availableMinutes'], $pending['pendingMinutes']]);

        $this->as('sana')->postApi("/leave-requests/$first/decision", ['action' => 'APPROVE'])->assertOk()->assertJsonPath('status', 'APPROVED');
        $blocked = $this->assertApiError($this->postApi("/leave-requests/$second/decision", ['action' => 'APPROVE']), 422, 'POLICY_BLOCKED');
        $this->assertStringContainsString('Insufficient Annual leave balance: 0 days available, 2.1 requested', $blocked->json('message'));

        $this->assertSame(0, $this->available('hira'));
        $this->assertSame('PENDING', $this->inOrg(fn () => LeaveRequest::query()->findOrFail($second)->status));
        $this->assertSame(1, $this->inOrg(fn () => LeaveLedgerEntry::query()->whereIn('request_id', [$first, $second])->count()));

        // Unpaid leave explicitly allows a negative balance.
        $unpaid = $this->as('hira')->postApi('/leave-requests', ['typeId' => $this->id('lt-unpaid'), 'startDate' => Tz::addDays($monday, 7), 'endDate' => Tz::addDays($monday, 7), 'submit' => true])->json('id');
        $this->as('sana')->postApi("/leave-requests/$unpaid/decision", ['action' => 'APPROVE'])->assertOk();
        $this->assertSame(-495, $this->available('hira', 'lt-unpaid'));
    }

    public function test_approving_leave_for_today_consumes_entitlement_and_updates_the_day(): void
    {
        $monday = $this->quietMonday();
        $this->travelToLocal($monday, '08:00');
        $before = $this->available('fatima');
        $id = $this->request('fatima', $monday);
        $this->as('sana')->postApi("/leave-requests/$id/decision", ['action' => 'APPROVE'])->assertOk()->assertJsonPath('canCancel', false);

        $entry = $this->inOrg(fn () => LeaveLedgerEntry::query()->where('request_id', $id)->sole());
        $this->assertSame('USE', $entry->entry_type);
        $this->assertSame($before - 480, $this->available('fatima'));
        $row = $this->inOrg(fn () => DailyAttendance::query()->where('employee_id', $this->emp('fatima'))->whereDate('business_date', $monday)->first());
        $this->assertSame(['LEAVE', 0], [$row?->status, $row?->scheduled_minutes]);
    }

    public function test_a_managers_own_request_needs_another_approver(): void
    {
        $monday = $this->quietMonday();
        $this->travelToLocal(Tz::addDays($monday, -3), '10:00');
        $id = $this->request('hamza', $monday);
        $this->assertApiError($this->as('hamza')->postApi("/leave-requests/$id/decision", ['action' => 'RECOMMEND']), 403, 'FORBIDDEN');
        $this->assertFalse(collect($this->getApi('/leave-requests?scope=approvals')->json())->contains('id', $id));
        $this->as('sana')->postApi("/leave-requests/$id/decision", ['action' => 'APPROVE'])->assertOk()->assertJsonPath('status', 'APPROVED');

        // HR never decides their own request either.
        $own = $this->request('sana', $monday);
        $this->assertApiError($this->as('sana')->postApi("/leave-requests/$own/decision", ['action' => 'APPROVE']), 403, 'FORBIDDEN');
        $this->assertFalse(collect($this->getApi('/leave-requests?scope=approvals')->json())->contains('id', $own));
    }

    public function test_lists_approval_queue_and_availability_only_team_calendar(): void
    {
        $mine = $this->as('ali')->getApi('/leave-requests?scope=mine')->assertOk();
        $this->assertSame([$this->id('lv-2')], array_column($mine->json(), 'id'));
        $mine->assertJsonPath('0.note', 'Travel')->assertJsonPath('0.canWithdraw', true)->assertJsonPath('0.typeName', 'Annual leave');
        $this->assertApiError($this->getApi('/leave-requests?scope=approvals'), 403, 'FORBIDDEN');

        // The manager reviews coverage but never sees the restricted note.
        $queue = collect($this->as('hamza')->getApi('/leave-requests?scope=approvals')->assertOk()->json())->keyBy('id');
        $this->assertSame([$this->id('lv-2')], $queue->keys()->all()); // Hira's request already has his recommendation
        $this->assertArrayNotHasKey('note', $queue[$this->id('lv-2')]);
        $this->assertTrue($queue[$this->id('lv-2')]['noteHidden']);
        $this->assertTrue($queue[$this->id('lv-2')]['canRecommend']);

        $hr = collect($this->as('sana')->getApi('/leave-requests?scope=approvals')->assertOk()->json())->keyBy('id');
        $this->assertEqualsCanonicalizing([$this->id('lv-2'), $this->id('lv-4')], $hr->keys()->all());
        $this->assertSame('Medical appointment (certificate attached)', $hr[$this->id('lv-4')]['note']);
        $this->assertTrue($hr[$this->id('lv-4')]['canDecide']);

        // Team calendar: a colleague sees availability only.
        $calendar = collect($this->as('zara')->getApi('/leave-requests?scope=team&from='.$this->d(-10).'&to='.$this->d(30))->assertOk()->json())->keyBy('id');
        $this->assertTrue($calendar->has($this->id('lv-2')) && $calendar->has($this->id('lv-3')));
        $this->assertFalse($calendar->has($this->id('lv-4'))); // Hira is in another team
        $entry = $calendar[$this->id('lv-2')];
        $this->assertSame('Unavailable', $entry['typeName']);
        $this->assertSame('Ali Hassan', $entry['employeeName']);
        foreach (['note', 'typeId', 'requestedMinutes', 'managerDecision', 'hrDecision'] as $restricted) {
            $this->assertArrayNotHasKey($restricted, $entry);
        }
        $this->assertFalse($entry['hasDocument']);
        $this->assertSame([$this->d(8), $this->d(9), 'PENDING'], [$entry['startDate'], $entry['endDate'], $entry['status']]);
        $this->assertSame([], $this->getApi('/leave-requests?scope=team&from='.$this->d(40).'&to='.$this->d(50))->json());

        $full = collect($this->as('sana')->getApi('/leave-requests?scope=team')->json())->keyBy('id');
        $this->assertSame('Sick leave', $full[$this->id('lv-4')]['typeName']);
        $this->assertTrue($full[$this->id('lv-4')]['hasDocument']);
    }
}
