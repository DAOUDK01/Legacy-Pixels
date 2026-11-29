<?php

namespace App\Http\Controllers\V1\People;

use App\Domain\People\Directory;
use App\Domain\People\OffboardingChecklist;
use App\Domain\People\StatusChanges;
use App\Domain\People\Teams;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\EmployeePrivateProfile;
use App\Models\PolicyAcknowledgement;
use App\Models\Team;
use App\Models\User;
use App\Support\Api;
use App\Support\Audit;
use App\Support\Authz;
use App\Support\Versioning;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Employee directory, HR profile, status changes and the offboarding checklist
 * (specification sections 4 and 15). Compensation is not exposed by any of these routes.
 */
class EmployeeController extends Controller
{
    /** Contact fields an employee may change on their own record. */
    private const SELF_FIELDS = ['workPhone'];

    /** Controlled fields: HR only (employee.manage). */
    private const HR_FIELDS = ['workPhone', 'title', 'teamId', 'managerId', 'displayName', 'workEmail', 'startDate', 'endDate', 'timezone', 'avatarColor'];

    /** Private HR fields: HR with employee.private.read. */
    private const PRIVATE_FIELDS = ['legalName', 'paymentReference', 'emergencyContactName', 'emergencyContactPhone'];

    /** Private fields nobody may approve on their own record. */
    private const NO_SELF_APPROVAL = ['legalName', 'paymentReference'];

    private const PHONE = '/^[+0-9 ()-]{6,20}$/';

    public function index(Request $request): JsonResponse
    {
        Authz::require('employee.read');
        $visible = Authz::visibleEmployees('employee.read');
        $team = (string) $request->query('team', '');
        $status = (string) $request->query('status', '');
        $q = trim((string) $request->query('q', ''));

        $employees = Employee::query()
            ->when($visible !== 'all', fn ($b) => $b->whereIn('id', $visible))
            ->when($team !== '', fn ($b) => $b->where('team_id', $team))
            ->when($status !== '', fn ($b) => $b->where('employment_status', $status))
            ->get()
            ->filter(fn (Employee $e) => Api::searchMatches($q, $e->display_name, $e->employee_code, $e->title, $e->work_email))
            ->sort(fn (Employee $a, Employee $b) => strcasecmp($a->display_name, $b->display_name) ?: strcmp($a->id, $b->id))
            ->values();

        return response()->json(['items' => Directory::rows($employees)]);
    }

    public function show(string $id): JsonResponse
    {
        $employee = Directory::find($id);
        $self = Authz::isSelf($employee->id);

        return response()->json(Directory::row($employee) + [
            'isSelf' => $self,
            'canEditContact' => $self || Authz::can('employee.manage'),
            'canManage' => Directory::canManagePeople(),
            'canReadPrivate' => Directory::canReadPrivate($employee->id),
        ]);
    }

    /**
     * Private HR record behind its own permission boundary. Every read by someone other than the
     * employee is audited, and so is every denied attempt.
     */
    public function privateProfile(Request $request, string $id): JsonResponse
    {
        $employee = Employee::query()->find($id);
        if ($employee === null) {
            Api::notFound('Employee not found.');
        }
        $self = Authz::isSelf($employee->id);
        if (! Authz::canSeeEmployee('employee.read', $employee->id)) {
            Audit::denied('employee.private.read', 'Employee', $employee->id, 'Employee is outside the caller\'s scope');
            Api::notFound('Employee not found.');
        }
        if (! $self && ! Authz::can('employee.private.read')) {
            Audit::denied('employee.private.read', 'Employee', $employee->id, 'Missing employee.private.read');
            Api::forbidden('Private HR records are restricted to HR and the owner.');
        }

        $profile = EmployeePrivateProfile::query()->find($employee->id);
        if ($profile === null) {
            Api::notFound('No private profile on record.');
        }
        if (! $self) {
            $reason = trim((string) $request->query('reason', ''));
            Audit::log('employee.private.read', 'Employee', $employee->id, ['reason' => $reason !== '' ? mb_substr($reason, 0, 500) : null]);
        }

        // Allow-listed serialization: the payment reference only ever leaves masked.
        return response()->json($profile->toApi() + Api::compact([
            'startDate' => $employee->start_date?->toDateString(),
            'endDate' => $employee->end_date?->toDateString(),
        ]) + [
            'documents' => Api::list(EmployeeDocument::query()->where('employee_id', $employee->id)->orderBy('uploaded_at')->orderBy('id')->get()),
            'acknowledgements' => PolicyAcknowledgement::query()->where('employee_id', $employee->id)->orderByDesc('acknowledged_at')->get()
                ->map(fn (PolicyAcknowledgement $a) => ['policyType' => $a->policy_type, 'version' => (int) $a->version, 'acknowledgedAt' => Api::ts($a->acknowledged_at)])->all(),
        ]);
    }

    /**
     * Edit a profile. The employee may change permitted contact fields; HR changes controlled fields.
     * There is no generic entity update: every accepted key is listed above.
     */
    public function update(Request $request, string $id): JsonResponse
    {
        $body = $request->json()->all();

        $row = DB::transaction(function () use ($request, $id, $body): array {
            Directory::find($id);
            $employee = Employee::query()->lockForUpdate()->findOrFail($id);
            $self = Authz::isSelf($employee->id);
            $hr = Authz::can('employee.manage');
            if (! $self && ! $hr) {
                Api::forbidden("You can't edit this profile.");
            }
            // Only an owner edits an owner's record; every other privileged profile stays editable by HR.
            if (! $self && ! Authz::hasRole('OWNER') && $employee->user_id !== null
                && ($owner = User::query()->find($employee->user_id)) !== null
                && in_array('OWNER', Authz::rolesForUser($owner), true)) {
                Api::forbidden("Only the owner can edit the owner's profile.");
            }
            Versioning::check($request, $employee, false, Directory::row($employee));

            $allowed = $hr ? array_merge(self::HR_FIELDS, Authz::can('employee.private.read') ? self::PRIVATE_FIELDS : []) : self::SELF_FIELDS;
            $unknown = array_values(array_diff(array_map('strval', array_keys($body)), $allowed));
            if ($unknown !== []) {
                Api::validation(array_fill_keys($unknown, "This field can't be changed here."), 'Some fields are controlled and need HR approval.');
            }
            if ($body === []) {
                Api::validation([], 'No changes were provided.');
            }
            if ($self) {
                $own = array_values(array_intersect(array_keys($body), self::NO_SELF_APPROVAL));
                if ($own !== []) {
                    Api::validation(array_fill_keys($own, 'Another HR user must change this on your own record.'), 'Some fields are controlled and need HR approval.');
                }
            }

            [$changes, $private, $team] = $this->validateChanges($employee, $body);

            $before = [];
            foreach (array_keys($changes) as $column) {
                $before[\Illuminate\Support\Str::camel($column)] = $employee->getAttribute($column) instanceof \DateTimeInterface
                    ? $employee->getAttribute($column)->format('Y-m-d') : $employee->getAttribute($column);
            }
            $employee->forceFill($changes);
            Versioning::bump($employee);
            $employee->save();
            if ($team !== null) {
                Teams::moveEmployee($employee, $team->id);
            }

            if ($private !== []) {
                $profile = EmployeePrivateProfile::query()->lockForUpdate()->find($employee->id);
                if ($profile === null) {
                    $profile = new EmployeePrivateProfile(['employee_id' => $employee->id, 'legal_name' => $employee->display_name]);
                }
                foreach (array_keys($private) as $column) {
                    $before[\Illuminate\Support\Str::camel($column)] = $profile->getAttribute($column);
                }
                $profile->forceFill($private)->save();
            }

            // Private values are redacted by the audit trail; only the fact of the change is kept.
            Audit::log('employee.update', 'Employee', $employee->id, ['before' => $before, 'after' => $body]);

            return Directory::row($employee->refresh());
        });

        return response()->json($row);
    }

    /**
     * @return array{0:array<string,mixed>,1:array<string,mixed>,2:?Team} [employee columns, private profile columns, new team]
     */
    private function validateChanges(Employee $employee, array $body): array
    {
        $errors = [];
        $changes = [];
        $private = [];
        $team = null;
        $has = static fn (string $key): bool => array_key_exists($key, $body);
        $text = static fn (string $key): ?string => is_string($body[$key] ?? null) ? trim($body[$key]) : null;
        $isDate = static fn (mixed $v): bool => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1 && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4));

        if ($has('workPhone')) {
            if (! is_string($body['workPhone']) || ! preg_match(self::PHONE, $body['workPhone'])) {
                $errors['workPhone'] = 'Enter a valid phone number.';
            } else {
                $changes['work_phone'] = $body['workPhone'];
            }
        }
        if ($has('title')) {
            if (! is_string($body['title']) || mb_strlen($body['title']) > 120) {
                $errors['title'] = 'Enter a title of at most 120 characters.';
            } else {
                $changes['title'] = trim($body['title']);
            }
        }
        if ($has('displayName')) {
            $name = $text('displayName');
            if ($name === null || $name === '' || mb_strlen($name) > 120) {
                $errors['displayName'] = 'Display name is required.';
            } else {
                $changes['display_name'] = $name;
            }
        }
        if ($has('workEmail')) {
            $email = $text('workEmail');
            if ($email === null || ! filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190) {
                $errors['workEmail'] = 'Enter a valid work email.';
            } else {
                $changes['work_email'] = mb_strtolower($email);
            }
        }
        if ($has('teamId')) {
            if ($body['teamId'] === null || $body['teamId'] === '') {
                $changes['team_id'] = null;
            } elseif (! is_string($body['teamId']) || ($team = Team::query()->find($body['teamId'])) === null) {
                $errors['teamId'] = 'Choose a team.';
            } else {
                $changes['team_id'] = $team->id;
            }
        }
        if ($has('managerId')) {
            $managerId = $body['managerId'];
            if ($managerId === null || $managerId === '') {
                $changes['manager_id'] = null;
            } elseif ($managerId === $employee->id) {
                $errors['managerId'] = "An employee can't manage themselves.";
            } elseif (! is_string($managerId) || ($manager = Employee::query()->find($managerId)) === null) {
                $errors['managerId'] = 'Choose a manager.';
            } elseif ($manager->employment_status === 'OFFBOARDED') {
                $errors['managerId'] = "An offboarded employee can't be a manager.";
            } elseif ($this->reportsTo($manager, $employee->id)) {
                $errors['managerId'] = 'This would create a reporting loop.';
            } else {
                $changes['manager_id'] = $manager->id;
            }
        }
        if ($has('timezone')) {
            $zone = $text('timezone');
            if ($zone === null || ! in_array($zone, timezone_identifiers_list(), true)) {
                $errors['timezone'] = 'Use an IANA timezone such as Asia/Karachi.';
            } else {
                $changes['timezone'] = $zone;
            }
        }
        if ($has('avatarColor')) {
            $color = $text('avatarColor');
            if ($color === null || ! preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
                $errors['avatarColor'] = 'Use a colour like #64748b.';
            } else {
                $changes['avatar_color'] = strtolower($color);
            }
        }
        if ($has('startDate')) {
            if (! $isDate($body['startDate'])) {
                $errors['startDate'] = 'Enter a valid date.';
            } else {
                $changes['start_date'] = $body['startDate'];
            }
        }
        if ($has('endDate')) {
            if ($body['endDate'] === null || $body['endDate'] === '') {
                $changes['end_date'] = null;
            } elseif (! $isDate($body['endDate'])) {
                $errors['endDate'] = 'Enter a valid date.';
            } else {
                $changes['end_date'] = $body['endDate'];
            }
        }
        if (! isset($errors['startDate']) && ! isset($errors['endDate'])) {
            $start = $changes['start_date'] ?? $employee->start_date?->toDateString();
            $end = array_key_exists('end_date', $changes) ? $changes['end_date'] : $employee->end_date?->toDateString();
            if ($end !== null && $start !== null && $end < $start && ($has('startDate') || $has('endDate'))) {
                $errors[$has('endDate') ? 'endDate' : 'startDate'] = 'The end date must be on or after the start date.';
            }
        }

        if ($has('legalName')) {
            $legal = $text('legalName');
            if ($legal === null || $legal === '' || mb_strlen($legal) > 190) {
                $errors['legalName'] = 'Legal name is required.';
            } else {
                $private['legal_name'] = $legal;
            }
        }
        if ($has('paymentReference')) {
            $ref = $body['paymentReference'];
            if ($ref === null || $ref === '') {
                $private['payment_reference'] = null;
            } elseif (! is_string($ref) || mb_strlen(trim($ref)) < 4 || mb_strlen($ref) > 64) {
                $errors['paymentReference'] = 'Enter a payment reference of 4 to 64 characters.';
            } else {
                $private['payment_reference'] = trim($ref);
            }
        }
        if ($has('emergencyContactName')) {
            $value = $body['emergencyContactName'];
            if ($value !== null && (! is_string($value) || mb_strlen($value) > 190)) {
                $errors['emergencyContactName'] = 'Enter a name of at most 190 characters.';
            } else {
                $private['emergency_contact_name'] = $value === null || trim($value) === '' ? null : trim($value);
            }
        }
        if ($has('emergencyContactPhone')) {
            $value = $body['emergencyContactPhone'];
            if ($value === null || $value === '') {
                $private['emergency_contact_phone'] = null;
            } elseif (! is_string($value) || ! preg_match(self::PHONE, $value)) {
                $errors['emergencyContactPhone'] = 'Enter a valid phone number.';
            } else {
                $private['emergency_contact_phone'] = $value;
            }
        }

        if ($errors !== []) {
            Api::validation($errors);
        }

        return [$changes, $private, $team];
    }

    /** True when $candidate already reports (directly or indirectly) to $employeeId. */
    private function reportsTo(Employee $candidate, string $employeeId): bool
    {
        $seen = [];
        $current = $candidate;
        while ($current !== null && $current->manager_id !== null && ! isset($seen[$current->id])) {
            if ($current->manager_id === $employeeId) {
                return true;
            }
            $seen[$current->id] = true;
            $current = Employee::query()->find($current->manager_id);
        }

        return false;
    }

    /** Suspend, reactivate or offboard — one transaction, access revoked immediately, nothing deleted. */
    public function status(Request $request, string $id): JsonResponse
    {
        if (! Directory::canManagePeople()) {
            Api::forbidden('Only HR or administrators can change employment status.');
        }
        $data = Api::input($request, ['action' => 'required|string', 'reason' => 'nullable|string|max:1000']);

        $row = DB::transaction(function () use ($request, $id, $data): array {
            Directory::find($id);
            $employee = Employee::query()->lockForUpdate()->findOrFail($id);
            Versioning::check($request, $employee, false, Directory::row($employee));
            if (! in_array($data['action'], StatusChanges::ACTIONS, true)) {
                Api::validation(['action' => 'Unknown action.']);
            }
            StatusChanges::apply($employee, $data['action'], Api::reason($request));

            return Directory::row($employee->refresh());
        });

        return response()->json($row);
    }

    /**
     * DELETE /employees/{id} {reason?} (If-Match optional) — soft delete. Refused for your own record and
     * for an owner; the account is closed like an offboarding before the row is soft-deleted.
     */
    public function destroy(Request $request, string $id): JsonResponse
    {
        Authz::require('employee.manage', 'Only HR or the owner can delete employees.');
        $data = Api::input($request, ['reason' => 'nullable|string|max:1000']);
        $reason = trim((string) ($data['reason'] ?? ''));

        DB::transaction(function () use ($request, $id, $reason): void {
            Directory::find($id);
            $employee = Employee::query()->lockForUpdate()->findOrFail($id);
            Versioning::check($request, $employee, false, Directory::row($employee));
            StatusChanges::delete($employee, $reason !== '' ? $reason : null);
        });

        return response()->json(['ok' => true]);
    }

    public function offboarding(string $id): JsonResponse
    {
        if (! Directory::canManagePeople()) {
            Api::forbidden('Offboarding is managed by HR and administrators.');
        }

        return response()->json(OffboardingChecklist::for(Directory::find($id)));
    }
}
