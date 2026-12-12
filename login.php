<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/includes/auth.php';
app_start_session();

$loginPathForRole = static fn (string $role): string => $role === 'Administrator'
    ? 'index.php'
    : 'staff/index.php';

try {
    $currentUser = app_current_user();
    if ($currentUser !== null) {
        $destination = $currentUser['must_change_password']
            ? 'change_password.php'
            : $loginPathForRole($currentUser['role']);
        header('Location: ' . $destination, true, 303);
        exit;
    }
} catch (RuntimeException) {
    http_response_code(503);
    exit('Authentication is temporarily unavailable. Please try again later.');
}

$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $csrfToken = $_POST['csrf_token'] ?? null;
    $username = $_POST['username'] ?? null;
    $password = $_POST['password'] ?? null;
    unset($_POST['password']);

    if (!app_has_valid_csrf_token($csrfToken)) {
        http_response_code(400);
        $error = 'The form expired or was invalid. Reload this page and try again.';
    } elseif (!is_string($username) || !is_string($password)) {
        http_response_code(400);
        $error = 'Enter a valid username and password.';
    } else {
        $username = trim($username);

        if ($username === '' || strlen($username) > 100) {
            $error = 'Invalid username or password.';
        } else {
            try {
                $pdo = require __DIR__ . '/../app/config/database.php';
                $statement = $pdo->prepare(
                    'SELECT u.id, u.username, u.password_hash, u.is_active,
                            u.must_change_password, u.auth_version, r.role_name
                     FROM users AS u
                     INNER JOIN roles AS r ON r.id = u.role_id
                     WHERE u.username = :username
                     LIMIT 1'
                );
                $statement->execute(['username' => $username]);
                $user = $statement->fetch();
                $passwordIsValid = $user !== false
                    && (int) $user['is_active'] === 1
                    && is_string($user['role_name'])
                    && in_array($user['role_name'], app_supported_roles(), true)
                    && password_verify($password, $user['password_hash']);
                unset($password);

                if (!$passwordIsValid) {
                    $error = 'Invalid username or password.';
                } else {
                    if (!session_regenerate_id(true)) {
                        throw new RuntimeException('Unable to renew the session ID.');
                    }

                    $_SESSION = [
                        'user' => [
                            'id' => (int) $user['id'],
                            'username' => (string) $user['username'],
                            'role' => (string) $user['role_name'],
                            'auth_version' => (int) $user['auth_version'],
                            'must_change_password' => (int) $user['must_change_password'] === 1,
                        ],
                        'csrf_token' => bin2hex(random_bytes(32)),
                    ];

                    $authenticatedUser = app_current_user();
                    if ($authenticatedUser === null) {
                        $error = 'Invalid username or password.';
                    } else {
                        $destination = $authenticatedUser['must_change_password']
                            ? 'change_password.php'
                            : $loginPathForRole($authenticatedUser['role']);
                        header('Location: ' . $destination, true, 303);
                        exit;
                    }
                }
            } catch (RuntimeException) {
                unset($password, $_POST['password']);
                http_response_code(503);
                $error = 'Login is temporarily unavailable. Please try again later.';
            }
        }
    }
    unset($password);
}

$csrfToken = app_csrf_token();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sign in | GOHEALTH EHIMS</title>
    <link rel="stylesheet" href="assets/css/login.css">
</head>
<body>
    <main class="login-layout">
        <section class="login-brand-panel" aria-labelledby="brand-heading">
            <div class="brand-content">
                <img class="login-logo" src="assets/images/gohealth-logo.png" alt="GOHEALTH logo">
                <p class="brand-eyebrow">GOMBE STATE HEALTH SYSTEM</p>
                <h1 id="brand-heading">GOHEALTH <span>EHIMS</span></h1>
                <p class="brand-description">
                    Electronic Health Information Management System
                </p>
                <p class="brand-supporting-copy">
                    A connected workspace for managing beneficiary information and supporting
                    health services across Gombe State.
                </p>
                <div class="brand-accent" aria-hidden="true"><span></span><span></span><span></span></div>
            </div>
            <p class="brand-panel-footer">Gombe State | Healthcare information management</p>
        </section>

        <section class="login-form-panel" aria-labelledby="login-heading">
            <div class="login-form-card">
                <div class="form-heading">
                    <p class="form-eyebrow">SECURE STAFF ACCESS</p>
                    <h2 id="login-heading">Welcome back</h2>
                    <p>Sign in with your GOHEALTH EHIMS account to continue.</p>
                </div>
                <?php if ($error !== ''): ?>
                    <p class="error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p>
                <?php endif; ?>
                <form method="post" action="login.php">
                    <input type="hidden" name="csrf_token"
                           value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                    <label for="username">Username</label>
                    <input id="username" name="username" type="text" maxlength="100"
                           autocomplete="username" required autofocus>
                    <label for="password">Password</label>
                    <div class="password-input-wrap">
                        <input id="password" name="password" type="password"
                               autocomplete="current-password" required>
                        <button class="password-toggle" type="button" aria-label="Show password"
                                aria-controls="password" aria-pressed="false">
                            <svg class="password-toggle-icon" viewBox="0 0 24 24" fill="none"
                                 stroke="currentColor" stroke-width="1.8" stroke-linecap="round"
                                 stroke-linejoin="round" aria-hidden="true">
                                <path class="eye-open" d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7-10-7-10-7Z"></path>
                                <circle class="eye-open" cx="12" cy="12" r="3"></circle>
                                <path class="eye-closed" d="m3 3 18 18"></path>
                                <path class="eye-closed" d="M10.6 10.6a2 2 0 0 0 2.8 2.8"></path>
                                <path class="eye-closed" d="M9.9 5.2A10.7 10.7 0 0 1 12 5c6.4 0 10 7 10 7a15.7 15.7 0 0 1-3.1 3.8"></path>
                                <path class="eye-closed" d="M6.2 6.2C3.5 8 2 12 2 12s3.6 7 10 7a10.7 10.7 0 0 0 4-.8"></path>
                            </svg>
                        </button>
                    </div>
                    <div class="form-options">
                        <a class="password-help-link" href="forgot_password.php">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                                 stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <circle cx="8" cy="15" r="4"></circle>
                                <path d="m11 12 9-9m-3 3 3 3m-6 0 3 3"></path>
                            </svg>
                            <span>Forgot Password?</span>
                        </a>
                    </div>
                    <button type="submit">Login</button>
                </form>
                <p class="security-note"><span aria-hidden="true"></span>Authorized users only</p>
            </div>
        </section>
    </main>
    <script>
        const passwordInput = document.getElementById('password');
        const passwordToggle = document.querySelector('.password-toggle');
        const passwordToggleIcon = passwordToggle.querySelector('.password-toggle-icon');

        passwordToggle.addEventListener('click', () => {
            const isVisible = passwordInput.type === 'text';
            passwordInput.type = isVisible ? 'password' : 'text';
            passwordToggle.setAttribute('aria-pressed', String(!isVisible));
            passwordToggle.setAttribute('aria-label', isVisible ? 'Show password' : 'Hide password');
            passwordToggleIcon.classList.toggle('is-visible', !isVisible);
        });
    </script>
</body>
</html>
