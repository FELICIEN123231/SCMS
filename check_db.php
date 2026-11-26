<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

$currentUser = scms_require_auth();
if (($currentUser['role'] ?? '') !== 'super_admin') {
    http_response_code(403);
    exit('Forbidden: Super Administrator access required.');
}

header('Content-Type: text/plain; charset=utf-8');

try {
    $pdo = scms_database();
    echo "DB Connected successfully!\n";
    $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    echo "Tables in DB:\n" . implode(', ', $tables) . "\n";
} catch (Throwable $e) {
    error_log('SCMS check_db error: ' . $e->getMessage());
    http_response_code(500);
    echo "Database connection check failed. See server error logs for details.\n";
}
