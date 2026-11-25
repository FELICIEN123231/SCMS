<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !scms_csrf_is_valid($_POST['csrf_token'] ?? null)) {
    http_response_code(400);
    exit('Invalid sign-out request. Return to the dashboard and try again.');
}

$_SESSION = [];
$cookie = session_get_cookie_params();
if (ini_get('session.use_cookies')) {
    setcookie(session_name(), '', [
        'expires' => time() - 42000,
        'path' => $cookie['path'],
        'domain' => $cookie['domain'],
        'secure' => $cookie['secure'],
        'httponly' => $cookie['httponly'],
        'samesite' => $cookie['samesite'] ?? 'Lax',
    ]);
}

if (!session_destroy()) {
    throw new RuntimeException('Unable to end the current session.');
}

header('Location: login.php?logged_out=1');
exit;
