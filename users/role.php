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
    exit('The role change request was invalid. Reload the page and try again.');
}

$userIdInput = $_POST['user_id'] ?? null;
$roleName = $_POST['role_name'] ?? null;
$userId = is_string($userIdInput)
    ? filter_var($userIdInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
    : false;
$approvedRoles = [
    'Enrolment Officer',
    'Audit Officer',
    'Reports Officer',
    'General Staff',
];

if (
    $userId === false
    || !is_string($roleName)
    || !in_array($roleName, $approvedRoles, true)
) {
    http_response_code(400);
    exit('The requested role change is invalid.');
}

if ($userId === $user['id']) {
    http_response_code(403);
    exit('Access denied.');
}

$pdo = null;
try {
    $pdo = require __DIR__ . '/../../app/config/database.php';
    $pdo->beginTransaction();

    $targetStatement = $pdo->prepare(
        'SELECT u.id, u.role_id, r.role_name
         FROM users AS u
         LEFT JOIN roles AS r ON r.id = u.role_id
         WHERE u.id = :user_id
         LIMIT 1
         FOR UPDATE'
    );
    $targetStatement->execute(['user_id' => $userId]);
    $target = $targetStatement->fetch();

    if ($target === false) {
        $pdo->rollBack();
        $_SESSION['user_management_error'] = 'The requested account was not found.';
        header('Location: index.php', true, 303);
        exit;
    }

    if ($target['role_name'] === 'Administrator') {
        $pdo->rollBack();
        http_response_code(403);
        exit('Access denied.');
    }

    if (!is_string($target['role_name'])) {
        $pdo->rollBack();
        $_SESSION['user_management_error'] = 'The account role could not be verified. No changes were made.';
        header('Location: index.php', true, 303);
        exit;
    }

    $roleStatement = $pdo->prepare(
        'SELECT id
         FROM roles
         WHERE role_name = :role_name
         LIMIT 1
         FOR UPDATE'
    );
    $roleStatement->execute(['role_name' => $roleName]);
    $newRoleId = $roleStatement->fetchColumn();

    if ($newRoleId === false) {
        $pdo->rollBack();
        $_SESSION['user_management_error'] = 'The selected department role is unavailable. Apply the approved department-role migration before changing staff roles.';
        header('Location: index.php', true, 303);
        exit;
    }

    if ((int) $target['role_id'] === (int) $newRoleId) {
        $pdo->commit();
        $_SESSION['user_management_success'] = 'The account already has that role.';
        header('Location: index.php', true, 303);
        exit;
    }

    $updateStatement = $pdo->prepare(
        'UPDATE users
         SET role_id = :role_id
         WHERE id = :user_id'
    );
    $updateStatement->execute([
        'role_id' => $newRoleId,
        'user_id' => $userId,
    ]);

    $details = json_encode([
        'previous_role' => $target['role_name'],
        'new_role' => $roleName,
    ], JSON_THROW_ON_ERROR);

    $auditStatement = $pdo->prepare(
        'INSERT INTO audit_logs (actor_user_id, action, entity_type, entity_id, details)
         VALUES (:actor_user_id, :action, :entity_type, :entity_id, :details)'
    );
    $auditStatement->execute([
        'actor_user_id' => $user['id'],
        'action' => 'user.role_changed',
        'entity_type' => 'user',
        'entity_id' => $userId,
        'details' => $details,
    ]);

    $pdo->commit();
    $_SESSION['user_management_success'] = 'Staff role updated successfully.';
} catch (PDOException | RuntimeException | JsonException) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    $_SESSION['user_management_error'] = 'The staff role could not be changed. Please try again later.';
}

header('Location: index.php', true, 303);
exit;
