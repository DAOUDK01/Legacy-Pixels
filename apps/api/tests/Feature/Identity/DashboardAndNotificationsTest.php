<?php

namespace Tests\Feature\Identity;

use App\Models\Notification;
use App\Support\Notifier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Dashboard, lookups, search, notifications and preferences (specification sections 4, 15). */
class DashboardAndNotificationsTest extends TestCase
{
    public function test_employee_dashboard_shows_own_work_without_org_metrics(): void
    {
        $d = $this->as('ali')->getApi('/dashboard')->assertOk();
        $d->assertJsonStructure(['myTasks' => ['open', 'dueSoon', 'overdue', 'revision', 'items'], 'pendingReviews', 'syncIssues', 'approvals', 'attendance', 'tracking']);
        $d->assertJsonMissingPath('org')->assertJsonMissingPath('team');
        $this->assertGreaterThan(0, $d->json('myTasks.open'));
        foreach ($d->json('myTasks.items') as $task) {
            $this->assertSame($this->emp('ali'), $task['assigneeId']);
        }
    }

    public function test_owner_dashboard_summarizes_delivery_and_operations(): void
    {
        $d = $this->as('ayesha')->getApi('/dashboard')->assertOk();
        $d->assertJsonPath('org.activeProjects', 2)->assertJsonPath('org.payrollState', 'UNDER_REVIEW');
        $this->assertEqualsWithDelta(34.0, $d->json('org.outputAcceptedPoints'), 0.001);
        $labels = collect($d->json('approvals'))->pluck('label');
        $this->assertContains('Payroll runs awaiting owner approval', $labels);
        $this->assertContains('Policies awaiting approval', $labels);
    }

    public function test_reviewer_sees_pending_reviews_and_manager_sees_team_workload(): void
    {
        $r = $this->as('zara')->getApi('/dashboard')->assertOk();
        $this->assertSame(2, $r->json('pendingReviews.count'));
        $this->assertSame(1, $r->json('pendingReviews.items.0.submission.sequence'));

        $m = $this->as('hamza')->getApi('/dashboard')->assertOk();
        $names = collect($m->json('team.workload'))->pluck('employee.displayName');
        $this->assertContains('Ali Hassan', $names);
        $this->assertNotContains('Hamza Qureshi', $names);
        $m->assertJsonMissingPath('org');
    }

    public function test_lookups_and_search_are_scoped_to_visible_records(): void
    {
        $ali = $this->as('ali')->getApi('/lookups')->assertOk();
        $codes = collect($ali->json('projects'))->pluck('code');
        $this->assertContains('BRAND-REFRESH', $codes);
        $this->assertNotContains('VID-Q4', $codes); // not a member, assignee or reviewer there

        $this->assertSame([], $this->getApi('/search?q=Episode')->assertOk()->json('results'));
        $this->assertNotEmpty($this->getApi('/search?q=logo')->json('results'));

        $owner = $this->as('ayesha')->getApi('/search?q=Episode')->assertOk();
        $this->assertContains('Task', collect($owner->json('results'))->pluck('type'));
    }

    public function test_notifications_are_per_user_and_reading_one_is_idempotent(): void
    {
        $list = $this->as('ali')->getApi('/notifications')->assertOk();
        $this->assertSame(3, $list->json('unread'));
        $this->assertCount(5, $list->json('items'));
        $unread = collect($list->json('items'))->firstWhere('readAt', null);

        $this->postApi("/notifications/{$unread['id']}/read")->assertOk();
        $this->assertSame(2, $this->getApi('/notifications?unread=true')->json('unread'));

        // Another user cannot read (or even see) it.
        $this->assertApiError($this->as('fatima')->postApi("/notifications/{$unread['id']}/read"), 404, 'NOT_FOUND');
    }

    public function test_cursor_pagination_walks_all_notifications_without_gaps(): void
    {
        $this->as('ali');
        $seen = [];
        $cursor = null;
        do {
            $page = $this->getApi('/notifications?limit=2'.($cursor ? '&cursor='.urlencode($cursor) : ''))->assertOk();
            $this->assertLessThanOrEqual(2, count($page->json('items')));
            array_push($seen, ...collect($page->json('items'))->pluck('id')->all());
            $cursor = $page->json('nextCursor');
        } while ($cursor);
        $this->assertCount(5, array_unique($seen));
    }

    public function test_muted_kinds_are_skipped_but_mandatory_notices_always_arrive(): void
    {
        $this->as('ali')->putApi('/me/notification-preferences', [
            'muted' => ['DUE_REMINDER', 'SECURITY'], 'quietHours' => ['enabled' => false, 'start' => '20:00', 'end' => '08:00'], 'email' => false,
        ])->assertOk()->assertJsonPath('preferences.muted', ['DUE_REMINDER']); // SECURITY cannot be muted

        $before = Notification::query()->where('user_id', $this->usr('ali'))->count();
        DB::transaction(function () {
            Notifier::employee($this->emp('ali'), 'DUE_REMINDER', 'Due soon', 'x', '/tasks');
            Notifier::employee($this->emp('ali'), 'SECURITY', 'Device revoked', 'x', '/tracking');
        });
        $this->assertSame($before + 1, Notification::query()->where('user_id', $this->usr('ali'))->count());
        $this->assertTrue((bool) Notification::query()->where('user_id', $this->usr('ali'))->where('kind', 'SECURITY')->latest('created_at')->first()->mandatory);
    }

    public function test_quiet_hours_validation_and_cross_midnight_window(): void
    {
        $bad = $this->as('ali')->putApi('/me/notification-preferences', ['muted' => [], 'quietHours' => ['enabled' => true, 'start' => '22:00', 'end' => '22:00'], 'email' => false]);
        $this->assertApiError($bad, 400, 'VALIDATION_ERROR')->assertJsonPath('fieldErrors.end', 'Quiet hours must start and end at different times.');

        $prefs = ['muted' => [], 'quietHours' => ['enabled' => true, 'start' => '20:00', 'end' => '08:00'], 'email' => false];
        $tz = 'Asia/Karachi'; // UTC+5
        $this->assertSame('2026-12-02T03:00:00+00:00', Notifier::quietHoursEnd($prefs, $tz, Carbon::parse('2026-12-01T18:00:00Z'))->toIso8601String());
        $this->assertSame('2026-12-02T03:00:00+00:00', Notifier::quietHoursEnd($prefs, $tz, Carbon::parse('2026-12-02T01:00:00Z'))->toIso8601String());
        $this->assertNull(Notifier::quietHoursEnd($prefs, $tz, Carbon::parse('2026-12-02T07:00:00Z')));
    }

    public function test_notifications_created_after_rollback_are_never_delivered(): void
    {
        $before = Notification::query()->count();
        try {
            DB::transaction(function () {
                Notifier::employee($this->emp('ali'), 'ASSIGNMENT', 'Never sent', 'x');
                throw new \RuntimeException('rollback');
            });
        } catch (\RuntimeException) {
        }
        $this->assertSame($before, Notification::query()->count());
    }
}
