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

    $isSecure = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    // Ensure a writable session directory (fall back to /tmp on read-only serverless filesystems)
    $sessionDir = __DIR__ . '/session';
    if (!is_dir($sessionDir)) {
        @mkdir($sessionDir, 0777, true);
    }
    if (!is_dir($sessionDir) || !is_writable($sessionDir)) {
        $sessionDir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'scms_sessions';
        if (!is_dir($sessionDir)) {
            @mkdir($sessionDir, 0777, true);
        }
    }
    @session_save_path($sessionDir);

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

function scms_phone_number_is_valid(string $phone): bool
{
    return $phone === '' || preg_match('/^[0-9]{10}$/D', $phone) === 1;
}

function scms_is_valid_date(string $date): bool
{
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    $dateErrors = DateTimeImmutable::getLastErrors();

    return $parsed !== false
        && $parsed->format('Y-m-d') === $date
        && ($dateErrors === false || ($dateErrors['warning_count'] === 0 && $dateErrors['error_count'] === 0));
}

function scms_is_valid_non_future_date(string $date): bool
{
    return scms_is_valid_date($date)
        && $date <= (new DateTimeImmutable('today'))->format('Y-m-d');
}

function scms_is_valid_student_birth_date(string $date): bool
{
    return scms_is_valid_date($date)
        && $date <= (new DateTimeImmutable('today'))->modify('-3 years')->format('Y-m-d');
}

function scms_latest_student_birth_date(): string
{
    return (new DateTimeImmutable('today'))->modify('-3 years')->format('Y-m-d');
}

/**
 * Resolves an academic year parameter into concrete date range boundaries.
 * Format e.g. "2025 - 2026", "2026"
 */
function scms_resolve_academic_year_range(?string $yearParam): array
{
    $currentYear = (int) date('Y');
    $currentMonth = (int) date('n');
    $defaultStart = $currentMonth >= 8 ? $currentYear : $currentYear - 1;

    $cleanParam = $yearParam !== null ? trim($yearParam) : '';
    if (preg_match('/^(\d{4})\s*(?:-\s*(\d{4}))?$/', $cleanParam, $matches)) {
        $startYear = (int) $matches[1];
        $endYear = isset($matches[2]) && $matches[2] !== '' ? (int) $matches[2] : $startYear + 1;
    } else {
        $startYear = $defaultStart;
        $endYear = $startYear + 1;
    }

    $label = "{$startYear} - {$endYear}";
    return [
        'label'         => $label,
        'start_year'    => $startYear,
        'end_year'      => $endYear,
        'start_date'    => sprintf('%04d-08-01 00:00:00', $startYear),
        'end_date'      => sprintf('%04d-07-31 23:59:59', $endYear),
        'session_start' => sprintf('%04d-08-01 00:00:00', $startYear),
        'session_end'   => sprintf('%04d-07-31 23:59:59', $endYear),
    ];
}

/**
 * Returns a list of academic year strings around the current period.
 */
function scms_available_academic_years(int $pastYears = 4, int $futureYears = 1): array
{
    $currentYear = (int) date('Y');
    $baseStart = (int) date('n') >= 8 ? $currentYear : $currentYear - 1;
    $years = [];
    for ($i = $futureYears; $i >= -$pastYears; $i--) {
        $s = $baseStart + $i;
        $e = $s + 1;
        $years[] = "{$s} - {$e}";
    }
    return $years;
}

function scms_current_user(): ?array
{
    if (!isset($_SESSION['user_id']) || !is_int($_SESSION['user_id']) || $_SESSION['user_id'] < 1) {
        return null;
    }

    if (!isset($_SESSION['first_name'], $_SESSION['last_name'], $_SESSION['role_id'], $_SESSION['school_id'])) {
        return null;
    }

    return [
        'id' => $_SESSION['user_id'],
        'username' => $_SESSION['username'],
        'email' => $_SESSION['email'],
        'first_name' => $_SESSION['first_name'],
        'last_name' => $_SESSION['last_name'],
        'role_id' => $_SESSION['role_id'],
        'school_id' => $_SESSION['school_id'],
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
        'SELECT u.id, u.username, u.email, u.first_name, u.last_name, u.image_path, u.role_id, u.school_id, r.name as role_name
         FROM users u
         JOIN roles r ON r.id = u.role_id
         WHERE u.id = :id AND u.status = \'active\'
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

    if ($verifiedUser === false || !in_array($verifiedUser['role_name'], ['school_admin', 'registrar', 'staff', 'super_admin', 'teacher'], true)) {
        unset($_SESSION['user_id'], $_SESSION['username'], $_SESSION['email'], $_SESSION['first_name'], $_SESSION['last_name'], $_SESSION['role_id'], $_SESSION['school_id'], $_SESSION['role'], $_SESSION['authenticated_at']);
        header('Location: login.php');
        exit;
    }

    return [
        'id' => (int) $verifiedUser['id'],
        'username' => $verifiedUser['username'],
        'email' => $verifiedUser['email'],
        'first_name' => $verifiedUser['first_name'],
        'last_name' => $verifiedUser['last_name'],
        'image_path' => $verifiedUser['image_path'],
        'role_id' => (int) $verifiedUser['role_id'],
        'school_id' => (int) $verifiedUser['school_id'],
        'role' => $verifiedUser['role_name'],
    ];
}

function scms_current_tenant(): ?int
{
    return isset($_SESSION['school_id']) && is_int($_SESSION['school_id']) && $_SESSION['school_id'] > 0
        ? $_SESSION['school_id']
        : null;
}

function scms_resolve_tenant(): int
{
    $tenantId = scms_current_tenant();
    if ($tenantId !== null) {
        return $tenantId;
    }

    // Try subdomain resolution
    $host = $_SERVER['HTTP_HOST'] ?? '';
    $parts = explode('.', $host);
    if (count($parts) >= 2) {
        $subdomain = $parts[0];
        if ($subdomain !== 'www' && $subdomain !== 'localhost' && $subdomain !== '127') {
            try {
                $stmt = scms_database()->prepare('SELECT id FROM schools WHERE slug = :slug AND status = \'active\' LIMIT 1');
                $stmt->execute(['slug' => $subdomain]);
                $school = $stmt->fetch();
                if ($school !== false) {
                    return (int) $school['id'];
                }
            } catch (PDOException $e) {
                error_log('Tenant resolution error: ' . $e->getMessage());
            }
        }
    }

    // Default to first active school
    try {
        $stmt = scms_database()->prepare('SELECT id FROM schools WHERE status = \'active\' ORDER BY id LIMIT 1');
        $stmt->execute();
        $school = $stmt->fetch();
        if ($school !== false) {
            return (int) $school['id'];
        }
    } catch (PDOException $e) {
        error_log('Default tenant resolution error: ' . $e->getMessage());
    }

    throw new RuntimeException('Unable to resolve tenant.');
}

function scms_has_permission(string $permission): bool
{
    $user = scms_current_user();
    if ($user === null) {
        return false;
    }

    try {
        $stmt = scms_database()->prepare(
            'SELECT COUNT(*) FROM role_permissions rp
             JOIN permissions p ON p.id = rp.permission_id
             WHERE rp.role_id = :role_id AND p.name = :permission'
        );
        $stmt->execute(['role_id' => $user['role_id'] ?? 0, 'permission' => $permission]);
        return (int) $stmt->fetchColumn() > 0;
    } catch (PDOException $e) {
        error_log('Permission check error: ' . $e->getMessage());
        return false;
    }
}

function scms_require_permission(string $permission): void
{
    if (!scms_has_permission($permission)) {
        http_response_code(403);
        exit('You do not have permission to perform this action.');
    }
}

function scms_tenant_query(string $table, string $where = '', array $params = []): PDOStatement
{
    $schoolId = scms_current_tenant();
    if ($schoolId === null) {
        throw new RuntimeException('No tenant context.');
    }
    $sql = "SELECT * FROM {$table} WHERE school_id = :school_id";
    if ($where !== '') {
        $sql .= ' AND ' . $where;
    }
    $stmt = scms_database()->prepare($sql);
    $stmt->execute(array_merge(['school_id' => $schoolId], $params));
    return $stmt;
}

function scms_audit_log(
    string $action,
    ?string $entityType = null,
    ?int $entityId = null,
    ?array $metadata = null,
    ?int $schoolId = null
): void
{
    try {
        $stmt = scms_database()->prepare(
            'INSERT INTO audit_logs (school_id, user_id, action, entity_type, entity_id, ip_address, user_agent, metadata)
             VALUES (:school_id, :user_id, :action, :entity_type, :entity_id, :ip_address, :user_agent, :metadata)'
        );
        $user = scms_current_user();
        $stmt->execute([
            'school_id' => $schoolId ?? scms_current_tenant() ?? 0,
            'user_id' => $user['id'] ?? null,
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'ip_address' => $_SERVER['REMOTE_ADDR'] ?? null,
            'user_agent' => substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 500),
            'metadata' => $metadata ? json_encode($metadata) : null,
        ]);
    } catch (PDOException $e) {
        error_log('Audit log error: ' . $e->getMessage());
    }
}

function scms_escape(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

scms_start_session();
