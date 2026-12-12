<?php
declare(strict_types=1);

function app_start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    header('Cache-Control: no-store, private');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    session_set_cookie_params([
        'httponly' => true,
        'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'samesite' => 'Strict',
        'path' => '/',
    ]);

    if (!session_start()) {
        throw new RuntimeException('Unable to start the session.');
    }
}

function app_csrf_token(): string
{
    app_start_session();
    if (!isset($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function app_has_valid_csrf_token(mixed $token): bool
{
    app_start_session();

    return is_string($token)
        && isset($_SESSION['csrf_token'])
        && is_string($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $token);
}

function app_supported_roles(): array
{
    return [
        'Administrator',
        'Enrolment Officer',
        'Audit Officer',
        'Reports Officer',
        'General Staff',
        'Staff',
    ];
}

function app_current_user(): ?array
{
    app_start_session();
    $user = $_SESSION['user'] ?? null;

    if (
        !is_array($user)
        || !isset($user['id'], $user['username'], $user['role'])
        || !is_int($user['id'])
        || !is_string($user['username'])
        || !is_string($user['role'])
        || !in_array($user['role'], app_supported_roles(), true)
    ) {
        unset($GLOBALS['app_current_user_cache']);
        return null;
    }

    if (
        !isset($user['auth_version'])
        || !is_int($user['auth_version'])
        || $user['auth_version'] < 1
        || !array_key_exists('must_change_password', $user)
        || !is_bool($user['must_change_password'])
    ) {
        app_invalidate_session();
        return null;
    }

    $cachedUser = $GLOBALS['app_current_user_cache'] ?? null;
    if (
        is_array($cachedUser)
        && isset($cachedUser['id'], $cachedUser['username'], $cachedUser['role'], $cachedUser['auth_version'])
        && array_key_exists('must_change_password', $cachedUser)
        && is_int($cachedUser['id'])
        && is_string($cachedUser['username'])
        && is_string($cachedUser['role'])
        && is_int($cachedUser['auth_version'])
        && is_bool($cachedUser['must_change_password'])
        && $cachedUser['id'] === $user['id']
        && $cachedUser['username'] === $user['username']
        && $cachedUser['role'] === $user['role']
        && $cachedUser['auth_version'] === $user['auth_version']
        && $cachedUser['must_change_password'] === $user['must_change_password']
    ) {
        return $cachedUser;
    }
    unset($GLOBALS['app_current_user_cache']);

    try {
        $pdo = require __DIR__ . '/../config/database.php';
        $statement = $pdo->prepare(
            'SELECT u.id, u.username, u.is_active, u.must_change_password,
                    u.auth_version, r.role_name
             FROM users AS u
             LEFT JOIN roles AS r ON r.id = u.role_id
             WHERE u.id = :user_id
             LIMIT 1'
        );
        $statement->execute(['user_id' => $user['id']]);
        $currentUser = $statement->fetch();
    } catch (PDOException | RuntimeException) {
        throw new RuntimeException('Unable to verify the authenticated account.');
    }

    if (
        $currentUser === false
        || (int) $currentUser['is_active'] !== 1
        || !is_string($currentUser['role_name'])
        || !in_array($currentUser['role_name'], app_supported_roles(), true)
        || (int) $currentUser['auth_version'] < 1
        || (int) $currentUser['auth_version'] !== $user['auth_version']
    ) {
        app_invalidate_session();
        return null;
    }

    $_SESSION['user'] = [
        'id' => (int) $currentUser['id'],
        'username' => (string) $currentUser['username'],
        'role' => (string) $currentUser['role_name'],
        'auth_version' => (int) $currentUser['auth_version'],
        'must_change_password' => (int) $currentUser['must_change_password'] === 1,
    ];
    $GLOBALS['app_current_user_cache'] = $_SESSION['user'];

    return $_SESSION['user'];
}

function app_invalidate_session(): void
{
    unset($GLOBALS['app_current_user_cache']);
    app_start_session();
    $_SESSION = [];
    $cookieParams = session_get_cookie_params();

    if (ini_get('session.use_cookies')) {
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => $cookieParams['path'],
            'domain' => $cookieParams['domain'],
            'secure' => $cookieParams['secure'],
            'httponly' => $cookieParams['httponly'],
            'samesite' => $cookieParams['samesite'],
        ]);
    }

    if (!session_destroy()) {
        throw new RuntimeException('Unable to invalidate the authenticated session.');
    }
}

function require_authentication(): void
{
    try {
        $user = app_current_user();
    } catch (RuntimeException) {
        http_response_code(503);
        exit('Authentication is temporarily unavailable. Please try again later.');
    }

    if ($user === null) {
        $scriptName = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
        $publicDirectory = strpos($scriptName, '/public/');
        $loginPath = $publicDirectory === false
            ? 'login.php'
            : substr($scriptName, 0, $publicDirectory + strlen('/public/')) . 'login.php';
        header('Location: ' . $loginPath, true, 303);
        exit;
    }

    $scriptName = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
    $publicDirectory = strpos($scriptName, '/public/');
    $publicBasePath = $publicDirectory === false
        ? ''
        : substr($scriptName, 0, $publicDirectory + strlen('/public/'));
    $currentPage = basename($scriptName);

    if (
        $user['must_change_password']
        && !in_array($currentPage, ['change_password.php', 'logout.php'], true)
    ) {
        header('Location: ' . $publicBasePath . 'change_password.php', true, 303);
        exit;
    }
}
