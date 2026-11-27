<?php

namespace App\Http\Controllers\V1\Identity;

use App\Http\Controllers\Controller;
use App\Models\Notification;
use App\Models\NotificationPreference;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Ctx;
use App\Support\Notifier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * In-app notifications and preferences (specification section 15). Read state is per user and
 * reading a notification never approves the request it refers to.
 */
class NotificationController extends Controller
{
    /** Notifications visible now: ordinary notices held for quiet hours appear once the window ends. */
    private function visible(): Builder
    {
        return Notification::query()->where('user_id', Ctx::userId())
            ->where(fn ($q) => $q->whereNull('deliver_after')->orWhere('deliver_after', '<=', now()));
    }

    public function index(Request $request): JsonResponse
    {
        $unread = $this->visible()->whereNull('read_at')->count();
        $query = $this->visible();
        if ($request->query('unread') === 'true') {
            $query->whereNull('read_at');
        }
        if ($request->query->has('limit')) {
            return Api::page($query, $request, 'created_at', 'desc', null, ['unread' => $unread]);
        }

        return response()->json([
            'items' => Api::list($query->orderByDesc('created_at')->orderByDesc('id')->limit(200)->get()),
            'unread' => $unread,
        ]);
    }

    public function read(string $id): JsonResponse
    {
        $notification = Notification::query()->where('user_id', Ctx::userId())->find($id) ?? Api::notFound('Notification not found.');
        if ($notification->read_at === null) {
            $notification->forceFill(['read_at' => now()])->save();
        }

        return response()->json($notification->toApi());
    }

    public function readAll(): JsonResponse
    {
        $this->visible()->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['ok' => true]);
    }

    public function preferences(): JsonResponse
    {
        $ctx = Ctx::get();

        return response()->json([
            'preferences' => Notifier::preferencesFor($ctx->user->id),
            'mandatoryKinds' => Notifier::MANDATORY_KINDS,
            'timezone' => $ctx->employee?->timezone ?? Ctx::timezone(),
            'heldCount' => Notification::query()->where('user_id', $ctx->user->id)->where('deliver_after', '>', now())->count(),
        ]);
    }

    public function updatePreferences(Request $request): JsonResponse
    {
        $data = Api::input($request, [
            'muted' => 'array',
            'muted.*' => 'string',
            'quietHours' => 'array:enabled,start,end',
            'email' => 'boolean',
        ]);

        $quiet = array_merge(Notifier::DEFAULT_PREFS['quietHours'], $data['quietHours'] ?? []);
        $errors = [];
        foreach (['start', 'end'] as $field) {
            if (! is_string($quiet[$field]) || ! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $quiet[$field])) {
                $errors[$field] = 'Use HH:mm.';
            }
        }
        if (! $errors && filter_var($quiet['enabled'], FILTER_VALIDATE_BOOL) && $quiet['start'] === $quiet['end']) {
            $errors['end'] = 'Quiet hours must start and end at different times.';
        }
        if ($errors) {
            Api::validation($errors);
        }
        // Mandatory security/policy notices can never be muted.
        $muted = array_values(array_diff(array_unique($data['muted'] ?? []), Notifier::MANDATORY_KINDS));

        $userId = Ctx::userId();
        DB::transaction(function () use ($userId, $muted, $quiet, $data) {
            NotificationPreference::query()->updateOrCreate(['user_id' => $userId], [
                'organization_id' => Ctx::orgId(),
                'muted' => $muted,
                'quiet_hours' => ['enabled' => (bool) $quiet['enabled'], 'start' => $quiet['start'], 'end' => $quiet['end']],
                'email' => (bool) ($data['email'] ?? false),
            ]);
            Audit::log('notification.preferences.update', 'User', $userId);
        });

        return response()->json(['preferences' => Notifier::preferencesFor($userId)]);
    }
}
