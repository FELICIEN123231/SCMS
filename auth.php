<?php
declare(strict_types=1);

require_once __DIR__ . '/config/database.php';

function scms_start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    if (headers_sent()) {
        throw new RuntimeException('Session headers cannot be sent after output.');
    }

    $isSecure = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    session_name('SCMSSESSID');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $isSecure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    if (!session_start()) {
        throw new RuntimeException('Unable to start a secure session.');
    }
}

function scms_csrf_token(): string
{
    if (!isset($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function scms_csrf_is_valid(mixed $token): bool
{
    return is_string($token)
        && isset($_SESSION['csrf_token'])
        && is_string($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $token);
}

function scms_current_user(): ?array
{
    if (!isset($_SESSION['user_id']) || !is_int($_SESSION['user_id']) || $_SESSION['user_id'] < 1) {
        return null;
    }

    if (!isset($_SESSION['first_name'], $_SESSION['last_name'])) {
        return null;
    }

    return [
        'id' => $_SESSION['user_id'],
        'username' => $_SESSION['username'],
        'email' => $_SESSION['email'],
        'first_name' => $_SESSION['first_name'],
        'last_name' => $_SESSION['last_name'],
        'role' => $_SESSION['role'],
    ];
}

function scms_require_auth(): array
{
    $currentUser = scms_current_user();
    if ($currentUser === null) {
        header('Location: login.php');
        exit;
    }

    try {
        $statement = scms_database()->prepare(
            'SELECT id, username, email, first_name, last_name, role
             FROM users
             WHERE id = :id AND status = \'active\'
             LIMIT 1'
        );
        $statement->execute(['id' => $currentUser['id']]);
        $verifiedUser = $statement->fetch();
    } catch (PDOException $exception) {
        error_log('SCMS dashboard database error: ' . $exception->getMessage());
        http_response_code(503);
        exit('The dashboard is temporarily unavailable. Please try again later.');
    } catch (RuntimeException $exception) {
        error_log('SCMS dashboard configuration error: ' . $exception->getMessage());
        http_response_code(503);
        exit('The dashboard is not configured. Please contact the system administrator.');
    }

    if ($verifiedUser === false || !in_array($verifiedUser['role'], ['admin', 'registrar', 'staff'], true)) {
        unset($_SESSION['user_id'], $_SESSION['username'], $_SESSION['email'], $_SESSION['first_name'], $_SESSION['last_name'], $_SESSION['role'], $_SESSION['authenticated_at']);
        header('Location: login.php');
        exit;
    }

    return [
        'id' => (int) $verifiedUser['id'],
        'username' => $verifiedUser['username'],
        'email' => $verifiedUser['email'],
        'first_name' => $verifiedUser['first_name'],
        'last_name' => $verifiedUser['last_name'],
        'role' => $verifiedUser['role'],
    ];
}

function scms_escape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

scms_start_session();
