<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/includes/school_branding.php';
require_once __DIR__ . '/includes/user_profile.php';

scms_start_session();
$user = scms_require_auth();
$isSuperAdmin = ($user['role'] === 'super_admin');

if (!$isSuperAdmin && !scms_has_permission('staff.view')) {
    http_response_code(403);
    exit('You do not have permission to review staff registrations.');
}

$canCreateStaff = $isSuperAdmin || scms_has_permission('staff.create');
$canEditStaff   = $isSuperAdmin || scms_has_permission('staff.edit');

$database = scms_database();
$csrfToken = scms_csrf_token();
$notice = (string) ($_SESSION['flash_notice'] ?? '');
$error  = (string) ($_SESSION['flash_error'] ?? '');
unset($_SESSION['flash_notice'], $_SESSION['flash_error']);

$registrationId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
if ($registrationId === false || $registrationId === null || $registrationId < 1) {
    header('Location: staff_registrations.php');
    exit;
}

// -------------------------------------------------------------
// Fetch Registration Record
// -------------------------------------------------------------
$fetchQuery = "SELECT r.*, s.name AS school_name,
                      u.username AS reviewer_username,
                      u.first_name AS reviewer_first_name,
                      u.last_name AS reviewer_last_name
               FROM staff_registrations r
               INNER JOIN schools s ON s.id = r.school_id
               LEFT JOIN users u ON u.id = r.reviewed_by
               WHERE r.id = :id
               LIMIT 1";
$fetchStmt = $database->prepare($fetchQuery);
$fetchStmt->execute(['id' => $registrationId]);
$registration = $fetchStmt->fetch();

if ($registration === false) {
    $_SESSION['flash_error'] = 'Registration record not found.';
    header('Location: staff_registrations.php');
    exit;
}

// Multi-tenant isolation check
$tenantSchoolId = scms_current_tenant();
if (!$isSuperAdmin && (int)$registration['school_id'] !== $tenantSchoolId) {
    http_response_code(403);
    exit('Access restricted to your assigned school.');
}

// -------------------------------------------------------------
// Handle Workflow Actions (POST)
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = $_POST['csrf_token'] ?? '';
    if (!scms_csrf_is_valid($submittedToken)) {
        $error = 'Invalid security token. Please refresh and try again.';
    } else {
        $action = trim((string) ($_POST['action'] ?? ''));

        // 1. APPROVE ACTION
        if ($action === 'approve') {
            if (!$canCreateStaff) {
                $error = 'You do not have permission to approve staff registrations.';
            } else {
                $employeeCode = trim((string) ($_POST['employee_code'] ?? ''));
                $deptInput     = trim((string) ($_POST['department'] ?? $registration['department']));
                $roleInput     = trim((string) ($_POST['role'] ?? $registration['role']));
                $empTypeInput  = trim((string) ($_POST['employment_type'] ?? $registration['employment_type']));
                $createUser    = isset($_POST['create_user_account']) && $_POST['create_user_account'] === '1';
                $enqueueCard   = isset($_POST['enqueue_id_card']) && $_POST['enqueue_id_card'] === '1';
                $adminNotes    = trim((string) ($_POST['approval_notes'] ?? 'Approved and onboarded by administrator'));

                if ($employeeCode === '') {
                    $employeeCode = !empty($registration['sdms_code'])
                        ? strtoupper(trim((string)$registration['sdms_code']))
                        : 'EMP-' . $registration['school_id'] . '-' . str_pad((string)$registration['id'], 4, '0', STR_PAD_LEFT);
                } else {
                    $employeeCode = strtoupper($employeeCode);
                }

                $database->beginTransaction();
                try {
                    // Check duplicate employee code within school
                    $codeCheckStmt = $database->prepare('SELECT id FROM staff_members WHERE school_id = :school_id AND sdms_code = :code LIMIT 1');
                    $codeCheckStmt->execute(['school_id' => $registration['school_id'], 'code' => $employeeCode]);
                    if ($codeCheckStmt->fetchColumn() !== false) {
                        throw new RuntimeException("The employee code '{$employeeCode}' is already in use at this school.");
                    }

                    // Copy photo to permanent staff-profiles
                    $photoPath = $registration['profile_image_path'];
                    if (str_starts_with($photoPath, 'uploads/staff-registrations/profiles/')) {
                        $targetDir = __DIR__ . '/uploads/staff-profiles';
                        if (!is_dir($targetDir)) {
                            @mkdir($targetDir, 0755, true);
                        }
                        $destPath = 'uploads/staff-profiles/' . basename($photoPath);
                        if (file_exists(__DIR__ . '/' . $photoPath)) {
                            @copy(__DIR__ . '/' . $photoPath, __DIR__ . '/' . $destPath);
                            $photoPath = $destPath;
                        }
                    }

                    $newUserId = null;
                    if ($createUser) {
                        $usernameInput = trim((string) ($_POST['username'] ?? ''));
                        if ($usernameInput === '') {
                            $usernameInput = strtolower(explode('@', $registration['email'])[0]);
                        }
                        // Ensure unique username
                        $uCheck = $database->prepare('SELECT id FROM users WHERE username = :u LIMIT 1');
                        $uCheck->execute(['u' => $usernameInput]);
                        if ($uCheck->fetchColumn() !== false) {
                            $usernameInput .= '_' . mt_rand(100, 999);
                        }

                        $rawPassword = (string) ($_POST['password'] ?? '');
                        if (strlen($rawPassword) < 8) {
                            $rawPassword = bin2hex(random_bytes(4)) . '!Aa1';
                        }
                        $passwordHash = password_hash($rawPassword, PASSWORD_DEFAULT);

                        // Role mapping
                        $roleIdInput = filter_var($_POST['user_role_id'] ?? null, FILTER_VALIDATE_INT);
                        if ($roleIdInput === false || $roleIdInput === null || $roleIdInput < 1) {
                            $findRoleStmt = $database->prepare('SELECT id FROM roles WHERE school_id = :school_id AND name = "staff" LIMIT 1');
                            $findRoleStmt->execute(['school_id' => $registration['school_id']]);
                            $roleIdInput = (int) $findRoleStmt->fetchColumn();
                            if (!$roleIdInput) {
                                $anyRoleStmt = $database->prepare('SELECT id FROM roles WHERE school_id = :school_id ORDER BY id ASC LIMIT 1');
                                $anyRoleStmt->execute(['school_id' => $registration['school_id']]);
                                $roleIdInput = (int) $anyRoleStmt->fetchColumn();
                            }
                        }

                        $userInsert = $database->prepare(
                            'INSERT INTO users (
                                school_id, role_id, username, email, first_name, last_name,
                                image_path, telephone_number, password_hash, role, status
                            ) VALUES (
                                :school_id, :role_id, :username, :email, :first_name, :last_name,
                                :image_path, :telephone_number, :password_hash, "staff", "active"
                            )'
                        );
                        $userInsert->execute([
                            'school_id' => $registration['school_id'],
                            'role_id' => $roleIdInput,
                            'username' => $usernameInput,
                            'email' => $registration['email'],
                            'first_name' => $registration['first_name'],
                            'last_name' => $registration['last_name'],
                            'image_path' => $photoPath,
                            'telephone_number' => $registration['phone'],
                            'password_hash' => $passwordHash,
                        ]);
                        $newUserId = (int) $database->lastInsertId();
                    }

                    // Insert into staff_members
                    $todayStr = (new DateTimeImmutable('today'))->format('Y-m-d');
                    $hireDateVal = ($registration['hire_date'] > $todayStr) ? $todayStr : $registration['hire_date'];

                    $staffInsert = $database->prepare(
                        'INSERT INTO staff_members (
                            school_id, user_id, first_name, last_name, profile_image_path,
                            sdms_code, email, phone, department, role, employment_type,
                            gender, status, hire_date
                        ) VALUES (
                            :school_id, :user_id, :first_name, :last_name, :profile_image_path,
                            :sdms_code, :email, :phone, :department, :role, :employment_type,
                            :gender, "active", :hire_date
                        )'
                    );
                    $staffInsert->execute([
                        'school_id' => $registration['school_id'],
                        'user_id' => $newUserId,
                        'first_name' => $registration['first_name'],
                        'last_name' => $registration['last_name'],
                        'profile_image_path' => $photoPath,
                        'sdms_code' => $employeeCode,
                        'email' => $registration['email'],
                        'phone' => $registration['phone'],
                        'department' => $deptInput,
                        'role' => $roleInput,
                        'employment_type' => $empTypeInput,
                        'gender' => $registration['gender'],
                        'hire_date' => $hireDateVal,
                    ]);
                    $newStaffId = (int) $database->lastInsertId();

                    // Optional ID card enqueue
                    if ($enqueueCard) {
                        $cardNumber = 'CRD-' . strtoupper(bin2hex(random_bytes(4)));
                        $fullName = trim($registration['first_name'] . ' ' . $registration['last_name']);
                        $cardStmt = $database->prepare(
                            'INSERT INTO id_cards (
                                school_id, card_number, card_type, source_type, source_id,
                                person_name, person_email, person_code, person_photo, department,
                                role, status, issue_date, generated_by
                            ) VALUES (
                                :school_id, :card_number, "staff", "staff", :source_id,
                                :person_name, :person_email, :person_code, :person_photo, :department,
                                :role, "active", :issue_date, :generated_by
                            )'
                        );
                        $cardStmt->execute([
                            'school_id' => $registration['school_id'],
                            'card_number' => $cardNumber,
                            'source_id' => $newStaffId,
                            'person_name' => $fullName,
                            'person_email' => $registration['email'],
                            'person_code' => $employeeCode,
                            'person_photo' => $photoPath,
                            'department' => $deptInput,
                            'role' => $roleInput,
                            'issue_date' => $todayStr,
                            'generated_by' => $user['id'],
                        ]);
                    }

                    // Update registration
                    $updateStmt = $database->prepare(
                        'UPDATE staff_registrations
                         SET status = "approved", admin_notes = :notes, reviewed_by = :reviewer, reviewed_at = NOW()
                         WHERE id = :id'
                    );
                    $updateStmt->execute([
                        'notes' => $adminNotes,
                        'reviewer' => $user['id'],
                        'id' => $registrationId,
                    ]);

                    // Log action
                    $logComment = "Approved by {$user['first_name']} {$user['last_name']}. Assigned Code: {$employeeCode}.";
                    if ($createUser) {
                        $logComment .= ' User login account provisioned.';
                    }
                    if ($enqueueCard) {
                        $logComment .= ' ID card queued.';
                    }
                    $logStmt = $database->prepare(
                        'INSERT INTO staff_registration_logs (registration_id, action, performed_by, comment)
                         VALUES (:reg_id, "approved", :user_id, :comment)'
                    );
                    $logStmt->execute([
                        'reg_id' => $registrationId,
                        'user_id' => $user['id'],
                        'comment' => $logComment,
                    ]);

                    $database->commit();
                    $_SESSION['flash_notice'] = "Registration successfully approved! Staff member onboarded with code {$employeeCode}.";
                    header('Location: review_staff_registration.php?id=' . $registrationId);
                    exit;
                } catch (Throwable $t) {
                    if ($database->inTransaction()) {
                        $database->rollBack();
                    }
                    $error = 'Approval error: ' . $t->getMessage();
                }
            }
        }

        // 2. REQUEST INFORMATION ACTION
        elseif ($action === 'request_info') {
            if (!$canCreateStaff && !$canEditStaff) {
                $error = 'You do not have permission to request changes.';
            } else {
                $instructions = trim((string) ($_POST['instructions_to_applicant'] ?? ''));
                $deficiencyItems = $_POST['deficiency_items'] ?? [];
                $checklistText = '';
                if (is_array($deficiencyItems) && $deficiencyItems !== []) {
                    $checklistText = "Required revisions:\n- " . implode("\n- ", array_map('htmlspecialchars', $deficiencyItems)) . "\n\n";
                }
                $finalMessage = trim($checklistText . $instructions);

                if ($finalMessage === '') {
                    $error = 'Please provide details on what information or document the applicant must update.';
                } else {
                    try {
                        $upStmt = $database->prepare(
                            'UPDATE staff_registrations
                             SET status = "action_required", admin_notes = :notes, reviewed_by = :reviewer, reviewed_at = NOW()
                             WHERE id = :id'
                        );
                        $upStmt->execute([
                            'notes' => $finalMessage,
                            'reviewer' => $user['id'],
                            'id' => $registrationId,
                        ]);

                        $logStmt = $database->prepare(
                            'INSERT INTO staff_registration_logs (registration_id, action, performed_by, comment)
                             VALUES (:reg_id, "requested_changes", :user_id, :comment)'
                        );
                        $logStmt->execute([
                            'reg_id' => $registrationId,
                            'user_id' => $user['id'],
                            'comment' => $finalMessage,
                        ]);

                        $_SESSION['flash_notice'] = 'Application status updated to Action Required. Applicant can now amend their submission.';
                        header('Location: review_staff_registration.php?id=' . $registrationId);
                        exit;
                    } catch (Throwable $t) {
                        $error = 'Failed to request changes: ' . $t->getMessage();
                    }
                }
            }
        }

        // 3. REJECT ACTION
        elseif ($action === 'reject') {
            if (!$canCreateStaff && !$canEditStaff) {
                $error = 'You do not have permission to reject registrations.';
            } else {
                $rejectionCat = trim((string) ($_POST['rejection_category'] ?? 'General Ineligibility'));
                $rejectionMsg = trim((string) ($_POST['rejection_message'] ?? ''));
                $combinedNotes = $rejectionCat . ($rejectionMsg !== '' ? ': ' . $rejectionMsg : '');

                try {
                    $upStmt = $database->prepare(
                        'UPDATE staff_registrations
                         SET status = "rejected", admin_notes = :notes, reviewed_by = :reviewer, reviewed_at = NOW()
                         WHERE id = :id'
                    );
                    $upStmt->execute([
                        'notes' => $combinedNotes,
                        'reviewer' => $user['id'],
                        'id' => $registrationId,
                    ]);

                    $logStmt = $database->prepare(
                        'INSERT INTO staff_registration_logs (registration_id, action, performed_by, comment)
                         VALUES (:reg_id, "rejected", :user_id, :comment)'
                    );
                    $logStmt->execute([
                        'reg_id' => $registrationId,
                        'user_id' => $user['id'],
                        'comment' => $combinedNotes,
                    ]);

                    $_SESSION['flash_notice'] = 'Staff registration application has been rejected.';
                    header('Location: review_staff_registration.php?id=' . $registrationId);
                    exit;
                } catch (Throwable $t) {
                    $error = 'Failed to reject registration: ' . $t->getMessage();
                }
            }
        }
    }
}

// -------------------------------------------------------------
// Refresh Data & Fetch Documents and Logs
// -------------------------------------------------------------
$fetchStmt->execute(['id' => $registrationId]);
$registration = $fetchStmt->fetch();

// Documents
$docStmt = $database->prepare('SELECT * FROM staff_registration_documents WHERE registration_id = :id ORDER BY uploaded_at ASC');
$docStmt->execute(['id' => $registrationId]);
$documents = $docStmt->fetchAll();

// Logs
$logsStmt = $database->prepare(
    'SELECT l.*, u.first_name, u.last_name, u.username
     FROM staff_registration_logs l
     LEFT JOIN users u ON u.id = l.performed_by
     WHERE l.registration_id = :id
     ORDER BY l.created_at DESC'
);
$logsStmt->execute(['id' => $registrationId]);
$logs = $logsStmt->fetchAll();

// Conflict / Duplicate Checks
$conflicts = [];
$chkEmailStmt = $database->prepare('SELECT id, first_name, last_name, role FROM staff_members WHERE email = :e AND school_id = :sch LIMIT 1');
$chkEmailStmt->execute(['e' => $registration['email'], 'sch' => $registration['school_id']]);
$conflictStaffEmail = $chkEmailStmt->fetch();
if ($conflictStaffEmail) {
    $conflicts[] = "Email is already assigned to active staff member: {$conflictStaffEmail['first_name']} {$conflictStaffEmail['last_name']} (Role: {$conflictStaffEmail['role']}).";
}

$chkPhoneStmt = $database->prepare('SELECT id, first_name, last_name FROM staff_members WHERE phone = :p AND school_id = :sch LIMIT 1');
$chkPhoneStmt->execute(['p' => $registration['phone'], 'sch' => $registration['school_id']]);
$conflictStaffPhone = $chkPhoneStmt->fetch();
if ($conflictStaffPhone) {
    $conflicts[] = "Phone number is already registered to active staff: {$conflictStaffPhone['first_name']} {$conflictStaffPhone['last_name']}.";
}

if (!empty($registration['sdms_code'])) {
    $chkSdmsStmt = $database->prepare('SELECT id, first_name, last_name FROM staff_members WHERE sdms_code = :c AND school_id = :sch LIMIT 1');
    $chkSdmsStmt->execute(['c' => $registration['sdms_code'], 'sch' => $registration['school_id']]);
    $conflictSdms = $chkSdmsStmt->fetch();
    if ($conflictSdms) {
        $conflicts[] = "SDMS Code '{$registration['sdms_code']}' is currently used by staff member {$conflictSdms['first_name']} {$conflictSdms['last_name']}.";
    }
}

// Available system roles for user creation dropdown
$rolesStmt = $database->prepare('SELECT id, name, description FROM roles WHERE school_id = :school_id ORDER BY name ASC');
$rolesStmt->execute(['school_id' => $registration['school_id']]);
$availableRoles = $rolesStmt->fetchAll();

// Calculations
$fullName = trim($registration['first_name'] . ' ' . ($registration['middle_name'] ? $registration['middle_name'] . ' ' : '') . $registration['last_name']);
$dob = new DateTimeImmutable($registration['date_of_birth']);
$today = new DateTimeImmutable('today');
$age = $today->diff($dob)->y;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Review Dossier: <?= scms_escape($fullName) ?> | SCMS</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="stylesheet" href="assets/css/theme.css">
    <link rel="stylesheet" href="assets/css/sidebar.css">
    <link rel="stylesheet" href="assets/css/staff_registrations.css">
</head>
<body>
    <?php include __DIR__ . '/sidebar.php'; ?>

    <div class="page-shell">
        <main class="content">
            <?php
            $topbarSearch = [
                'id' => 'dossier-search',
                'name' => 'search',
                'placeholder' => 'Search...',
                'label' => 'Search',
            ];
            include __DIR__ . '/includes/topbar.php';
            ?>

            <div class="reg-module-container">
                <!-- Breadcrumbs -->
                <div class="breadcrumb mb-3" style="font-size:0.85rem;color:var(--text-muted);display:flex;align-items:center;gap:0.4rem;">
                    <a href="dashboard.php" style="color:inherit;text-decoration:none;"><i class="fa-solid fa-house"></i></a>
                    <span>/</span>
                    <a href="staff_management.php" style="color:inherit;text-decoration:none;">Staff</a>
                    <span>/</span>
                    <a href="staff_registrations.php" style="color:inherit;text-decoration:none;">Registration Queue</a>
                    <span>/</span>
                    <span style="color:var(--text-main);font-weight:600;">Dossier #<?= (int) $registration['id'] ?></span>
                </div>

                <!-- Flash Notices -->
                <?php if ($notice !== ''): ?>
                    <div class="alert alert-success alert-dismissible fade show" role="alert">
                        <i class="fa-solid fa-circle-check me-2"></i> <?= scms_escape($notice) ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                <?php endif; ?>
                <?php if ($error !== ''): ?>
                    <div class="alert alert-danger alert-dismissible fade show" role="alert">
                        <i class="fa-solid fa-triangle-exclamation me-2"></i> <?= scms_escape($error) ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                <?php endif; ?>

                <!-- Hero Action Card -->
                <div class="dossier-hero">
                    <div class="dossier-hero-left">
                        <img src="<?= scms_escape($registration['profile_image_path']) ?>" alt="<?= scms_escape($fullName) ?>"
                             class="dossier-hero-avatar" onerror="this.onerror=null;this.src='assets/images/staff-placeholder.svg';">
                        <div class="dossier-hero-info">
                            <h2><?= scms_escape($fullName) ?></h2>
                            <div class="dossier-hero-meta">
                                <span><i class="fa-solid fa-school me-1"></i> <?= scms_escape($registration['school_name']) ?></span>
                                <span>&bull;</span>
                                <span><i class="fa-solid fa-briefcase me-1"></i> <?= ucwords(str_replace('_', ' ', (string)$registration['role'])) ?></span>
                                <span>&bull;</span>
                                <span><i class="fa-solid fa-building me-1"></i> <?= scms_escape($registration['department']) ?></span>
                                <span>&bull;</span>
                                <?php
                                $statusBadgeClass = match ($registration['status']) {
                                    'approved' => 'reg-badge-approved',
                                    'rejected' => 'reg-badge-rejected',
                                    'action_required' => 'reg-badge-action',
                                    default => 'reg-badge-pending',
                                };
                                ?>
                                <span class="reg-badge <?= $statusBadgeClass ?>">
                                    <?= ucwords(str_replace('_', ' ', (string)$registration['status'])) ?>
                                </span>
                            </div>
                        </div>
                    </div>

                    <div class="dossier-hero-actions">
                        <a href="staff_registrations.php" class="btn btn-outline-secondary btn-sm">
                            <i class="fa-solid fa-arrow-left me-1"></i> Back to Queue
                        </a>

                        <?php if ($registration['status'] === 'pending' || $registration['status'] === 'action_required'): ?>
                            <?php if ($canCreateStaff): ?>
                                <button type="button" class="btn btn-success btn-sm" data-bs-toggle="modal" data-bs-target="#approveModal">
                                    <i class="fa-solid fa-user-check me-1"></i> Approve &amp; Onboard
                                </button>
                            <?php endif; ?>

                            <?php if ($canCreateStaff || $canEditStaff): ?>
                                <button type="button" class="btn btn-outline-primary btn-sm" data-bs-toggle="modal" data-bs-target="#requestInfoModal">
                                    <i class="fa-solid fa-pen-to-square me-1"></i> Request Changes
                                </button>
                                <button type="button" class="btn btn-outline-danger btn-sm" data-bs-toggle="modal" data-bs-target="#rejectModal">
                                    <i class="fa-solid fa-ban me-1"></i> Reject Application
                                </button>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Conflict Check Banner -->
                <?php if ($conflicts !== []): ?>
                    <div class="dossier-conflict-banner has-conflict">
                        <i class="fa-solid fa-triangle-exclamation fa-lg mt-1"></i>
                        <div>
                            <strong>Potential Conflict Detected:</strong>
                            <ul class="mb-0 mt-1 ps-3">
                                <?php foreach ($conflicts as $cnf): ?>
                                    <li><?= scms_escape($cnf) ?></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    </div>
                <?php else: ?>
                    <div class="dossier-conflict-banner no-conflict">
                        <i class="fa-solid fa-shield-check fa-lg mt-1"></i>
                        <div>
                            <strong>No Duplicate Conflicts:</strong>
                            Email, phone number, and SDMS code are clear and unique in the database.
                        </div>
                    </div>
                <?php endif; ?>

                <!-- Two-Column Layout -->
                <div class="dossier-grid">
                    <!-- Left Column: Applicant Data -->
                    <div class="dossier-left-col">
                        <!-- Personal & Identity Details -->
                        <div class="dossier-card">
                            <div class="dossier-card-header">
                                <h3 class="dossier-card-title">
                                    <i class="fa-solid fa-id-card text-primary"></i> Personal &amp; Identity Profile
                                </h3>
                            </div>
                            <div class="dossier-card-body">
                                <div class="dossier-field-grid">
                                    <div class="dossier-field">
                                        <span class="dossier-field-label">First Name</span>
                                        <span class="dossier-field-value"><?= scms_escape($registration['first_name']) ?></span>
                                    </div>
                                    <div class="dossier-field">
                                        <span class="dossier-field-label">Middle Name</span>
                                        <span class="dossier-field-value"><?= scms_escape($registration['middle_name'] ?: '-') ?></span>
                                    </div>
                                    <div class="dossier-field">
                                        <span class="dossier-field-label">Last Name</span>
                                        <span class="dossier-field-value"><?= scms_escape($registration['last_name']) ?></span>
                                    </div>
                                    <div class="dossier-field">
                                        <span class="dossier-field-label">Date of Birth / Age</span>
                                        <span class="dossier-field-value">
                                            <?= scms_escape(date('M j, Y', strtotime((string)$registration['date_of_birth']))) ?>
                                            (<?= (int)$age ?> years old)
                                        </span>
                                    </div>
                                    <div class="dossier-field">
                                        <span class="dossier-field-label">Gender</span>
                                        <span class="dossier-field-value text-capitalize">
                                            <?= scms_escape(str_replace('_', ' ', (string)$registration['gender'])) ?>
                                        </span>
                                    </div>
                                    <div class="dossier-field">
                                        <span class="dossier-field-label">Tracking Reference Token</span>
                                        <span class="dossier-field-value font-monospace small">
                                            <?= scms_escape($registration['registration_token']) ?>
                                        </span>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Institutional Placement Details -->
                        <div class="dossier-card">
                            <div class="dossier-card-header">
                                <h3 class="dossier-card-title">
                                    <i class="fa-solid fa-graduation-cap text-success"></i> Placement &amp; Employment
                                </h3>
                            </div>
                            <div class="dossier-card-body">
                                <div class="dossier-field-grid">
                                    <div class="dossier-field">
                                        <span class="dossier-field-label">Target School</span>
                                        <span class="dossier-field-value"><?= scms_escape($registration['school_name']) ?></span>
                                    </div>
                                    <div class="dossier-field">
                                        <span class="dossier-field-label">Designated Role</span>
                                        <span class="dossier-field-value text-capitalize">
                                            <?= scms_escape(str_replace('_', ' ', (string)$registration['role'])) ?>
                                        </span>
                                    </div>
                                    <div class="dossier-field">
                                        <span class="dossier-field-label">Department</span>
                                        <span class="dossier-field-value"><?= scms_escape($registration['department']) ?></span>
                                    </div>
                                    <div class="dossier-field">
                                        <span class="dossier-field-label">Employment Type</span>
                                        <span class="dossier-field-value text-capitalize">
                                            <?= scms_escape(str_replace('_', ' ', (string)$registration['employment_type'])) ?>
                                        </span>
                                    </div>
                                    <div class="dossier-field">
                                        <span class="dossier-field-label">Submitted SDMS Code</span>
                                        <span class="dossier-field-value font-monospace">
                                            <?= scms_escape($registration['sdms_code'] ?: 'Not provided') ?>
                                        </span>
                                    </div>
                                    <div class="dossier-field">
                                        <span class="dossier-field-label">Proposed Hire Date</span>
                                        <span class="dossier-field-value">
                                            <?= scms_escape(date('M j, Y', strtotime((string)$registration['hire_date']))) ?>
                                        </span>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Contact & Application Metadata -->
                        <div class="dossier-card">
                            <div class="dossier-card-header">
                                <h3 class="dossier-card-title">
                                    <i class="fa-solid fa-envelope text-info"></i> Contact &amp; Submission Telemetry
                                </h3>
                            </div>
                            <div class="dossier-card-body">
                                <div class="dossier-field-grid">
                                    <div class="dossier-field">
                                        <span class="dossier-field-label">Email Address</span>
                                        <span class="dossier-field-value">
                                            <a href="mailto:<?= scms_escape($registration['email']) ?>" class="text-decoration-none">
                                                <?= scms_escape($registration['email']) ?>
                                            </a>
                                        </span>
                                    </div>
                                    <div class="dossier-field">
                                        <span class="dossier-field-label">Phone Number</span>
                                        <span class="dossier-field-value">
                                            <a href="tel:<?= scms_escape($registration['phone']) ?>" class="text-decoration-none">
                                                <?= scms_escape($registration['phone']) ?>
                                            </a>
                                        </span>
                                    </div>
                                    <div class="dossier-field">
                                        <span class="dossier-field-label">Submission IP</span>
                                        <span class="dossier-field-value font-monospace small">
                                            <?= scms_escape($registration['ip_address']) ?>
                                        </span>
                                    </div>
                                    <div class="dossier-field">
                                        <span class="dossier-field-label">Submitted Date &amp; Time</span>
                                        <span class="dossier-field-value">
                                            <?= scms_escape($registration['created_at']) ?>
                                        </span>
                                    </div>
                                </div>
                                <?php if (!empty($registration['admin_notes'])): ?>
                                    <div class="mt-3 p-3 bg-light rounded border">
                                        <strong class="d-block text-secondary small text-uppercase mb-1">Current Administrative Remarks:</strong>
                                        <p class="mb-0 small" style="white-space:pre-wrap;"><?= scms_escape($registration['admin_notes']) ?></p>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <!-- Right Column: Verification Documents & Audit Trail -->
                    <div class="dossier-right-col">
                        <!-- Verification Documents Card -->
                        <div class="dossier-card" id="documents">
                            <div class="dossier-card-header">
                                <h3 class="dossier-card-title">
                                    <i class="fa-solid fa-folder-open text-warning"></i> Verification Documents (<?= count($documents) ?>)
                                </h3>
                            </div>
                            <div class="dossier-card-body">
                                <?php if ($documents === []): ?>
                                    <div class="text-center py-4 text-muted">
                                        <i class="fa-solid fa-file-circle-xmark fa-2x mb-2 text-secondary" style="opacity:0.4;"></i>
                                        <p class="mb-0 small">No supplementary documents uploaded.</p>
                                    </div>
                                <?php else: ?>
                                    <div class="dossier-doc-list">
                                        <?php foreach ($documents as $doc):
                                            $isPdf = str_contains((string)$doc['mime_type'], 'pdf');
                                            $isImg = str_starts_with((string)$doc['mime_type'], 'image/');
                                            $iconClass = $isPdf ? 'doc-icon-pdf' : ($isImg ? 'doc-icon-image' : 'doc-icon-generic');
                                            $iconFa = $isPdf ? 'fa-file-pdf' : ($isImg ? 'fa-file-image' : 'fa-file-lines');
                                            $kb = round($doc['file_size_bytes'] / 1024, 1);
                                            $docUrl = 'download_registration_doc.php?id=' . (int) $doc['id'];
                                        ?>
                                            <div class="dossier-doc-item">
                                                <div class="dossier-doc-meta">
                                                    <div class="dossier-doc-icon <?= $iconClass ?>">
                                                        <i class="fa-solid <?= $iconFa ?>"></i>
                                                    </div>
                                                    <div>
                                                        <span class="dossier-doc-name" title="<?= scms_escape($doc['original_filename']) ?>">
                                                            <?= scms_escape($doc['original_filename']) ?>
                                                        </span>
                                                        <span class="dossier-doc-sub">
                                                            <?= ucwords(str_replace('_', ' ', (string)$doc['document_type'])) ?> &bull; <?= $kb ?> KB
                                                        </span>
                                                    </div>
                                                </div>
                                                <div class="dossier-doc-actions">
                                                    <a href="<?= scms_escape($docUrl) ?>" target="_blank" class="btn btn-sm btn-outline-primary" title="View / Download Document">
                                                        <i class="fa-solid fa-eye me-1"></i> View
                                                    </a>
                                                </div>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- Audit History & Communication Log -->
                        <div class="dossier-card">
                            <div class="dossier-card-header">
                                <h3 class="dossier-card-title">
                                    <i class="fa-solid fa-clock-rotate-left text-secondary"></i> Activity Log &amp; Audit Trail
                                </h3>
                            </div>
                            <div class="dossier-card-body">
                                <?php if ($logs === []): ?>
                                    <p class="text-muted small mb-0">No log entries recorded.</p>
                                <?php else: ?>
                                    <div class="dossier-timeline">
                                        <?php foreach ($logs as $log):
                                            $bulletClass = 'bullet-' . ($log['action'] ?? 'reviewed');
                                            $performerName = !empty($log['first_name']) ? trim($log['first_name'] . ' ' . $log['last_name']) : 'Applicant / System';
                                        ?>
                                            <div class="dossier-timeline-item">
                                                <div class="dossier-timeline-bullet <?= $bulletClass ?>"></div>
                                                <div class="dossier-timeline-content">
                                                    <div class="dossier-timeline-header">
                                                        <span class="dossier-timeline-action">
                                                            <?= scms_escape(str_replace('_', ' ', (string)$log['action'])) ?>
                                                        </span>
                                                        <span class="dossier-timeline-time">
                                                            <?= scms_escape(date('M j, Y H:i', strtotime((string)$log['created_at']))) ?>
                                                        </span>
                                                    </div>
                                                    <div class="small text-secondary mb-1">
                                                        By: <strong><?= scms_escape($performerName) ?></strong>
                                                    </div>
                                                    <?php if (!empty($log['comment'])): ?>
                                                        <p class="dossier-timeline-comment"><?= scms_escape($log['comment']) ?></p>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </main>
    </div>

    <!-- Approve Modal -->
    <div class="modal fade reg-modal" id="approveModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content">
                <form method="post" action="review_staff_registration.php?id=<?= (int) $registration['id'] ?>">
                    <input type="hidden" name="csrf_token" value="<?= scms_escape($csrfToken) ?>">
                    <input type="hidden" name="action" value="approve">

                    <div class="modal-header">
                        <h5 class="modal-title">
                            <i class="fa-solid fa-user-check text-success me-2"></i> Approve Staff Registration &amp; Onboard
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>

                    <div class="modal-body">
                        <div class="p-3 mb-3 rounded-3 bg-light border d-flex align-items-center gap-3">
                            <img src="<?= scms_escape($registration['profile_image_path']) ?>" alt="Staff Photo" class="rounded-3 border" style="width: 60px; height: 75px; object-fit: cover;">
                            <div>
                                <h6 class="mb-1 fw-bold"><?= scms_escape($registration['first_name'] . ' ' . $registration['last_name']) ?></h6>
                                <div class="small text-muted mb-1"><?= scms_escape(ucwords($registration['department'] ?? 'General')) ?> &bull; <?= scms_escape(ucwords(str_replace('_', ' ', $registration['role'] ?? 'Staff'))) ?></div>
                                <div class="small font-monospace text-primary">
                                    <i class="fa-solid fa-hashtag me-1"></i><strong>SDMS Code:</strong> <?= scms_escape($registration['sdms_code'] ?: 'Not provided (will be assigned below)') ?>
                                </div>
                            </div>
                        </div>

                        <div class="row g-3">
                            <div class="col-md-6">
                                <label for="employeeCode" class="form-label fw-semibold">Employee / SDMS Code <span class="text-danger">*</span></label>
                                <input type="text" class="form-control font-monospace" id="employeeCode" name="employee_code"
                                       value="<?= scms_escape($registration['sdms_code'] ?: 'EMP-' . $registration['school_id'] . '-' . str_pad((string)$registration['id'], 4, '0', STR_PAD_LEFT)) ?>" required>
                                <small class="text-muted">Will serve as primary employee identifier in staff directory.</small>
                            </div>

                            <div class="col-md-6">
                                <label for="role" class="form-label fw-semibold">Staff Role</label>
                                <select class="form-select" id="role" name="role">
                                    <?php foreach (['teacher', 'head_teacher', 'administrator', 'accountant', 'school_nurse', 'librarian', 'support_staff', 'other'] as $r): ?>
                                        <option value="<?= $r ?>" <?= $registration['role'] === $r ? 'selected' : '' ?>>
                                            <?= ucwords(str_replace('_', ' ', $r)) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="col-md-6">
                                <label for="department" class="form-label fw-semibold">Department</label>
                                <input type="text" class="form-control" id="department" name="department" value="<?= scms_escape($registration['department']) ?>">
                            </div>

                            <div class="col-md-6">
                                <label for="employmentType" class="form-label fw-semibold">Employment Type</label>
                                <select class="form-select" id="employmentType" name="employment_type">
                                    <?php foreach (['full_time', 'part_time', 'contract', 'temporary'] as $et): ?>
                                        <option value="<?= $et ?>" <?= $registration['employment_type'] === $et ? 'selected' : '' ?>>
                                            <?= ucwords(str_replace('_', ' ', $et)) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="col-12 mt-4 pt-3 border-top">
                                <div class="form-check form-switch mb-2">
                                    <input class="form-check-input" type="checkbox" id="createUserAccount" name="create_user_account" value="1" checked onchange="document.getElementById('userAccountFields').style.display = this.checked ? 'block' : 'none';">
                                    <label class="form-check-label fw-semibold" for="createUserAccount">Provision Login Account in Users System</label>
                                </div>
                                <small class="text-muted d-block mb-3">Enables the staff member to log in to SCMS using credentials.</small>

                                <div id="userAccountFields" class="p-3 bg-light rounded border">
                                    <div class="row g-3">
                                        <div class="col-md-4">
                                            <label for="usernameInput" class="form-label small fw-semibold">Username</label>
                                            <input type="text" class="form-control form-control-sm" id="usernameInput" name="username"
                                                   value="<?= scms_escape(strtolower(explode('@', $registration['email'])[0])) ?>">
                                        </div>
                                        <div class="col-md-4">
                                            <label for="passwordInput" class="form-label small fw-semibold">Initial Password</label>
                                            <input type="text" class="form-control form-control-sm" id="passwordInput" name="password"
                                                   value="Welcome@<?= date('Y') ?>">
                                        </div>
                                        <div class="col-md-4">
                                            <label for="userRoleId" class="form-label small fw-semibold">System RBAC Role</label>
                                            <select class="form-select form-select-sm" id="userRoleId" name="user_role_id">
                                                <?php foreach ($availableRoles as $ar): ?>
                                                    <option value="<?= (int) $ar['id'] ?>" <?= $ar['name'] === 'staff' ? 'selected' : '' ?>>
                                                        <?= scms_escape(ucwords(str_replace('_', ' ', $ar['name']))) ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div class="col-12 mt-3">
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" id="enqueueIdCard" name="enqueue_id_card" value="1" checked>
                                    <label class="form-check-label fw-semibold" for="enqueueIdCard">Generate &amp; Enqueue Staff ID Card</label>
                                </div>
                                <small class="text-muted">Adds card record into ID cards registry ready for print/export.</small>
                            </div>

                            <div class="col-12 mt-3">
                                <label for="approvalNotes" class="form-label fw-semibold">Administrative Remarks (Audit Memo)</label>
                                <textarea class="form-control" id="approvalNotes" name="approval_notes" rows="2" placeholder="Optional approval remark..."></textarea>
                            </div>
                        </div>
                    </div>

                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-success">
                            <i class="fa-solid fa-check me-1"></i> Confirm &amp; Finalize Onboarding
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Request Info Modal -->
    <div class="modal fade reg-modal" id="requestInfoModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form method="post" action="review_staff_registration.php?id=<?= (int) $registration['id'] ?>">
                    <input type="hidden" name="csrf_token" value="<?= scms_escape($csrfToken) ?>">
                    <input type="hidden" name="action" value="request_info">

                    <div class="modal-header">
                        <h5 class="modal-title">
                            <i class="fa-solid fa-pen-to-square text-primary me-2"></i> Request Changes / Additional Info
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>

                    <div class="modal-body">
                        <p class="small text-muted mb-3">
                            Check all applicable items that require correction by <strong><?= scms_escape($fullName) ?></strong>:
                        </p>

                        <div class="mb-3 d-flex flex-column gap-2 p-3 bg-light rounded border">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="deficiency_items[]" value="Profile photo does not meet standards (clear plain background required)" id="chkPhoto">
                                <label class="form-check-label small" for="chkPhoto">Profile photo does not meet ID card standards</label>
                            </div>
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="deficiency_items[]" value="National ID copy is illegible or expired" id="chkId">
                                <label class="form-check-label small" for="chkId">National ID document illegible or expired</label>
                            </div>
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="deficiency_items[]" value="Academic certificates required for designated role" id="chkCert">
                                <label class="form-check-label small" for="chkCert">Updated academic certificates required</label>
                            </div>
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="deficiency_items[]" value="SDMS identification code mismatch" id="chkSdms">
                                <label class="form-check-label small" for="chkSdms">SDMS identification code mismatch</label>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label for="instructionsApplicant" class="form-label fw-semibold">Specific Instructions to Applicant <span class="text-danger">*</span></label>
                            <textarea class="form-control" id="instructionsApplicant" name="instructions_to_applicant" rows="4" required
                                      placeholder="Explain clearly what the applicant needs to correct or upload..."></textarea>
                            <small class="text-muted">The applicant will see these instructions upon checking their registration tracking token.</small>
                        </div>
                    </div>

                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">
                            <i class="fa-solid fa-paper-plane me-1"></i> Send Request &amp; Flag Application
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Reject Modal -->
    <div class="modal fade reg-modal" id="rejectModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form method="post" action="review_staff_registration.php?id=<?= (int) $registration['id'] ?>">
                    <input type="hidden" name="csrf_token" value="<?= scms_escape($csrfToken) ?>">
                    <input type="hidden" name="action" value="reject">

                    <div class="modal-header">
                        <h5 class="modal-title">
                            <i class="fa-solid fa-ban text-danger me-2"></i> Reject Staff Application
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>

                    <div class="modal-body">
                        <p class="mb-3">
                            Are you sure you want to reject the application for <strong><?= scms_escape($fullName) ?></strong>?
                        </p>

                        <div class="mb-3">
                            <label for="rejectionCategory" class="form-label fw-semibold">Rejection Category</label>
                            <select class="form-select" id="rejectionCategory" name="rejection_category">
                                <option value="Ineligible for position">Ineligible for position</option>
                                <option value="Duplicate application">Duplicate application</option>
                                <option value="Falsified or invalid documentation">Falsified or invalid documentation</option>
                                <option value="Position no longer available">Position no longer available</option>
                                <option value="Failed institutional verification">Failed institutional verification</option>
                                <option value="Other">Other</option>
                            </select>
                        </div>

                        <div class="mb-3">
                            <label for="rejectionMessage" class="form-label fw-semibold">Reason / Audit Comments</label>
                            <textarea class="form-control" id="rejectionMessage" name="rejection_message" rows="3" required
                                      placeholder="Provide audit justification for this decision..."></textarea>
                        </div>
                    </div>

                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-danger">
                            <i class="fa-solid fa-ban me-1"></i> Confirm Rejection
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
