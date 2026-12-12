<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/includes/auth.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('Method not allowed.');
}

app_start_session();

if (!app_has_valid_csrf_token($_POST['csrf_token'] ?? null)) {
    http_response_code(400);
    exit('The logout request was invalid. Reload the page and try again.');
}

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
    http_response_code(500);
    exit('Unable to complete logout. Please try again.');
}

header('Location: login.php', true, 303);
exit;
