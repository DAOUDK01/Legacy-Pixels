<?php

namespace App\Support;

use App\Mail\PortalNotificationMail;
use App\Models\Employee;
use App\Models\Notification;
use App\Models\NotificationPreference;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * In-app notifications (specification section 15). Calls enqueue an outbox event inside the current
 * transaction; delivery happens only after commit, is de-duplicated per (event, recipient), honours
 * each recipient's preferences and quiet hours, and never downgrades mandatory security/policy notices.
 *
 * Kinds: ASSIGNMENT, REVISION, REVIEW_APPROVED, DUE_REMINDER, LEAVE_DECISION, CORRECTION,
 * PAYROLL_PUBLISHED, ASSET_ACTION, POLICY_ACK, SYNC_FAILURE, SECURITY.
 */
final class Notifier
{
    public const MANDATORY_KINDS = ['SECURITY', 'POLICY_ACK', 'SYNC_FAILURE'];

    public const DEFAULT_PREFS = [
        'muted' => [],
        'quietHours' => ['enabled' => false, 'start' => '20:00', 'end' => '08:00'],
        'email' => false,
    ];

    /** Notify the user linked to an employee (no-op when the employee has no account). */
    public static function employee(?string $employeeId, string $kind, string $title, string $body, ?string $href = null, bool $mandatory = false): void
    {
        if ($employeeId === null) {
            return;
        }
        Outbox::emit('notify', ['target' => ['employeeId' => $employeeId]] + compact('kind', 'title', 'body', 'href', 'mandatory'));
    }

    /** Notify every active user currently holding a role (OWNER, HR, PAYROLL, ...). */
    public static function role(string $role, string $kind, string $title, string $body, ?string $href = null, bool $mandatory = false): void
    {
        Outbox::emit('notify', ['target' => ['role' => $role]] + compact('kind', 'title', 'body', 'href', 'mandatory'));
    }

    public static function user(string $userId, string $kind, string $title, string $body, ?string $href = null, bool $mandatory = false): void
    {
        Outbox::emit('notify', ['target' => ['userId' => $userId]] + compact('kind', 'title', 'body', 'href', 'mandatory'));
    }

    /** Called by the outbox handler after commit. */
    public static function deliver(array $payload, string $eventId): void
    {
        $target = $payload['target'] ?? [];
        $users = collect();
        if (! empty($target['employeeId'])) {
            $employee = Employee::query()->find($target['employeeId']);
            if ($employee?->user_id) {
                $users = User::query()->whereKey($employee->user_id)->get();
            }
        } elseif (! empty($target['role'])) {
            $users = Authz::usersWithRole($target['role']);
        } elseif (! empty($target['userId'])) {
            $users = User::query()->whereKey($target['userId'])->get();
        }

        foreach ($users as $user) {
            self::deliverTo($user, $payload, $eventId);
        }
    }

    private static function deliverTo(User $user, array $payload, string $eventId): void
    {
        $kind = (string) $payload['kind'];
        $mandatory = ! empty($payload['mandatory']) || in_array($kind, self::MANDATORY_KINDS, true);
        $prefs = self::preferencesFor($user->id);
        if (! $mandatory && in_array($kind, $prefs['muted'], true)) {
            return;
        }
        // Retries of the same outbox event must not create a second visible notice.
        if (Notification::query()->where('user_id', $user->id)->where('event_key', $eventId)->exists()) {
            return;
        }

        $employee = Employee::query()->where('user_id', $user->id)->first();
        $tz = $employee?->timezone ?: Ctx::timezone();
        $deliverAfter = $mandatory ? null : self::quietHoursEnd($prefs, $tz);

        Notification::query()->create([
            'organization_id' => $user->organization_id,
            'user_id' => $user->id,
            'kind' => $kind,
            'title' => $payload['title'],
            'body' => $payload['body'],
            'href' => $payload['href'] ?? null,
            'mandatory' => $mandatory,
            'deliver_after' => $deliverAfter,
            'event_key' => $eventId,
        ]);

        if ($prefs['email'] && $user->status === 'ACTIVE') {
            // Transactional email: no salaries, screenshots or private leave notes — only a link back.
            // A mail failure never blocks the in-app notification (already stored above).
            try {
                Mail::to($user->email)->queue(new PortalNotificationMail($payload['title'], $payload['href'] ?? '/notifications'));
            } catch (Throwable $e) {
                Log::warning('notification.mail_failed', ['kind' => $kind, 'error' => class_basename($e)]);
            }
        }
    }

    /** @return array{muted:list<string>,quietHours:array{enabled:bool,start:string,end:string},email:bool} */
    public static function preferencesFor(string $userId): array
    {
        $row = NotificationPreference::query()->withoutGlobalScopes()->find($userId);
        if ($row === null) {
            // People who never changed their preferences get e-mail when the deployment enables it.
            return ['email' => (bool) config('portal.notification_email_default')] + self::DEFAULT_PREFS;
        }

        return [
            'muted' => array_values($row->muted ?? []),
            'quietHours' => array_merge(self::DEFAULT_PREFS['quietHours'], $row->quiet_hours ?? []),
            'email' => (bool) $row->email,
        ];
    }

    /**
     * If $now falls inside the user's quiet hours (in their timezone), returns when the window ends.
     * Handles windows that cross midnight (e.g. 20:00–08:00).
     */
    public static function quietHoursEnd(array $prefs, string $tz, ?Carbon $now = null): ?Carbon
    {
        $q = $prefs['quietHours'] ?? null;
        if (! $q || empty($q['enabled']) || $q['start'] === $q['end']) {
            return null;
        }
        $now = ($now ?? now())->copy()->utc();
        $local = $now->copy()->setTimezone($tz);
        $cur = $local->hour * 60 + $local->minute;
        $toMin = static function (string $hhmm): int {
            [$h, $m] = array_map('intval', explode(':', $hhmm));

            return $h * 60 + $m;
        };
        $s = $toMin($q['start']);
        $e = $toMin($q['end']);
        $inside = $s < $e ? ($cur >= $s && $cur < $e) : ($cur >= $s || $cur < $e);
        if (! $inside) {
            return null;
        }
        $endDate = ($s < $e || $cur < $e) ? $local->toDateString() : $local->copy()->addDay()->toDateString();

        return Tz::zonedToUtc($endDate, $q['end'], $tz);
    }
}
