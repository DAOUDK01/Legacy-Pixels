<?php

namespace Tests\Feature\Platform;

use App\Models\AuditEvent;
use App\Models\Notification;
use App\Models\Organization;
use App\Models\OutboxEvent;
use App\Models\Project;
use App\Models\Task;
use App\Support\Audit;
use App\Support\Ctx;
use App\Support\Outbox;
use LogicException;
use Tests\TestCase;

/** Idempotency, outbox, audit and tenant isolation (specification sections 1, 2, 16, 23). */
class PlatformTest extends TestCase
{
    public function test_idempotency_key_replays_the_original_result(): void
    {
        $this->as('ali');
        $list = $this->getApi('/notifications')->json('items');
        $id = collect($list)->firstWhere('readAt', null)['id'];

        $first = $this->postApi("/notifications/$id/read", [], ['Idempotency-Key' => 'k-1'])->assertOk();
        $second = $this->postApi("/notifications/$id/read", [], ['Idempotency-Key' => 'k-1'])->assertOk();
        $second->assertHeader('Idempotent-Replay', 'true');
        $this->assertSame($first->json(), $second->json());
    }

    public function test_same_idempotency_key_with_a_different_body_is_a_conflict(): void
    {
        $this->as('ali');
        $body = ['muted' => [], 'quietHours' => ['enabled' => false, 'start' => '20:00', 'end' => '08:00'], 'email' => false];
        $this->putApi('/me/notification-preferences', $body, ['Idempotency-Key' => 'k-2'])->assertOk();
        $this->assertApiError($this->putApi('/me/notification-preferences', ['email' => true] + $body, ['Idempotency-Key' => 'k-2']), 409, 'IDEMPOTENCY_CONFLICT');
    }

    public function test_outbox_retries_failed_events_and_dead_letters_them(): void
    {
        Ctx::setOrganization(Organization::query()->first());
        config(['portal.outbox.max_attempts' => 2]);
        $event = Outbox::emit('no.such.handler', ['x' => 1]);
        $this->assertSame('PENDING', $event->fresh()->status);
        $this->assertSame(1, $event->fresh()->attempts);
        $this->assertTrue($event->fresh()->available_at->isFuture()); // backoff

        Outbox::process($event->id);
        $this->assertSame('DEAD', $event->fresh()->status);
        $this->assertSame(0, Outbox::relay());
    }

    public function test_outbox_delivery_is_deduplicated_per_event_and_recipient(): void
    {
        Ctx::setOrganization(Organization::query()->first());
        $before = Notification::query()->where('user_id', $this->usr('ali'))->count();
        $event = Outbox::emit('notify', ['target' => ['employeeId' => $this->emp('ali')], 'kind' => 'ASSIGNMENT', 'title' => 'T', 'body' => 'B']);
        OutboxEvent::query()->whereKey($event->id)->update(['status' => 'PENDING']); // simulate a retry of a delivered event
        Outbox::process($event->id);
        $this->assertSame($before + 1, Notification::query()->where('user_id', $this->usr('ali'))->count());
    }

    public function test_audit_events_are_append_only_and_redacted(): void
    {
        $this->as('ayesha')->getApi('/me');
        $event = Audit::log('test.action', 'Thing', 'thing-1', ['reason' => 'because', 'after' => ['amount' => '5000', 'token' => 'abc', 'state' => 'OK']]);
        $this->assertSame('[redacted]', $event->change['after']['amount']);
        $this->assertSame('[redacted]', $event->change['after']['token']);
        $this->assertSame('OK', $event->change['after']['state']);
        $this->assertSame($this->usr('ayesha'), $event->actor_id);

        $this->expectException(LogicException::class);
        AuditEvent::query()->first()->update(['action' => 'tampered']);
    }

    public function test_records_of_another_organization_are_invisible(): void
    {
        $other = Organization::query()->create(['name' => 'Other Org', 'timezone' => 'UTC', 'payroll_currency' => 'USD', 'status' => 'ACTIVE']);
        $foreign = Ctx::forOrganization($other, fn () => Project::query()->create([
            'code' => 'X-1', 'name' => 'Foreign project', 'manager_id' => $this->emp('hamza'), 'state' => 'ACTIVE', 'planned_start' => '2026-01-01', 'planned_end' => '2026-02-01',
        ]));
        $this->assertSame($other->id, $foreign->organization_id);

        $this->as('ayesha')->getApi('/me')->assertOk(); // owner context of the demo organization
        $this->assertNull(Project::query()->find($foreign->id));
        $this->assertSame(5, Project::query()->count());
        $this->assertSame([], $this->getApi('/search?q=Foreign')->json('results'));
        $this->assertSame(16, Task::query()->count());
    }

    public function test_health_endpoint_is_public(): void
    {
        $this->getApi('/health')->assertOk()->assertJsonPath('status', 'ok');
    }
}
