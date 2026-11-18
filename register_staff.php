<?php

declare(strict_types=1);

require_once __DIR__ . '/auth.php';

$database = scms_database();

// Fetch active schools
$schools = $database->query("SELECT id, name FROM schools WHERE status = 'active' ORDER BY name")->fetchAll();
$schoolIds = array_map(static fn (array $school): int => (int) $school['id'], $schools);

$requestedSchoolId = filter_var($_POST['school_id'] ?? $_GET['school_id'] ?? null, FILTER_VALIDATE_INT);
$selectedSchoolId = ($requestedSchoolId !== false && $requestedSchoolId !== null && in_array((int) $requestedSchoolId, $schoolIds, true))
    ? (int) $requestedSchoolId
    : ($schoolIds[0] ?? 0);

$errors = [];
$registrationSuccess = false;
$submittedTrackingCode = '';

$allowedRoles = ['teacher', 'head_teacher', 'administrator', 'accountant', 'school_nurse', 'librarian', 'support_staff', 'other'];
$allowedEmploymentTypes = ['full_time', 'part_time', 'contract', 'temporary'];
$allowedGenders = ['male', 'female', 'other', 'prefer_not_to_say'];
$allowedQualifications = ['high_school', 'diploma', 'bachelors', 'masters', 'doctorate', 'other'];

$formValues = [
    'school_id' => $selectedSchoolId,
    'first_name' => '',
    'middle_name' => '',
    'last_name' => '',
    'date_of_birth' => '',
    'gender' => 'prefer_not_to_say',
    'national_id_number' => '',
    'nationality' => '',
    'email' => '',
    'phone' => '',
    'alt_phone' => '',
    'address' => '',
    'city' => '',
    'postal_code' => '',
    'emergency_name' => '',
    'emergency_relation' => '',
    'emergency_phone' => '',
    'department' => '',
    'role' => 'teacher',
    'employment_type' => 'full_time',
    'sdms_code' => '',
    'hire_date' => '',
    'highest_qualification' => 'bachelors',
    'specialization' => '',
    'previous_employer' => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // 1. Bot Honeypot Check
    if (!empty($_POST['website_url_hp'])) {
        http_response_code(400);
        exit('Invalid submission request.');
    }

    // 2. CSRF Verification
    if (!scms_csrf_is_valid($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session expired. Please refresh the page and submit again.';
    } else {
        foreach ($formValues as $key => $defaultVal) {
            if (isset($_POST[$key]) && is_string($_POST[$key])) {
                $formValues[$key] = trim($_POST[$key]);
            }
        }

        $submittedSchoolId = filter_var($_POST['school_id'] ?? null, FILTER_VALIDATE_INT);
        if ($submittedSchoolId === false || !in_array((int) $submittedSchoolId, $schoolIds, true)) {
            $errors[] = 'Please select a valid school institution.';
        } else {
            $formValues['school_id'] = (int) $submittedSchoolId;
        }

        // Institutional & Identification Validation
        if ($formValues['national_id_number'] === '') {
            $errors[] = 'National ID or Passport number is required.';
        }
        if ($formValues['nationality'] === '') {
            $errors[] = 'Nationality is required.';
        }

        // Personal Validation
        if ($formValues['first_name'] === '' || mb_strlen($formValues['first_name']) > 80) {
            $errors[] = 'First name is required (max 80 characters).';
        }
        if ($formValues['last_name'] === '' || mb_strlen($formValues['last_name']) > 80) {
            $errors[] = 'Last name is required (max 80 characters).';
        }

        // Age Verification (>= 18 years)
        if ($formValues['date_of_birth'] === '' || !scms_is_valid_date($formValues['date_of_birth'])) {
            $errors[] = 'Please enter a valid date of birth.';
        } else {
            $dobObj = new DateTimeImmutable($formValues['date_of_birth']);
            $minAgeCutoff = (new DateTimeImmutable('today'))->modify('-18 years');
            if ($dobObj > $minAgeCutoff) {
                $errors[] = 'Staff members must be at least 18 years of age.';
            }
        }

        if (!in_array($formValues['gender'], $allowedGenders, true)) {
            $errors[] = 'Please choose a valid gender option.';
        }

        // Email validation & collision check
        if (!filter_var($formValues['email'], FILTER_VALIDATE_EMAIL) || mb_strlen($formValues['email']) > 255) {
            $errors[] = 'Please enter a valid email address.';
        } else {
            $normalizedEmail = strtolower($formValues['email']);
            $chkEmailStaff = $database->prepare('SELECT id FROM staff_members WHERE LOWER(email) = :e LIMIT 1');
            $chkEmailStaff->execute(['e' => $normalizedEmail]);
            if ($chkEmailStaff->fetch()) {
                $errors[] = 'A staff record with this email address already exists.';
            }
            $chkEmailReg = $database->prepare('SELECT id FROM staff_registrations WHERE LOWER(email) = :e AND status = "pending" LIMIT 1');
            $chkEmailReg->execute(['e' => $normalizedEmail]);
            if ($chkEmailReg->fetch()) {
                $errors[] = 'An onboarding application with this email address is currently pending review.';
            }
        }

        // Phone validation (10 digits)
        if (!scms_phone_number_is_valid($formValues['phone'])) {
            $errors[] = 'Primary phone number must contain exactly 10 digits.';
        }
        if ($formValues['alt_phone'] !== '' && !scms_phone_number_is_valid($formValues['alt_phone'])) {
            $errors[] = 'Alternative phone number must contain exactly 10 digits.';
        }
        if (!scms_phone_number_is_valid($formValues['emergency_phone'])) {
            $errors[] = 'Emergency phone number must contain exactly 10 digits.';
        }

        // Address & emergency
        if ($formValues['address'] === '') {
            $errors[] = 'Residential address is required.';
        }
        if ($formValues['city'] === '') {
            $errors[] = 'City/town is required.';
        }
        if ($formValues['emergency_name'] === '') {
            $errors[] = 'Emergency contact person name is required.';
        }

        // Professional Validation
        if ($formValues['department'] === '' || mb_strlen($formValues['department']) > 100) {
            $errors[] = 'Department is required (max 100 characters).';
        }
        if (!in_array($formValues['role'], $allowedRoles, true)) {
            $errors[] = 'Please select a valid staff role.';
        }
        if (!in_array($formValues['employment_type'], $allowedEmploymentTypes, true)) {
            $errors[] = 'Please select a valid employment type.';
        }
        if ($formValues['hire_date'] === '' || !scms_is_valid_date($formValues['hire_date'])) {
            $errors[] = 'Anticipated start date must be a valid date.';
        }
        if (!in_array($formValues['highest_qualification'], $allowedQualifications, true)) {
            $errors[] = 'Please select a valid highest qualification.';
        }

        // Terms acknowledgment
        if (empty($_POST['terms_acknowledged'])) {
            $errors[] = 'You must confirm the statutory declaration to submit your application.';
        }

        // 3. File Uploads Processing
        $fileInfo = new finfo(FILEINFO_MIME_TYPE);
        $profileImagePath = 'assets/images/staff-placeholder.svg';
        $uploadedDocs = [];

        // Profile Photo
        $profileFile = $_FILES['profile_image'] ?? null;
        if (!is_array($profileFile) || ($profileFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $errors[] = 'An official passport-style profile photo is required for ID card issuance.';
        } else {
            $pSize = (int) ($profileFile['size'] ?? 0);
            $pTmp = (string) ($profileFile['tmp_name'] ?? '');
            if ($pSize < 1 || $pSize > 5 * 1024 * 1024) {
                $errors[] = 'Profile photo must not exceed 5 MB.';
            } else {
                $pMime = $fileInfo->file($pTmp);
                $allowedPhotoMimes = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
                if (!isset($allowedPhotoMimes[$pMime])) {
                    $errors[] = 'Profile photo must be a JPG, PNG, or WebP image.';
                } else {
                    $pExt = $allowedPhotoMimes[$pMime];
                    $pName = bin2hex(random_bytes(16)) . '.' . $pExt;
                    $pDest = __DIR__ . '/uploads/staff-registrations/profiles/' . $pName;
                    if (move_uploaded_file($pTmp, $pDest)) {
                        $profileImagePath = 'uploads/staff-registrations/profiles/' . $pName;
                    } else {
                        $errors[] = 'Failed to save the uploaded profile photo.';
                    }
                }
            }
        }

        // Process document scans
        $processDoc = function (string $inputName, string $docType, bool $required) use (&$errors, $fileInfo, &$uploadedDocs): void {
            $doc = $_FILES[$inputName] ?? null;
            if (!is_array($doc) || ($doc['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                if ($required) {
                    $errors[] = "The mandatory verification document ({$docType}) was not provided.";
                }
                return;
            }

            if (($doc['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
                $errors[] = "Error uploading document ({$docType}).";
                return;
            }

            $size = (int) ($doc['size'] ?? 0);
            $tmp = (string) ($doc['tmp_name'] ?? '');
            if ($size < 1 || $size > 10 * 1024 * 1024) {
                $errors[] = "Document ({$docType}) exceeds the 10 MB file size limit.";
                return;
            }

            $mime = $fileInfo->file($tmp);
            $allowedMimes = [
                'application/pdf' => 'pdf',
                'image/jpeg' => 'jpg',
                'image/png' => 'png',
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
                'application/msword' => 'doc',
            ];

            if (!isset($allowedMimes[$mime])) {
                $errors[] = "Document ({$docType}) has an unsupported file format ({$mime}).";
                return;
            }

            $ext = $allowedMimes[$mime];
            $savedName = bin2hex(random_bytes(16)) . '.' . $ext;
            $destination = __DIR__ . '/uploads/staff-registrations/documents/' . $savedName;

            if (move_uploaded_file($tmp, $destination)) {
                $uploadedDocs[] = [
                    'document_type' => $docType,
                    'original_filename' => basename((string) ($doc['name'] ?? 'document.' . $ext)),
                    'stored_file_path' => 'uploads/staff-registrations/documents/' . $savedName,
                    'file_size_bytes' => $size,
                    'mime_type' => $mime,
                ];
            } else {
                $errors[] = "Failed to store document ({$docType}).";
            }
        };

        $processDoc('doc_national_id', 'national_id', true);
        $processDoc('doc_academic_cert', 'academic_cert', true);
        $processDoc('doc_resume', 'resume', false);

        // 4. Save to Database Transaction
        if ($errors === []) {
            $database->beginTransaction();
            try {
                $regToken = bin2hex(random_bytes(32));
                $ipAddress = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
                $userAgent = substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255);

                $stmt = $database->prepare(
                    'INSERT INTO staff_registrations (
                        registration_token, school_id, first_name, middle_name, last_name,
                        date_of_birth, gender, national_id_number, nationality, email, phone, alt_phone, address,
                        city, postal_code, emergency_name, emergency_relation, emergency_phone, department, role,
                        employment_type, sdms_code, hire_date, highest_qualification, specialization, previous_employer,
                        profile_image_path, status, ip_address, user_agent
                    ) VALUES (
                        :token, :school_id, :first_name, :middle_name, :last_name,
                        :dob, :gender, :national_id_number, :nationality, :email, :phone, :alt_phone, :address,
                        :city, :postal_code, :emerg_name, :emerg_rel, :emerg_phone, :dept, :role,
                        :emp_type, :sdms, :hire_date, :highest_qual, :spec, :prev_emp,
                        :photo, "pending", :ip, :ua
                    )'
                );

                $stmt->execute([
                    'token' => $regToken,
                    'school_id' => $formValues['school_id'],
                    'first_name' => $formValues['first_name'],
                    'middle_name' => $formValues['middle_name'] !== '' ? $formValues['middle_name'] : null,
                    'last_name' => $formValues['last_name'],
                    'dob' => $formValues['date_of_birth'],
                    'gender' => $formValues['gender'],
                    'national_id_number' => $formValues['national_id_number'],
                    'nationality' => $formValues['nationality'],
                    'email' => strtolower($formValues['email']),
                    'phone' => $formValues['phone'],
                    'alt_phone' => $formValues['alt_phone'] !== '' ? $formValues['alt_phone'] : null,
                    'address' => $formValues['address'],
                    'city' => $formValues['city'],
                    'postal_code' => $formValues['postal_code'] !== '' ? $formValues['postal_code'] : null,
                    'emerg_name' => $formValues['emergency_name'],
                    'emerg_rel' => $formValues['emergency_relation'] !== '' ? $formValues['emergency_relation'] : 'Other',
                    'emerg_phone' => $formValues['emergency_phone'],
                    'dept' => $formValues['department'],
                    'role' => $formValues['role'],
                    'emp_type' => $formValues['employment_type'],
                    'sdms' => $formValues['sdms_code'] !== '' ? strtoupper($formValues['sdms_code']) : null,
                    'hire_date' => $formValues['hire_date'],
                    'highest_qual' => $formValues['highest_qualification'],
                    'spec' => $formValues['specialization'] !== '' ? $formValues['specialization'] : null,
                    'prev_emp' => $formValues['previous_employer'] !== '' ? $formValues['previous_employer'] : null,
                    'photo' => $profileImagePath,
                    'ip' => $ipAddress,
                    'ua' => $userAgent,
                ]);

                $regId = (int) $database->lastInsertId();

                // Insert documents
                $docStmt = $database->prepare(
                    'INSERT INTO staff_registration_documents (
                        registration_id, document_type, original_filename, stored_file_path, file_size_bytes, mime_type
                    ) VALUES (
                        :reg_id, :doc_type, :orig_name, :path, :size, :mime
                    )'
                );

                foreach ($uploadedDocs as $docRow) {
                    $docStmt->execute([
                        'reg_id' => $regId,
                        'doc_type' => $docRow['document_type'],
                        'orig_name' => $docRow['original_filename'],
                        'path' => $docRow['stored_file_path'],
                        'size' => $docRow['file_size_bytes'],
                        'mime' => $docRow['mime_type'],
                    ]);
                }

                // Log submission
                $logStmt = $database->prepare(
                    'INSERT INTO staff_registration_logs (registration_id, action, comment) VALUES (:reg_id, "submitted", "Application submitted by staff member.")'
                );
                $logStmt->execute(['reg_id' => $regId]);

                $database->commit();

                $registrationSuccess = true;
                $submittedTrackingCode = 'REG-' . date('Y') . '-' . str_pad((string) $regId, 5, '0', STR_PAD_LEFT);
            } catch (Throwable $e) {
                $database->rollBack();
                error_log('Registration submission error: ' . $e->getMessage());
                $errors[] = 'A database error occurred while submitting your registration. Please try again.';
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
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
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

    <?php if ($registrationSuccess): ?>
      <div class="wizard-card success-card">
        <div class="success-icon-badge">
          <i class="fa-solid fa-check"></i>
        </div>
        <h2>Application Submitted Successfully!</h2>
        <p>Your employee onboarding information has been recorded and submitted to school administrators for formal review and document verification.</p>
        
        <p>Your Application Tracking Code:</p>
        <div class="tracking-pill"><?= scms_escape($submittedTrackingCode) ?></div>

        <p style="color: var(--text-muted); font-size: 0.9rem; max-width: 540px; margin: 1rem auto 2rem;">
          Once verified and approved by school administration, your profile will be added to the official central staff database and your official Staff Identification Card will be queued for printing. Updates will be sent to <strong><?= scms_escape($formValues['email']) ?></strong>.
        </p>

        <div>
          <a class="btn-primary" href="home.php">
            <i class="fa-solid fa-house"></i> Return to Homepage
          </a>
        </div>
      </div>
    <?php else: ?>

      <?php if (!empty($errors)): ?>
        <div style="background-color: #fef2f2; border: 1px solid #fecaca; color: #b91c1c; padding: 1rem 1.25rem; border-radius: 10px; margin-bottom: 1.5rem;">
          <strong style="display: block; margin-bottom: 0.35rem;"><i class="fa-solid fa-triangle-exclamation"></i> Please correct the following errors:</strong>
          <ul style="margin: 0; padding-left: 1.25rem; font-size: 0.875rem;">
            <?php foreach ($errors as $errorMsg): ?>
              <li><?= scms_escape($errorMsg) ?></li>
            <?php endforeach; ?>
          </ul>
        </div>
      <?php endif; ?>

      <!-- Stepper Navigation Header -->
      <nav class="stepper-nav" aria-label="Onboarding Steps">
        <div class="stepper-step active" data-step="1">
          <span class="stepper-number">1</span>
          <span>Institution &amp; ID</span>
        </div>
        <div class="stepper-step" data-step="2">
          <span class="stepper-number">2</span>
          <span>Personal Info</span>
        </div>
        <div class="stepper-step" data-step="3">
          <span class="stepper-number">3</span>
          <span>Professional</span>
        </div>
        <div class="stepper-step" data-step="4">
          <span class="stepper-number">4</span>
          <span>Documents &amp; Photo</span>
        </div>
        <div class="stepper-step" data-step="5">
          <span class="stepper-number">5</span>
          <span>Review &amp; Submit</span>
        </div>
      </nav>

      <!-- Main Form Card Shell -->
      <form id="staff-register-form" action="register_staff.php" method="post" enctype="multipart/form-data">
        <input type="hidden" name="csrf_token" value="<?= scms_escape($csrfToken) ?>">
        <!-- Honeypot protection field -->
        <input type="text" name="website_url_hp" style="display:none !important; visibility:hidden;" tabindex="-1" autocomplete="off">

        <div class="wizard-card">
          <!-- STEP 1: Institution & Identification -->
          <div class="wizard-step active" data-step="1">
            <div class="wizard-card-header">
              <h2>Step 1: School Affiliation &amp; Government Identification</h2>
              <p>Select your assigned school institution and provide your official identification details.</p>
            </div>
            <div class="wizard-card-body">
              <div class="form-grid">
                <div class="form-group col-full">
                  <label for="school_id">School Institution <span class="required-mark">*</span></label>
                  <select class="form-select" id="school_id" name="school_id" required>
                    <?php foreach ($schools as $school): ?>
                      <option value="<?= (int) $school['id'] ?>" <?= (int) $school['id'] === $formValues['school_id'] ? 'selected' : '' ?>>
                        <?= scms_escape($school['name']) ?>
                      </option>
                    <?php endforeach; ?>
                  </select>
                  <span class="field-hint">Select the institution where you are employed.</span>
                </div>

                <div class="form-group">
                  <label for="national_id_number">National ID or Passport Number <span class="required-mark">*</span></label>
                  <input class="form-control" type="text" id="national_id_number" name="national_id_number" value="<?= scms_escape($formValues['national_id_number']) ?>" placeholder="e.g. ID-98214567 or Passport number" required>
                  <span class="field-hint">Your official government identification number.</span>
                </div>

                <div class="form-group">
                  <label for="nationality">Country of Citizenship / Nationality <span class="required-mark">*</span></label>
                  <input class="form-control" type="text" id="nationality" name="nationality" value="<?= scms_escape($formValues['nationality'] ?: 'Domestic') ?>" required>
                </div>
              </div>
            </div>
          </div>

          <!-- STEP 2: Personal Profile & Contact Information -->
          <div class="wizard-step" data-step="2">
            <div class="wizard-card-header">
              <h2>Step 2: Personal Identification &amp; Contact Details</h2>
              <p>Provide your legal name, residential address, and emergency contact details.</p>
            </div>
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
                    <option value="male" <?= $formValues['gender'] === 'male' ? 'selected' : '' ?>>Male</option>
                    <option value="female" <?= $formValues['gender'] === 'female' ? 'selected' : '' ?>>Female</option>
                    <option value="other" <?= $formValues['gender'] === 'other' ? 'selected' : '' ?>>Other</option>
                    <option value="prefer_not_to_say" <?= $formValues['gender'] === 'prefer_not_to_say' ? 'selected' : '' ?>>Prefer not to say</option>
                  </select>
                </div>
                <div class="form-group">
                  <label for="email">Contact Email Address <span class="required-mark">*</span></label>
                  <input class="form-control" type="email" id="email" name="email" value="<?= scms_escape($formValues['email']) ?>" placeholder="name@example.com" required>
                </div>

                <div class="form-group">
                  <label for="phone">Primary Phone (10 digits) <span class="required-mark">*</span></label>
                  <input class="form-control" type="tel" id="phone" name="phone" value="<?= scms_escape($formValues['phone']) ?>" maxlength="10" placeholder="0123456789" required>
                </div>
                <div class="form-group">
                  <label for="alt_phone">Alternative Phone (10 digits)</label>
                  <input class="form-control" type="tel" id="alt_phone" name="alt_phone" value="<?= scms_escape($formValues['alt_phone']) ?>" maxlength="10" placeholder="Optional">
                </div>
                <div class="form-group">
                  <label for="postal_code">Postal Code</label>
                  <input class="form-control" type="text" id="postal_code" name="postal_code" value="<?= scms_escape($formValues['postal_code']) ?>">
                </div>

                <div class="form-group col-full">
                  <label for="address">Residential Physical Address <span class="required-mark">*</span></label>
                  <input class="form-control" type="text" id="address" name="address" value="<?= scms_escape($formValues['address']) ?>" placeholder="Street name, house number, apartment..." required>
                </div>
                <div class="form-group col-full">
                  <label for="city">City / Municipality <span class="required-mark">*</span></label>
                  <input class="form-control" type="text" id="city" name="city" value="<?= scms_escape($formValues['city']) ?>" required>
                </div>

                <div class="form-group">
                  <label for="emergency_name">Emergency Contact Name <span class="required-mark">*</span></label>
                  <input class="form-control" type="text" id="emergency_name" name="emergency_name" value="<?= scms_escape($formValues['emergency_name']) ?>" required>
                </div>
                <div class="form-group">
                  <label for="emergency_relation">Relationship</label>
                  <input class="form-control" type="text" id="emergency_relation" name="emergency_relation" value="<?= scms_escape($formValues['emergency_relation'] ?: 'Spouse') ?>" placeholder="e.g. Spouse, Parent">
                </div>
                <div class="form-group">
                  <label for="emergency_phone">Emergency Phone (10 digits) <span class="required-mark">*</span></label>
                  <input class="form-control" type="tel" id="emergency_phone" name="emergency_phone" value="<?= scms_escape($formValues['emergency_phone']) ?>" maxlength="10" required>
                </div>
              </div>
            </div>
          </div>

          <!-- STEP 3: Professional & Employment -->
          <div class="wizard-step" data-step="3">
            <div class="wizard-card-header">
              <h2>Step 3: Professional &amp; Academic Qualifications</h2>
              <p>Indicate your assigned department, designation, qualifications, and start date.</p>
            </div>
            <div class="wizard-card-body">
              <div class="form-grid">
                <div class="form-group">
                  <label for="department">Department / Faculty <span class="required-mark">*</span></label>
                  <input class="form-control" type="text" id="department" name="department" value="<?= scms_escape($formValues['department']) ?>" placeholder="e.g. Science, Mathematics, Administration" required>
                </div>

                <div class="form-group">
                  <label for="role">Staff Role / Designation <span class="required-mark">*</span></label>
                  <select class="form-select" id="role" name="role" required>
                    <?php foreach ($allowedRoles as $roleOption): ?>
                      <option value="<?= scms_escape($roleOption) ?>" <?= $formValues['role'] === $roleOption ? 'selected' : '' ?>>
                        <?= scms_escape(ucwords(str_replace('_', ' ', $roleOption))) ?>
                      </option>
                    <?php endforeach; ?>
                  </select>
                </div>

                <div class="form-group">
                  <label for="employment_type">Employment Type <span class="required-mark">*</span></label>
                  <select class="form-select" id="employment_type" name="employment_type" required>
                    <?php foreach ($allowedEmploymentTypes as $typeOption): ?>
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
                  <label for="highest_qualification">Highest Completed Qualification <span class="required-mark">*</span></label>
                  <select class="form-select" id="highest_qualification" name="highest_qualification" required>
                    <?php foreach ($allowedQualifications as $qual): ?>
                      <option value="<?= scms_escape($qual) ?>" <?= $formValues['highest_qualification'] === $qual ? 'selected' : '' ?>>
                        <?= scms_escape(ucwords(str_replace('_', ' ', $qual))) ?>
                      </option>
                    <?php endforeach; ?>
                  </select>
                </div>

                <div class="form-group">
                  <label for="specialization">Specialization / Major Subject</label>
                  <input class="form-control" type="text" id="specialization" name="specialization" value="<?= scms_escape($formValues['specialization']) ?>" placeholder="e.g. Physics Education">
                </div>

                <div class="form-group">
                  <label for="sdms_code">SDMS / Ministry Staff Code (If assigned)</label>
                  <input class="form-control" type="text" id="sdms_code" name="sdms_code" value="<?= scms_escape($formValues['sdms_code']) ?>" placeholder="e.g. SDMS-12345">
                </div>

                <div class="form-group">
                  <label for="previous_employer">Previous School or Employer</label>
                  <input class="form-control" type="text" id="previous_employer" name="previous_employer" value="<?= scms_escape($formValues['previous_employer']) ?>" placeholder="e.g. St. Jude High School">
                </div>
              </div>
            </div>
          </div>

          <!-- STEP 4: Documents & Photo -->
          <div class="wizard-step" data-step="4">
            <div class="wizard-card-header">
              <h2>Step 4: ID Card Photo &amp; Verification Documents</h2>
              <p>Upload your official passport photo for ID card printing and required documentation.</p>
            </div>
            <div class="wizard-card-body">
              <!-- Official ID Photo -->
              <div class="form-group" style="margin-bottom: 2rem;">
                <label>Official Staff ID Card Photo <span class="required-mark">*</span></label>
                <div class="photo-upload-container">
                  <div class="photo-preview-box">
                    <img id="photo-preview-img" src="assets/images/staff-placeholder.svg" alt="Preview portrait">
                  </div>
                  <div class="photo-upload-meta">
                    <p style="margin: 0 0 0.5rem; font-weight: 600; font-size: 0.95rem;">Passport-style Portrait</p>
                    <p style="margin: 0 0 1rem; color: var(--text-muted); font-size: 0.85rem;">
                      Please upload a clear, forward-facing photo with a plain white or light neutral background. Recommended aspect ratio is 3:4. Formats: JPG, PNG, WebP (Max 5 MB).
                    </p>
                    <input type="file" id="profile_image" name="profile_image" accept="image/jpeg,image/png,image/webp" capture="user" required>
                  </div>
                </div>
              </div>

              <!-- Mandatory Documents -->
              <div class="form-grid">
                <div class="form-group">
                  <label>National ID or Passport Scan <span class="required-mark">*</span></label>
                  <div class="doc-upload-card">
                    <label class="doc-upload-label" for="doc_national_id">
                      <div class="doc-upload-icon"><i class="fa-solid fa-id-card"></i></div>
                      <div class="doc-upload-text">
                        <strong>Upload National ID / Passport</strong>
                        <span>PDF, JPG, or PNG (Max 10 MB)</span>
                      </div>
                    </label>
                    <input type="file" id="doc_national_id" name="doc_national_id" accept=".pdf,image/jpeg,image/png" style="display:none;" required>
                    <div class="file-selected-pill" id="doc_national_id-pill">
                      <span id="doc_national_id-name">File chosen</span>
                      <i class="fa-solid fa-circle-check"></i>
                    </div>
                  </div>
                </div>

                <div class="form-group">
                  <label>Degree / Qualification Certificate <span class="required-mark">*</span></label>
                  <div class="doc-upload-card">
                    <label class="doc-upload-label" for="doc_academic_cert">
                      <div class="doc-upload-icon"><i class="fa-solid fa-graduation-cap"></i></div>
                      <div class="doc-upload-text">
                        <strong>Upload Degree Certificate</strong>
                        <span>PDF, JPG, or PNG (Max 10 MB)</span>
                      </div>
                    </label>
                    <input type="file" id="doc_academic_cert" name="doc_academic_cert" accept=".pdf,image/jpeg,image/png" style="display:none;" required>
                    <div class="file-selected-pill" id="doc_academic_cert-pill">
                      <span id="doc_academic_cert-name">File chosen</span>
                      <i class="fa-solid fa-circle-check"></i>
                    </div>
                  </div>
                </div>

                <div class="form-group col-full">
                  <label>Curriculum Vitae / Resume (Optional)</label>
                  <div class="doc-upload-card">
                    <label class="doc-upload-label" for="doc_resume">
                      <div class="doc-upload-icon"><i class="fa-solid fa-file-lines"></i></div>
                      <div class="doc-upload-text">
                        <strong>Upload Resume / CV</strong>
                        <span>PDF, DOCX (Max 10 MB)</span>
                      </div>
                    </label>
                    <input type="file" id="doc_resume" name="doc_resume" accept=".pdf,.docx,.doc" style="display:none;">
                    <div class="file-selected-pill" id="doc_resume-pill">
                      <span id="doc_resume-name">File chosen</span>
                      <i class="fa-solid fa-circle-check"></i>
                    </div>
                  </div>
                </div>
              </div>
            </div>
          </div>

          <!-- STEP 5: Review & Consent -->
          <div class="wizard-step" data-step="5">
            <div class="wizard-card-header">
              <h2>Step 5: Review Summary &amp; Legal Declaration</h2>
              <p>Confirm the accuracy of your information before submitting to administration.</p>
            </div>
            <div class="wizard-card-body">
              <table class="review-summary-table">
                <tr><th>Assigned School</th><td id="sum-school">-</td></tr>
                <tr><th>National ID / Passport</th><td id="sum-national-id">-</td></tr>
                <tr><th>Full Legal Name</th><td id="sum-name">-</td></tr>
                <tr><th>Contact Email</th><td id="sum-email">-</td></tr>
                <tr><th>Contact Phone</th><td id="sum-phone">-</td></tr>
                <tr><th>Department</th><td id="sum-dept">-</td></tr>
                <tr><th>Designation / Role</th><td id="sum-role">-</td></tr>
                <tr><th>Anticipated Start Date</th><td id="sum-hire-date">-</td></tr>
              </table>

              <div style="background-color: var(--bg-surface-hover); border: 1px solid var(--border-subtle); border-radius: 8px; padding: 1rem 1.25rem; margin-top: 1.5rem;">
                <label style="display: flex; gap: 0.75rem; align-items: flex-start; cursor: pointer; font-size: 0.875rem;">
                  <input type="checkbox" id="terms_acknowledged" name="terms_acknowledged" value="1" style="margin-top: 0.2rem;" required>
                  <span>
                    <strong>Statutory Accuracy &amp; Verification Declaration:</strong><br>
                    I hereby certify under penalty of administrative revocation that all personal, employment, and academic information submitted is accurate and true. I authorize the school administration to verify these records and produce an official Staff Identification Card.
                  </span>
                </label>
              </div>
            </div>
          </div>

          <!-- Wizard Navigation Footer -->
          <div class="wizard-card-footer">
            <button class="btn-secondary" type="button" id="btn-prev" style="display:none;">
              <i class="fa-solid fa-arrow-left"></i> Previous Step
            </button>
            <div style="margin-left: auto;">
              <button class="btn-primary" type="button" id="btn-next">
                Next Step <i class="fa-solid fa-arrow-right"></i>
              </button>
              <button class="btn-primary" type="submit" id="btn-submit" style="display:none; background-color: #059669; border-color: #059669;">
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
