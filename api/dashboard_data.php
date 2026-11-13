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
    echo json_encode(['error' => 'Please sign in to view dashboard information.']);
    exit;
}

try {
    $user = scms_require_auth();
    $isSuperAdmin = ($user['role'] ?? '') === 'super_admin';
    $canViewStudents = $isSuperAdmin || scms_has_permission('students.view');
    $canViewStaff = $isSuperAdmin || scms_has_permission('staff.view');

    if (!$canViewStudents && !$canViewStaff) {
        http_response_code(403);
        echo json_encode(['error' => 'You do not have permission to view dashboard records.']);
        exit;
    }

    $schoolId = scms_current_tenant();
    if (!$isSuperAdmin && $schoolId === null) {
        http_response_code(403);
        echo json_encode(['error' => 'Your account is not assigned to a school.']);
        exit;
    }

    $database = scms_database();
    $scope = $isSuperAdmin ? '' : ' WHERE school_id = :school_id';
    $params = $isSuperAdmin ? [] : ['school_id' => $schoolId];
    $metrics = [];
    $students = null;
    $staff = null;
    $trends = ['students' => null, 'staff' => null];
    $yearStart = date('Y') . '-01-01 00:00:00';
    $nextYearStart = ((int) date('Y') + 1) . '-01-01 00:00:00';

    if ($canViewStudents) {
        $countQuery = $database->prepare(
            'SELECT COUNT(*) AS total,
                    COALESCE(SUM(CASE WHEN status = \'active\' THEN 1 ELSE 0 END), 0) AS active
             FROM students' . $scope
        );
        $countQuery->execute($params);
        $metrics['students'] = $countQuery->fetch();

        $recentQuery = $database->prepare(
            'SELECT s.id, s.school_id, s.first_name, s.last_name,
                    s.admission_number AS sdms_code, s.class_name, s.section,
                    s.status, s.updated_at, schools.name AS school_name
             FROM students s
             INNER JOIN schools ON schools.id = s.school_id
             ' . ($isSuperAdmin ? '' : 'WHERE s.school_id = :school_id') . '
             ORDER BY s.updated_at DESC, s.id DESC
             LIMIT 8'
        );
        $recentQuery->execute($params);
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
                    'updated_at' => (string) $student['updated_at'],
                ];
            },
            $recentQuery->fetchAll()
        );

        $trendQuery = $database->prepare(
            'SELECT MONTH(created_at) AS month, COUNT(*) AS total
             FROM students
             ' . ($isSuperAdmin ? 'WHERE' : 'WHERE school_id = :school_id AND') . '
                 created_at >= :year_start AND created_at < :next_year_start
             GROUP BY MONTH(created_at)'
        );
        $trendQuery->execute($params + [
            'year_start' => $yearStart,
            'next_year_start' => $nextYearStart,
        ]);
        $trends['students'] = array_map(
            static fn (array $row): array => [
                'month' => (int) $row['month'],
                'total' => (int) $row['total'],
            ],
            $trendQuery->fetchAll()
        );
    }

    if ($canViewStaff) {
        $countQuery = $database->prepare(
            'SELECT COUNT(*) AS total,
                    COALESCE(SUM(CASE WHEN status = \'active\' THEN 1 ELSE 0 END), 0) AS active
             FROM staff_members' . $scope
        );
        $countQuery->execute($params);
        $metrics['staff'] = $countQuery->fetch();

        $recentQuery = $database->prepare(
            'SELECT s.id, s.school_id, s.first_name, s.last_name,
                    s.employee_code, s.email, s.phone, s.department, s.role, s.status,
                    s.updated_at, schools.name AS school_name
             FROM staff_members s
             INNER JOIN schools ON schools.id = s.school_id
             ' . ($isSuperAdmin ? '' : 'WHERE s.school_id = :school_id') . '
             ORDER BY s.updated_at DESC, s.id DESC
             LIMIT 8'
        );
        $recentQuery->execute($params);
        $staff = array_map(
            static function (array $member): array {
                return [
                    'id' => (int) $member['id'],
                    'school_id' => (int) $member['school_id'],
                    'first_name' => (string) $member['first_name'],
                    'last_name' => (string) $member['last_name'],
                    'employee_code' => (string) $member['employee_code'],
                    'email' => (string) ($member['email'] ?? ''),
                    'phone' => (string) ($member['phone'] ?? ''),
                    'department' => (string) $member['department'],
                    'role' => (string) $member['role'],
                    'status' => (string) $member['status'],
                    'school_name' => (string) $member['school_name'],
                    'updated_at' => (string) $member['updated_at'],
                ];
            },
            $recentQuery->fetchAll()
        );

        $trendQuery = $database->prepare(
            'SELECT MONTH(created_at) AS month, COUNT(*) AS total
             FROM staff_members
             ' . ($isSuperAdmin ? 'WHERE' : 'WHERE school_id = :school_id AND') . '
                 created_at >= :year_start AND created_at < :next_year_start
             GROUP BY MONTH(created_at)'
        );
        $trendQuery->execute($params + [
            'year_start' => $yearStart,
            'next_year_start' => $nextYearStart,
        ]);
        $trends['staff'] = array_map(
            static fn (array $row): array => [
                'month' => (int) $row['month'],
                'total' => (int) $row['total'],
            ],
            $trendQuery->fetchAll()
        );
    }

    $schoolCounts = null;
    if ($isSuperAdmin) {
        $schoolCounts = $database->query(
            'SELECT s.id, s.name,
                    (SELECT COUNT(*) FROM students st WHERE st.school_id = s.id) AS students,
                    (SELECT COUNT(*) FROM staff_members sm WHERE sm.school_id = s.id) AS staff
             FROM schools s
             WHERE s.status != \'archived\'
             ORDER BY s.name
             LIMIT 6'
        )->fetchAll();
        $schoolCounts = array_map(
            static fn (array $school): array => [
                'id' => (int) $school['id'],
                'students' => (int) $school['students'],
                'staff' => (int) $school['staff'],
            ],
            $schoolCounts
        );
    }

    echo json_encode([
        'metrics' => [
            'students' => $metrics['students'] ?? null,
            'staff' => $metrics['staff'] ?? null,
        ],
        'students' => $students,
        'staff' => $staff,
        'trends' => $trends,
        'schools' => $schoolCounts,
        'generated_at' => gmdate(DateTimeInterface::ATOM),
    ], JSON_INVALID_UTF8_SUBSTITUTE);
} catch (PDOException $exception) {
    error_log('SCMS dashboard API database error: ' . $exception->getMessage());
    http_response_code(503);
    echo json_encode(['error' => 'Dashboard information is temporarily unavailable.']);
} catch (RuntimeException $exception) {
    error_log('SCMS dashboard API configuration error: ' . $exception->getMessage());
    http_response_code(503);
    echo json_encode(['error' => 'Dashboard information is temporarily unavailable.']);
}
