<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/includes/permissions.php';
require_once __DIR__ . '/../../app/includes/sidebar.php';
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

$error = '';
$username = '';
$selectedRole = '';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$approvedRoles = [
    'Enrolment Officer',
    'Audit Officer',
    'Reports Officer',
    'General Staff',
];
$availableRoles = [];
$rolesReady = false;
$rolesLookupFailed = false;
$pdo = null;

try {
    $pdo = require __DIR__ . '/../../app/config/database.php';
    $roleStatement = $pdo->prepare(
        'SELECT id, role_name
         FROM roles
         WHERE role_name IN (
             :enrolment_officer,
             :audit_officer,
             :reports_officer,
             :general_staff
         )
         ORDER BY role_name'
    );
    $roleStatement->execute([
        'enrolment_officer' => 'Enrolment Officer',
        'audit_officer' => 'Audit Officer',
        'reports_officer' => 'Reports Officer',
        'general_staff' => 'General Staff',
    ]);
    foreach ($roleStatement->fetchAll() as $roleRow) {
        $availableRoles[$roleRow['role_name']] = (int) $roleRow['id'];
    }
    $rolesReady = count($availableRoles) === count($approvedRoles)
        && count(array_diff($approvedRoles, array_keys($availableRoles))) === 0;
} catch (PDOException | RuntimeException) {
    $rolesLookupFailed = true;
    http_response_code(503);
}

if ($method === 'POST') {
    $submittedUsername = $_POST['username'] ?? null;
    $submittedRole = $_POST['role_name'] ?? null;
    $password = $_POST['password'] ?? null;
    $passwordConfirmation = $_POST['password_confirmation'] ?? null;
    unset($_POST['password'], $_POST['password_confirmation']);

    if (!app_has_valid_csrf_token($_POST['csrf_token'] ?? null)) {
        unset($password, $passwordConfirmation);
        http_response_code(400);
        $error = 'The form expired or was invalid. Reload this page and try again.';
    } elseif ($rolesLookupFailed) {
        http_response_code(503);
        $error = 'Department roles could not be loaded. Please try again later.';
        unset($password, $passwordConfirmation);
    } elseif (!$rolesReady) {
        http_response_code(503);
        $error = 'Department roles are not configured. An administrator must apply the approved department-role migration before staff accounts can be created.';
        unset($password, $passwordConfirmation);
    } else {
        if (
            !is_string($submittedUsername)
            || !is_string($submittedRole)
            || !is_string($password)
            || !is_string($passwordConfirmation)
        ) {
            http_response_code(400);
            $error = 'Enter a valid username, role, and password.';
        } else {
            $username = trim($submittedUsername);
            $selectedRole = $submittedRole;
            $usernameLength = preg_match_all('/./us', $username);
            $usernameIsValid = $username !== ''
                && $usernameLength !== false
                && $usernameLength <= 100
                && preg_match('//u', $username) === 1
                && preg_match('/[\x00-\x1F\x7F]/u', $username) === 0;
            $passwordLength = preg_match_all('/./us', $password);

            if (!in_array($selectedRole, $approvedRoles, true)) {
                http_response_code(400);
                $error = 'Choose one of the approved staff roles.';
            } elseif (!$usernameIsValid) {
                http_response_code(400);
                $error = 'Username is required, must be valid text, and cannot exceed 100 characters.';
            } elseif (
                $passwordLength === false
                || $passwordLength < 12
                || strlen($password) > 72
                || strpos($password, "\0") !== false
            ) {
                http_response_code(400);
                $error = 'Password must be at least 12 characters and no more than 72 bytes.';
            } elseif (!hash_equals($password, $passwordConfirmation)) {
                http_response_code(400);
                $error = 'The password confirmation does not match.';
            } else {
                $passwordHash = password_hash($password, PASSWORD_DEFAULT);
                unset($password, $passwordConfirmation);

                if ($passwordHash === false) {
                    http_response_code(500);
                    $error = 'The account could not be created. Please try again later.';
                } else {
                    try {
                        $pdo->beginTransaction();

                        $duplicateStatement = $pdo->prepare(
                            'SELECT id FROM users WHERE username = :username LIMIT 1'
                        );
                        $duplicateStatement->execute(['username' => $username]);
                        if ($duplicateStatement->fetchColumn() !== false) {
                            $pdo->rollBack();
                            http_response_code(409);
                            $error = 'That username is already in use.';
                        } else {
                            $roleStatement = $pdo->prepare(
                                'SELECT id FROM roles WHERE role_name = :role_name LIMIT 1'
                            );
                            $roleStatement->execute(['role_name' => $selectedRole]);
                            $selectedRoleId = $roleStatement->fetchColumn();

                            if ($selectedRoleId === false) {
                                $pdo->rollBack();
                                http_response_code(503);
                                $error = 'The selected department role is no longer available. Reload the page and try again.';
                            } else {
                                $insertStatement = $pdo->prepare(
                                    'INSERT INTO users (role_id, username, password_hash, is_active)
                                     VALUES (:role_id, :username, :password_hash, 1)'
                                );
                                $insertStatement->execute([
                                    'role_id' => $selectedRoleId,
                                    'username' => $username,
                                    'password_hash' => $passwordHash,
                                ]);
                                $createdUserId = $pdo->lastInsertId();

                                $auditStatement = $pdo->prepare(
                                    'INSERT INTO audit_logs (actor_user_id, action, entity_type, entity_id)
                                     VALUES (:actor_user_id, :action, :entity_type, :entity_id)'
                                );
                                $auditStatement->execute([
                                    'actor_user_id' => $user['id'],
                                    'action' => 'user.created',
                                    'entity_type' => 'user',
                                    'entity_id' => $createdUserId,
                                ]);

                                $pdo->commit();
                                $_SESSION['user_management_success'] = 'Staff account created successfully.';
                                header('Location: index.php', true, 303);
                                exit;
                            }
                        }
                    } catch (PDOException | RuntimeException $exception) {
                        if ($pdo instanceof PDO && $pdo->inTransaction()) {
                            $pdo->rollBack();
                        }

                        if ($exception instanceof PDOException && $exception->getCode() === '23000') {
                            http_response_code(409);
                            $error = 'That username is already in use.';
                        } else {
                            http_response_code(500);
                            $error = 'The account could not be created. Please try again later.';
                        }
                    } finally {
                        unset($passwordHash);
                    }
                }
            }
        }
        unset($password, $passwordConfirmation);
    }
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
    <title>Create Staff Account | GOHEALTH EHIMS</title>
    <link rel="stylesheet" href="../assets/css/admin-dashboard.css">
</head>
<body>
    <div class="dashboard-shell">
        <?php app_render_sidebar($user, 'users', '../', $csrfToken); ?>

        <main class="main-content">
            <header class="page-header">
                <div>
                    <p class="eyebrow">USER MANAGEMENT</p>
                    <h1>Create Staff account</h1>
                    <p class="welcome-message">Choose an approved departmental role for the new staff account.</p>
                </div>
                <div class="role-badge"><span class="status-dot" aria-hidden="true"></span><?= $escape($user['role']) ?></div>
            </header>

            <section class="record-panel detail-panel" aria-labelledby="create-heading">
                <div class="record-panel-heading">
                    <div><h2 id="create-heading">Account details</h2><p>Provide a username, role, and password.</p></div>
                </div>
                <?php if (!$rolesReady): ?>
                    <p class="error-message" role="alert">
                        <?= $rolesLookupFailed
                            ? 'Department roles could not be loaded. Please try again later.'
                            : 'Department roles are not configured. An administrator must apply the approved department-role migration before staff accounts can be created.' ?>
                    </p>
                <?php endif; ?>
                <?php if ($error !== ''): ?>
                    <p class="error-message" role="alert"><?= $escape($error) ?></p>
                <?php endif; ?>
                <form class="user-create-form" method="post" action="create.php">
                    <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                    <div class="form-field">
                        <label for="username">Username</label>
                        <input id="username" name="username" type="text" maxlength="100"
                               autocomplete="username" value="<?= $escape($username) ?>" required>
                    </div>
                    <div class="form-field">
                        <label for="role_name">Departmental role</label>
                        <select id="role_name" name="role_name" required <?= $rolesReady ? '' : 'disabled' ?>>
                            <option value="">Select a role</option>
                            <?php foreach ($approvedRoles as $roleName): ?>
                                <?php if (isset($availableRoles[$roleName])): ?>
                                    <option value="<?= $escape($roleName) ?>"
                                        <?= $selectedRole === $roleName ? 'selected' : '' ?>>
                                        <?= $escape($roleName) ?>
                                    </option>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-field">
                        <label for="password">Password</label>
                        <input id="password" name="password" type="password" minlength="12" maxlength="72"
                               autocomplete="new-password" required>
                        <p class="form-help">Use at least 12 characters. Passwords are never displayed or recorded in audit logs.</p>
                    </div>
                    <div class="form-field">
                        <label for="password-confirmation">Confirm password</label>
                        <input id="password-confirmation" name="password_confirmation" type="password"
                               minlength="12" maxlength="72" autocomplete="new-password" required>
                    </div>
                    <div class="form-actions">
                        <button class="primary-button" type="submit" <?= $rolesReady ? '' : 'disabled' ?>>Create Staff account</button>
                        <a class="secondary-link" href="index.php">Back to User Management</a>
                    </div>
                </form>
            </section>
            <footer class="page-footer"><span>GOHEALTH EHIMS</span><span>Administrator workspace</span></footer>
        </main>
    </div>
</body>
</html>
