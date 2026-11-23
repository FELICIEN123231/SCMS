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
    $canViewCards = $isSuperAdmin || scms_has_permission('cards.view');

    $schoolId = scms_current_tenant();
    if (!$isSuperAdmin && $schoolId === null) {
        http_response_code(403);
        echo json_encode(['error' => 'Your account is not assigned to a school.']);
        exit;
    }
    if (!$canViewStudents && !$canViewStaff && !$canViewCards) {
        http_response_code(403);
        echo json_encode(['error' => 'You do not have permission to view dashboard records.']);
        exit;
    }

    $targetSchoolId = null;
    if ($isSuperAdmin) {
        if (isset($_GET['school_id']) && $_GET['school_id'] !== 'all' && is_numeric($_GET['school_id'])) {
            $targetSchoolId = (int) $_GET['school_id'];
        }
    } else {
        $targetSchoolId = $schoolId;
    }

    $yearParam = isset($_GET['year']) ? (string) $_GET['year'] : null;
    $academicYear = scms_resolve_academic_year_range($yearParam);
    $yearStart = $academicYear['start_date'];
    $yearEnd = $academicYear['end_date'];

    $database = scms_database();
    $isScopedToSchool = $targetSchoolId !== null;
    $params = $isScopedToSchool ? ['school_id' => $targetSchoolId] : [];
    $dateParams = ['year_start' => $yearStart, 'year_end' => $yearEnd];
    $combinedParams = $params + $dateParams;

    $metrics = [];
    $students = null;
    $staff = null;
    $cards = null;
    $trends = ['students' => null, 'staff' => null];

    if ($canViewStudents) {
        $countQuery = $database->prepare(
            'SELECT COUNT(*) AS total,
                    COALESCE(SUM(CASE WHEN status = \'active\' THEN 1 ELSE 0 END), 0) AS active
             FROM students
             WHERE ' . ($isScopedToSchool ? 'school_id = :school_id AND ' : '') . '
                 COALESCE(enrollment_date, created_at) BETWEEN :year_start AND :year_end'
        );
        $countQuery->execute($combinedParams);
        $metrics['students'] = $countQuery->fetch();

        $recentQuery = $database->prepare(
            'SELECT s.id, s.school_id, s.first_name, s.last_name,
                    s.admission_number AS sdms_code, s.class_name, s.section,
                    s.status, s.updated_at, schools.name AS school_name
             FROM students s
             INNER JOIN schools ON schools.id = s.school_id
             WHERE ' . ($isScopedToSchool ? 's.school_id = :school_id AND ' : '') . '
                 COALESCE(s.enrollment_date, s.created_at) BETWEEN :year_start AND :year_end
             ORDER BY s.updated_at DESC, s.id DESC
             LIMIT 8'
        );
        $recentQuery->execute($combinedParams);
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
            'SELECT MONTH(COALESCE(enrollment_date, created_at)) AS month, COUNT(*) AS total
             FROM students
             WHERE ' . ($isScopedToSchool ? 'school_id = :school_id AND ' : '') . '
                 COALESCE(enrollment_date, created_at) BETWEEN :year_start AND :year_end
             GROUP BY MONTH(COALESCE(enrollment_date, created_at))'
        );
        $trendQuery->execute($combinedParams);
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
             FROM staff_members
             WHERE ' . ($isScopedToSchool ? 'school_id = :school_id AND ' : '') . '
                 COALESCE(hire_date, created_at) BETWEEN :year_start AND :year_end'
        );
        $countQuery->execute($combinedParams);
        $metrics['staff'] = $countQuery->fetch();

        $recentQuery = $database->prepare(
            'SELECT s.id, s.school_id, s.first_name, s.last_name,
                    s.sdms_code, s.email, s.phone, s.department, s.role, s.status,
                    s.updated_at, schools.name AS school_name
             FROM staff_members s
             INNER JOIN schools ON schools.id = s.school_id
             WHERE ' . ($isScopedToSchool ? 's.school_id = :school_id AND ' : '') . '
                 COALESCE(s.hire_date, s.created_at) BETWEEN :year_start AND :year_end
             ORDER BY s.updated_at DESC, s.id DESC
             LIMIT 8'
        );
        $recentQuery->execute($combinedParams);
        $staff = array_map(
            static function (array $member): array {
                return [
                    'id' => (int) $member['id'],
                    'school_id' => (int) $member['school_id'],
                    'first_name' => (string) $member['first_name'],
                    'last_name' => (string) $member['last_name'],
                    'sdms_code' => (string) ($member['sdms_code'] ?? ''),
                    'employee_code' => (string) ($member['sdms_code'] ?? ''),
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
            'SELECT MONTH(COALESCE(hire_date, created_at)) AS month, COUNT(*) AS total
             FROM staff_members
             WHERE ' . ($isScopedToSchool ? 'school_id = :school_id AND ' : '') . '
                 COALESCE(hire_date, created_at) BETWEEN :year_start AND :year_end
             GROUP BY MONTH(COALESCE(hire_date, created_at))'
        );
        $trendQuery->execute($combinedParams);
        $trends['staff'] = array_map(
            static fn (array $row): array => [
                'month' => (int) $row['month'],
                'total' => (int) $row['total'],
            ],
            $trendQuery->fetchAll()
        );
    }

    if ($canViewCards) {
        $cardMetricsQuery = $database->prepare(
            "SELECT COUNT(*) AS total,
                    COALESCE(SUM(CASE
                        WHEN status = 'active' AND (expiry_date IS NULL OR expiry_date >= CURRENT_DATE())
                        THEN 1 ELSE 0 END), 0) AS active,
                    COALESCE(SUM(CASE
                        WHEN status = 'expired' OR (status = 'active' AND expiry_date < CURRENT_DATE())
                        THEN 1 ELSE 0 END), 0) AS expired,
                    COALESCE(SUM(CASE WHEN status = 'revoked' THEN 1 ELSE 0 END), 0) AS revoked,
                    COALESCE(SUM(CASE WHEN card_type = 'student' THEN 1 ELSE 0 END), 0) AS student,
                    COALESCE(SUM(CASE WHEN card_type = 'staff' THEN 1 ELSE 0 END), 0) AS staff
             FROM id_cards
             WHERE " . ($isScopedToSchool ? 'school_id = :school_id AND ' : '') . "
                 COALESCE(issue_date, created_at) BETWEEN :year_start AND :year_end"
        );
        $cardMetricsQuery->execute($combinedParams);
        $cardMetrics = $cardMetricsQuery->fetch();

        $recentCardsQuery = $database->prepare(
            "SELECT c.id, c.school_id, c.person_name, c.person_code, c.card_number,
                    c.card_type,
                    CASE WHEN c.status = 'active' AND c.expiry_date < CURRENT_DATE()
                         THEN 'expired' ELSE c.status END AS status,
                    c.expiry_date, c.created_at, s.name AS school_name
             FROM id_cards c
             INNER JOIN schools s ON s.id = c.school_id
             WHERE " . ($isScopedToSchool ? 'c.school_id = :school_id AND ' : '') . "
                 COALESCE(c.issue_date, c.created_at) BETWEEN :year_start AND :year_end
             ORDER BY c.created_at DESC, c.id DESC
             LIMIT 8"
        );
        $recentCardsQuery->execute($combinedParams);
        $recentCards = array_map(
            static fn (array $card): array => [
                'id' => (int) $card['id'],
                'school_id' => (int) $card['school_id'],
                'person_name' => (string) $card['person_name'],
                'person_code' => (string) ($card['person_code'] ?? ''),
                'card_number' => (string) $card['card_number'],
                'card_type' => (string) $card['card_type'],
                'status' => (string) $card['status'],
                'expiry_date' => (string) ($card['expiry_date'] ?? ''),
                'school_name' => (string) $card['school_name'],
                'created_at' => (string) $card['created_at'],
            ],
            $recentCardsQuery->fetchAll()
        );

        $cardTrendQuery = $database->prepare(
            "SELECT DATE_FORMAT(COALESCE(issue_date, created_at), '%Y-%m') AS month, card_type, COUNT(*) AS total
             FROM id_cards
             WHERE " . ($isScopedToSchool ? 'school_id = :school_id AND ' : '') . "
                 COALESCE(issue_date, created_at) BETWEEN :year_start AND :year_end
             GROUP BY DATE_FORMAT(COALESCE(issue_date, created_at), '%Y-%m'), card_type
             ORDER BY month, card_type"
        );
        $cardTrendQuery->execute($combinedParams);
        $cards = [
            'metrics' => [
                'total' => (int) $cardMetrics['total'],
                'active' => (int) $cardMetrics['active'],
                'expired' => (int) $cardMetrics['expired'],
                'revoked' => (int) $cardMetrics['revoked'],
                'student' => (int) $cardMetrics['student'],
                'staff' => (int) $cardMetrics['staff'],
            ],
            'recent' => $recentCards,
            'trend' => array_map(
                static fn (array $row): array => [
                    'month' => (string) $row['month'],
                    'card_type' => (string) $row['card_type'],
                    'total' => (int) $row['total'],
                ],
                $cardTrendQuery->fetchAll()
            ),
        ];
    }

    $schoolCounts = null;
    $platformStats = null;
    if ($isSuperAdmin) {
        $schoolCountsQuery = $database->prepare(
            'SELECT s.id, s.name,
                    (SELECT COUNT(*) FROM students st WHERE st.school_id = s.id AND COALESCE(st.enrollment_date, st.created_at) BETWEEN :st_year_start AND :st_year_end) AS students,
                    (SELECT COUNT(*) FROM staff_members sm WHERE sm.school_id = s.id AND COALESCE(sm.hire_date, sm.created_at) BETWEEN :sm_year_start AND :sm_year_end) AS staff,
                    (SELECT COUNT(*) FROM id_cards c WHERE c.school_id = s.id AND COALESCE(c.issue_date, c.created_at) BETWEEN :c_year_start AND :c_year_end) AS cards
             FROM schools s
             WHERE s.status != \'archived\'
             ORDER BY s.name
             LIMIT 6'
        );
        $schoolCountsQuery->execute([
            'st_year_start' => $yearStart,
            'st_year_end'   => $yearEnd,
            'sm_year_start' => $yearStart,
            'sm_year_end'   => $yearEnd,
            'c_year_start'  => $yearStart,
            'c_year_end'    => $yearEnd,
        ]);
        $schoolCounts = array_map(
            static fn (array $school): array => [
                'id' => (int) $school['id'],
                'name' => (string) $school['name'],
                'students' => (int) $school['students'],
                'staff' => (int) $school['staff'],
                'cards' => (int) $school['cards'],
            ],
            $schoolCountsQuery->fetchAll()
        );

        $platformStats = [
            'schools' => (int) $database->query("SELECT COUNT(*) FROM schools WHERE status != 'archived'")->fetchColumn(),
            'students' => (int) ($metrics['students']['total'] ?? 0),
            'active_students' => (int) ($metrics['students']['active'] ?? 0),
            'staff' => (int) ($metrics['staff']['total'] ?? 0),
            'active_staff' => (int) ($metrics['staff']['active'] ?? 0),
            'users' => (int) $database->query("SELECT COUNT(*) FROM users WHERE status = 'active'")->fetchColumn(),
            'cards' => (int) ($cardMetrics['total'] ?? 0),
            'active_cards' => (int) ($cardMetrics['active'] ?? 0),
        ];
    }

    $pipeline = null;
    if ($canViewStaff && !$isSuperAdmin && $schoolId !== null) {
        $pipelineStmt = $database->prepare(
            "SELECT
               COALESCE(SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END), 0) AS pending,
               COALESCE(SUM(CASE WHEN status = 'action_required' THEN 1 ELSE 0 END), 0) AS action_required,
               COUNT(*) AS total
             FROM staff_registrations
             WHERE school_id = :school_id AND status IN ('pending', 'action_required')"
        );
        $pipelineStmt->execute(['school_id' => $schoolId]);
        $pipelineRow = $pipelineStmt->fetch();
        $pipelineStats = [
            'pending' => (int) ($pipelineRow['pending'] ?? 0),
            'action_required' => (int) ($pipelineRow['action_required'] ?? 0),
            'total' => (int) ($pipelineRow['total'] ?? 0),
        ];

        $queueStmt = $database->prepare(
            "SELECT id, first_name, last_name, department, role, status, created_at,
                    TIMESTAMPDIFF(HOUR, created_at, NOW()) AS hours_in_queue
             FROM staff_registrations
             WHERE school_id = :school_id AND status IN ('pending', 'action_required')
             ORDER BY created_at ASC
             LIMIT 3"
        );
        $queueStmt->execute(['school_id' => $schoolId]);
        $queueRows = $queueStmt->fetchAll();
        $queueItems = array_map(
            static fn (array $row): array => [
                'id' => (int) $row['id'],
                'first_name' => (string) $row['first_name'],
                'last_name' => (string) $row['last_name'],
                'department' => (string) ($row['department'] ?? ''),
                'role' => (string) ($row['role'] ?? ''),
                'status' => (string) $row['status'],
                'hours_in_queue' => (int) $row['hours_in_queue'],
                'created_at' => (string) $row['created_at'],
            ],
            $queueRows
        );

        $pipeline = [
            'stats' => $pipelineStats,
            'queue' => $queueItems,
        ];
    }

    $recentActivities = null;
    $recentStmt = $database->prepare(
        'SELECT u.first_name, u.last_name, r.name AS role_name, u.created_at
         FROM users u
         JOIN roles r ON r.id = u.role_id
         ' . ($isScopedToSchool
             ? "WHERE u.school_id = :school_id AND u.status = 'active'"
             : "WHERE u.status = 'active'") . '
         ORDER BY u.created_at DESC, u.id DESC
         LIMIT 5'
    );
    $recentStmt->execute($params);
    $recentActivities = array_map(
        static fn (array $u): array => [
            'first_name' => (string) $u['first_name'],
            'last_name' => (string) $u['last_name'],
            'role_name' => (string) $u['role_name'],
            'created_at' => (string) $u['created_at'],
        ],
        $recentStmt->fetchAll()
    );

    echo json_encode([
        'metrics' => [
            'students' => $metrics['students'] ?? null,
            'staff' => $metrics['staff'] ?? null,
        ],
        'students' => $students,
        'staff' => $staff,
        'cards' => $cards,
        'trends' => $trends,
        'schools' => $schoolCounts,
        'platform_stats' => $platformStats,
        'pipeline' => $pipeline,
        'recent_activities' => $recentActivities,
        'academic_year' => $academicYear['label'],
        'school_id' => $targetSchoolId !== null ? (int) $targetSchoolId : 'all',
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
