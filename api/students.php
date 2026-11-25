<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');

$respond = static function (array $payload, int $status = 200): void {
    http_response_code($status);
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET');
    $respond(['error' => 'Only GET requests are allowed.'], 405);
}

require_once __DIR__ . '/../auth.php';

if (scms_current_user() === null) {
    $respond(['error' => 'Please sign in to view student records.'], 401);
}

try {
    $user = scms_require_auth();
    $isSuperAdmin = ($user['role'] ?? '') === 'super_admin';
    if (!$isSuperAdmin && !scms_has_permission('students.view')) {
        $respond(['error' => 'You do not have permission to view student records.'], 403);
    }

    $database = scms_database();
    if ($isSuperAdmin) {
        $schools = $database->query('SELECT id, name FROM schools ORDER BY name')->fetchAll();
        $requestedSchoolId = filter_var($_GET['school_id'] ?? null, FILTER_VALIDATE_INT);
        $selectedSchool = null;
        if ($requestedSchoolId !== false && $requestedSchoolId !== null && (int) $requestedSchoolId > 0) {
            foreach ($schools as $school) {
                if ((int) $school['id'] === (int) $requestedSchoolId) {
                    $selectedSchool = $school;
                    break;
                }
            }
        }
        $schoolId = $selectedSchool === null ? 0 : (int) $selectedSchool['id'];
        $schoolName = $selectedSchool === null ? 'All Registered Schools' : (string) $selectedSchool['name'];
    } else {
        $schoolId = scms_current_tenant();
        if ($schoolId === null) {
            $respond(['error' => 'Your account is not assigned to a school.'], 403);
        }
        $schoolQuery = $database->prepare('SELECT name FROM schools WHERE id = :school_id LIMIT 1');
        $schoolQuery->execute(['school_id' => $schoolId]);
        $schoolName = $schoolQuery->fetchColumn();
        if (!is_string($schoolName)) {
            $respond(['error' => 'The assigned school could not be found.'], 403);
        }
    }

    $searchValue = $_GET['search'] ?? '';
    if (!is_string($searchValue)) {
        $respond(['error' => 'The search term is invalid.'], 400);
    }
    $searchTerm = trim($searchValue);
    if (strlen($searchTerm) > 200) {
        $respond(['error' => 'The search term must not exceed 200 characters.'], 400);
    }

    $query = 'SELECT s.id, s.school_id, s.first_name, s.last_name,
                     s.profile_image_path, s.admission_number, s.email, s.status,
                     c.class_name, c.section, schools.name AS school_name
              FROM students s
              INNER JOIN schools ON schools.id = s.school_id
              INNER JOIN school_classes c ON c.id = s.class_id AND c.school_id = s.school_id';
    $conditions = [];
    $params = [];
    if ($schoolId > 0) {
        $conditions[] = 's.school_id = :school_id';
        $params['school_id'] = $schoolId;
    }
    if ($searchTerm !== '') {
        $conditions[] = '(
            s.first_name LIKE :first_name_search OR s.last_name LIKE :last_name_search OR
            s.admission_number LIKE :admission_search OR c.class_name LIKE :class_search OR
            c.section LIKE :section_search OR s.email LIKE :email_search OR
            s.guardian_name LIKE :guardian_search
        )';
        $searchPattern = '%' . $searchTerm . '%';
        $params += [
            'first_name_search' => $searchPattern,
            'last_name_search' => $searchPattern,
            'admission_search' => $searchPattern,
            'class_search' => $searchPattern,
            'section_search' => $searchPattern,
            'email_search' => $searchPattern,
            'guardian_search' => $searchPattern,
        ];
    }
    if ($conditions !== []) {
        $query .= ' WHERE ' . implode(' AND ', $conditions);
    }
    $query .= ' ORDER BY s.last_name, s.first_name, s.id';

    $statement = $database->prepare($query);
    $statement->execute($params);
    $students = $statement->fetchAll();

    $summary = ['total' => count($students), 'active' => 0, 'transferred' => 0, 'graduated' => 0];
    $classCounts = [];
    foreach ($students as $student) {
        $status = (string) $student['status'];
        if (array_key_exists($status, $summary)) {
            $summary[$status]++;
        }
        $className = (string) $student['class_name'];
        $classCounts[$className] = ($classCounts[$className] ?? 0) + 1;
    }
    arsort($classCounts);

    $respond([
        'success' => true,
        'school_id' => $schoolId,
        'school_name' => $schoolName,
        'count' => count($students),
        'students' => array_map(
            static fn (array $student): array => [
                'id' => (int) $student['id'],
                'school_id' => (int) $student['school_id'],
                'first_name' => (string) $student['first_name'],
                'last_name' => (string) $student['last_name'],
                'profile_image_path' => (string) $student['profile_image_path'],
                'admission_number' => (string) $student['admission_number'],
                'email' => (string) ($student['email'] ?? ''),
                'status' => (string) $student['status'],
                'class_name' => (string) $student['class_name'],
                'section' => (string) ($student['section'] ?? ''),
                'school_name' => (string) $student['school_name'],
            ],
            $students
        ),
        'summary' => $summary,
        'class_counts' => $classCounts,
    ]);
} catch (PDOException $exception) {
    error_log('SCMS students API database error: ' . $exception->getMessage());
    $respond(['error' => 'Student information is temporarily unavailable.'], 503);
} catch (RuntimeException $exception) {
    error_log('SCMS students API configuration error: ' . $exception->getMessage());
    $respond(['error' => 'Student information is temporarily unavailable.'], 503);
}
