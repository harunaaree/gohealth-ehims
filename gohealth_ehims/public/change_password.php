<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/includes/auth.php';
require_authentication();

try {
    $user = app_current_user();
} catch (RuntimeException) {
    http_response_code(503);
    exit('Authentication is temporarily unavailable. Please try again later.');
}

if ($user === null) {
    http_response_code(503);
    exit('Authentication is temporarily unavailable. Please try again later.');
}

$dashboardPath = $user['role'] === 'Administrator'
    ? 'index.php'
    : 'staff/index.php';
if (!$user['must_change_password']) {
    header('Location: ' . $dashboardPath, true, 303);
    exit;
}

$error = '';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'POST') {
    $newPassword = $_POST['new_password'] ?? null;
    $passwordConfirmation = $_POST['password_confirmation'] ?? null;
    unset($_POST['new_password'], $_POST['password_confirmation']);

    if (!app_has_valid_csrf_token($_POST['csrf_token'] ?? null)) {
        unset($newPassword, $passwordConfirmation);
        http_response_code(400);
        $error = 'The form expired or was invalid. Reload this page and try again.';
    } elseif (!is_string($newPassword) || !is_string($passwordConfirmation)) {
        http_response_code(400);
        $error = 'Enter and confirm a valid new password.';
    } else {
        $passwordLength = preg_match_all('/./us', $newPassword);
        if (
            $passwordLength === false
            || $passwordLength < 12
            || strlen($newPassword) > 72
            || strpos($newPassword, "\0") !== false
        ) {
            http_response_code(400);
            $error = 'Password must be at least 12 characters and no more than 72 bytes.';
        } elseif (!hash_equals($newPassword, $passwordConfirmation)) {
            http_response_code(400);
            $error = 'The password confirmation does not match.';
        } else {
            $passwordHash = password_hash($newPassword, PASSWORD_DEFAULT);
            unset($passwordConfirmation);

            if ($passwordHash === false) {
                unset($newPassword);
                http_response_code(500);
                $error = 'The password could not be changed. Please try again later.';
            } else {
                $pdo = null;
                $changeSucceeded = false;
                $sessionIsStale = false;
                $mustChangeWasCleared = false;

                try {
                    $pdo = require __DIR__ . '/../app/config/database.php';
                    $pdo->beginTransaction();

                    $accountStatement = $pdo->prepare(
                        'SELECT password_hash, must_change_password, auth_version
                         FROM users
                         WHERE id = :user_id
                         LIMIT 1
                         FOR UPDATE'
                    );
                    $accountStatement->execute(['user_id' => $user['id']]);
                    $account = $accountStatement->fetch();

                    if (
                        $account === false
                        || (int) $account['auth_version'] !== $user['auth_version']
                    ) {
                        $pdo->rollBack();
                        $sessionIsStale = true;
                    } elseif ((int) $account['must_change_password'] !== 1) {
                        $pdo->rollBack();
                        $mustChangeWasCleared = true;
                    } elseif (password_verify($newPassword, (string) $account['password_hash'])) {
                        $pdo->rollBack();
                        http_response_code(400);
                        $error = 'Choose a password different from the temporary password.';
                    } else {
                        $updateStatement = $pdo->prepare(
                            'UPDATE users
                             SET password_hash = :password_hash,
                                 must_change_password = 0,
                                 auth_version = auth_version + 1
                             WHERE id = :user_id
                               AND auth_version = :auth_version'
                        );
                        $updateStatement->execute([
                            'password_hash' => $passwordHash,
                            'user_id' => $user['id'],
                            'auth_version' => $user['auth_version'],
                        ]);

                        if ($updateStatement->rowCount() !== 1) {
                            throw new RuntimeException('The account changed during password update.');
                        }

                        $auditStatement = $pdo->prepare(
                            'INSERT INTO audit_logs (actor_user_id, action, entity_type, entity_id)
                             VALUES (:actor_user_id, :action, :entity_type, :entity_id)'
                        );
                        $auditStatement->execute([
                            'actor_user_id' => $user['id'],
                            'action' => 'user.password_changed',
                            'entity_type' => 'user',
                            'entity_id' => $user['id'],
                        ]);

                        $pdo->commit();
                        $changeSucceeded = true;
                    }
                } catch (PDOException | RuntimeException) {
                    if ($pdo instanceof PDO && $pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    http_response_code(500);
                    $error = 'The password could not be changed. Please try again later.';
                } finally {
                    unset($passwordHash, $newPassword);
                }

                if ($sessionIsStale) {
                    app_invalidate_session();
                    header('Location: login.php', true, 303);
                    exit;
                }
                if ($mustChangeWasCleared) {
                    header('Location: ' . $dashboardPath, true, 303);
                    exit;
                }
                if ($changeSucceeded) {
                    if (!session_regenerate_id(true)) {
                        http_response_code(503);
                        exit('Your password was changed, but the session could not be renewed. Sign in again with your new password.');
                    }

                    $_SESSION = [
                        'user' => [
                            'id' => $user['id'],
                            'username' => $user['username'],
                            'role' => $user['role'],
                            'auth_version' => $user['auth_version'] + 1,
                            'must_change_password' => false,
                        ],
                        'csrf_token' => bin2hex(random_bytes(32)),
                    ];
                    unset($GLOBALS['app_current_user_cache']);
                    header('Location: ' . $dashboardPath, true, 303);
                    exit;
                }
            }
        }
    }
    unset($newPassword, $passwordConfirmation);
} elseif ($method !== 'GET') {
    header('Allow: GET, POST');
    http_response_code(405);
    exit('Method not allowed.');
}

$csrfToken = app_csrf_token();
$escape = static fn (mixed $value): string => htmlspecialchars(
    (string) $value,
    ENT_QUOTES | ENT_SUBSTITUTE,
    'UTF-8'
);
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Change Password | GOHEALTH EHIMS</title>
    <link rel="stylesheet" href="assets/css/admin-dashboard.css">
</head>
<body>
    <main class="account-security-page">
        <section class="account-security-panel" aria-labelledby="password-heading">
            <p class="eyebrow">ACCOUNT SECURITY</p>
            <h1 id="password-heading">Create a new password</h1>
            <p class="welcome-message">
                Your temporary password must be replaced before you can access the system.
            </p>
            <?php if ($error !== ''): ?>
                <p class="error-message" role="alert"><?= $escape($error) ?></p>
            <?php endif; ?>
            <form class="record-edit-form account-security-form" method="post" action="change_password.php">
                <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                <div class="form-field">
                    <label for="new-password">New password</label>
                    <input id="new-password" name="new_password" type="password"
                           autocomplete="new-password" minlength="12" required>
                </div>
                <div class="form-field">
                    <label for="password-confirmation">Confirm new password</label>
                    <input id="password-confirmation" name="password_confirmation" type="password"
                           autocomplete="new-password" minlength="12" required>
                </div>
                <div class="form-actions">
                    <button class="primary-button" type="submit">Save new password</button>
                </div>
            </form>
            <form class="account-security-logout" method="post" action="logout.php">
                <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                <button class="secondary-link" type="submit">Log out</button>
            </form>
        </section>
    </main>
</body>
</html>
