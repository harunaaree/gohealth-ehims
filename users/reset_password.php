<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/includes/permissions.php';

header('Cache-Control: no-store, private, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'");

require_authentication();

try {
    $user = app_current_user();
    $hasPermission = app_user_can('users.manage');
} catch (RuntimeException) {
    http_response_code(503);
    exit('Authentication is temporarily unavailable. Please try again later.');
}

if ($user === null || $user['role'] !== 'Administrator' || !$hasPermission) {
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
    exit('The password reset request was invalid. Reload User Management and try again.');
}

$userIdInput = $_POST['user_id'] ?? null;
$targetUserId = is_string($userIdInput)
    ? filter_var($userIdInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
    : false;

if ($targetUserId === false) {
    http_response_code(400);
    exit('The requested account is invalid.');
}

if ($targetUserId === $user['id']) {
    http_response_code(403);
    exit('You cannot reset your own password through User Management.');
}

$temporaryPassword = bin2hex(random_bytes(16));
$passwordHash = password_hash($temporaryPassword, PASSWORD_DEFAULT);
if ($passwordHash === false) {
    unset($temporaryPassword);
    http_response_code(500);
    exit('The password reset could not be completed. Please try again later.');
}

$pdo = null;
$resetSucceeded = false;
try {
    $pdo = require __DIR__ . '/../../app/config/database.php';
    $pdo->beginTransaction();

    $targetStatement = $pdo->prepare(
        'SELECT id
         FROM users
         WHERE id = :user_id
         LIMIT 1
         FOR UPDATE'
    );
    $targetStatement->execute(['user_id' => $targetUserId]);

    if ($targetStatement->fetchColumn() === false) {
        $pdo->rollBack();
        $errorMessage = 'The requested account was not found.';
    } else {
        $updateStatement = $pdo->prepare(
            'UPDATE users
             SET password_hash = :password_hash,
                 must_change_password = 1,
                 auth_version = auth_version + 1
             WHERE id = :user_id'
        );
        $updateStatement->execute([
            'password_hash' => $passwordHash,
            'user_id' => $targetUserId,
        ]);
        if ($updateStatement->rowCount() !== 1) {
            throw new RuntimeException('The target account was not updated.');
        }

        $auditStatement = $pdo->prepare(
            'INSERT INTO audit_logs (actor_user_id, action, entity_type, entity_id)
             VALUES (:actor_user_id, :action, :entity_type, :entity_id)'
        );
        $auditStatement->execute([
            'actor_user_id' => $user['id'],
            'action' => 'user.password_reset',
            'entity_type' => 'user',
            'entity_id' => $targetUserId,
        ]);

        $pdo->commit();
        $resetSucceeded = true;
    }
} catch (PDOException | RuntimeException) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $errorMessage = 'The password reset could not be completed. Please try again later.';
}

unset($passwordHash);

if (!$resetSucceeded) {
    unset($temporaryPassword);
    $_SESSION['user_management_error'] = $errorMessage;
    header('Location: index.php', true, 303);
    exit;
}

$escapedTemporaryPassword = htmlspecialchars(
    $temporaryPassword,
    ENT_QUOTES | ENT_SUBSTITUTE,
    'UTF-8'
);
unset($temporaryPassword);
header('Content-Type: text/html; charset=UTF-8');
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Temporary Password | GOHEALTH EHIMS</title>
    <link rel="stylesheet" href="../assets/css/admin-dashboard.css">
</head>
<body>
    <main class="account-security-page">
        <section class="account-security-panel" aria-labelledby="reset-heading">
            <p class="eyebrow">USER MANAGEMENT</p>
            <h1 id="reset-heading">Password reset complete</h1>
            <p class="welcome-message">
                Copy this temporary password and provide it securely to the user. It will not be shown again.
                The user must create a new password at their next login.
            </p>
            <p class="temporary-password" aria-label="Temporary password"><?= $escapedTemporaryPassword ?></p>
            <a class="primary-link" href="index.php">Return to User Management</a>
        </section>
    </main>
</body>
</html>
