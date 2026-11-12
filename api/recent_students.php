<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    echo json_encode(['error' => 'Only GET requests are allowed.']);
    exit;
}

require_once __DIR__ . '/../auth.php';

if (scms_current_user() === null) {
    http_response_code(401);
    echo json_encode(['error' => 'Please sign in to view recent students.']);
    exit;
}

try {
    $user = scms_require_auth();
    $isSuperAdmin = ($user['role'] ?? '') === 'super_admin';
    if (!$isSuperAdmin && !scms_has_permission('students.view')) {
        http_response_code(403);
        echo json_encode(['error' => 'You do not have permission to view student records.']);
        exit;
    }

    $database = scms_database();
    $schoolId = scms_current_tenant();
    if (!$isSuperAdmin && $schoolId === null) {
        http_response_code(403);
        echo json_encode(['error' => 'Your account is not assigned to a school.']);
        exit;
    }

    $query = $database->prepare(
        'SELECT s.id, s.school_id, s.first_name, s.last_name, s.admission_number AS sdms_code,
                s.class_name, s.section, s.status, s.created_at, s.updated_at, schools.name AS school_name
         FROM students s
         INNER JOIN schools ON schools.id = s.school_id
         ' . ($isSuperAdmin ? '' : 'WHERE s.school_id = :school_id') . '
         ORDER BY s.updated_at DESC, s.id DESC
         LIMIT 8'
    );
    $query->execute($isSuperAdmin ? [] : ['school_id' => $schoolId]);
    $students = array_map(
        static function (array $student): array {
            return [
                'id' => (int) $student['id'],
                'school_id' => (int) $student['school_id'],
                'first_name' => (string) $student['first_name'],
                'last_name' => (string) $student['last_name'],
                'sdms_code' => (string) $student['sdms_code'],
                'class_name' => (string) $student['class_name'],
                'section' => (string) ($student['section'] ?? ''),
                'status' => (string) $student['status'],
                'school_name' => (string) $student['school_name'],
                'created_at' => (string) $student['created_at'],
                'updated_at' => (string) $student['updated_at'],
            ];
        },
        $query->fetchAll()
    );

    echo json_encode(
        ['students' => $students, 'generated_at' => gmdate(DateTimeInterface::ATOM)],
        JSON_INVALID_UTF8_SUBSTITUTE
    );
} catch (PDOException $exception) {
    error_log('SCMS recent students API database error: ' . $exception->getMessage());
    http_response_code(503);
    echo json_encode(['error' => 'Recent student information is temporarily unavailable.']);
} catch (RuntimeException $exception) {
    error_log('SCMS recent students API configuration error: ' . $exception->getMessage());
    http_response_code(503);
    echo json_encode(['error' => 'Recent student information is temporarily unavailable.']);
}
