<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../includes/school_branding.php';
require_once __DIR__ . '/../includes/user_profile.php';

// Rate limiting: maximum 40 requests per minute per IP / session
$ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
$rateKey = 'rate_limit_verify_' . md5($ip);
$now = time();
if (!isset($_SESSION[$rateKey]) || !is_array($_SESSION[$rateKey])) {
    $_SESSION[$rateKey] = [];
}
// Clean timestamps older than 60s
$_SESSION[$rateKey] = array_filter($_SESSION[$rateKey], fn($t) => ($now - $t) < 60);
if (count($_SESSION[$rateKey]) >= 50) {
    http_response_code(429);
    echo json_encode([
        'success' => false,
        'message' => 'Too many verification attempts. Please wait a minute and try again.',
    ]);
    exit;
}
$_SESSION[$rateKey][] = $now;

$rawCode = $_GET['code'] ?? $_POST['code'] ?? $_GET['sdms_code'] ?? $_POST['sdms_code'] ?? $_GET['admission_number'] ?? $_POST['admission_number'] ?? $_GET['card_number'] ?? $_POST['card_number'] ?? '';
if (!is_string($rawCode) || trim($rawCode) === '') {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'Please provide an SDMS Code, Administration Number, or Card Number.',
    ]);
    exit;
}

$code = trim($rawCode);

// If the code is a URL (e.g. from QR scanner), parse out query parameters
if (filter_var($code, FILTER_VALIDATE_URL) !== false) {
    $parsedUrl = parse_url($code);
    if (!empty($parsedUrl['query'])) {
        parse_str($parsedUrl['query'], $queryParams);
        if (!empty($queryParams['code'])) {
            $code = trim((string) $queryParams['code']);
        } elseif (!empty($queryParams['sdms_code'])) {
            $code = trim((string) $queryParams['sdms_code']);
        } elseif (!empty($queryParams['admission_number'])) {
            $code = trim((string) $queryParams['admission_number']);
        } elseif (!empty($queryParams['card_number'])) {
            $code = trim((string) $queryParams['card_number']);
        } elseif (!empty($queryParams['card'])) {
            $code = trim((string) $queryParams['card']);
        }
    }
}

// If the code is a JSON payload, parse it
if (str_starts_with($code, '{') && str_ends_with($code, '}')) {
    $decoded = json_decode($code, true);
    if (is_array($decoded)) {
        if (!empty($decoded['sdms_code'])) {
            $code = trim((string) $decoded['sdms_code']);
        } elseif (!empty($decoded['admission_number'])) {
            $code = trim((string) $decoded['admission_number']);
        } elseif (!empty($decoded['card_number'])) {
            $code = trim((string) $decoded['card_number']);
        }
    }
}

// Normalize code
$code = mb_substr($code, 0, 100);

try {
    $database = scms_database();
    
    // Step 1: Search in id_cards table first.
    // Note: PDO::ATTR_EMULATE_PREPARES is false, so each bound placeholder name must be unique.
    $stmt = $database->prepare(
        'SELECT c.*, 
                s.name AS school_name, s.slug AS school_slug, s.logo_url, s.logo_version,
                s.primary_color, s.secondary_color, s.district, s.province, s.school_type
         FROM id_cards c
         JOIN schools s ON s.id = c.school_id
         WHERE c.person_code = :search_person OR c.card_number = :search_card
         ORDER BY CASE WHEN c.person_code = :order_person THEN 0 ELSE 1 END, c.id DESC
         LIMIT 1'
    );
    $stmt->execute([
        'search_person' => $code,
        'search_card' => $code,
        'order_person' => $code,
    ]);
    $card = $stmt->fetch();

    if ($card !== false) {
        // Card found in id_cards
        $status = (string) $card['status'];
        $isExpired = false;
        if ($card['expiry_date'] !== null && $card['expiry_date'] !== '') {
            $expiryTimestamp = strtotime((string) $card['expiry_date'] . ' 23:59:59');
            if ($expiryTimestamp !== false && $expiryTimestamp < time()) {
                $isExpired = true;
                if ($status === 'active') {
                    $status = 'expired';
                }
            }
        }

        $isValid = ($status === 'active' && !$isExpired);

        $schoolBranding = [
            'name' => $card['school_name'],
            'slug' => $card['school_slug'],
            'logo_url' => $card['logo_url'],
            'logo_version' => $card['logo_version'],
            'primary_color' => $card['primary_color'],
            'secondary_color' => $card['secondary_color'],
        ];
        $logoUrl = scms_school_logo_url($schoolBranding);

        $photoUrl = !empty($card['person_photo']) && is_string($card['person_photo'])
            ? $card['person_photo']
            : 'assets/images/user-placeholder.svg';

        $result = [
            'success' => true,
            'valid' => $isValid,
            'status' => $status,
            'source' => 'id_card',
            'card' => [
                'card_number' => $card['card_number'],
                'sdms_code' => $card['person_code'],
                'person_code' => $card['person_code'],
                'card_type' => $card['card_type'],
                'person_name' => $card['person_name'],
                'person_photo' => $photoUrl,
                'department' => $card['department'] ?? '',
                'role' => $card['role'] ?? '',
                'section' => $card['section'] ?? '',
                'school_name' => $card['school_name'],
                'school_logo' => $logoUrl,
                'school_district' => $card['district'] ?? '',
                'school_province' => $card['province'] ?? '',
                'primary_color' => $card['primary_color'] ?? '#102a43',
                'secondary_color' => $card['secondary_color'] ?? '#138a83',
                'issue_date' => $card['issue_date'] ? date('M j, Y', strtotime((string) $card['issue_date'])) : null,
                'expiry_date' => $card['expiry_date'] ? date('M j, Y', strtotime((string) $card['expiry_date'])) : null,
                'verified_at' => date('Y-m-d H:i:s T'),
            ],
        ];

        scms_audit_log('card.verify', 'id_card', (int) $card['id'], [
            'sdms_code' => $card['person_code'],
            'card_number' => $card['card_number'],
            'valid' => $isValid,
            'status' => $status,
            'method' => 'api',
        ], (int) $card['school_id']);

        echo json_encode($result);
        exit;
    }

    // Step 2: Fallback lookup in students table by admission_number (SDMS Code)
    $studentStmt = $database->prepare(
        'SELECT st.id, st.school_id, st.first_name, st.last_name, st.admission_number,
                st.profile_image_path, st.email, st.class_name, st.section, st.status,
                s.name AS school_name, s.slug AS school_slug, s.logo_url, s.logo_version,
                s.primary_color, s.secondary_color, s.district, s.province, s.academic_year
         FROM students st
         JOIN schools s ON s.id = st.school_id
         WHERE st.admission_number = :student_code
         LIMIT 1'
    );
    $studentStmt->execute(['student_code' => $code]);
    $student = $studentStmt->fetch();

    if ($student !== false) {
        $status = (string) $student['status'];
        $isValid = ($status === 'active');
        $schoolBranding = [
            'name' => $student['school_name'],
            'slug' => $student['school_slug'],
            'logo_url' => $student['logo_url'],
            'logo_version' => $student['logo_version'],
            'primary_color' => $student['primary_color'],
            'secondary_color' => $student['secondary_color'],
        ];

        $result = [
            'success' => true,
            'valid' => $isValid,
            'status' => $status,
            'source' => 'student_registry',
            'card' => [
                'card_number' => 'Pending Issuance',
                'sdms_code' => $student['admission_number'],
                'person_code' => $student['admission_number'],
                'card_type' => 'student',
                'person_name' => trim($student['first_name'] . ' ' . $student['last_name']),
                'person_photo' => !empty($student['profile_image_path']) ? $student['profile_image_path'] : 'assets/images/user-placeholder.svg',
                'department' => $student['section'] ?? '',
                'role' => $student['class_name'],
                'section' => $student['section'] ?? '',
                'school_name' => $student['school_name'],
                'school_logo' => scms_school_logo_url($schoolBranding),
                'school_district' => $student['district'] ?? '',
                'school_province' => $student['province'] ?? '',
                'primary_color' => $student['primary_color'] ?? '#102a43',
                'secondary_color' => $student['secondary_color'] ?? '#138a83',
                'issue_date' => 'Registered Student Record',
                'expiry_date' => $student['academic_year'] ?? 'Current Academic Session',
                'verified_at' => date('Y-m-d H:i:s T'),
            ],
        ];

        scms_audit_log('student.verify', 'student', (int) $student['id'], [
            'sdms_code' => $student['admission_number'],
            'valid' => $isValid,
            'status' => $status,
            'method' => 'api',
        ], (int) $student['school_id']);

        echo json_encode($result);
        exit;
    }

    // Step 3: Fallback lookup in staff_members table by sdms_code
    $staffStmt = $database->prepare(
        'SELECT sm.id, sm.school_id, sm.first_name, sm.last_name, sm.sdms_code,
                sm.profile_image_path, sm.email, sm.role, sm.department, sm.status,
                s.name AS school_name, s.slug AS school_slug, s.logo_url, s.logo_version,
                s.primary_color, s.secondary_color, s.district, s.province
         FROM staff_members sm
         JOIN schools s ON s.id = sm.school_id
         WHERE sm.sdms_code = :staff_code
         LIMIT 1'
    );
    $staffStmt->execute(['staff_code' => $code]);
    $staff = $staffStmt->fetch();

    if ($staff !== false) {
        $status = (string) $staff['status'];
        $isValid = ($status === 'active');
        $schoolBranding = [
            'name' => $staff['school_name'],
            'slug' => $staff['school_slug'],
            'logo_url' => $staff['logo_url'],
            'logo_version' => $staff['logo_version'],
            'primary_color' => $staff['primary_color'],
            'secondary_color' => $staff['secondary_color'],
        ];

        $result = [
            'success' => true,
            'valid' => $isValid,
            'status' => $status,
            'source' => 'staff_registry',
            'card' => [
                'card_number' => 'Pending Issuance',
                'sdms_code' => $staff['sdms_code'],
                'person_code' => $staff['sdms_code'],
                'card_type' => 'staff',
                'person_name' => trim($staff['first_name'] . ' ' . $staff['last_name']),
                'person_photo' => !empty($staff['profile_image_path']) ? $staff['profile_image_path'] : 'assets/images/staff-placeholder.svg',
                'department' => $staff['department'] ?? '',
                'role' => ucfirst(str_replace('_', ' ', (string) $staff['role'])),
                'section' => '',
                'school_name' => $staff['school_name'],
                'school_logo' => scms_school_logo_url($schoolBranding),
                'school_district' => $staff['district'] ?? '',
                'school_province' => $staff['province'] ?? '',
                'primary_color' => $staff['primary_color'] ?? '#102a43',
                'secondary_color' => $staff['secondary_color'] ?? '#138a83',
                'issue_date' => 'Registered Staff Record',
                'expiry_date' => 'Active Employment',
                'verified_at' => date('Y-m-d H:i:s T'),
            ],
        ];

        scms_audit_log('staff.verify', 'staff_member', (int) $staff['id'], [
            'sdms_code' => $staff['sdms_code'],
            'valid' => $isValid,
            'status' => $status,
            'method' => 'api',
        ], (int) $staff['school_id']);

        echo json_encode($result);
        exit;
    }

    // Not found in id_cards, students, or staff_members
    http_response_code(404);
    echo json_encode([
        'success' => false,
        'message' => 'No record matching SDMS Code or Administration Number "' . $code . '" was found.',
        'searched_code' => $code,
    ]);
} catch (PDOException $e) {
    error_log('Card verification DB error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'The verification service encountered a database error: ' . $e->getMessage(),
    ]);
} catch (Throwable $e) {
    error_log('Card verification system error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'An unexpected error occurred during verification.',
    ]);
}
