<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

$currentUser = scms_require_auth();

if (!scms_has_permission('admin.users') || $currentUser['role'] !== 'super_admin') {
    http_response_code(403);
    exit('You do not have permission to export user data.');
}

$database = scms_database();
$isSuperAdmin = ($currentUser['role'] === 'super_admin');
$schoolId = scms_current_tenant();

$sql = "SELECT u.id, u.username, u.first_name, u.last_name, u.email, u.telephone_number,
               r.name AS role_name, u.status, s.name AS school_name, u.created_at,
               u.last_login_at, u.last_login_ip
        FROM users u
        LEFT JOIN roles r ON r.id = u.role_id
        LEFT JOIN schools s ON s.id = u.school_id";

$params = [];
$filterSchool = filter_var($_GET['school_id'] ?? null, FILTER_VALIDATE_INT);
if (!$isSuperAdmin) {
    $sql .= " WHERE u.school_id = :school_id";
    $params['school_id'] = $schoolId;
} elseif ($filterSchool !== false && $filterSchool !== null && $filterSchool > 0) {
    $sql .= " WHERE u.school_id = :school_id";
    $params['school_id'] = $filterSchool;
}

$sql .= " ORDER BY u.id ASC";

try {
    $stmt = $database->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="scms_users_export_' . date('Y-m-d') . '.csv"');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');

    $output = fopen('php://output', 'wb');
    if ($output === false) {
        throw new RuntimeException('Failed to open output stream.');
    }

    // Write CSV UTF-8 BOM
    fwrite($output, "\xEF\xBB\xBF");

    // CSV Header row
    fputcsv($output, [
        'User ID',
        'Username',
        'First Name',
        'Last Name',
        'Full Name',
        'Email Address',
        'Phone Number',
        'Role',
        'Status',
        'Assigned School',
        'Account Created',
        'Last Login Date',
        'Last Login IP',
    ]);

    foreach ($rows as $user) {
        fputcsv($output, [
            $user['id'],
            $user['username'],
            $user['first_name'],
            $user['last_name'],
            trim($user['first_name'] . ' ' . $user['last_name']),
            $user['email'],
            $user['telephone_number'] ?? '',
            ucfirst(str_replace('_', ' ', (string) ($user['role_name'] ?? 'User'))),
            ucfirst((string) $user['status']),
            $user['school_name'] ?? 'Default School',
            $user['created_at'],
            $user['last_login_at'] ?? 'Never',
            $user['last_login_ip'] ?? '',
        ]);
    }

    fclose($output);

    scms_audit_log('user.export_csv', 'user', null, [
        'records_exported' => count($rows),
    ]);
    exit;
} catch (Throwable $e) {
    error_log('User export error: ' . $e->getMessage());
    http_response_code(500);
    exit('Could not export users.');
}
