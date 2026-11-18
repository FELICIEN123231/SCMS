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
require_once __DIR__ . '/auth.php';


/**
 * Obtain a PDO connection with exceptions enabled.
 *
 * @return PDO
 */
function get_db(): PDO
{
    $pdo = scms_database(); // Use existing scms_database() helper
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
function validate_registration(array $data, array $files, PDO $db): array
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
        $stmt = $db->prepare('SELECT id FROM staff_registrations WHERE LOWER(email) = :e AND status = "pending" LIMIT 1');
        $stmt->execute(['e' => $email]);
        if ($stmt->fetch()) {
            $errors[] = 'An onboarding application with this email address is currently pending review.';
        }
    }

    // -----------------------------------------------------------------
    // 4️⃣ Phone numbers
    // -----------------------------------------------------------------
    foreach (['phone'] as $field) {
        $value = $data[$field] ?? '';
        if (!scms_phone_number_is_valid($value)) {
            $errors[] = ucfirst(str_replace('_', ' ', $field)) . ' must contain exactly 10 digits.';
        }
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
    // Define role and employment type options locally
    $allowedRoles = ['teacher','head_teacher','administrator','accountant','school_nurse','librarian','support_staff','other'];
    $allowedEmploymentTypes = ['full_time','part_time','contract','temporary'];
    // expose to globals for rendering
    $GLOBALS['allowedRoles'] = $allowedRoles;
    require_once __DIR__ . '/auth.php';

    $whitelists = [
        'gender' => ['male', 'female', 'other', 'prefer_not_to_say'],
        'role' => $GLOBALS['allowedRoles'] ?? [],
        'employment_type' => $GLOBALS['allowedEmploymentTypes'] ?? [],
        'highest_qualification' => $GLOBALS['allowedQualifications'] ?? []
    ];
    foreach ($whitelists as $field => $list) {
        if (!in_array($data[$field] ?? '', $list, true)) {
            $errors[] = "Please select a valid {$field} option.";
        }
    }

    // -----------------------------------------------------------------
    // 7️⃣ File uploads (profile photo & documents)
    // -----------------------------------------------------------------
    $validateFile = static function(string $key, bool $required) use ($files, &$errors): void {
        $file = $files[$key] ?? null;
        if (!is_array($file) || $file['error'] === UPLOAD_ERR_NO_FILE) {
            if ($required) {
                $errors[] = "The {$key} file is required.";
            }
            return;
        }
        if ($file['error'] !== UPLOAD_ERR_OK) {
            $errors[] = "Error uploading {$key}.";
            return;
        }
        $size = (int) $file['size'];
        if ($size < 1 || $size > 10 * 1024 * 1024) {
            $errors[] = "The {$key} file exceeds the 10 MiB limit.";
            return;
        }
        $allowed = [
            'profile_image' => ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'],
            // 'doc_academic_cert' => ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'],
            'doc_resume' => [
                'application/pdf' => 'pdf',
                'application/msword' => 'doc',
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx'
            ]
        ];
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($file['tmp_name']);
        if (!isset($allowed[$key][$mime])) {
            $errors[] = "Unsupported file type for {$key}.";
        }
    };
    $validateFile('profile_image', true);
        // $validateFile('doc_academic_cert', false);
    $validateFile('doc_resume', false);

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
                date_of_birth, gender, email, phone, alt_phone, address,
                city, postal_code, emergency_name, emergency_relation,
                emergency_phone, department, role, employment_type,
                sdms_code, hire_date, highest_qualification, specialization,
                profile_image_path, status, ip_address,
                user_agent
            ) VALUES (
                :token, :school_id, :first_name, :middle_name, :last_name,
                :dob, :gender, :email, :phone, :alt_phone, :address,
                :city, :postal_code, :emerg_name, :emerg_rel,
                :emerg_phone, :dept, :role, :emp_type,
                :sdms, :hire_date, :spec,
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
            'alt_phone'    => $values['alt_phone'] ?: null,
            'address'      => $values['address'],
            'city'         => $values['city'],
            'postal_code'  => $values['postal_code'] ?: null,
            'emerg_name'   => $values['emergency_name'],
            'emerg_rel'    => $values['emergency_relation'] ?: 'Other',
            'emerg_phone'  => $values['emergency_phone'],
            'dept'         => $values['department'],
            'role'         => $values['role'],
            'emp_type'     => $values['employment_type'],
            'sdms'         => $values['sdms_code'] ?: null,
            'hire_date'    => $values['hire_date'],
            'highest_qual' => $values['highest_qualification'],
            'spec'         => $values['specialization'] ?: null,
            'prev_emp'     => $values['previous_employer'] ?: null,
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
        // Centralised error logging – never expose internal details to the user
        error_log(
            sprintf(
                '[%s] Registration error (IP %s, UA %s): %s',
                (new DateTimeImmutable())->format('Y-m-d H:i:s'),
                $_SERVER['REMOTE_ADDR'] ?? '-',
                substr($_SERVER['HTTP_USER_AGENT'] ?? '-', 0, 255),
                $e->getMessage()
            )
        );

        // Generic, user‑friendly exception
        throw new RuntimeException('An unexpected error occurred while processing your registration. Please try again later.');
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

// Initialise defaults (with the removed fields omitted)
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
    // national_id_number and nationality removed
    'email'                => '',
    'phone'                => '',
    'department'           => '',
    'role'                 => 'teacher',
    'employment_type'      => 'full_time',
    'sdms_code'            => '',
    'hire_date'            => '',
    'specialization'       => ''
];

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
        // Populate $formValues from POST (trim strings)
        foreach (array_keys($formValues) as $key) {
            $formValues[$key] = trim($_POST[$key] ?? $formValues[$key]);
        }

        // Validation (includes file‑upload checks)
        $errors = array_merge($errors, validate_registration($_POST, $_FILES, $database));

        if (empty($errors)) {
            // -------------------------------------------------------------
            // Process file uploads
            // -------------------------------------------------------------
            $fileInfo = new finfo(FILEINFO_MIME_TYPE);
            $uploadedDocs = [];
            $profileImagePath = 'assets/images/staff-placeholder.svg';

            // Profile image (required)
            $profileFile = $_FILES['profile_image'] ?? null;
            if (is_array($profileFile) && $profileFile['error'] === UPLOAD_ERR_OK) {
                $size = (int)($profileFile['size'] ?? 0);
                $tmp  = (string)($profileFile['tmp_name'] ?? '');
                if ($size >= 1 && $size <= 5 * 1024 * 1024) {
                    $mime = $fileInfo->file($tmp);
                    $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
                    if (isset($allowed[$mime])) {
                        $ext  = $allowed[$mime];
                        $name = bin2hex(random_bytes(16)) . '.' . $ext;
                        $dest = __DIR__ . '/uploads/staff-registrations/profiles/' . $name;
                        if (move_uploaded_file($tmp, $dest)) {
                            $profileImagePath = 'uploads/staff-registrations/profiles/' . $name;
                        } else {
                            $errors[] = 'Failed to save the uploaded profile photo.';
                        }
                    } else {
                        $errors[] = 'Profile photo must be a JPG, PNG, or WebP image.';
                    }
                } else {
                    $errors[] = 'Profile photo must not exceed 5 MiB.';
                }
            } else {
                $errors[] = 'An official passport‑style profile photo is required for ID card issuance.';
            }

            // Helper to process a document upload
            $processDoc = static function(string $inputName, string $docType, bool $required) use (
                &$errors, $fileInfo, &$uploadedDocs
            ): void {
                $doc = $_FILES[$inputName] ?? null;
                if (!is_array($doc) || $doc['error'] === UPLOAD_ERR_NO_FILE) {
                    if ($required) {
                        $errors[] = "The mandatory verification document ({$docType}) was not provided.";
                    }
                    return;
                }
                if ($doc['error'] !== UPLOAD_ERR_OK) {
                    $errors[] = "Error uploading document ({$docType}).";
                    return;
                }
                $size = (int)($doc['size'] ?? 0);
                $tmp  = (string)($doc['tmp_name'] ?? '');
                if ($size < 1 || $size > 10 * 1024 * 1024) {
                    $errors[] = "Document ({$docType}) exceeds the 10 MiB limit.";
                    return;
                }
                $mime = $fileInfo->file($tmp);
                $allowed = [
                    'application/pdf' => 'pdf',
                    'image/jpeg' => 'jpg',
                    'image/png' => 'png',
                    'application/msword' => 'doc',
                    'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx'
                ];
                if (!isset($allowed[$mime])) {
                    $errors[] = "Document ({$docType}) has an unsupported file format ({$mime}).";
                    return;
                }
                $ext  = $allowed[$mime];
                $name = bin2hex(random_bytes(16)) . '.' . $ext;
                $dest = __DIR__ . '/uploads/staff-registrations/documents/' . $name;
                if (move_uploaded_file($tmp, $dest)) {
                    $uploadedDocs[] = [
                        'document_type'      => $docType,
                        'original_filename'  => basename($doc['name'] ?? "document.{$ext}"),
                        'stored_file_path'   => 'uploads/staff-registrations/documents/' . $name,
                        'file_size_bytes'    => $size,
                        'mime_type'          => $mime,
                    ];
                } else {
                    $errors[] = "Failed to store document ({$docType}).";
                }
            };

            // Required academic certificate, optional resume
            // $processDoc('doc_academic_cert', 'academic_cert', false); // made optional for smoother UX
            $processDoc('doc_resume', 'resume', false);

            // -------------------------------------------------------------
            // If all uploads succeeded, persist the record
            // -------------------------------------------------------------
            if (empty($errors)) {
                $formValues['profile_image_path'] = $profileImagePath;
                try {
                    $regId = store_registration($formValues, $uploadedDocs, $database);
                    $registrationSuccess = true;
                    $submittedTrackingCode = 'REG-' . date('Y') . '-' . str_pad((string)$regId, 5, '0', STR_PAD_LEFT);
                } catch (RuntimeException $e) {
                    $errors[] = $e->getMessage(); // safe message from store_registration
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
    <link rel="stylesheet" href="assets/css/theme.css">
    <link rel="stylesheet" href="assets/css/staff_register.css">
    <script src="assets/js/staff_register.js" defer></script>
</head>
<body class="register-page">
<div class="register-container">
    <header class="register-header">
        <a class="register-brand" href="home.php">
            <svg class="register-brand-icon" viewBox="0 0 52 48" fill="none">
                <path d="M3 12 26 1l23 11-23 12L3 12Z" fill="currentColor"/>
                <path d="M10 18v13l16 9 16-9V18L26 27 10 18Z" fill="currentColor"/>
                <path d="M5 14v13" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"/>
                <circle cx="5" cy="30" r="2.5" fill="currentColor"/>
            </svg>
            <div>
                <h1>SCMS</h1>
                <small>School Staff Onboarding Portal</small>
            </div>
        </a>
        <p class="register-subheading">Submit your employee and professional details for institutional registration and staff ID card issuance.</p>
    </header>

    <!-- DEBUG allowedRoles: <?= implode(',', $GLOBALS['allowedRoles'] ?? []) ?> -->
<?php if ($registrationSuccess): ?>
        <div class="wizard-card success-card">
            <div class="success-icon-badge"><i class="fa-solid fa-check"></i></div>
            <h2>Application Submitted Successfully!</h2>
            <p>Your employee onboarding information has been recorded and submitted to school administrators for formal review and document verification.</p>
            <p>Application Tracking Code:</p>
            <div class="tracking-pill"><?= scms_escape($submittedTrackingCode) ?></div>
            <p style="color: var(--text-muted); font-size: .9rem; max-width: 540px; margin: 1rem auto 2rem;">
                Once verified and approved by school administration, your profile will be added to the official central staff database and your official Staff Identification Card will be queued for printing. Updates will be sent to <strong><?= scms_escape($formValues['email']) ?></strong>.
            </p>
            <div>
                <a class="btn-primary" href="home.php"><i class="fa-solid fa-house"></i> Return to Homepage</a>
            </div>
        </div>
    <?php else: ?>
        <?php if (!empty($errors)): ?>
            <div style="background:#fef2f2;border:1px solid #fecaca;color:#b91c1c;padding:1rem 1.25rem;border-radius:10px;margin-bottom:1.5rem;">
                <strong style="display:block;margin-bottom:.35rem;"><i class="fa-solid fa-triangle-exclamation"></i> Please correct the following errors:</strong>
                <ul style="margin:0;padding-left:1.25rem;font-size:.875rem;">
                    <?php foreach ($errors as $msg): ?>
                        <li><?= scms_escape($msg) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>
        <form id="staff-register-form" action="register_staff.php" method="post" enctype="multipart/form-data">
            <input type="hidden" name="csrf_token" value="<?= scms_escape($csrfToken) ?>">
            <input type="text" name="website_url_hp" style="display:none !important;visibility:hidden;" tabindex="-1" autocomplete="off">

            <div class="wizard-card">
                <!-- STEP 1 – School affiliation (national ID fields removed) -->
                <div class="wizard-step active" data-step="1">
                    <div class="wizard-card-header"><h2>Step 1: School Affiliation</h2>
                        <p>Select your assigned school institution.</p></div>
                    <div class="wizard-card-body">
                        <div class="form-grid">
                            <div class="form-group col-full">
                                <label for="school_id">School Institution <span class="required-mark">*</span></label>
                                <select class="form-select" id="school_id" name="school_id" required>
                                    <?php foreach ($schools as $school): ?>
                                        <option value="<?= (int)$school['id'] ?>" <?= (int)$school['id'] === $formValues['school_id'] ? 'selected' : '' ?>>
                                            <?= scms_escape($school['name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <span class="field-hint">Select the institution where you are employed.</span>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- STEP 2 – Personal Info (unchanged) -->
                <div class="wizard-step" data-step="2">
                    <div class="wizard-card-header"><h2>Step 2: Personal Identification &amp; Contact Details</h2>
                        <p>Provide your legal name, residential address, and emergency contact details.</p></div>
                    <div class="wizard-card-body">
                        <div class="form-grid grid-3">
                            <div class="form-group">
                                <label for="first_name">First Name <span class="required-mark">*</span></label>
                                <input class="form-control" type="text" id="first_name" name="first_name" value="<?= scms_escape($formValues['first_name']) ?>" required>
                            </div>
                            <div class="form-group">
                                <label for="middle_name">Middle Name</label>
                                <input class="form-control" type="text" id="middle_name" name="middle_name" value="<?= scms_escape($formValues['middle_name']) ?>">
                            </div>
                            <div class="form-group">
                                <label for="last_name">Last Name <span class="required-mark">*</span></label>
                                <input class="form-control" type="text" id="last_name" name="last_name" value="<?= scms_escape($formValues['last_name']) ?>" required>
                            </div>
                            <div class="form-group">
                                <label for="date_of_birth">Date of Birth <span class="required-mark">*</span></label>
                                <input class="form-control" type="date" id="date_of_birth" name="date_of_birth" value="<?= scms_escape($formValues['date_of_birth']) ?>" max="<?= date('Y-m-d', strtotime('-18 years')) ?>" required>
                                <span class="field-hint">Staff members must be at least 18 years of age.</span>
                            </div>
                            <div class="form-group">
                                <label for="gender">Gender <span class="required-mark">*</span></label>
                                <select class="form-select" id="gender" name="gender" required>
                                    <?php foreach (['male','female','other','prefer_not_to_say'] as $g): ?>
                                        <option value="<?= $g ?>" <?= $formValues['gender'] === $g ? 'selected' : '' ?>><?= ucfirst(str_replace('_', ' ', $g)) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label for="email">Contact Email Address <span class="required-mark">*</span></label>
                                <input class="form-control" type="email" id="email" name="email" value="<?= scms_escape($formValues['email']) ?>" placeholder="name@example.com" required>
                            </div>
                            <div class="form-group">
                                <label for="phone">Primary Phone (10 digits) <span class="required-mark">*</span></label>
                                <input class="form-control" type="tel" id="phone" name="phone" value="<?= scms_escape($formValues['phone']) ?>" maxlength="10" placeholder="0781234567" required>
                            </div>
                           
                            
                           
                           
                        </div>
                    </div>
                </div>

                <!-- STEP 3 – Professional & Employment (unchanged) -->
                <div class="wizard-step" data-step="3">
                    <div class="wizard-card-header"><h2>Step 3: Professional &amp; Academic Qualifications</h2>
                        <p>Indicate your assigned department, designation, qualifications, and start date.</p></div>
                    <div class="wizard-card-body">
                        <div class="form-grid">
                            <div class="form-group">
                                <label for="department">Department / Faculty <span class="required-mark">*</span></label>
                                <input class="form-control" type="text" id="department" name="department" value="<?= scms_escape($formValues['department']) ?>" placeholder="e.g. Science, Mathematics, Administration" required>
                            </div>
                            <div class="form-group">
                                <label for="role">Staff Role / Designation <span class="required-mark">*</span></label>
                                <select class="form-select" id="role" name="role" required>
                                    <?php foreach ($GLOBALS['allowedRoles'] ?? [] as $roleOption): ?>
                                        <option value="<?= scms_escape($roleOption) ?>" <?= $formValues['role'] === $roleOption ? 'selected' : '' ?>>
                                            <?= scms_escape(ucwords(str_replace('_', ' ', $roleOption))) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label for="employment_type">Employment Type <span class="required-mark">*</span></label>
                                <select class="form-select" id="employment_type" name="employment_type" required>
                                    <?php foreach ($GLOBALS['allowedEmploymentTypes'] ?? [] as $typeOption): ?>
                                        <option value="<?= scms_escape($typeOption) ?>" <?= $formValues['employment_type'] === $typeOption ? 'selected' : '' ?>>
                                            <?= scms_escape(ucwords(str_replace('_', ' ', $typeOption))) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label for="hire_date">Anticipated Hire / Start Date <span class="required-mark">*</span></label>
                                <input class="form-control" type="date" id="hire_date" name="hire_date" value="<?= scms_escape($formValues['hire_date'] ?: date('Y-m-d')) ?>" required>
                            </div>
                                                      
                            <div class="form-group">
                                <label for="sdms_code">SDMS Code</label>
                                <input class="form-control" type="text" id="sdms_code" name="sdms_code" value="<?= scms_escape($formValues['sdms_code']) ?>" placeholder="e.g. 251434566445" required pattern="\d{10,12}" title="Enter a numeric SDMS code (10‑12 digits)">
                            </div>
                           
                        </div>
                    </div>
                </div>

                <!-- STEP 4 – Documents & Photo -->
                <div class="wizard-step" data-step="4">
                    <div class="wizard-card-header"><h2>Step 4: ID Card Photo &amp; Verification Documents</h2>
                        <p>Upload your official passport‑style photo and required documentation.</p></div>
                    <div class="wizard-card-body">
                        <!-- Profile photo -->
                        <div class="form-group" style="margin-bottom:2rem;">
                            <label>Official Staff ID Card Photo <span class="required-mark">*</span></label>
                            <div class="photo-upload-container">
                                <div class="photo-preview-box">
                                    <img id="photo-preview-img" src="assets/images/staff-placeholder.svg" alt="Preview portrait">
                                </div>
                                <div class="photo-upload-meta">
                                    <p style="margin:0 0 .5rem; font-weight:600; font-size:.95rem;">Passport‑style Portrait</p>
                                    <p style="margin:0 0 1rem; color:var(--text-muted); font-size:.85rem;">
                                        Please upload a clear, forward‑facing photo with a plain white or light neutral background. Recommended aspect ratio is 3:4. Formats: JPG, PNG, WebP (max 5 MiB).
                                    </p>
                                    <input type="file" id="profile_image" name="profile_image" accept="image/jpeg,image/png,image/webp" capture="user" required>
                                </div>
                            </div>
                        </div>
                      
                    </div>
                </div>

                <!-- STEP 5 – Review & Consent -->
                <div class="wizard-step" data-step="5">
                    <div class="wizard-card-header"><h2>Step 5: Review Summary &amp; Legal Declaration</h2>
                        <p>Confirm the accuracy of your information before submitting to administration.</p></div>
                    <div class="wizard-card-body">
                        <table class="review-summary-table">
                            <tr><th>Assigned School</th><td id="sum-school">-</td></tr>
                            <tr><th>Full Legal Name</th><td id="sum-name">-</td></tr>
                            <tr><th>Contact Email</th><td id="sum-email">-</td></tr>
                            <tr><th>Contact Phone</th><td id="sum-phone">-</td></tr>
                            <tr><th>Department</th><td id="sum-dept">-</td></tr>
                            <tr><th>Designation / Role</th><td id="sum-role">-</td></tr>
                            <tr><th>Anticipated Start Date</th><td id="sum-hire-date">-</td></tr>
                        </table>
                        <div style="background-color: var(--bg-surface-hover); border:1px solid var(--border-subtle); border-radius:8px; padding:1rem 1.25rem; margin-top:1.5rem;">
                            <label style="display:flex; gap:.75rem; align-items:flex-start; cursor:pointer; font-size:.875rem;">
                                <input type="checkbox" id="terms_acknowledged" name="terms_acknowledged" value="1" required>
                                <span><strong>Statutory Accuracy &amp; Verification Declaration:</strong><br>
                                    I hereby certify under penalty of administrative revocation that all personal, employment, and academic information submitted is accurate and true. I authorize the school administration to verify these records and produce an official Staff Identification Card.
                                </span>
                            </label>
                        </div>
                    </div>
                </div>

                <!-- Wizard navigation -->
                <div class="wizard-card-footer">
                    <button class="btn-secondary" type="button" id="btn-prev" style="display:none;">
                        <i class="fa-solid fa-arrow-left"></i> Previous Step
                    </button>
                    <div style="margin-left:auto;">
                        <button class="btn-primary" type="button" id="btn-next">Next Step <i class="fa-solid fa-arrow-right"></i></button>
                        <button class="btn-primary" type="submit" id="btn-submit" style="display:none; background-color:#059669; border-color:#059669;">
                            <i class="fa-solid fa-paper-plane"></i> Submit Application
                        </button>
                    </div>
                </div>
            </div>
        </form>
    <?php endif; ?>
</div>
</body>
</html>
