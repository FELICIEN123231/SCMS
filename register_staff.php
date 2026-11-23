<?php
declare(strict_types=1);

// ---------------------------------------------------------------------
// register_staff.php – Staff onboarding registration endpoint
// Implements robust input validation, PDO error handling, CSRF protection,
// secure file uploads and user‑friendly feedback.
// ---------------------------------------------------------------------

// Global role and employment type definitions for form rendering
$allowedRoles = ['teacher','head_teacher','administrator','accountant','school_nurse','librarian','support_staff','other'];
$allowedEmploymentTypes = ['full_time','part_time','contract','temporary'];
// expose to globals for the HTML view
$GLOBALS['allowedRoles'] = $allowedRoles;
$GLOBALS['allowedEmploymentTypes'] = $allowedEmploymentTypes;
require_once __DIR__ . '/auth.php';

/**
 * Obtain a PDO connection with exceptions enabled.
 *
 * @return PDO
 */
function get_db(): PDO
{
    $pdo = scms_database();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
    return $pdo;
}

/**
 * Validate the registration payload.
 *
 * @param array $data   Cleaned $_POST values.
 * @param array $files  $_FILES array.
 * @param PDO   $db     PDO connection for duplicate checks.
 *
 * @return string[] List of validation error messages (empty if OK).
 */
function validate_registration(array $data, array $files, PDO $db, ?int $excludeRegId = null): array
{
    $errors = [];

    // -----------------------------------------------------------------
    // 1️⃣ School selection
    // -----------------------------------------------------------------
    $schoolIds = array_map(
        static fn(array $s): int => (int)$s['id'],
        $db->query("SELECT id FROM schools WHERE status = 'active'")
           ->fetchAll(PDO::FETCH_ASSOC)
    );
    $schoolId = filter_var($data['school_id'] ?? null, FILTER_VALIDATE_INT);
    if ($schoolId === false || !in_array($schoolId, $schoolIds, true)) {
        $errors[] = 'Please select a valid school institution.';
    }

    // -----------------------------------------------------------------
    // 2️⃣ Personal details (first/last name)
    // -----------------------------------------------------------------
    $maxNameLen = 80;
    foreach (['first_name', 'last_name'] as $field) {
        $value = trim($data[$field] ?? '');
        if ($value === '' || mb_strlen($value) > $maxNameLen) {
            $errors[] = ucfirst(str_replace('_', ' ', $field)) . " is required (max {$maxNameLen} characters).";
        }
    }

    // -----------------------------------------------------------------
    // 3️⃣ Email validation & duplicate checks
    // -----------------------------------------------------------------
    $email = strtolower(trim($data['email'] ?? ''));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 255) {
        $errors[] = 'Please enter a valid email address.';
    } else {
        $stmt = $db->prepare('SELECT id FROM staff_members WHERE LOWER(email) = :e LIMIT 1');
        $stmt->execute(['e' => $email]);
        if ($stmt->fetch()) {
            $errors[] = 'A staff record with this email address already exists.';
        }
        $regCheckSql = 'SELECT id FROM staff_registrations WHERE LOWER(email) = :e AND status = "pending"';
        $regParams = ['e' => $email];
        if ($excludeRegId !== null) {
            $regCheckSql .= ' AND id != :exclude_id';
            $regParams['exclude_id'] = $excludeRegId;
        }
        $regCheckSql .= ' LIMIT 1';
        $stmt = $db->prepare($regCheckSql);
        $stmt->execute($regParams);
        if ($stmt->fetch()) {
            $errors[] = 'An onboarding application with this email address is currently pending review.';
        }
    }

    // -----------------------------------------------------------------
    // 4️⃣ Phone numbers
    // -----------------------------------------------------------------
    $phone = trim($data['phone'] ?? '');
    if (!scms_phone_number_is_valid($phone)) {
        $errors[] = 'Phone number must contain exactly 10 digits.';
    }

    // -----------------------------------------------------------------
    // 5️⃣ Date of birth (must be >= 18 years)
    // -----------------------------------------------------------------
    $dob = $data['date_of_birth'] ?? '';
    if ($dob === '' || !scms_is_valid_date($dob)) {
        $errors[] = 'Please enter a valid date of birth.';
    } else {
        $dobObj = new DateTimeImmutable($dob);
        $minAge = (new DateTimeImmutable('today'))->modify('-18 years');
        if ($dobObj > $minAge) {
            $errors[] = 'Staff members must be at least 18 years of age.';
        }
    }

    // -----------------------------------------------------------------
    // 6️⃣ Enumerated fields (whitelists)
    // -----------------------------------------------------------------
    $whitelists = [
        'gender' => ['male', 'female', 'other', 'prefer_not_to_say'],
        'role' => $GLOBALS['allowedRoles'] ?? [],
        'employment_type' => $GLOBALS['allowedEmploymentTypes'] ?? []
    ];
    foreach ($whitelists as $field => $list) {
        if (!in_array($data[$field] ?? '', $list, true)) {
            $errors[] = "Please select a valid {$field} option.";
        }
    }

    // Department validation
    $dept = trim($data['department'] ?? '');
    if ($dept === '' || mb_strlen($dept) > 100) {
        $errors[] = 'Department / Faculty is required (max 100 characters).';
    }

    // Hire date validation
    $hireDate = $data['hire_date'] ?? '';
    if ($hireDate === '' || !scms_is_valid_date($hireDate)) {
        $errors[] = 'Please enter a valid start date.';
    }

    // SDMS Code validation: Mandatory, exactly 10 to 12 numeric digits
    $sdms = trim((string)($data['sdms_code'] ?? ''));
    if ($sdms === '') {
        $errors[] = 'SDMS / National Teacher ID Code is mandatory.';
    } elseif (!preg_match('/^\d{10,12}$/', $sdms)) {
        $errors[] = 'SDMS Code must be between 10 and 12 numeric digits only.';
    }

    // -----------------------------------------------------------------
    // 7️⃣ File uploads (profile photo & documents)
    // -----------------------------------------------------------------
    $profileFile = $files['profile_image'] ?? null;
    $hasExistingPhoto = ($excludeRegId !== null);
    if (!is_array($profileFile) || $profileFile['error'] === UPLOAD_ERR_NO_FILE) {
        if (!$hasExistingPhoto) {
            $errors[] = 'An official passport‑style profile photo is required for ID card issuance.';
        }
    } elseif ($profileFile['error'] !== UPLOAD_ERR_OK) {
        $errors[] = 'Error uploading profile photo.';
    } else {
        $size = (int) $profileFile['size'];
        if ($size < 1 || $size > 5 * 1024 * 1024) {
            $errors[] = 'Profile photo must not exceed 5 MiB.';
        } else {
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $mime = $finfo->file($profileFile['tmp_name']);
            $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
            if (!isset($allowed[$mime])) {
                $errors[] = 'Profile photo must be a JPG, PNG, or WebP image.';
            }
        }
    }

    // Optional document upload check
    $resumeFile = $files['doc_resume'] ?? null;
    if (is_array($resumeFile) && $resumeFile['error'] === UPLOAD_ERR_OK) {
        $size = (int) $resumeFile['size'];
        if ($size > 10 * 1024 * 1024) {
            $errors[] = 'The resume file exceeds the 10 MiB limit.';
        } else {
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $mime = $finfo->file($resumeFile['tmp_name']);
            $allowedDocs = [
                'application/pdf' => 'pdf',
                'application/msword' => 'doc',
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx'
            ];
            if (!isset($allowedDocs[$mime])) {
                $errors[] = 'The resume must be a PDF or Word document.';
            }
        }
    }

    // -----------------------------------------------------------------
    // 8️⃣ Terms acknowledgement
    // -----------------------------------------------------------------
    if (empty($data['terms_acknowledged'])) {
        $errors[] = 'You must confirm the statutory declaration to submit your application.';
    }

    return $errors;
}

/**
 * Store a validated registration in the database.
 *
 * @param array $values      Normalised form values (including the profile image path).
 * @param array $uploadedDocs Array of document metadata prepared by the upload step.
 * @param PDO   $db          PDO connection.
 *
 * @return int The newly created registration ID.
 *
 * @throws RuntimeException on any failure (generic message for UI).
 */
function store_registration(array $values, array $uploadedDocs, PDO $db): int
{
    $db->beginTransaction();
    try {
        $stmt = $db->prepare(
            'INSERT INTO staff_registrations (
                registration_token, school_id, first_name, middle_name, last_name,
                date_of_birth, gender, email, phone, department,
                role, employment_type, sdms_code, hire_date,
                profile_image_path, status, ip_address, user_agent
            ) VALUES (
                :token, :school_id, :first_name, :middle_name, :last_name,
                :dob, :gender, :email, :phone, :dept,
                :role, :emp_type, :sdms, :hire_date,
                :photo, "pending", :ip, :ua
            )'
        );
        $stmt->execute([
            'token'        => bin2hex(random_bytes(32)),
            'school_id'    => $values['school_id'],
            'first_name'   => $values['first_name'],
            'middle_name'  => $values['middle_name'] ?: null,
            'last_name'    => $values['last_name'],
            'dob'          => $values['date_of_birth'],
            'gender'       => $values['gender'],
            'email'        => strtolower($values['email']),
            'phone'        => $values['phone'],
            'dept'         => $values['department'],
            'role'         => $values['role'],
            'emp_type'     => $values['employment_type'],
            'sdms'         => $values['sdms_code'] ?: null,
            'hire_date'    => $values['hire_date'],
            'photo'        => $values['profile_image_path'],
            'ip'           => $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
            'ua'           => substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255)
        ]);

        $regId = (int)$db->lastInsertId();

        // Store document rows
        $docStmt = $db->prepare(
            'INSERT INTO staff_registration_documents (
                registration_id, document_type, original_filename,
                stored_file_path, file_size_bytes, mime_type
            ) VALUES (
                :reg_id, :doc_type, :orig_name, :path, :size, :mime
            )'
        );
        foreach ($uploadedDocs as $doc) {
            $docStmt->execute([
                'reg_id'    => $regId,
                'doc_type'  => $doc['document_type'],
                'orig_name' => $doc['original_filename'],
                'path'      => $doc['stored_file_path'],
                'size'      => $doc['file_size_bytes'],
                'mime'      => $doc['mime_type']
            ]);
        }

        // Log the submission
        $logStmt = $db->prepare(
            'INSERT INTO staff_registration_logs (registration_id, action, comment) VALUES (:reg_id, "submitted", "Application submitted by staff member.")'
        );
        $logStmt->execute(['reg_id' => $regId]);

        $db->commit();
        return $regId;
    } catch (Throwable $e) {
        $db->rollBack();
        error_log(
            sprintf(
                '[%s] Registration error (IP %s, UA %s): %s',
                (new DateTimeImmutable())->format('Y-m-d H:i:s'),
                $_SERVER['REMOTE_ADDR'] ?? '-',
                substr($_SERVER['HTTP_USER_AGENT'] ?? '-', 0, 255),
                $e->getMessage()
            )
        );

        throw new RuntimeException('An error occurred while saving your registration: ' . $e->getMessage());
    }
}

/**
 * Update an existing registration when action was required.
 */
function update_registration(int $regId, array $values, array $uploadedDocs, PDO $db): void
{
    $db->beginTransaction();
    try {
        $updateSql = 'UPDATE staff_registrations SET
            first_name = :first_name,
            middle_name = :middle_name,
            last_name = :last_name,
            date_of_birth = :dob,
            gender = :gender,
            email = :email,
            phone = :phone,
            department = :dept,
            role = :role,
            employment_type = :emp_type,
            sdms_code = :sdms,
            hire_date = :hire_date,
            status = "pending",
            updated_at = NOW()';

        $params = [
            'first_name'   => $values['first_name'],
            'middle_name'  => $values['middle_name'] ?: null,
            'last_name'    => $values['last_name'],
            'dob'          => $values['date_of_birth'],
            'gender'       => $values['gender'],
            'email'        => strtolower($values['email']),
            'phone'        => $values['phone'],
            'dept'         => $values['department'],
            'role'         => $values['role'],
            'emp_type'     => $values['employment_type'],
            'sdms'         => $values['sdms_code'] ?: null,
            'hire_date'    => $values['hire_date'],
            'id'           => $regId,
        ];

        if ($values['profile_image_path'] !== 'assets/images/staff-placeholder.svg') {
            $updateSql .= ', profile_image_path = :photo';
            $params['photo'] = $values['profile_image_path'];
        }

        $updateSql .= ' WHERE id = :id';
        $stmt = $db->prepare($updateSql);
        $stmt->execute($params);

        if ($uploadedDocs !== []) {
            $docStmt = $db->prepare(
                'INSERT INTO staff_registration_documents (
                    registration_id, document_type, original_filename,
                    stored_file_path, file_size_bytes, mime_type
                ) VALUES (
                    :reg_id, :doc_type, :orig_name, :path, :size, :mime
                )'
            );
            foreach ($uploadedDocs as $doc) {
                $docStmt->execute([
                    'reg_id'    => $regId,
                    'doc_type'  => $doc['document_type'],
                    'orig_name' => $doc['original_filename'],
                    'path'      => $doc['stored_file_path'],
                    'size'      => $doc['file_size_bytes'],
                    'mime'      => $doc['mime_type'],
                ]);
            }
        }

        $logStmt = $db->prepare(
            'INSERT INTO staff_registration_logs (registration_id, action, comment)
             VALUES (:reg_id, "reviewed", "Applicant updated submission following action required notice.")'
        );
        $logStmt->execute(['reg_id' => $regId]);

        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw new RuntimeException('Failed to update registration: ' . $e->getMessage());
    }
}

// ---------------------------------------------------------------------
// Main request handling
// ---------------------------------------------------------------------
$database = get_db();
$schools   = $database->query(
    "SELECT id, name FROM schools WHERE status = 'active' ORDER BY name"
)->fetchAll(PDO::FETCH_ASSOC);
$schoolIds = array_map(static fn(array $s): int => (int)$s['id'], $schools);

$requestedSchoolId = filter_var(
    $_POST['school_id'] ?? $_GET['school_id'] ?? null,
    FILTER_VALIDATE_INT
);
$selectedSchoolId = ($requestedSchoolId !== false && $requestedSchoolId !== null && in_array($requestedSchoolId, $schoolIds, true))
    ? $requestedSchoolId
    : ($schoolIds[0] ?? 0);

$errors = [];
$registrationSuccess = false;
$submittedTrackingCode = '';

$formValues = [
    'school_id'            => $selectedSchoolId,
    'first_name'           => '',
    'middle_name'          => '',
    'last_name'            => '',
    'date_of_birth'        => '',
    'gender'               => 'prefer_not_to_say',
    'email'                => '',
    'phone'                => '',
    'department'           => '',
    'role'                 => 'teacher',
    'employment_type'      => 'full_time',
    'sdms_code'            => '',
    'hire_date'            => date('Y-m-d'),
    'profile_image_path'   => 'assets/images/staff-placeholder.svg'
];

// Tracking token lookup (for amendment or status check)
$trackingToken = trim((string)($_GET['token'] ?? $_POST['tracking_token'] ?? ''));
$trackedRecord = null;
if ($trackingToken !== '') {
    $trkStmt = $database->prepare('SELECT * FROM staff_registrations WHERE registration_token = :tok LIMIT 1');
    $trkStmt->execute(['tok' => $trackingToken]);
    $trackedRecord = $trkStmt->fetch();
    if ($trackedRecord) {
        $selectedSchoolId = (int)$trackedRecord['school_id'];
        $formValues = [
            'school_id'            => $selectedSchoolId,
            'first_name'           => $trackedRecord['first_name'],
            'middle_name'          => $trackedRecord['middle_name'] ?? '',
            'last_name'            => $trackedRecord['last_name'],
            'date_of_birth'        => $trackedRecord['date_of_birth'],
            'gender'               => $trackedRecord['gender'],
            'email'                => $trackedRecord['email'],
            'phone'                => $trackedRecord['phone'],
            'department'           => $trackedRecord['department'],
            'role'                 => $trackedRecord['role'],
            'employment_type'      => $trackedRecord['employment_type'],
            'sdms_code'            => $trackedRecord['sdms_code'] ?? '',
            'hire_date'            => $trackedRecord['hire_date'],
            'profile_image_path'   => $trackedRecord['profile_image_path'] ?: 'assets/images/staff-placeholder.svg'
        ];
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // -----------------------------------------------------------------
    // Bot honeypot check
    // -----------------------------------------------------------------
    if (!empty($_POST['website_url_hp'])) {
        http_response_code(400);
        exit('Invalid submission request.');
    }

    // -----------------------------------------------------------------
    // CSRF check
    // -----------------------------------------------------------------
    if (!scms_csrf_is_valid($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session expired. Please refresh the page and submit again.';
    } else {
        foreach (array_keys($formValues) as $key) {
            $formValues[$key] = trim((string)($_POST[$key] ?? $formValues[$key]));
        }

        // Validation (includes file checks and exclude own ID when amending)
        $excludeRegId = ($trackedRecord && $trackedRecord['status'] === 'action_required') ? (int)$trackedRecord['id'] : null;
        $errors = array_merge($errors, validate_registration($_POST, $_FILES, $database, $excludeRegId));

        if (empty($errors)) {
            $fileInfo = new finfo(FILEINFO_MIME_TYPE);
            $uploadedDocs = [];
            $profileImagePath = ($trackedRecord && !empty($trackedRecord['profile_image_path']))
                ? $trackedRecord['profile_image_path']
                : 'assets/images/staff-placeholder.svg';

            // Profile image
            $profileFile = $_FILES['profile_image'] ?? null;
            if (is_array($profileFile) && $profileFile['error'] === UPLOAD_ERR_OK) {
                $tmp  = (string)($profileFile['tmp_name'] ?? '');
                $mime = $fileInfo->file($tmp);
                $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
                $ext  = $allowed[$mime] ?? 'jpg';
                $name = bin2hex(random_bytes(16)) . '.' . $ext;
                $destDir = __DIR__ . '/uploads/staff-registrations/profiles';
                if (!is_dir($destDir)) {
                    mkdir($destDir, 0755, true);
                }
                $dest = $destDir . '/' . $name;
                if (move_uploaded_file($tmp, $dest)) {
                    $profileImagePath = 'uploads/staff-registrations/profiles/' . $name;
                } else {
                    $errors[] = 'Failed to save the uploaded profile photo.';
                }
            }

            // Optional Resume document
            $resumeFile = $_FILES['doc_resume'] ?? null;
            if (empty($errors) && is_array($resumeFile) && $resumeFile['error'] === UPLOAD_ERR_OK) {
                $tmp = (string)($resumeFile['tmp_name'] ?? '');
                $mime = $fileInfo->file($tmp);
                $allowedDocs = [
                    'application/pdf' => 'pdf',
                    'application/msword' => 'doc',
                    'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx'
                ];
                $ext = $allowedDocs[$mime] ?? 'pdf';
                $name = bin2hex(random_bytes(16)) . '.' . $ext;
                $destDir = __DIR__ . '/uploads/staff-registrations/documents';
                if (!is_dir($destDir)) {
                    mkdir($destDir, 0755, true);
                }
                $dest = $destDir . '/' . $name;
                if (move_uploaded_file($tmp, $dest)) {
                    $uploadedDocs[] = [
                        'document_type'      => 'resume',
                        'original_filename'  => basename($resumeFile['name'] ?? "resume.{$ext}"),
                        'stored_file_path'   => 'uploads/staff-registrations/documents/' . $name,
                        'file_size_bytes'    => (int)$resumeFile['size'],
                        'mime_type'          => $mime,
                    ];
                }
            }

            if (empty($errors)) {
                $formValues['profile_image_path'] = $profileImagePath;
                try {
                    if ($trackedRecord && $trackedRecord['status'] === 'action_required') {
                        update_registration((int)$trackedRecord['id'], $formValues, $uploadedDocs, $database);
                        $registrationSuccess = true;
                        $submittedTrackingCode = 'REG-' . date('Y') . '-' . str_pad((string)$trackedRecord['id'], 5, '0', STR_PAD_LEFT);
                    } else {
                        $regId = store_registration($formValues, $uploadedDocs, $database);
                        $registrationSuccess = true;
                        $submittedTrackingCode = 'REG-' . date('Y') . '-' . str_pad((string)$regId, 5, '0', STR_PAD_LEFT);
                    }
                } catch (RuntimeException $e) {
                    $errors[] = $e->getMessage();
                }
            }
        }
    }
}

$csrfToken = scms_csrf_token();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Staff Onboarding &amp; Registration | SCMS</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="stylesheet" href="assets/css/theme.css">
    <link rel="stylesheet" href="assets/css/staff_register.css?v=<?= filemtime(__DIR__ . '/assets/css/staff_register.css') ?>">
    <script src="assets/js/staff_register.js?v=<?= filemtime(__DIR__ . '/assets/js/staff_register.js') ?>" defer></script>
</head>
<body class="register-page">
<div class="register-container">
    <div class="register-topbar">
        <a href="home.php" class="back-link">
            <i class="fa-solid fa-arrow-left"></i>
            <span>Return to SCMS Home</span>
        </a>
        <div style="display:flex;align-items:center;gap:16px;">
            <a href="track_application.php" class="back-link" style="color:var(--primary,#2563eb);font-weight:600;">
                <i class="fa-solid fa-location-crosshairs"></i>
                <span>Track Application</span>
            </a>
            <div class="secure-badge">
                <i class="fa-solid fa-shield-halved"></i>
                <span>Institutional Registry &bull; Encrypted</span>
            </div>
        </div>
    </div>

    <header class="register-header">
        <a class="register-brand" href="home.php">
            <div class="register-brand-icon-wrap">
                <svg class="register-brand-icon" viewBox="0 0 52 48" fill="none">
                    <path d="M3 12 26 1l23 11-23 12L3 12Z" fill="currentColor"/>
                    <path d="M10 18v13l16 9 16-9V18L26 27 10 18Z" fill="currentColor"/>
                    <path d="M5 14v13" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"/>
                    <circle cx="5" cy="30" r="2.5" fill="currentColor"/>
                </svg>
            </div>
            <div class="register-brand-copy">
                <h1>SCMS Staff Portal</h1>
                <small>Official Employee Onboarding &amp; ID Card Issuance</small>
            </div>
        </a>
        <p class="register-subheading">Complete your employee credentials and passport portrait upload to initiate central school record indexing and ID badge generation.</p>
    </header>

    <?php if ($registrationSuccess): ?>
        <div class="wizard-card success-card">
            <div class="success-icon-badge-wrap">
                <div class="success-icon-pulse"></div>
                <div class="success-icon-badge"><i class="fa-solid fa-check"></i></div>
            </div>
            <span class="success-kicker">Submission Recorded</span>
            <h2>Application Submitted Successfully!</h2>
            <p class="success-lead">Your staff onboarding credentials have been submitted for official review and institutional ID card printing.</p>

            <div class="tracking-container">
                <span class="tracking-label">Official Tracking Reference</span>
                <div class="tracking-pill-box">
                    <span class="tracking-pill" id="tracking-pill-text"><?= scms_escape($submittedTrackingCode) ?></span>
                    <button type="button" class="btn-copy-code" id="btn-copy-code" title="Copy tracking code">
                        <i class="fa-regular fa-copy"></i> Copy
                    </button>
                </div>
                <span class="tracking-note">Please save this reference code for inquiring about your onboarding status.</span>
            </div>

            <div class="onboarding-steps-timeline">
                <div class="timeline-step done">
                    <div class="timeline-dot"><i class="fa-solid fa-check"></i></div>
                    <div class="timeline-text">
                        <strong>1. Submitted</strong>
                        <small>Application logged</small>
                    </div>
                </div>
                <div class="timeline-connector"></div>
                <div class="timeline-step current">
                    <div class="timeline-dot"><i class="fa-solid fa-clock"></i></div>
                    <div class="timeline-text">
                        <strong>2. Administrative Review</strong>
                        <small>Credential verification</small>
                    </div>
                </div>
                <div class="timeline-connector"></div>
                <div class="timeline-step">
                    <div class="timeline-dot"><i class="fa-solid fa-id-card"></i></div>
                    <div class="timeline-text">
                        <strong>3. ID Issuance</strong>
                        <small>Physical card generation</small>
                    </div>
                </div>
            </div>

            <div class="success-footer-note">
                <i class="fa-solid fa-envelope"></i> Formal confirmation and status updates will be sent to <strong><?= scms_escape($formValues['email']) ?></strong>.
            </div>

            <div class="success-actions" style="display:flex;gap:12px;justify-content:center;flex-wrap:wrap;">
                <a class="btn-primary" href="track_application.php?token=<?= urlencode((string)$submittedTrackingCode) ?>"><i class="fa-solid fa-location-crosshairs"></i> Track Application Status</a>
                <a class="btn-secondary" href="home.php" style="text-decoration:none;"><i class="fa-solid fa-house"></i> Return to Homepage</a>
            </div>
        </div>
    <?php elseif ($trackedRecord && in_array($trackedRecord['status'], ['pending', 'approved', 'rejected'], true)): ?>
        <div class="wizard-card" style="text-align:center;padding:48px 24px;border-radius:16px;">
            <?php if ($trackedRecord['status'] === 'pending'): ?>
                <div style="width:68px;height:68px;background:#fef3c7;color:#d97706;border-radius:50%;display:flex;align-items:center;justify-content:center;margin:0 auto 20px;font-size:26px;">
                    <i class="fa-solid fa-hourglass-half"></i>
                </div>
                <h2 style="font-size:1.6rem;font-weight:700;color:var(--text-main,#0f172a);margin-bottom:8px;">Application Under Review</h2>
                <p style="color:var(--text-muted,#64748b);max-width:540px;margin:0 auto 24px;">
                    Your staff registration application submitted on <strong><?= scms_escape(date('M j, Y H:i', strtotime((string)$trackedRecord['created_at']))) ?></strong> is currently undergoing administrative review by school administration.
                </p>
                <div style="background:#f8fafc;border:1px solid #e2e8f0;padding:12px 24px;border-radius:8px;display:inline-block;margin-bottom:28px;">
                    <span style="font-size:0.75rem;color:#64748b;text-transform:uppercase;font-weight:700;letter-spacing:0.05em;display:block;">Current Status</span>
                    <strong style="color:#d97706;font-size:1.15rem;">PENDING APPROVAL</strong>
                </div>
            <?php elseif ($trackedRecord['status'] === 'approved'): ?>
                <div style="width:68px;height:68px;background:#d1fae5;color:#059669;border-radius:50%;display:flex;align-items:center;justify-content:center;margin:0 auto 20px;font-size:26px;">
                    <i class="fa-solid fa-check"></i>
                </div>
                <h2 style="font-size:1.6rem;font-weight:700;color:var(--text-main,#0f172a);margin-bottom:8px;">Registration Approved!</h2>
                <p style="color:var(--text-muted,#64748b);max-width:540px;margin:0 auto 24px;">
                    Congratulations! Your staff onboarding credentials have been approved and activated. You can now contact your school office or check your registered email for login instructions and ID badge collection.
                </p>
                <div style="background:#f8fafc;border:1px solid #e2e8f0;padding:12px 24px;border-radius:8px;display:inline-block;margin-bottom:28px;">
                    <span style="font-size:0.75rem;color:#64748b;text-transform:uppercase;font-weight:700;letter-spacing:0.05em;display:block;">Current Status</span>
                    <strong style="color:#059669;font-size:1.15rem;">ACTIVE &bull; ONBOARDED</strong>
                </div>
            <?php else: ?>
                <div style="width:68px;height:68px;background:#fee2e2;color:#dc2626;border-radius:50%;display:flex;align-items:center;justify-content:center;margin:0 auto 20px;font-size:26px;">
                    <i class="fa-solid fa-xmark"></i>
                </div>
                <h2 style="font-size:1.6rem;font-weight:700;color:var(--text-main,#0f172a);margin-bottom:8px;">Application Not Approved</h2>
                <p style="color:var(--text-muted,#64748b);max-width:540px;margin:0 auto 16px;">
                    Your staff registration application could not be approved at this time.
                </p>
                <?php if (!empty($trackedRecord['admin_notes'])): ?>
                    <div style="background:#fef2f2;border:1px solid #fecaca;padding:14px 20px;border-radius:8px;max-width:540px;margin:0 auto 24px;text-align:left;color:#991b1b;font-size:0.9rem;">
                        <strong>Administrative Remarks:</strong>
                        <p style="margin:4px 0 0 0;"><?= scms_escape($trackedRecord['admin_notes']) ?></p>
                    </div>
                <?php endif; ?>
            <?php endif; ?>

            <div>
                <a class="btn-primary" href="home.php" style="display:inline-block;text-decoration:none;"><i class="fa-solid fa-house me-1"></i> Return to Homepage</a>
            </div>
        </div>
    <?php else: ?>
        <?php if ($trackedRecord && $trackedRecord['status'] === 'action_required'): ?>
            <div style="background:#e0f2fe;border:1px solid #bae6fd;border-radius:12px;padding:18px 24px;margin-bottom:24px;color:#0369a1;">
                <h3 style="margin:0 0 6px 0;font-size:1.15rem;font-weight:700;display:flex;align-items:center;gap:8px;color:#0369a1;">
                    <i class="fa-solid fa-pen-to-square"></i> Action Required by School Administration
                </h3>
                <p style="margin:0 0 8px 0;font-size:0.925rem;">
                    The school administration has reviewed your application and requested the following corrections or document updates:
                </p>
                <div style="background:#ffffff;border:1px solid #bae6fd;border-radius:8px;padding:12px 16px;font-size:0.9rem;white-space:pre-wrap;color:#0c4a6e;font-weight:500;">
                    <?= scms_escape($trackedRecord['admin_notes'] ?: 'Please review and resubmit your registration.') ?>
                </div>
                <small style="display:block;margin-top:8px;font-size:0.8rem;color:#0284c7;">
                    Please update the necessary fields or upload new documents below, then submit to return your application to the review queue.
                </small>
            </div>
        <?php endif; ?>

        <?php if (!empty($errors)): ?>
            <div class="alert-banner alert-banner-danger" role="alert">
                <div class="alert-icon">
                    <i class="fa-solid fa-triangle-exclamation"></i>
                </div>
                <div class="alert-content">
                    <h4 class="alert-title">Please correct the following errors before proceeding:</h4>
                    <ul class="alert-list">
                        <?php foreach ($errors as $msg): ?>
                            <li><?= scms_escape($msg) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>
        <?php endif; ?>

        <!-- Multi-step Stepper Indicator -->
        <nav class="stepper-nav" aria-label="Registration Progress">
            <div class="stepper-track-progress" aria-hidden="true">
                <div class="stepper-progress-bar" id="stepper-progress-bar" style="width: 0%;"></div>
            </div>
            <div class="stepper-step active" data-step="1" role="button" tabindex="0" aria-label="Step 1: School Affiliation">
                <div class="stepper-node">
                    <span class="stepper-number">1</span>
                    <i class="fa-solid fa-check stepper-check"></i>
                </div>
                <div class="stepper-info">
                    <span class="stepper-title">School</span>
                    <span class="stepper-desc">Affiliation</span>
                </div>
            </div>
            <div class="stepper-step" data-step="2" role="button" tabindex="0" aria-label="Step 2: Personal Details">
                <div class="stepper-node">
                    <span class="stepper-number">2</span>
                    <i class="fa-solid fa-check stepper-check"></i>
                </div>
                <div class="stepper-info">
                    <span class="stepper-title">Personal</span>
                    <span class="stepper-desc">Identity &amp; Bio</span>
                </div>
            </div>
            <div class="stepper-step" data-step="3" role="button" tabindex="0" aria-label="Step 3: Role & Employment">
                <div class="stepper-node">
                    <span class="stepper-number">3</span>
                    <i class="fa-solid fa-check stepper-check"></i>
                </div>
                <div class="stepper-info">
                    <span class="stepper-title">Role</span>
                    <span class="stepper-desc">Employment</span>
                </div>
            </div>
            <div class="stepper-step" data-step="4" role="button" tabindex="0" aria-label="Step 4: Photo & Documents">
                <div class="stepper-node">
                    <span class="stepper-number">4</span>
                    <i class="fa-solid fa-check stepper-check"></i>
                </div>
                <div class="stepper-info">
                    <span class="stepper-title">ID Photo</span>
                    <span class="stepper-desc">Badge Portrait</span>
                </div>
            </div>
            <div class="stepper-step" data-step="5" role="button" tabindex="0" aria-label="Step 5: Review & Submit">
                <div class="stepper-node">
                    <span class="stepper-number">5</span>
                    <i class="fa-solid fa-check stepper-check"></i>
                </div>
                <div class="stepper-info">
                    <span class="stepper-title">Review</span>
                    <span class="stepper-desc">Verification</span>
                </div>
            </div>
        </nav>

        <form id="staff-register-form" action="register_staff.php<?= !empty($trackingToken) ? '?token=' . urlencode($trackingToken) : '' ?>" method="post" enctype="multipart/form-data" novalidate>
            <input type="hidden" name="csrf_token" value="<?= scms_escape($csrfToken) ?>">
            <?php if (!empty($trackingToken)): ?>
                <input type="hidden" name="tracking_token" value="<?= scms_escape($trackingToken) ?>">
            <?php endif; ?>
            <input type="text" name="website_url_hp" style="display:none !important;visibility:hidden;" tabindex="-1" autocomplete="off">

            <div class="wizard-card">
                <!-- STEP 1 – School affiliation -->
                <div class="wizard-step active" data-step="1">
                    <div class="wizard-card-header">
                        <div class="wizard-step-badge">Step 1 of 5</div>
                        <h2>School Affiliation</h2>
                        <p>Select your assigned educational institution to begin staff registration.</p>
                    </div>
                    <div class="wizard-card-body">
                        <div class="form-grid">
                            <div class="form-group col-full">
                                <label for="school_id">
                                    <i class="fa-solid fa-school field-icon"></i> School Institution <span class="required-mark">*</span>
                                </label>
                                <div class="select-wrapper">
                                    <select class="form-select" id="school_id" name="school_id" required>
                                        <?php foreach ($schools as $school): ?>
                                            <option value="<?= (int)$school['id'] ?>" <?= (int)$school['id'] === (int)$formValues['school_id'] ? 'selected' : '' ?>>
                                                <?= scms_escape($school['name']) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <span class="field-hint"><i class="fa-solid fa-circle-info"></i> Select the school institution where you are officially employed or appointed.</span>
                            </div>
                        </div>
                        <div class="info-callout">
                            <i class="fa-solid fa-circle-info callout-icon"></i>
                            <div>
                                <strong>Need help selecting your school?</strong>
                                <p>If your assigned institution is not listed, please consult your school administrator or registrar prior to submitting your onboarding record.</p>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- STEP 2 – Personal Info -->
                <div class="wizard-step" data-step="2">
                    <div class="wizard-card-header">
                        <div class="wizard-step-badge">Step 2 of 5</div>
                        <h2>Personal Identification &amp; Contact Details</h2>
                        <p>Provide your legal identity, contact details, and date of birth for institutional records.</p>
                    </div>
                    <div class="wizard-card-body">
                        <div class="form-grid grid-3">
                            <div class="form-group">
                                <label for="first_name">First Name <span class="required-mark">*</span></label>
                                <input class="form-control" type="text" id="first_name" name="first_name" value="<?= scms_escape($formValues['first_name']) ?>" placeholder="e.g. Alexander" required>
                            </div>
                            <div class="form-group">
                                <label for="middle_name">Middle Name <span class="optional-tag">Optional</span></label>
                                <input class="form-control" type="text" id="middle_name" name="middle_name" value="<?= scms_escape($formValues['middle_name']) ?>" placeholder="e.g. Thomas">
                            </div>
                            <div class="form-group">
                                <label for="last_name">Last Name <span class="required-mark">*</span></label>
                                <input class="form-control" type="text" id="last_name" name="last_name" value="<?= scms_escape($formValues['last_name']) ?>" placeholder="e.g. Mwangi" required>
                            </div>
                            <div class="form-group">
                                <label for="date_of_birth">Date of Birth <span class="required-mark">*</span></label>
                                <input class="form-control" type="date" id="date_of_birth" name="date_of_birth" value="<?= scms_escape($formValues['date_of_birth']) ?>" max="<?= date('Y-m-d', strtotime('-18 years')) ?>" required>
                                <span class="field-hint"><i class="fa-solid fa-id-badge"></i> Must be at least 18 years of age.</span>
                            </div>
                            <div class="form-group">
                                <label for="gender">Gender <span class="required-mark">*</span></label>
                                <div class="select-wrapper">
                                    <select class="form-select" id="gender" name="gender" required>
                                        <?php foreach (['male','female','other','prefer_not_to_say'] as $g): ?>
                                            <option value="<?= $g ?>" <?= $formValues['gender'] === $g ? 'selected' : '' ?>><?= ucfirst(str_replace('_', ' ', $g)) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>
                            <div class="form-group">
                                <label for="email">Contact Email Address <span class="required-mark">*</span></label>
                                <input class="form-control" type="email" id="email" name="email" value="<?= scms_escape($formValues['email']) ?>" placeholder="name@school.ac.ke" required>
                            </div>
                            <div class="form-group">
                                <label for="phone">Primary Phone (10 digits) <span class="required-mark">*</span></label>
                                <input class="form-control" type="tel" id="phone" name="phone" value="<?= scms_escape($formValues['phone']) ?>" maxlength="10" placeholder="0712345678" required>
                                <span class="field-hint">e.g. 07XXXXXXXX</span>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- STEP 3 – Professional & Employment -->
                <div class="wizard-step" data-step="3">
                    <div class="wizard-card-header">
                        <div class="wizard-step-badge">Step 3 of 5</div>
                        <h2>Professional &amp; Employment Details</h2>
                        <p>Indicate your assigned department, staff designation, and start date.</p>
                    </div>
                    <div class="wizard-card-body">
                        <div class="form-grid">
                            <div class="form-group">
                                <label for="department">Department / Faculty <span class="required-mark">*</span></label>
                                <input class="form-control" type="text" id="department" name="department" value="<?= scms_escape($formValues['department']) ?>" placeholder="e.g. Sciences, Mathematics, Administration" required>
                                <span class="field-hint">The primary academic or administrative unit you belong to.</span>
                            </div>
                            <div class="form-group">
                                <label for="role">Staff Role / Designation <span class="required-mark">*</span></label>
                                <div class="select-wrapper">
                                    <select class="form-select" id="role" name="role" required>
                                        <?php foreach ($GLOBALS['allowedRoles'] ?? [] as $roleOption): ?>
                                            <option value="<?= scms_escape($roleOption) ?>" <?= $formValues['role'] === $roleOption ? 'selected' : '' ?>>
                                                <?= scms_escape(ucwords(str_replace('_', ' ', $roleOption))) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>
                            <div class="form-group">
                                <label for="employment_type">Employment Type <span class="required-mark">*</span></label>
                                <div class="select-wrapper">
                                    <select class="form-select" id="employment_type" name="employment_type" required>
                                        <?php foreach ($GLOBALS['allowedEmploymentTypes'] ?? [] as $typeOption): ?>
                                            <option value="<?= scms_escape($typeOption) ?>" <?= $formValues['employment_type'] === $typeOption ? 'selected' : '' ?>>
                                                <?= scms_escape(ucwords(str_replace('_', ' ', $typeOption))) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>
                            <div class="form-group">
                                <label for="hire_date">Anticipated Start Date <span class="required-mark">*</span></label>
                                <input class="form-control" type="date" id="hire_date" name="hire_date" value="<?= scms_escape($formValues['hire_date']) ?>" required>
                            </div>
                            <div class="form-group col-full">
                                <label for="sdms_code">SDMS Code <span class="required-mark">*</span></label>
                                <input class="form-control" type="text" id="sdms_code" name="sdms_code" 
                                       value="<?= scms_escape($formValues['sdms_code']) ?>" 
                                       placeholder="Enter 10 to 12 digit numeric code (e.g. 251434566445)" 
                                       inputmode="numeric" 
                                       pattern="[0-9]{10,12}" 
                                       minlength="10" 
                                       maxlength="12" 
                                       required>
                                <span class="field-hint">Mandatory: Unique 10 to 12 numeric digit  SDMS identification number.</span>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- STEP 4 – Documents & Photo -->
                <div class="wizard-step" data-step="4">
                    <div class="wizard-card-header">
                        <div class="wizard-step-badge">Step 4 of 5</div>
                        <h2>Staff ID Badge Portrait &amp; Verification Documents</h2>
                        <p>Upload your official passport-style portrait photograph for ID badge generation.</p>
                    </div>
                    <div class="wizard-card-body">
                        <div class="photo-upload-section">
                            <div class="photo-upload-container">
                                <div class="photo-preview-wrapper">
                                    <div class="photo-preview-box">
                                        <img id="photo-preview-img" src="assets/images/staff-placeholder.svg" alt="Preview portrait" onerror="this.src='assets/images/staff-placeholder.svg'">
                                        <label for="profile_image" class="photo-preview-overlay">
                                            <i class="fa-solid fa-camera"></i>
                                            <span>Upload Photo</span>
                                        </label>
                                    </div>
                                    <span class="badge-ratio-hint">Standard 3:4 Aspect Ratio</span>
                                </div>
                                <div class="photo-upload-meta">
                                    <div class="upload-headline">
                                        <h3>Official Passport-style Portrait <span class="required-mark">*</span></h3>
                                        <p class="upload-subtext">This photograph will be printed on your official institutional Staff ID card and stored in the central school registry.</p>
                                    </div>

                                    <div class="photo-requirements-list">
                                        <div class="req-item"><i class="fa-solid fa-circle-check"></i> Clear, sharp, forward-facing color photograph</div>
                                        <div class="req-item"><i class="fa-solid fa-circle-check"></i> Plain white or light neutral background</div>
                                        <div class="req-item"><i class="fa-solid fa-circle-check"></i> No sunglasses or obscuring headwear</div>
                                        <div class="req-item"><i class="fa-solid fa-circle-check"></i> JPG, PNG, or WebP format (max 5 MB)</div>
                                    </div>

                                    <div class="custom-file-action">
                                        <input type="file" id="profile_image" name="profile_image" accept="image/jpeg,image/png,image/webp" class="file-input-hidden" required>
                                        <label for="profile_image" class="btn-upload-trigger">
                                            <i class="fa-solid fa-cloud-arrow-up"></i>
                                            <span id="upload-btn-label">Choose Portrait Photo</span>
                                        </label>
                                        <span class="file-chosen-status" id="photo-filename">No file selected</span>
                                    </div>
                                </div>
                            </div>

                            <!-- Optional CV / Resume Document Upload -->
                            <div class="doc-upload-box">
                                <div class="doc-upload-header">
                                    <div class="doc-icon"><i class="fa-solid fa-file-pdf"></i></div>
                                    <div>
                                        <h4>Curriculum Vitae / Appointment Letter <span class="optional-tag">Optional</span></h4>
                                        <p>Upload your latest CV, appointment letter, or professional certificates (PDF or Word, max 10 MB).</p>
                                    </div>
                                </div>
                                <div class="custom-file-action">
                                    <input type="file" id="doc_resume" name="doc_resume" accept=".pdf,.doc,.docx" class="file-input-hidden">
                                    <label for="doc_resume" class="btn-secondary btn-sm-upload">
                                        <i class="fa-solid fa-paperclip"></i>
                                        <span id="resume-btn-label">Attach Document</span>
                                    </label>
                                    <span class="file-chosen-status" id="resume-filename">No document attached</span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- STEP 5 – Review & Consent -->
                <div class="wizard-step" data-step="5">
                    <div class="wizard-card-header">
                        <div class="wizard-step-badge">Step 5 of 5</div>
                        <h2>Review Summary &amp; Statutory Declaration</h2>
                        <p>Carefully verify your submitted details before transmitting to school administrators.</p>
                    </div>
                    <div class="wizard-card-body">
                        <!-- Identity & ID Badge Preview Card -->
                        <div class="review-identity-card">
                            <div class="review-photo-box">
                                <img id="sum-photo-preview" src="<?= scms_escape($formValues['profile_image_path']) ?>" alt="Staff portrait preview" onerror="this.src='assets/images/staff-placeholder.svg'">
                            </div>
                            <div class="review-identity-info">
                                <span class="review-badge-tag"><i class="fa-solid fa-id-badge"></i> Staff ID Card Preview</span>
                                <h3 id="sum-badge-name" class="review-identity-name"><?= scms_escape($formValues['first_name'] ? trim($formValues['first_name'] . ' ' . $formValues['last_name']) : 'Applicant Name') ?></h3>
                                <div class="review-identity-meta">
                                    <div class="review-identity-pill">
                                        <span class="review-pill-label"><i class="fa-solid fa-hashtag"></i> SDMS Code:</span>
                                        <strong id="sum-badge-sdms" class="review-pill-value font-monospace"><?= scms_escape($formValues['sdms_code'] ?: 'Not provided') ?></strong>
                                    </div>
                                    <div class="review-identity-pill">
                                        <span class="review-pill-label"><i class="fa-solid fa-user-tag"></i> Role:</span>
                                        <strong id="sum-badge-role" class="review-pill-value"><?= scms_escape(ucwords(str_replace('_', ' ', $formValues['role'] ?: 'Staff'))) ?></strong>
                                    </div>
                                    <div class="review-identity-pill">
                                        <span class="review-pill-label"><i class="fa-solid fa-building"></i> Department:</span>
                                        <strong id="sum-badge-dept" class="review-pill-value"><?= scms_escape($formValues['department'] ?: 'General') ?></strong>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="review-grid">
                            <div class="review-card">
                                <div class="review-card-title"><i class="fa-solid fa-user-circle"></i> Personal Information</div>
                                <div class="review-item">
                                    <span class="review-label">Full Legal Name</span>
                                    <span class="review-value" id="sum-name">-</span>
                                </div>
                                <div class="review-item">
                                    <span class="review-label">Contact Email Address</span>
                                    <span class="review-value" id="sum-email">-</span>
                                </div>
                                <div class="review-item">
                                    <span class="review-label">Primary Phone</span>
                                    <span class="review-value" id="sum-phone">-</span>
                                </div>
                            </div>

                            <div class="review-card">
                                <div class="review-card-title"><i class="fa-solid fa-briefcase"></i> Employment &amp; Institution</div>
                                <div class="review-item">
                                    <span class="review-label">Assigned School</span>
                                    <span class="review-value" id="sum-school">-</span>
                                </div>
                                <div class="review-item">
                                    <span class="review-label">Department / Unit</span>
                                    <span class="review-value" id="sum-dept">-</span>
                                </div>
                                <div class="review-item">
                                    <span class="review-label">Staff Role / Designation</span>
                                    <span class="review-value" id="sum-role">-</span>
                                </div>
                                <div class="review-item">
                                    <span class="review-label">SDMS Code</span>
                                    <span class="review-value font-monospace" id="sum-sdms"><?= scms_escape($formValues['sdms_code'] ?: 'Not provided') ?></span>
                                </div>
                                <div class="review-item">
                                    <span class="review-label">Anticipated Start Date</span>
                                    <span class="review-value" id="sum-hire-date">-</span>
                                </div>
                            </div>
                        </div>

                        <!-- Statutory Declaration Card -->
                        <div class="declaration-card">
                            <div class="declaration-icon">
                                <i class="fa-solid fa-shield-halved"></i>
                            </div>
                            <div class="declaration-content">
                                <label class="declaration-checkbox-label">
                                    <input type="checkbox" id="terms_acknowledged" name="terms_acknowledged" value="1" required class="custom-checkbox">
                                    <span class="declaration-text">
                                        <strong>Statutory Accuracy &amp; Verification Declaration:</strong>
                                        <p>I hereby certify under penalty of administrative revocation that all personal, employment, and academic information submitted is accurate and true. I authorize the school administration to verify these records and produce an official Staff Identification Card.</p>
                                    </span>
                                </label>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Wizard navigation -->
                <div class="wizard-card-footer">
                    <button class="btn-secondary" type="button" id="btn-prev" style="display:none;">
                        <i class="fa-solid fa-arrow-left"></i> <span>Previous Step</span>
                    </button>
                    <div class="footer-actions-right">
                        <button class="btn-primary" type="button" id="btn-next">
                            <span>Next Step</span> <i class="fa-solid fa-arrow-right"></i>
                        </button>
                        <button class="btn-submit" type="submit" id="btn-submit" style="display:none;">
                            <i class="fa-solid fa-paper-plane"></i> <span>Submit Application</span>
                        </button>
                    </div>
                </div>
            </div>
        </form>
    <?php endif; ?>
</div>
</body>
</html>
