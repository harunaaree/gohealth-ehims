<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/includes/permissions.php';
require_authentication();

try {
    $user = app_current_user();
    $hasPermission = app_user_can('users.manage');
} catch (RuntimeException) {
    http_response_code(503);
    exit('Authentication is temporarily unavailable. Please try again later.');
}

if ($user === null || !$hasPermission) {
    http_response_code(403);
    exit('Access denied.');
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('Method not allowed.');
}

if (!app_has_valid_csrf_token($_POST['csrf_token'] ?? null)) {
    http_response_code(400);
    exit('The form expired or was invalid. Reload the page and try again.');
}

$userIdInput = $_POST['user_id'] ?? null;
$action = $_POST['action'] ?? null;
$userId = is_string($userIdInput)
    ? filter_var($userIdInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
    : false;

if ($userId === false || !is_string($action) || !in_array($action, ['activate', 'deactivate'], true)) {
    http_response_code(400);
    exit('The requested account action is invalid.');
}

if ($action === 'deactivate' && $userId === $user['id']) {
    $_SESSION['user_management_error'] = 'You cannot deactivate your own account.';
    header('Location: index.php', true, 303);
    exit;
}

$pdo = null;
try {
    $pdo = require __DIR__ . '/../../app/config/database.php';
    $pdo->beginTransaction();

    $administratorRoleStatement = $pdo->prepare(
        'SELECT id FROM roles WHERE role_name = :role_name LIMIT 1 FOR UPDATE'
    );
    $administratorRoleStatement->execute(['role_name' => 'Administrator']);
    $administratorRoleId = $administratorRoleStatement->fetchColumn();

    if ($administratorRoleId === false) {
        throw new RuntimeException('Administrator role is unavailable.');
    }

    $administratorLockStatement = $pdo->prepare(
        'SELECT id, is_active
         FROM users
         WHERE role_id = :role_id
         ORDER BY id
         FOR UPDATE'
    );
    $administratorLockStatement->execute(['role_id' => $administratorRoleId]);
    $administrators = $administratorLockStatement->fetchAll();

    $targetStatement = $pdo->prepare(
        'SELECT id, role_id, is_active
         FROM users
         WHERE id = :user_id
         LIMIT 1
         FOR UPDATE'
    );
    $targetStatement->execute(['user_id' => $userId]);
    $target = $targetStatement->fetch();

    if ($target === false) {
        $pdo->rollBack();
        $_SESSION['user_management_error'] = 'The requested account was not found.';
    } else {
        $isCurrentlyActive = (int) $target['is_active'] === 1;
        $shouldBeActive = $action === 'activate';

        if (!$shouldBeActive && (int) $target['role_id'] === (int) $administratorRoleId && $isCurrentlyActive) {
            $activeAdministratorCount = 0;
            foreach ($administrators as $administrator) {
                if ((int) $administrator['is_active'] === 1) {
                    $activeAdministratorCount++;
                }
            }

            if ($activeAdministratorCount <= 1) {
                $pdo->rollBack();
                $_SESSION['user_management_error'] = 'The last active Administrator cannot be deactivated.';
                header('Location: index.php', true, 303);
                exit;
            }
        }

        if ($isCurrentlyActive === $shouldBeActive) {
            $pdo->commit();
            $_SESSION['user_management_success'] = $shouldBeActive
                ? 'The account is already active.'
                : 'The account is already inactive.';
        } else {
            $updateStatement = $pdo->prepare(
                'UPDATE users SET is_active = :is_active WHERE id = :user_id'
            );
            $updateStatement->execute([
                'is_active' => $shouldBeActive ? 1 : 0,
                'user_id' => $userId,
            ]);

            $auditStatement = $pdo->prepare(
                'INSERT INTO audit_logs (actor_user_id, action, entity_type, entity_id)
                 VALUES (:actor_user_id, :action, :entity_type, :entity_id)'
            );
            $auditStatement->execute([
                'actor_user_id' => $user['id'],
                'action' => $shouldBeActive ? 'user.activated' : 'user.deactivated',
                'entity_type' => 'user',
                'entity_id' => $userId,
            ]);

            $pdo->commit();
            $_SESSION['user_management_success'] = $shouldBeActive
                ? 'Account activated successfully.'
                : 'Account deactivated successfully.';
        }
    }
} catch (PDOException | RuntimeException) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    $_SESSION['user_management_error'] = 'The account status could not be changed. Please try again later.';
}

header('Location: index.php', true, 303);
exit;
