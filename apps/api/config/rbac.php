<?php

/*
|--------------------------------------------------------------------------
| Role -> permission grants (specification section 3)
|--------------------------------------------------------------------------
| Permissions are "action.resource:scope" where scope is one of
| organization | team | project | self. The server denies by default.
| `php artisan rbac:sync` copies this map into the role_permissions table,
| which is what the API reads at runtime. Keep in sync with the portal's
| src/lib/rbac.ts (the portal only uses it for navigation hints).
*/

$config = [

    'labels' => [
        'OWNER' => 'Owner',
        'ADMIN' => 'Administrator',
        'HR' => 'HR',
        'PAYROLL' => 'Payroll officer',
        'MANAGER' => 'Manager',
        'REVIEWER' => 'Reviewer / team lead',
        'EMPLOYEE' => 'Employee',
        'AUDITOR' => 'Auditor',
    ],

    // Roles that require MFA at the identity provider and may only be granted by the owner.
    'privileged' => ['OWNER', 'ADMIN', 'HR', 'PAYROLL'],

    'roles' => [
        'OWNER' => [
            'dashboard.owner:organization',
            'project.read:organization', 'project.manage:organization',
            'task.read:organization', 'task.manage:organization',
            'submission.read:organization',
            'employee.read:organization', 'employee.private.read:organization',
            'attendance.read:organization', 'attendance.approve:organization',
            'leave.read:organization', 'overtime.read:organization',
            'monitoring.summary.read:organization', 'monitoring.evidence.read:organization',
            'monitoring.restrict:organization',
            'score.read:organization', 'score.override:organization', 'score.dispute.resolve:organization',
            'payroll.read:organization', 'payroll.approve:organization', 'payroll.reopen:organization',
            'compensation.read:organization',
            'asset.read:organization',
            'policy.read:organization', 'policy.approve:organization',
            'role.assign:organization', 'team.manage:organization',
            'report.read:organization', 'audit.read:organization',
            'admin.settings:organization', 'device.read:organization',
            'analytics.read:organization',
        ],
        'ADMIN' => [
            'project.read:organization',
            'employee.read:organization', 'user.invite:organization', 'user.deactivate:organization',
            'role.assign:organization', 'team.manage:organization',
            'device.read:organization', 'device.revoke:organization',
            'policy.read:organization', 'policy.draft:organization',
            'admin.settings:organization', 'media.health.read:organization',
            'audit.read:organization', 'asset.read:organization',
        ],
        'HR' => [
            'employee.read:organization', 'employee.private.read:organization', 'employee.manage:organization',
            'user.invite:organization',
            'attendance.read:organization', 'attendance.approve:organization',
            'shift.manage:organization',
            'leave.read:organization', 'leave.approve:organization',
            'overtime.read:organization',
            'asset.read:organization', 'asset.manage:organization',
            'policy.read:organization', 'policy.draft:organization',
            'report.read:organization', 'monitoring.summary.read:organization',
        ],
        'PAYROLL' => [
            'employee.read:organization',
            'compensation.read:organization',
            'payroll.read:organization', 'payroll.prepare:organization', 'payroll.export:organization',
            'overtime.read:organization', 'overtime.validate:organization',
            'attendance.read:organization',
            'report.read:organization',
        ],
        'MANAGER' => [
            'dashboard.manager:team',
            'project.read:team', 'project.manage:team',
            'task.read:team', 'task.manage:team',
            'submission.read:team',
            'employee.read:team',
            'attendance.read:team', 'attendance.recommend:team',
            'leave.read:team', 'leave.recommend:team',
            'overtime.read:team', 'overtime.recommend:team',
            'worklog.review:team',
            'monitoring.summary.read:team',
            'score.read:team',
            'report.read:team',
        ],
        'REVIEWER' => [
            'project.read:project', 'task.read:project',
            'submission.read:project', 'submission.review:project',
        ],
        'EMPLOYEE' => [
            'project.read:self', 'task.read:self', 'task.work:self',
            'submission.create:self',
            'attendance.read:self', 'attendance.event:self', 'attendance.correct:self',
            'leave.read:self', 'leave.request:self',
            'overtime.request:self',
            'monitoring.summary.read:self', 'monitoring.evidence.read:self',
            'score.read:self', 'score.dispute:self',
            'payslip.read:self',
            'asset.read:self',
            'employee.read:self',
        ],
        'AUDITOR' => [
            'project.read:organization', 'task.read:organization',
            'attendance.read:organization', 'leave.read:organization',
            'audit.read:organization', 'report.read:organization',
            'employee.read:organization',
        ],
    ],
];

/*
| The owner holds every permission in the system: its own list above plus, for every action granted
| to any other role, that action at organization scope (the broadest scope, which subsumes team,
| project and self grants). Computed here so a permission added to any role reaches the owner too.
| Deterministic: the owner's own list first, then the remaining permissions sorted, no duplicates.
*/
$ownerExtra = [];
foreach ($config['roles'] as $permissions) {
    foreach ($permissions as $permission) {
        $ownerExtra[] = explode(':', $permission)[0].':organization';
    }
}
$ownerExtra = array_values(array_diff(array_unique($ownerExtra), $config['roles']['OWNER']));
sort($ownerExtra);
$config['roles']['OWNER'] = array_values(array_unique(array_merge($config['roles']['OWNER'], $ownerExtra)));

return $config;
