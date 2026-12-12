<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

function app_user_can(string $permission): bool
{
    $user = app_current_user();
    if ($user === null) {
        return false;
    }

    $permissionsByRole = [
        'Administrator' => [
            'staff.dashboard',
            'enrollees.view',
            'enrollees.register',
            'enrollees.edit',
            'enrollees.print',
            'enrollees.export',
            'enrollees.id_card',
            'audit_logs.view',
            'reports.view',
            'users.manage',
            'hcp.manage',
        ],
        'Enrolment Officer' => [
            'staff.dashboard',
            'enrollees.view',
            'enrollees.register',
            'enrollees.edit',
            'enrollees.id_card',
        ],
        'Audit Officer' => [
            'staff.dashboard',
            'audit_logs.view',
            'reports.view',
        ],
        'Reports Officer' => [
            'staff.dashboard',
            'reports.view',
        ],
        'General Staff' => [
            'staff.dashboard',
            'enrollees.view',
            'enrollees.print',
            'enrollees.export',
        ],
    ];

    $role = $user['role'];
    if ($role === 'Staff') {
        $role = 'General Staff';
    }

    return isset($permissionsByRole[$role])
        && in_array($permission, $permissionsByRole[$role], true);
}

function app_user_has_role(string $role): bool
{
    $user = app_current_user();
    if ($user === null) {
        return false;
    }

    if ($user['role'] === 'Staff') {
        return $role === 'General Staff';
    }

    return in_array($role, [
        'Administrator',
        'Enrolment Officer',
        'Audit Officer',
        'Reports Officer',
        'General Staff',
    ], true) && $user['role'] === $role;
}
