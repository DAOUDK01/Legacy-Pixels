<?php

use App\Models\AuthSession;
use App\Models\Employee;
use App\Models\IdempotencyKey;
use App\Models\Invitation;
use App\Models\Organization;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Support\Outbox;
use App\Support\Rbac;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| Platform commands (foundation)
|--------------------------------------------------------------------------
| Domain commands live in app/Console/Commands and register their own schedule
| in routes/schedules/*.php (loaded at the bottom of this file).
*/

Artisan::command('rbac:sync', function () {
    $this->info('Synced '.Rbac::sync().' role permissions.');
})->purpose('Copy the role -> permission map from config/rbac.php into the database');

Artisan::command('outbox:relay {--limit=200}', function () {
    $this->info('Processed '.Outbox::relay((int) $this->option('limit')).' outbox event(s).');
})->purpose('Deliver pending transactional outbox events (retries with backoff, dead-letters after max attempts)');

Artisan::command('portal:prune', function () {
    $keys = IdempotencyKey::query()->where('expires_at', '<', now())->delete();
    $sessions = AuthSession::query()->where('expires_at', '<', now()->subDays(7))->delete();
    $invites = Invitation::query()->withoutGlobalScopes()->where('status', 'PENDING')->where('expires_at', '<', now())->update(['status' => 'EXPIRED']);
    $this->info("Pruned $keys idempotency key(s), $sessions old session(s); expired $invites invitation(s).");
})->purpose('Remove expired idempotency keys and sessions; expire stale invitations');

/*
 | One-time operator procedure (specification section 4): creates the organization and its first
 | owner. Refuses to run once an owner exists, so it is effectively disabled after use.
 */
Artisan::command('portal:bootstrap-owner {email} {name} {--organization=Legacy Pixels} {--timezone=Asia/Karachi} {--currency=PKR}', function () {
    if (RoleAssignment::query()->withoutGlobalScopes()->where('role', 'OWNER')->exists()) {
        $this->error('An owner already exists. Bootstrap is disabled.');

        return 1;
    }
    Rbac::sync();
    $email = Str::lower(trim((string) $this->argument('email')));
    DB::transaction(function () use ($email) {
        $org = Organization::query()->create([
            'name' => $this->option('organization'), 'timezone' => $this->option('timezone'), 'payroll_currency' => $this->option('currency'),
            'status' => 'ACTIVE', 'active_policy_version' => 1, 'settings' => ['agentKillSwitch' => false],
        ]);
        // The provider subject is linked on first sign-in through the identity provider.
        $user = User::query()->create(['organization_id' => $org->id, 'email' => $email, 'display_name' => $this->argument('name'), 'status' => 'ACTIVE', 'mfa_enrolled' => false]);
        Employee::query()->create([
            'organization_id' => $org->id, 'user_id' => $user->id, 'employee_code' => 'LP-001', 'display_name' => $this->argument('name'),
            'title' => 'Owner', 'work_email' => $email, 'start_date' => now()->toDateString(), 'employment_status' => 'ACTIVE', 'timezone' => $org->timezone,
        ]);
        foreach (['OWNER', 'EMPLOYEE'] as $role) {
            RoleAssignment::query()->create([
                'organization_id' => $org->id, 'user_id' => $user->id, 'role' => $role, 'scope_type' => $role === 'OWNER' ? 'organization' : 'self',
                'valid_from' => now()->toDateString(), 'approved_by' => $user->id,
            ]);
        }
    });
    $this->info("Owner $email created. They can now sign in through the identity provider.");

    return 0;
})->purpose('One-time creation of the organization and its first owner');

Schedule::command('outbox:relay')->everyMinute()->withoutOverlapping();
Schedule::command('portal:prune')->hourly();

foreach (glob(__DIR__.'/schedules/*.php') ?: [] as $file) {
    require $file;
}

Artisan::command('portal:mail-test {to : Address to send the test message to}', function (string $to) {
    \Illuminate\Support\Facades\Mail::html(
        '<p>This is a test message from the Legacy Pixels Workforce Portal.</p><p>If you can read this, e-mail delivery works.</p>',
        fn ($m) => $m->to($to)->subject('[Legacy Pixels] Test e-mail')
    );
    $this->info('Sent with the "'.config('mail.default').'" mailer from '.config('mail.from.address').'.');
})->purpose('Send a test e-mail to check the mail settings');
