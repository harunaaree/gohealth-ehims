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

$users = [];
$error = '';
$approvedRoles = [
    'Enrolment Officer',
    'Audit Officer',
    'Reports Officer',
    'General Staff',
];
$availableRoles = [];
$roleOptions = [];
$rolesAvailable = false;
$rolesError = '';
try {
    $pdo = require __DIR__ . '/../../app/config/database.php';
    $statement = $pdo->query(
        'SELECT u.id, u.username, u.is_active, u.created_at, r.role_name
         FROM users AS u
         INNER JOIN roles AS r ON r.id = u.role_id
         ORDER BY u.id'
    );
    $users = $statement->fetchAll();
} catch (PDOException | RuntimeException) {
    http_response_code(500);
    $error = 'User accounts are temporarily unavailable. Please try again later.';
}

if ($error === '') {
    try {
        $roleStatement = $pdo->prepare(
            'SELECT id, role_name
             FROM roles
             WHERE role_name IN (
                 :enrolment_officer,
                 :audit_officer,
                 :reports_officer,
                 :general_staff
             )'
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

        $rolesAvailable = count($availableRoles) === count($approvedRoles)
            && count(array_diff($approvedRoles, array_keys($availableRoles))) === 0;
        $roleOptions = array_values(array_intersect($approvedRoles, array_keys($availableRoles)));
        if (!$rolesAvailable) {
            $rolesError = 'Departmental roles are unavailable. Apply the approved department-role migration before changing staff roles.';
        }
    } catch (PDOException | RuntimeException) {
        http_response_code(500);
        $rolesError = 'Departmental role options are temporarily unavailable. Please try again later.';
    }
}

$successMessage = $_SESSION['user_management_success'] ?? '';
$errorMessage = $_SESSION['user_management_error'] ?? '';
unset($_SESSION['user_management_success'], $_SESSION['user_management_error']);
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
    <title>User Management | GOHEALTH EHIMS</title>
    <link rel="stylesheet" href="../assets/css/admin-dashboard.css">
</head>
<body>
    <div class="dashboard-shell">
        <?php app_render_sidebar($user, 'users', '../', $csrfToken); ?>

        <main class="main-content">
            <header class="page-header">
                <div>
                    <p class="eyebrow">ADMINISTRATION</p>
                    <h1>User Management</h1>
                    <p class="welcome-message">View accounts, create Staff accounts, and manage account access.</p>
                </div>
                <div class="role-badge"><span class="status-dot" aria-hidden="true"></span><?= $escape($user['role']) ?></div>
            </header>

            <?php if ($successMessage !== ''): ?>
                <p class="success-message" role="status"><?= $escape($successMessage) ?></p>
            <?php endif; ?>
            <?php if ($errorMessage !== ''): ?>
                <p class="error-message" role="alert"><?= $escape($errorMessage) ?></p>
            <?php endif; ?>
            <?php if ($error !== ''): ?>
                <p class="error-message" role="alert"><?= $escape($error) ?></p>
            <?php else: ?>
                <section class="record-panel user-management-panel" aria-labelledby="accounts-heading">
                    <div class="record-panel-heading">
                        <div>
                            <h2 id="accounts-heading">Existing accounts</h2>
                            <p>Account credentials are never displayed.</p>
                        </div>
                        <a class="primary-link" href="create.php">Create Staff account</a>
                    </div>
                    <?php if ($users === []): ?>
                        <p class="empty-state">No user accounts were found.</p>
                    <?php else: ?>
                        <div class="table-scroll">
                            <table class="data-table">
                                <thead>
                                    <tr>
                                        <th scope="col">Username</th>
                                        <th scope="col">Role</th>
                                        <th scope="col">Status</th>
                                        <th scope="col">Created</th>
                                        <th scope="col">Account actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($users as $account): ?>
                                        <?php $isActive = (int) $account['is_active'] === 1; ?>
                                        <?php $isCurrentUser = (int) $account['id'] === $user['id']; ?>
                                        <?php $hasApprovedCurrentRole = in_array($account['role_name'], $approvedRoles, true); ?>
                                        <tr>
                                            <td><?= $escape($account['username']) ?></td>
                                            <td><?= $escape($account['role_name']) ?></td>
                                            <td>
                                                <span class="status-label <?= $isActive ? 'status-active' : 'status-inactive' ?>">
                                                    <?= $isActive ? 'Active' : 'Inactive' ?>
                                                </span>
                                            </td>
                                            <td><?= $escape($account['created_at']) ?></td>
                                            <td>
                                                <?php if ($user['role'] === 'Administrator' && !$isCurrentUser): ?>
                                                    <form class="user-status-form" method="post" action="reset_password.php">
                                                        <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                                                        <input type="hidden" name="user_id" value="<?= $escape($account['id']) ?>">
                                                        <button type="submit">Reset password</button>
                                                    </form>
                                                <?php endif; ?>
                                                <?php if ($account['role_name'] !== 'Administrator'): ?>
                                                    <?php if ($rolesAvailable): ?>
                                                        <form class="user-status-form" method="post" action="role.php">
                                                            <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                                                            <input type="hidden" name="user_id" value="<?= $escape($account['id']) ?>">
                                                            <label class="visually-hidden" for="role-<?= $escape($account['id']) ?>">
                                                                Change role for <?= $escape($account['username']) ?>
                                                            </label>
                                                            <select id="role-<?= $escape($account['id']) ?>" name="role_name" required>
                                                                <?php if (!$hasApprovedCurrentRole): ?>
                                                                    <option value="" selected disabled>Choose a department role</option>
                                                                <?php endif; ?>
                                                                <?php foreach ($roleOptions as $roleName): ?>
                                                                    <option value="<?= $escape($roleName) ?>" <?= $account['role_name'] === $roleName ? 'selected' : '' ?>>
                                                                        <?= $escape($roleName) ?>
                                                                    </option>
                                                                <?php endforeach; ?>
                                                            </select>
                                                            <button type="submit">Change role</button>
                                                        </form>
                                                    <?php else: ?>
                                                        <p class="form-help"><?= $escape($rolesError) ?></p>
                                                    <?php endif; ?>
                                                <?php endif; ?>
                                                <form class="user-status-form" method="post" action="status.php">
                                                    <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                                                    <input type="hidden" name="user_id" value="<?= $escape($account['id']) ?>">
                                                    <input type="hidden" name="action" value="<?= $isActive ? 'deactivate' : 'activate' ?>">
                                                    <button type="submit"
                                                        <?= $isCurrentUser && $isActive ? 'disabled aria-describedby="self-account-note"' : '' ?>>
                                                        <?= $isActive ? 'Deactivate' : 'Activate' ?>
                                                    </button>
                                                </form>
                                                <?php if ($isCurrentUser && $isActive): ?>
                                                    <span id="self-account-note" class="visually-hidden">You cannot deactivate your own account.</span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </section>
            <?php endif; ?>

            <footer class="page-footer">
                <span>GOHEALTH EHIMS</span><span>Administrator workspace</span>
            </footer>
        </main>
    </div>
</body>
</html>
