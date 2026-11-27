<?php

namespace Tests\Feature\Admin;

use App\Models\AuditEvent;
use App\Support\Audit;
use App\Support\Tz;
use Tests\TestCase;

/** Audit search: audit.read only, filters, keyset pagination, redacted payloads, self-auditing (section 16). */
class AuditSearchTest extends TestCase
{
    private function search(string $query = ''): array
    {
        return $this->getApi('/audit'.($query !== '' ? "?$query" : ''))->assertOk()->json();
    }

    public function test_audit_log_is_listed_newest_first_with_total_and_target_types(): void
    {
        $page = $this->as('nadia')->search();
        $this->assertSame(15, $page['total']);
        $this->assertCount(15, $page['items']);
        $this->assertArrayNotHasKey('nextCursor', $page);
        $times = array_column($page['items'], 'occurredAt');
        $sorted = $times;
        rsort($sorted);
        $this->assertSame($sorted, $times);
        $this->assertSame(['Asset', 'AttendanceCorrection', 'Device', 'LeaveRequest', 'PayrollRun', 'PolicyVersion', 'Screenshot', 'Session', 'Submission', 'Task', 'User'], $page['targetTypes']);

        $first = $page['items'][0];
        foreach (['id', 'actorType', 'actorId', 'actorLabel', 'action', 'targetType', 'targetId', 'occurredAt', 'requestId', 'result'] as $key) {
            $this->assertArrayHasKey($key, $first);
        }
        $this->assertArrayNotHasKey('organizationId', $first);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/', $first['occurredAt']);
    }

    public function test_filters_by_actor_action_prefix_target_type_result_period_and_text(): void
    {
        $this->as('ayesha');
        $this->assertSame(2, $this->search('actor=zara')['total']);
        $this->assertSame(2, $this->search('actor='.$this->usr('zara'))['total']);
        $payroll = $this->search('action=payroll.');
        $this->assertSame(3, $payroll['total']);
        foreach ($payroll['items'] as $item) {
            $this->assertStringStartsWith('payroll.', $item['action']);
        }
        $this->assertSame(0, $this->search('action=run.approve')['total']); // prefix, not "contains"
        $this->assertSame(['policy.approve'], array_column($this->search('targetType=PolicyVersion')['items'], 'action'));

        $denied = $this->search('result=DENIED');
        $this->assertSame(1, $denied['total']);
        $this->assertSame('Account suspended', $denied['items'][0]['reason']);
        $this->assertSame('Kamran Shah', $denied['items'][0]['actorLabel']);

        $this->assertSame(['user.suspend'], array_column($this->search('q=hr-31')['items'], 'action'));
        $this->assertSame(1, $this->search('q='.$this->id('dev-kamran'))['total']);
        $this->assertSame(0, $this->search('q=100%25')['total']); // LIKE wildcards are literal

        // Period in organization business dates.
        $day = Tz::addDays(Tz::today('Asia/Karachi'), -14);
        $onDay = $this->search("from=$day&to=$day");
        $this->assertEqualsCanonicalizing(['device.revoke', 'user.suspend'], array_column($onDay['items'], 'action'));
        $this->assertSame(2, $this->search('to='.Tz::addDays($day, -1).'&action=payroll')['total']);
        $this->assertSame(1, $this->search("from=$day&actor=bilal&q=suspended&result=SUCCESS&targetType=Device")['total']);
    }

    public function test_invalid_filters_are_rejected(): void
    {
        $this->as('ayesha');
        $this->assertApiError($this->getApi('/audit?from=yesterday'), 400, 'VALIDATION_ERROR')->assertJsonStructure(['fieldErrors' => ['from']]);
        $this->assertApiError($this->getApi('/audit?to=2026-02-31'), 400, 'VALIDATION_ERROR');
        $this->assertApiError($this->getApi('/audit?result=MAYBE'), 400, 'VALIDATION_ERROR');
        $this->assertApiError($this->getApi('/audit?cursor=garbage'), 400, 'VALIDATION_ERROR');
    }

    public function test_keyset_pagination_walks_every_event_without_gaps_or_duplicates(): void
    {
        $this->as('nadia');
        $seen = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $this->search('limit=4'.($cursor ? '&cursor='.urlencode($cursor) : ''));
            $this->assertLessThanOrEqual(4, count($page['items']));
            array_push($seen, ...array_column($page['items'], 'id'));
            $cursor = $page['nextCursor'] ?? null;
            $pages++;
        } while ($cursor && $pages < 20);

        // The searches themselves were logged while paging, yet the walk still covers exactly the original events.
        $seeded = AuditEvent::query()->withoutGlobalScopes()->where('action', '!=', 'audit.search')->pluck('id')->all();
        $this->assertSame(4, $pages);
        $this->assertCount(15, $seen);
        $this->assertEqualsCanonicalizing($seeded, $seen);

        $filtered = $this->search('action=payroll.&limit=2');
        $this->assertCount(2, $filtered['items']);
        $this->assertSame(3, $filtered['total']);
        $rest = $this->search('action=payroll.&limit=2&cursor='.urlencode($filtered['nextCursor']));
        $this->assertCount(1, $rest['items']);
        $this->assertArrayNotHasKey('nextCursor', $rest);
    }

    public function test_reading_the_audit_log_is_itself_audited(): void
    {
        $this->as('nadia')->search('action=payroll.&result=SUCCESS');
        $events = AuditEvent::query()->withoutGlobalScopes()->where('action', 'audit.search')->get();
        $this->assertCount(1, $events);
        $this->assertSame($this->usr('nadia'), $events[0]->actor_id);
        $this->assertSame('Nadia Iqbal', $events[0]->actor_label);
        $this->assertSame(['action' => 'payroll.', 'result' => 'SUCCESS'], $events[0]->change['after']['filters']);
        $this->assertSame(3, $events[0]->change['after']['matches']);

        // The next search lists that access record.
        $this->assertSame('audit.search', $this->search()['items'][0]['action']);
    }

    public function test_before_and_after_are_returned_redacted_as_stored(): void
    {
        $this->as('ayesha')->getApi('/me');
        Audit::log('compensation.update', 'CompensationProfile', $this->id('cp-emp-ali'), [
            'reason' => 'Annual review',
            'before' => ['baseRate' => '100000', 'basis' => 'MONTHLY'],
            'after' => ['baseRate' => '110000', 'basis' => 'MONTHLY', 'apiToken' => 'abc'],
        ]);
        $item = $this->search('action=compensation.')['items'][0];
        $this->assertSame(['baseRate' => '[redacted]', 'basis' => 'MONTHLY'], $item['change']['before']);
        $this->assertSame(['baseRate' => '[redacted]', 'basis' => 'MONTHLY', 'apiToken' => '[redacted]'], $item['change']['after']);
        $this->assertStringNotContainsString('110000', json_encode($item));
    }

    public function test_only_audit_readers_can_search_and_nobody_can_change_the_trail(): void
    {
        foreach (['ayesha', 'bilal', 'nadia'] as $persona) {
            $this->as($persona)->getApi('/audit')->assertOk();
        }
        foreach (['sana', 'omar', 'hamza', 'zara', 'ali'] as $persona) {
            $this->assertApiError($this->as($persona)->getApi('/audit'), 403, 'FORBIDDEN');
        }
        $this->asGuest();
        $this->assertApiError($this->getApi('/audit'), 401, 'AUTH_REQUIRED');

        // There is no route that edits or removes audit events.
        $id = $this->id('aud-1');
        $this->as('ayesha');
        $this->assertContains($this->postApi('/audit', ['action' => 'x'])->status(), [404, 405]);
        $this->assertContains($this->deleteApi("/audit/$id")->status(), [404, 405]);
        $this->assertContains($this->patchApi("/audit/$id", ['reason' => 'x'])->status(), [404, 405]);
        $this->assertNotNull(AuditEvent::query()->withoutGlobalScopes()->find($id));
    }
}
