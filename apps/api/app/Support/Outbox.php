<?php

namespace App\Support;

use App\Models\OutboxEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Transactional outbox (specification section 2): a state change and the record of the work it must
 * trigger commit together, so the work eventually happens even if the queue/Redis is unavailable.
 *
 * Emit inside the mutation's transaction. After commit the event is processed immediately; if that
 * fails it stays PENDING and `php artisan outbox:relay` (scheduled every minute) retries it with
 * exponential backoff, dead-lettering after `portal.outbox.max_attempts` attempts.
 *
 * Handlers are resolved by convention: type "media.scan" -> App\Outbox\Handlers\MediaScan,
 * with a `handle(array $payload, OutboxEvent $event): void` method.
 */
final class Outbox
{
    public static function emit(string $type, array $payload = [], ?string $organizationId = null): OutboxEvent
    {
        $event = OutboxEvent::query()->create([
            'organization_id' => $organizationId ?? Ctx::orgId(),
            'type' => $type,
            'payload' => $payload,
            'status' => 'PENDING',
            'attempts' => 0,
            'available_at' => now(),
        ]);

        DB::afterCommit(static function () use ($event) {
            self::process($event->id);
        });

        return $event;
    }

    public static function handlerFor(string $type): ?string
    {
        $class = 'App\\Outbox\\Handlers\\'.Str::studly(str_replace(['.', '-'], '_', $type));

        return class_exists($class) ? $class : null;
    }

    /** Process one event. Never throws: failures are recorded on the event for retry. */
    public static function process(string $eventId): bool
    {
        $event = OutboxEvent::query()->withoutGlobalScopes()->find($eventId);
        if ($event === null || $event->status !== 'PENDING') {
            return false;
        }

        try {
            $handler = self::handlerFor($event->type);
            if ($handler === null) {
                throw new \RuntimeException("No outbox handler for type [{$event->type}].");
            }
            Ctx::forOrganization($event->organization_id, static fn () => app($handler)->handle($event->payload ?? [], $event));
            $event->forceFill(['status' => 'PROCESSED', 'processed_at' => now(), 'last_error' => null])->save();

            return true;
        } catch (Throwable $e) {
            $attempts = $event->attempts + 1;
            $max = (int) config('portal.outbox.max_attempts', 10);
            $event->forceFill([
                'attempts' => $attempts,
                'status' => $attempts >= $max ? 'DEAD' : 'PENDING',
                // exponential backoff: 30s, 60s, 2m ... capped at 1h
                'available_at' => now()->addSeconds(min(3600, 30 * (2 ** ($attempts - 1)))),
                'last_error' => Str::limit($e->getMessage(), 500),
            ])->save();
            Log::warning('outbox.handler_failed', ['event' => $event->id, 'type' => $event->type, 'attempts' => $attempts, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /** Process due events (used by the scheduler). Returns the number processed successfully. */
    public static function relay(int $limit = 200): int
    {
        $ids = OutboxEvent::query()->withoutGlobalScopes()
            ->where('status', 'PENDING')->where('available_at', '<=', now())
            ->orderBy('available_at')->limit($limit)->pluck('id');
        $done = 0;
        foreach ($ids as $id) {
            $done += self::process($id) ? 1 : 0;
        }

        return $done;
    }

    public static function backlog(): int
    {
        return OutboxEvent::query()->where('status', 'PENDING')->count();
    }
}
