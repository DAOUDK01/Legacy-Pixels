<?php

namespace App\Http\Controllers\V1\Workforce;

use App\Http\Controllers\Controller;
use App\Models\Holiday;
use App\Models\PolicyVersion;
use App\Models\ShiftAssignment;
use App\Models\ShiftTemplate;
use App\Models\Team;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Authz;
use App\Support\Ctx;
use App\Support\Outbox;
use App\Support\Tz;
use App\Support\Versioning;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Shift management (specification section 8): effective-dated templates with a weekly pattern, local
 * start/end in an IANA timezone, paid/unpaid breaks and grace, assigned to teams through effective-dated
 * shift_assignments rows, plus organization holidays. Days already materialized keep the schedule they
 * were resolved with; changes apply from today onwards.
 */
class ShiftController extends Controller
{
    private const FIELDS = [
        'name' => 'nullable|string|max:120',
        'timezone' => 'nullable|string|max:64',
        'localStart' => 'nullable|string',
        'localEnd' => 'nullable|string',
        'weekdays' => 'nullable|array',
        'paidBreakMinutes' => 'nullable',
        'unpaidBreakMinutes' => 'nullable',
        'graceMinutes' => 'nullable',
        'effectiveFrom' => 'nullable|string',
        'effectiveTo' => 'nullable|string',
        'assignedTeamIds' => 'nullable|array',
    ];

    /** GET /shifts */
    public function index(): JsonResponse
    {
        if (! Authz::can('shift.manage') && ! Authz::can('attendance.read')) {
            Api::forbidden('No access to shifts.');
        }

        return response()->json([
            'templates' => Api::list(ShiftTemplate::query()->orderBy('created_at')->orderBy('local_start')->orderBy('id')->get()),
            'holidays' => $this->holidayList(),
        ]);
    }

    /** POST /shifts */
    public function store(Request $request): JsonResponse
    {
        Authz::require('shift.manage');
        $data = Api::input($request, [
            'name' => 'nullable|string|max:120',
            'timezone' => 'nullable|string|max:64',
            'localStart' => 'nullable|string',
            'localEnd' => 'nullable|string',
            'weekdays' => 'nullable|array',
            'paidBreakMinutes' => 'nullable',
            'unpaidBreakMinutes' => 'nullable',
            'graceMinutes' => 'nullable',
            'effectiveFrom' => 'nullable|string',
            'effectiveTo' => 'nullable|string',
            'assignedTeamIds' => 'nullable|array',
        ]);
        $shift = $this->normalize($data + ['timezone' => null]);

        $template = DB::transaction(function () use ($shift) {
            $template = ShiftTemplate::query()->create($this->attributes($shift) + [
                'policy_version' => PolicyVersion::approved('ATTENDANCE')?->version ?? 1,
                'version' => 1,
            ]);
            $this->syncTeams($template, $shift['assignedTeamIds'], true);
            Audit::log('shift.create', 'ShiftTemplate', $template->id, ['after' => ['name' => $template->name, 'assignedTeamIds' => $shift['assignedTeamIds']]]);
            $this->refreshToday();

            return $template;
        });

        return response()->json($template->refresh()->toApi());
    }

    /** PATCH /shifts/{id} (If-Match) */
    public function update(Request $request, string $id): JsonResponse
    {
        Authz::require('shift.manage');
        $data = Api::input($request, [
            'name' => 'nullable|string|max:120',
            'timezone' => 'nullable|string|max:64',
            'localStart' => 'nullable|string',
            'localEnd' => 'nullable|string',
            'weekdays' => 'nullable|array',
            'paidBreakMinutes' => 'nullable',
            'unpaidBreakMinutes' => 'nullable',
            'graceMinutes' => 'nullable',
            'effectiveFrom' => 'nullable|string',
            'effectiveTo' => 'nullable|string',
            'assignedTeamIds' => 'nullable|array',
        ]);

        $template = DB::transaction(function () use ($request, $id, $data) {
            $template = ShiftTemplate::query()->whereKey($id)->lockForUpdate()->first() ?? Api::notFound('Shift not found.');
            Versioning::check($request, $template);

            // Merge the patch over the stored template, then validate the whole record.
            $current = [
                'name' => $template->name, 'timezone' => $template->timezone, 'localStart' => $template->local_start, 'localEnd' => $template->local_end,
                'weekdays' => $template->weekdays, 'paidBreakMinutes' => $template->paid_break_minutes, 'unpaidBreakMinutes' => $template->unpaid_break_minutes,
                'graceMinutes' => $template->grace_minutes, 'effectiveFrom' => $template->effective_from?->toDateString(),
                'effectiveTo' => $template->effective_to?->toDateString(), 'assignedTeamIds' => $template->assignedTeamIds(),
            ];
            $shift = $this->normalize(array_merge($current, array_intersect_key($data, self::FIELDS)));

            $watched = static fn (ShiftTemplate $t) => ['localStart' => $t->local_start, 'localEnd' => $t->local_end, 'weekdays' => $t->weekdays, 'graceMinutes' => $t->grace_minutes];
            $before = $watched($template);
            $template->fill($this->attributes($shift));
            Versioning::bump($template);
            $template->save();
            $this->syncTeams($template, $shift['assignedTeamIds'], false);
            Audit::log('shift.update', 'ShiftTemplate', $template->id, ['before' => $before, 'after' => $watched($template)]);
            $this->refreshToday();

            return $template;
        });

        return response()->json($template->refresh()->toApi());
    }

    /**
     * DELETE /shifts/{id} {reason?} (If-Match optional) — soft delete. Assignments that have not started
     * are removed and running ones end yesterday, so materialized past days and attendance keep the
     * schedule they were resolved with.
     */
    public function destroy(Request $request, string $id): JsonResponse
    {
        Authz::require('shift.manage');
        $data = Api::input($request, ['reason' => 'nullable|string|max:1000']);
        $reason = trim((string) ($data['reason'] ?? ''));

        DB::transaction(function () use ($request, $id, $reason): void {
            $template = ShiftTemplate::query()->whereKey($id)->lockForUpdate()->first() ?? Api::notFound('Shift not found.');
            Versioning::check($request, $template);
            $today = Tz::today();
            $utcToday = now()->toDateString();
            $first = min($today, $utcToday);
            $teamIds = $template->assignedTeamIds();

            $removed = ShiftAssignment::query()->where('shift_template_id', $template->id)->whereDate('effective_from', '>', $first)->delete();
            $ended = 0;
            ShiftAssignment::query()->where('shift_template_id', $template->id)
                ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $first))
                ->get()
                ->each(function (ShiftAssignment $assignment) use ($first, &$ended): void {
                    $assignment->forceFill(['effective_to' => Tz::addDays($first, -1)])->save();
                    $ended++;
                });

            $template->delete();
            Audit::log('shift.delete', 'ShiftTemplate', $template->id, [
                'reason' => $reason !== '' ? $reason : null,
                'before' => ['name' => $template->name, 'assignedTeamIds' => $teamIds],
                'after' => ['deleted' => true, 'assignmentsEnded' => $ended, 'futureAssignmentsRemoved' => $removed],
            ]);
            $this->refreshToday();
        });

        return response()->json(['ok' => true]);
    }

    /** GET /holidays */
    public function holidays(): JsonResponse
    {
        return response()->json($this->holidayList());
    }

    /** POST /holidays {date, name} */
    public function storeHoliday(Request $request): JsonResponse
    {
        Authz::require('shift.manage');
        $data = Api::input($request, [
            'date' => 'nullable|string',
            'name' => 'nullable|string|max:120',
        ]);
        $date = (string) ($data['date'] ?? '');
        $name = trim((string) ($data['name'] ?? ''));

        $holiday = DB::transaction(function () use ($date, $name) {
            $errors = [];
            $valid = self::isDate($date);
            if (! $valid) {
                $errors['date'] = 'Pick a date.';
            }
            if ($name === '') {
                $errors['name'] = 'Name the holiday.';
            }
            if ($valid && Holiday::query()->whereDate('date', $date)->lockForUpdate()->exists()) {
                $errors['date'] = 'A holiday already exists on this date.';
            }
            if ($errors) {
                Api::validation($errors);
            }
            $holiday = Holiday::query()->create(['date' => $date, 'name' => $name]);
            Audit::log('holiday.create', 'Holiday', $holiday->id, ['after' => ['date' => $date, 'name' => $name]]);
            // A holiday removes the day from eligibility: refresh summaries already materialized for it.
            if ($date <= Tz::today()) {
                Outbox::emit('attendance.recompute', ['from' => $date, 'to' => $date]);
            }

            return $holiday;
        });

        return response()->json($holiday->toApi());
    }

    /** PATCH /holidays/{id} {date?, name?} */
    public function updateHoliday(Request $request, string $id): JsonResponse
    {
        Authz::require('shift.manage');
        $data = Api::input($request, [
            'date' => 'nullable|string',
            'name' => 'nullable|string|max:120',
        ]);
        $body = $request->json()->all();

        $holiday = DB::transaction(function () use ($id, $data, $body) {
            $holiday = Holiday::query()->whereKey($id)->lockForUpdate()->first() ?? Api::notFound('Holiday not found.');
            $before = ['date' => $holiday->date->toDateString(), 'name' => $holiday->name];
            $date = array_key_exists('date', $body) ? (string) ($data['date'] ?? '') : $before['date'];
            $name = array_key_exists('name', $body) ? trim((string) ($data['name'] ?? '')) : $before['name'];

            $errors = [];
            $valid = self::isDate($date);
            if (! $valid) {
                $errors['date'] = 'Pick a date.';
            }
            if ($name === '') {
                $errors['name'] = 'Name the holiday.';
            }
            if ($valid && $date !== $before['date'] && Holiday::query()->whereDate('date', $date)->whereKeyNot($holiday->id)->lockForUpdate()->exists()) {
                $errors['date'] = 'A holiday already exists on this date.';
            }
            if ($errors) {
                Api::validation($errors);
            }
            if ($date === $before['date'] && $name === $before['name']) {
                return $holiday;
            }
            $holiday->forceFill(['date' => $date, 'name' => $name])->save();
            Audit::log('holiday.update', 'Holiday', $holiday->id, ['before' => $before, 'after' => ['date' => $date, 'name' => $name]]);
            $this->recomputeHolidayDates([$before['date'], $date]);

            return $holiday;
        });

        return response()->json($holiday->refresh()->toApi());
    }

    /** DELETE /holidays/{id} {reason?} — soft delete; days already summarized are recomputed. */
    public function destroyHoliday(Request $request, string $id): JsonResponse
    {
        Authz::require('shift.manage');
        $data = Api::input($request, ['reason' => 'nullable|string|max:1000']);
        $reason = trim((string) ($data['reason'] ?? ''));

        DB::transaction(function () use ($id, $reason): void {
            $holiday = Holiday::query()->whereKey($id)->lockForUpdate()->first() ?? Api::notFound('Holiday not found.');
            $date = $holiday->date->toDateString();
            $holiday->delete();
            Audit::log('holiday.delete', 'Holiday', $holiday->id, [
                'reason' => $reason !== '' ? $reason : null,
                'before' => ['date' => $date, 'name' => $holiday->name],
                'after' => ['deleted' => true],
            ]);
            $this->recomputeHolidayDates([$date]);
        });

        return response()->json(['ok' => true]);
    }

    /** A holiday change alters eligibility: refresh summaries already materialized for those days. */
    private function recomputeHolidayDates(array $dates): void
    {
        $today = Tz::today();
        foreach (array_unique($dates) as $date) {
            if ($date <= $today) {
                Outbox::emit('attendance.recompute', ['from' => $date, 'to' => $date]);
            }
        }
    }

    /* ------------------------------------------------------------------ helpers */

    private function holidayList(): array
    {
        return Api::list(Holiday::query()->orderBy('date')->orderBy('id')->get());
    }

    private static function isDate(mixed $value): bool
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && strtotime($value) !== false;
    }

    /** Validate a complete shift definition and return it normalized, or fail with field errors. */
    private function normalize(array $b): array
    {
        $errors = [];
        $hhmm = '/^([01]\d|2[0-3]):[0-5]\d$/';
        $name = trim((string) ($b['name'] ?? ''));
        if ($name === '') {
            $errors['name'] = 'Name the shift.';
        }
        $timezone = trim((string) ($b['timezone'] ?? '')) ?: Ctx::timezone();
        if (! in_array($timezone, timezone_identifiers_list(), true)) {
            $errors['timezone'] = 'Use an IANA timezone such as Asia/Karachi.';
        }
        $start = (string) ($b['localStart'] ?? '');
        $end = (string) ($b['localEnd'] ?? '');
        if (! preg_match($hhmm, $start)) {
            $errors['localStart'] = 'Use HH:mm.';
        }
        if (! preg_match($hhmm, $end)) {
            $errors['localEnd'] = 'Use HH:mm.';
        }
        if ($start !== '' && $start === $end) {
            $errors['localEnd'] = 'End must differ from start.';
        }

        $weekdays = [];
        foreach (is_array($b['weekdays'] ?? null) ? $b['weekdays'] : [] as $day) {
            if (! is_numeric($day) || (int) $day != $day || (int) $day < 0 || (int) $day > 6) {
                $errors['weekdays'] = 'Weekdays are numbers 0 (Sunday) to 6 (Saturday).';

                break;
            }
            $weekdays[(int) $day] = (int) $day;
        }
        ksort($weekdays);
        $weekdays = array_values($weekdays);
        if ($weekdays === [] && ! isset($errors['weekdays'])) {
            $errors['weekdays'] = 'Choose at least one weekday.';
        }

        $from = $b['effectiveFrom'] ?? null;
        $to = $b['effectiveTo'] ?? null;
        $to = $to === '' ? null : $to;
        if (! self::isDate($from)) {
            $errors['effectiveFrom'] = 'Choose an effective date.';
        }
        if ($to !== null && ! self::isDate($to)) {
            $errors['effectiveTo'] = 'Use a YYYY-MM-DD date.';
        } elseif ($to !== null && self::isDate($from) && $to < $from) {
            $errors['effectiveTo'] = 'Must be after the effective-from date.';
        }

        $minutes = [];
        foreach (['paidBreakMinutes', 'unpaidBreakMinutes', 'graceMinutes'] as $key) {
            $value = $b[$key] ?? 0;
            if (! is_numeric($value) || (float) $value < 0 || (float) $value > 240) {
                $errors[$key] = 'Between 0 and 240 minutes.';
            }
            $minutes[$key] = is_numeric($value) ? (int) $value : 0;
        }

        $teamIds = [];
        foreach (is_array($b['assignedTeamIds'] ?? null) ? $b['assignedTeamIds'] : [] as $teamId) {
            if (is_string($teamId) && $teamId !== '') {
                $teamIds[$teamId] = $teamId;
            } else {
                $errors['assignedTeamIds'] = 'Choose teams of this organization.';
            }
        }
        $teamIds = array_values($teamIds);
        if ($teamIds !== [] && Team::query()->whereIn('id', $teamIds)->count() !== count($teamIds)) {
            $errors['assignedTeamIds'] = 'Choose teams of this organization.';
        }

        if ($errors) {
            Api::validation($errors);
        }

        return [
            'name' => $name, 'timezone' => $timezone, 'localStart' => $start, 'localEnd' => $end, 'weekdays' => $weekdays,
            'effectiveFrom' => $from, 'effectiveTo' => $to, 'assignedTeamIds' => $teamIds,
        ] + $minutes;
    }

    private function attributes(array $shift): array
    {
        return [
            'name' => $shift['name'],
            'timezone' => $shift['timezone'],
            'local_start' => $shift['localStart'],
            'local_end' => $shift['localEnd'],
            'weekdays' => $shift['weekdays'],
            'paid_break_minutes' => $shift['paidBreakMinutes'],
            'unpaid_break_minutes' => $shift['unpaidBreakMinutes'],
            'grace_minutes' => $shift['graceMinutes'],
            'effective_from' => $shift['effectiveFrom'],
            'effective_to' => $shift['effectiveTo'],
        ];
    }

    /**
     * Team assignments are effective-dated rows: a removed team is end-dated (history stays resolvable),
     * an added team starts today — or with the template when the template itself is new.
     *
     * @param  list<string>  $teamIds
     */
    private function syncTeams(ShiftTemplate $template, array $teamIds, bool $new): void
    {
        $today = Tz::today();
        $utcToday = now()->toDateString();
        $templateFrom = $template->effective_from->toDateString();

        $active = ShiftAssignment::query()->where('shift_template_id', $template->id)->whereNotNull('team_id')
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', min($today, $utcToday)))->get();
        $kept = [];
        foreach ($active as $assignment) {
            if (in_array($assignment->team_id, $teamIds, true)) {
                $kept[$assignment->team_id] = true;
                if ($assignment->effective_to !== null) {
                    $assignment->forceFill(['effective_to' => null])->save();
                }

                continue;
            }
            $assignment->forceFill(['effective_to' => min(Tz::addDays($today, -1), Tz::addDays($utcToday, -1))])->save();
        }
        foreach ($teamIds as $teamId) {
            if (! isset($kept[$teamId])) {
                ShiftAssignment::query()->create([
                    'shift_template_id' => $template->id,
                    'team_id' => $teamId,
                    'effective_from' => $new ? $templateFrom : max($today, $templateFrom),
                ]);
            }
        }
    }

    /** Today's materialized rows follow the new schedule (past days keep theirs). */
    private function refreshToday(): void
    {
        $today = Tz::today();
        Outbox::emit('attendance.recompute', ['from' => $today, 'to' => $today]);
    }
}
