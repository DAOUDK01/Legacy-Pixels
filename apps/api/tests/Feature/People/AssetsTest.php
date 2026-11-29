<?php

namespace Tests\Feature\People;

use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\AssetCase;
use App\Models\AssetEvent;
use App\Models\AuditEvent;
use App\Models\Notification;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Asset register and custody (specification section 15; AC10: one active custodian). */
class AssetsTest extends TestCase
{
    private function asset(string $key): Asset
    {
        return Asset::query()->withoutGlobalScopes()->findOrFail($this->id($key));
    }

    private function notified(string $persona, string $title): ?Notification
    {
        return Notification::query()->withoutGlobalScopes()->where('user_id', $this->usr($persona))->where('title', $title)->first();
    }

    public function test_register_is_scoped_to_own_custody_unless_organization_wide(): void
    {
        $all = $this->as('sana')->getApi('/assets')->assertOk();
        $this->assertCount(10, $all->json('items'));
        $this->assertSame(['Camera', 'Laptop', 'Monitor', 'Pen tablet'], $all->json('types'));
        $tags = collect($all->json('items'))->pluck('assetTag')->all();
        $sorted = $tags;
        sort($sorted);
        $this->assertSame($sorted, $tags);
        $laptop = collect($all->json('items'))->firstWhere('assetTag', 'LP-LAP-001');
        $this->assertSame('Ali Hassan', $laptop['assignedName']);
        $this->assertSame($this->emp('ali'), $laptop['activeAssignment']['employeeId']);
        $this->assertTrue($laptop['canManage']);
        $this->assertFalse($laptop['canAcknowledge']);
        $this->assertArrayNotHasKey('issuedBy', $laptop['activeAssignment']);

        $own = $this->as('ali')->getApi('/assets')->assertOk();
        $this->assertSame(['LP-LAP-001', 'LP-MON-010'], collect($own->json('items'))->pluck('assetTag')->all());
        $this->assertSame(['Laptop', 'Monitor'], $own->json('types'));
        $own->assertJsonPath('items.0.canManage', false)->assertJsonPath('items.0.canAcknowledge', false);

        // Usman has not acknowledged his laptop yet.
        $this->as('usman')->getApi('/assets')->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.canAcknowledge', true);
        // A manager only sees their own equipment; the filter never widens the scope.
        $this->assertSame([], $this->as('hamza')->getApi('/assets?employeeId='.$this->emp('ali'))->assertOk()->json('items'));
        $this->assertSame([], $this->as('fatima')->getApi('/assets?employeeId='.$this->emp('ali'))->json('items'));
        $this->as('ayesha')->getApi('/assets')->assertOk()->assertJsonCount(10, 'items')->assertJsonPath('items.0.canManage', true); // the owner holds every permission
        $this->assertApiError($this->as('nadia')->getApi('/assets'), 403, 'FORBIDDEN');
    }

    public function test_register_filters_and_paging(): void
    {
        $this->as('sana');
        $this->assertSame(['LP-MON-010', 'LP-MON-011'], collect($this->getApi('/assets?type=Monitor')->json('items'))->pluck('assetTag')->all());
        $this->assertSame(['LP-CAM-030', 'LP-MON-011'], collect($this->getApi('/assets?state=AVAILABLE')->json('items'))->pluck('assetTag')->all());
        $this->assertSame(['LP-TAB-020', 'LP-TAB-021'], collect($this->getApi('/assets?q=wacom')->json('items'))->pluck('assetTag')->all());
        $this->assertSame(['LP-LAP-003'], collect($this->getApi('/assets?q=5cg31a')->json('items'))->pluck('assetTag')->all());
        $this->assertSame(['LP-LAP-001', 'LP-MON-010'], collect($this->getApi('/assets?employeeId='.$this->emp('ali'))->json('items'))->pluck('assetTag')->all());
        $page = $this->getApi('/assets?limit=4')->assertOk()->assertJsonCount(4, 'items');
        $this->assertNotNull($page->json('nextCursor'));
        $this->assertCount(4, $page->json('types'));
    }

    public function test_registering_an_asset(): void
    {
        $body = ['assetTag' => 'LP-LAP-005', 'serial' => 'C02XK9', 'type' => 'Laptop', 'model' => 'MacBook Air 13', 'condition' => 'NEW', 'referenceDate' => '2026-11-01'];
        foreach (['ali', 'hamza', 'bilal'] as $persona) {
            $this->assertApiError($this->as($persona)->postApi('/assets', $body), 403, 'FORBIDDEN');
        }
        $created = $this->as('sana')->postApi('/assets', $body)->assertOk()
            ->assertJsonPath('assetTag', 'LP-LAP-005')->assertJsonPath('state', 'AVAILABLE')->assertJsonPath('condition', 'NEW')
            ->assertJsonPath('referenceDate', '2026-11-01')->assertJsonPath('version', 1)->assertJsonPath('canManage', true)
            ->assertJsonPath('canAcknowledge', false)->assertJsonMissingPath('assignedEmployeeId')->assertJsonMissingPath('activeAssignment');
        $this->assertTrue(AuditEvent::query()->where('action', 'asset.create')->where('target_id', $created->json('id'))->exists());

        // The asset tag is unique per organization (case-insensitively).
        $this->assertApiError($this->postApi('/assets', ['assetTag' => 'lp-lap-005'] + $body), 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.assetTag', 'This asset tag already exists.');
        $missing = $this->postApi('/assets', ['assetTag' => ' ', 'condition' => 'SHINY']);
        $this->assertApiError($missing, 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.assetTag', 'Asset tag is required.')
            ->assertJsonPath('fieldErrors.serial', 'Serial is required.')->assertJsonPath('fieldErrors.type', 'Type is required.')
            ->assertJsonPath('fieldErrors.model', 'Model is required.')->assertJsonPath('fieldErrors.condition', 'Choose a condition.');
        $this->assertApiError($this->postApi('/assets', ['state' => 'ASSIGNED'] + $body), 400, 'VALIDATION_ERROR');
        // The condition defaults to NEW.
        $this->postApi('/assets', ['assetTag' => 'LP-KBD-001', 'serial' => 'K1', 'type' => 'Keyboard', 'model' => 'MX Keys'])->assertOk()->assertJsonPath('condition', 'NEW');
    }

    public function test_assigning_an_available_asset_to_an_active_employee(): void
    {
        $monitor = $this->id('ast-6');
        $this->assertApiError($this->as('ali')->postApi("/assets/$monitor/assignments", ['employeeId' => $this->emp('ali'), 'issueCondition' => 'New']), 403, 'FORBIDDEN');

        $this->as('sana');
        $this->assertApiError($this->postApi("/assets/$monitor/assignments", ['issueCondition' => 'New in box']), 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.employeeId', 'Choose an employee.');
        $this->assertApiError($this->postApi("/assets/$monitor/assignments", ['employeeId' => $this->emp('kamran'), 'issueCondition' => 'New in box']), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.employeeId', 'Assets can only be issued to active employees.');
        $this->assertApiError($this->postApi("/assets/$monitor/assignments", ['employeeId' => $this->emp('maryam'), 'issueCondition' => 'New in box']), 400, 'VALIDATION_ERROR');
        $this->assertApiError($this->postApi("/assets/$monitor/assignments", ['employeeId' => $this->emp('hira'), 'issueCondition' => ' ']), 400, 'VALIDATION_ERROR')
            ->assertJsonPath('fieldErrors.issueCondition', 'Record the condition at issue.');
        $this->assertApiError($this->postApi('/assets/'.$this->id('ast-none').'/assignments', ['employeeId' => $this->emp('hira'), 'issueCondition' => 'New']), 404, 'NOT_FOUND');
        $this->assertSame('AVAILABLE', $this->asset('ast-6')->state);

        $assigned = $this->postApi("/assets/$monitor/assignments", ['employeeId' => $this->emp('hira'), 'issueCondition' => 'New in box'], $this->ifMatch(1))->assertOk()
            ->assertJsonPath('state', 'ASSIGNED')->assertJsonPath('assignedEmployeeId', $this->emp('hira'))->assertJsonPath('assignedName', 'Hira Aslam')
            ->assertJsonPath('activeAssignment.issueCondition', 'New in box')->assertJsonPath('version', 2)->assertJsonMissingPath('activeAssignment.acknowledgedAt');
        $this->assertNotNull($assigned->json('activeAssignment.issuedAt'));

        $notice = $this->notified('hira', 'Asset issued: LP-MON-011');
        $this->assertSame('ASSET_ACTION', $notice->kind);
        $this->assertSame('/assets', $notice->href);
        $this->assertTrue(AuditEvent::query()->where('action', 'asset.assign')->where('target_id', $monitor)->exists());
        $this->as('hira')->getApi('/assets')->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.canAcknowledge', true);
    }

    public function test_ac10_an_asset_cannot_have_two_active_custodians(): void
    {
        $monitor = $this->id('ast-6');
        $this->as('sana')->postApi("/assets/$monitor/assignments", ['employeeId' => $this->emp('hira'), 'issueCondition' => 'New in box'], $this->ifMatch(1))->assertOk();

        // A second assignment fails: stale version, current version, and assets that are already out.
        $stale = $this->postApi("/assets/$monitor/assignments", ['employeeId' => $this->emp('fatima'), 'issueCondition' => 'Good'], $this->ifMatch(1));
        $this->assertApiError($stale, 409, 'VERSION_CONFLICT')->assertJsonPath('latest.state', 'ASSIGNED')->assertJsonPath('latest.version', 2)
            ->assertJsonPath('latest.assignedEmployeeId', $this->emp('hira'));
        $this->assertApiError($this->postApi("/assets/$monitor/assignments", ['employeeId' => $this->emp('fatima'), 'issueCondition' => 'Good'], $this->ifMatch(2)), 409, 'INVALID_TRANSITION');
        $this->assertApiError($this->postApi('/assets/'.$this->id('ast-1').'/assignments', ['employeeId' => $this->emp('fatima'), 'issueCondition' => 'Good']), 409, 'INVALID_TRANSITION');
        $this->assertApiError($this->postApi('/assets/'.$this->id('ast-8').'/assignments', ['employeeId' => $this->emp('fatima'), 'issueCondition' => 'Good']), 409, 'INVALID_TRANSITION');

        // Even if the asset row looked available to a racing request, the open custody row blocks it...
        DB::table('assets')->where('id', $monitor)->update(['state' => 'AVAILABLE']);
        $this->assertApiError($this->postApi("/assets/$monitor/assignments", ['employeeId' => $this->emp('fatima'), 'issueCondition' => 'Good']), 409, 'INVALID_TRANSITION')
            ->assertJsonPath('message', 'This asset already has an active custodian.');
        $this->assertSame(1, AssetAssignment::query()->withoutGlobalScopes()->where('asset_id', $monitor)->whereNull('returned_at')->count());
        $this->assertSame($this->emp('hira'), AssetAssignment::query()->withoutGlobalScopes()->where('asset_id', $monitor)->whereNull('returned_at')->value('employee_id'));

        // ...and the database itself refuses a second active row (asset_assignments_one_active).
        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('asset_assignments')->insert([
            'id' => $this->id('aa-duplicate'), 'organization_id' => $this->id('org-legacy-pixels'), 'asset_id' => $monitor,
            'employee_id' => $this->emp('fatima'), 'issued_at' => now(), 'issue_condition' => 'Good',
        ]);
    }

    public function test_ac10_only_the_assignee_can_acknowledge_receipt(): void
    {
        $laptop = $this->id('ast-3'); // issued to Usman, not acknowledged yet
        $this->assertApiError($this->as('fatima')->postApi("/assets/$laptop/acknowledge"), 404, 'NOT_FOUND'); // not visible to her at all
        $this->assertApiError($this->as('sana')->postApi("/assets/$laptop/acknowledge"), 403, 'FORBIDDEN');   // HR manages but is not the custodian
        $this->assertApiError($this->as('hamza')->postApi("/assets/$laptop/acknowledge"), 404, 'NOT_FOUND');  // his manager cannot do it for him
        $this->assertNull(AssetAssignment::query()->withoutGlobalScopes()->where('asset_id', $laptop)->value('acknowledged_at'));

        $ack = $this->as('usman')->postApi("/assets/$laptop/acknowledge")->assertOk()->assertJsonPath('canAcknowledge', false)->assertJsonPath('version', 1);
        $at = $ack->json('activeAssignment.acknowledgedAt');
        $this->assertNotNull($at);
        $this->assertTrue(AuditEvent::query()->where('action', 'asset.acknowledge')->where('target_id', $laptop)->where('actor_id', $this->usr('usman'))->exists());

        // Repeating it changes nothing.
        $this->travel(5)->minutes();
        $this->postApi("/assets/$laptop/acknowledge")->assertOk()->assertJsonPath('activeAssignment.acknowledgedAt', $at);
        $this->assertSame(1, AuditEvent::query()->where('action', 'asset.acknowledge')->where('target_id', $laptop)->count());
        // An available asset has nobody to acknowledge it.
        $this->assertApiError($this->as('sana')->postApi('/assets/'.$this->id('ast-9').'/acknowledge'), 403, 'FORBIDDEN');
    }

    public function test_return_request_and_return_close_the_custody(): void
    {
        $laptop = $this->id('ast-1');
        $this->assertApiError($this->as('ali')->postApi("/assets/$laptop/return-request", ['reason' => 'Mine']), 403, 'FORBIDDEN');
        $this->assertApiError($this->as('sana')->postApi('/assets/'.$this->id('ast-9').'/return-request', []), 409, 'INVALID_TRANSITION');
        $this->assertApiError($this->postApi('/assets/'.$this->id('ast-9').'/return', ['returnCondition' => 'Fine']), 409, 'INVALID_TRANSITION');

        $this->postApi("/assets/$laptop/return-request", ['reason' => 'Hardware refresh'], $this->ifMatch(1))->assertOk()
            ->assertJsonPath('state', 'RETURN_REQUESTED')->assertJsonPath('assignedEmployeeId', $this->emp('ali'))->assertJsonPath('version', 2);
        $this->assertSame('ASSET_ACTION', $this->notified('ali', 'Return requested: LP-LAP-001')->kind);
        $this->assertApiError($this->postApi("/assets/$laptop/return-request", ['reason' => 'Twice']), 409, 'INVALID_TRANSITION');

        $this->assertApiError($this->postApi("/assets/$laptop/return", ['returnCondition' => 'Scratched lid', 'condition' => 'FAIR'], $this->ifMatch(1)), 409, 'VERSION_CONFLICT')
            ->assertJsonPath('latest.state', 'RETURN_REQUESTED');
        $this->assertApiError($this->postApi("/assets/$laptop/return", ['condition' => 'FAIR']), 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.returnCondition', 'Record the condition on return.');
        $this->assertApiError($this->postApi("/assets/$laptop/return", ['returnCondition' => 'Scratched lid', 'condition' => 'MINT']), 400, 'VALIDATION_ERROR');
        $this->assertApiError($this->as('ali')->postApi("/assets/$laptop/return", ['returnCondition' => 'I returned it']), 403, 'FORBIDDEN');

        $returned = $this->as('sana')->postApi("/assets/$laptop/return", ['returnCondition' => 'Scratched lid', 'condition' => 'FAIR'], $this->ifMatch(2))->assertOk()
            ->assertJsonPath('state', 'RETURNED')->assertJsonPath('condition', 'FAIR')->assertJsonPath('version', 3)
            ->assertJsonMissingPath('assignedEmployeeId')->assertJsonMissingPath('activeAssignment')->assertJsonMissingPath('assignedName');
        $assignment = AssetAssignment::query()->withoutGlobalScopes()->where('asset_id', $laptop)->first();
        $this->assertNotNull($assignment->returned_at);
        $this->assertSame('Scratched lid', $assignment->return_condition);
        $this->assertSame($this->emp('ali'), $assignment->employee_id); // custody history keeps its attribution
        $this->assertSame(['LP-MON-010'], collect($this->as('ali')->getApi('/assets')->json('items'))->pluck('assetTag')->all());

        // Returned -> Available, then it can be issued again (the custody index is free).
        $this->assertApiError($this->as('sana')->postApi("/assets/$laptop/assignments", ['employeeId' => $this->emp('hira'), 'issueCondition' => 'Fair']), 409, 'INVALID_TRANSITION');
        $this->postApi("/assets/$laptop/state", ['state' => 'AVAILABLE'], $this->ifMatch(3))->assertOk()->assertJsonPath('state', 'AVAILABLE');
        $this->postApi("/assets/$laptop/assignments", ['employeeId' => $this->emp('hira'), 'issueCondition' => 'Fair, scratched lid'], $this->ifMatch(4))->assertOk()
            ->assertJsonPath('assignedEmployeeId', $this->emp('hira'));
        $this->assertSame(2, AssetAssignment::query()->withoutGlobalScopes()->where('asset_id', $laptop)->count());
        $this->assertSame($returned->json('id'), $laptop);
    }

    public function test_state_changes_follow_the_asset_lifecycle(): void
    {
        $camera = $this->id('ast-9'); // AVAILABLE
        $this->assertApiError($this->as('ali')->postApi("/assets/$camera/state", ['state' => 'RETIRED', 'reason' => 'Broken']), 403, 'FORBIDDEN');
        $this->as('sana');
        $this->assertApiError($this->postApi("/assets/$camera/state", ['state' => 'MAINTENANCE']), 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.reason', 'A reason is required.');
        $this->assertApiError($this->postApi("/assets/$camera/state", ['state' => 'ASSIGNED', 'reason' => 'Shortcut']), 409, 'INVALID_TRANSITION');
        $this->assertApiError($this->postApi("/assets/$camera/state", ['state' => 'RETURNED', 'reason' => 'Shortcut']), 409, 'INVALID_TRANSITION');
        $this->assertApiError($this->postApi('/assets/'.$this->id('ast-1').'/state', ['state' => 'AVAILABLE']), 409, 'INVALID_TRANSITION'); // still in custody
        $this->assertApiError($this->postApi('/assets/'.$this->id('ast-10').'/state', ['state' => 'AVAILABLE']), 409, 'INVALID_TRANSITION'); // retired is final

        $this->postApi("/assets/$camera/state", ['state' => 'MAINTENANCE', 'reason' => 'Sensor cleaning'], $this->ifMatch(1))->assertOk()->assertJsonPath('state', 'MAINTENANCE')->assertJsonPath('version', 2);
        $this->assertApiError($this->postApi("/assets/$camera/state", ['state' => 'AVAILABLE'], $this->ifMatch(1)), 409, 'VERSION_CONFLICT')->assertJsonPath('latest.state', 'MAINTENANCE');
        $this->postApi("/assets/$camera/state", ['state' => 'AVAILABLE'], $this->ifMatch(2))->assertOk()->assertJsonPath('state', 'AVAILABLE');
        $this->postApi("/assets/$camera/state", ['state' => 'RETIRED', 'reason' => 'End of life'], $this->ifMatch(3))->assertOk()->assertJsonPath('state', 'RETIRED');

        $audit = AuditEvent::query()->where('action', 'asset.state')->where('target_id', $camera)->orderByDesc('occurred_at')->get();
        $this->assertCount(3, $audit);
        $entries = collect($this->getApi("/assets/$camera/history")->assertOk()->json('entries'));
        $this->assertSame(['STATE', 'STATE', 'STATE'], $entries->pluck('kind')->all());
        $this->assertTrue($entries->contains(fn ($e) => $e['text'] === 'available → maintenance by Sana Malik: Sensor cleaning'));
    }

    public function test_damage_opens_a_review_case_and_never_touches_payroll(): void
    {
        $laptop = $this->id('ast-1');
        $components = DB::table('pay_components')->count();
        $deductions = DB::table('pay_components')->where('category', 'DEDUCTION')->count();
        $net = DB::table('payroll_lines')->where('employee_id', $this->emp('ali'))->pluck('net', 'id')->all();
        $runs = DB::table('payroll_runs')->pluck('version', 'id')->all();

        $this->assertApiError($this->as('ali')->postApi("/assets/$laptop/damage-case", ['description' => 'Dropped it']), 403, 'FORBIDDEN');
        $this->assertApiError($this->as('sana')->postApi("/assets/$laptop/damage-case", ['description' => 'bad']), 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.description', 'Describe the loss or damage.');
        $this->assertApiError($this->postApi("/assets/$laptop/damage-case", ['description' => 'Cracked screen', 'deductionAmount' => '50000']), 400, 'VALIDATION_ERROR');

        $case = $this->postApi("/assets/$laptop/damage-case", ['description' => 'Cracked screen after a fall'])->assertOk()
            ->assertJsonPath('assetId', $laptop)->assertJsonPath('employeeId', $this->emp('ali'))->assertJsonPath('status', 'OPEN')
            ->assertJsonPath('openedBy', 'Sana Malik')->assertJsonPath('description', 'Cracked screen after a fall');
        $this->assertNotNull($case->json('openedAt'));
        $this->assertSame('OPEN', AssetCase::query()->withoutGlobalScopes()->find($case->json('id'))->status);
        $asset = $this->asset('ast-1');
        $this->assertSame('DAMAGED', $asset->condition);
        $this->assertSame('ASSIGNED', $asset->state);
        $this->assertSame(2, $asset->version);

        // No payroll row was created or changed.
        $this->assertSame($components, DB::table('pay_components')->count());
        $this->assertSame($deductions, DB::table('pay_components')->where('category', 'DEDUCTION')->count());
        $this->assertSame($net, DB::table('payroll_lines')->where('employee_id', $this->emp('ali'))->pluck('net', 'id')->all());
        $this->assertSame($runs, DB::table('payroll_runs')->pluck('version', 'id')->all());

        $this->assertStringContainsString('Nothing is deducted', $this->notified('ali', 'Review case opened: LP-LAP-001')->body);
        $this->assertSame('Cracked screen after a fall', AuditEvent::query()->where('action', 'asset.damage_case')->where('target_id', $laptop)->value('reason'));

        $history = $this->getApi("/assets/$laptop/history")->assertOk()->assertJsonPath('asset.condition', 'DAMAGED')->assertJsonCount(1, 'cases')
            ->assertJsonPath('cases.0.id', $case->json('id'))->assertJsonPath('cases.0.openedBy', 'Sana Malik');
        $first = $history->json('entries.0');
        $this->assertSame('DAMAGE_CASE', $first['kind']);
        $this->assertStringContainsString('no automatic payroll deduction', $first['text']);
    }

    public function test_history_combines_custody_events_and_is_scoped(): void
    {
        $laptop = $this->id('ast-4'); // Kamran's laptop: issued, acknowledged, return requested
        $history = $this->as('sana')->getApi("/assets/$laptop/history")->assertOk()->assertJsonPath('asset.assetTag', 'LP-LAP-004')->assertJsonPath('cases', []);
        $entries = collect($history->json('entries'));
        $this->assertSame(['RETURN_REQUESTED', 'ACKNOWLEDGED', 'ISSUED'], $entries->pluck('kind')->all());
        $this->assertSame('Return requested by Sana Malik: Requested during suspension', $entries[0]['text']);
        $this->assertSame('Issued to Kamran Shah — Good, no visible marks', $entries[2]['text']);
        $times = $entries->pluck('at')->all();
        $sorted = $times;
        rsort($sorted);
        $this->assertSame($sorted, $times);
        foreach ($entries as $entry) {
            $this->assertSame(['id', 'at', 'kind', 'text'], array_keys($entry));
        }

        $this->postApi("/assets/$laptop/return", ['returnCondition' => 'Returned at reception'], $this->ifMatch(1))->assertOk();
        $after = collect($this->getApi("/assets/$laptop/history")->json('entries'));
        $this->assertSame('RETURNED', $after[0]['kind']);
        $this->assertSame('Returned — Returned at reception', $after[0]['text']);
        $this->assertTrue(AssetEvent::query()->withoutGlobalScopes()->where('asset_id', $laptop)->where('kind', 'RETURNED')->exists());

        // Employees read the history of their own equipment only.
        $this->as('ali')->getApi('/assets/'.$this->id('ast-1').'/history')->assertOk()->assertJsonPath('asset.canManage', false);
        $this->assertApiError($this->getApi('/assets/'.$this->id('ast-2').'/history'), 404, 'NOT_FOUND');
        $this->assertApiError($this->getApi('/assets/'.$this->id('ast-9').'/history'), 404, 'NOT_FOUND');
        $this->assertApiError($this->as('nadia')->getApi('/assets/'.$this->id('ast-1').'/history'), 404, 'NOT_FOUND');
    }
}
