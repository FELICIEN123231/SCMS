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

function scms_current_user(): ?int
{
    if (!isset($_SESSION['user_id']) || !is_int($_SESSION['user_id']) || $_SESSION['user_id'] < 1) {
        return null;
    }

    return $_SESSION['user_id'];
}

function scms_require_auth(): array
{
    $userId = scms_current_user();
    if ($userId === null) {
        header('Location: login.php');
        exit;
    }

    try {
        $statement = scms_database()->prepare(
            'SELECT id, username, email, full_name, role
             FROM users
             WHERE id = :id AND status = \'active\'
             LIMIT 1'
        );
        $statement->execute(['id' => $userId]);
        $currentUser = $statement->fetch();
    } catch (PDOException $exception) {
        error_log('SCMS dashboard database error: ' . $exception->getMessage());
        http_response_code(503);
        exit('The dashboard is temporarily unavailable. Please try again later.');
    } catch (RuntimeException $exception) {
        error_log('SCMS dashboard configuration error: ' . $exception->getMessage());
        http_response_code(503);
        exit('The dashboard is not configured. Please contact the system administrator.');
    }

    if ($currentUser === false || !in_array($currentUser['role'], ['admin', 'registrar', 'staff'], true)) {
        unset($_SESSION['user_id']);
        header('Location: login.php');
        exit;
    }

    return [
        'id' => (int) $currentUser['id'],
        'username' => $currentUser['username'],
        'email' => $currentUser['email'],
        'full_name' => $currentUser['full_name'],
        'role' => $currentUser['role'],
    ];
}

function scms_escape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

scms_start_session();
