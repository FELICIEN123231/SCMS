<?php

declare(strict_types=1);

require_once __DIR__ . '/auth.php';

$user = scms_require_auth();
$isSuperAdmin = $user['role'] === 'super_admin';

if (!$isSuperAdmin && (!scms_has_permission('staff.view') || !scms_has_permission('staff.edit'))) {
    http_response_code(403);
    exit('You do not have permission to edit staff members.');
}

$staffId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
if ($staffId === false || $staffId === null || $staffId < 1) {
    http_response_code(400);
    exit('A valid staff record is required.');
}

$database = scms_database();
$tenantSchoolId = scms_current_tenant();
if (!$isSuperAdmin && $tenantSchoolId === null) {
    http_response_code(403);
    exit('Your account is not assigned to a school.');
}

if ($isSuperAdmin) {
    $schools = $database->query('SELECT id, name FROM schools ORDER BY name')->fetchAll();
} else {
    $schoolStatement = $database->prepare('SELECT id, name FROM schools WHERE id = :id LIMIT 1');
    $schoolStatement->execute(['id' => $tenantSchoolId]);
    $schools = $schoolStatement->fetchAll();
}

$schoolIds = array_map(static fn (array $school): int => (int) $school['id'], $schools);
$requestedRecordSchoolId = filter_var(
    $_POST['record_school_id'] ?? $_GET['school_id'] ?? null,
    FILTER_VALIDATE_INT
);
$recordSchoolId = $requestedRecordSchoolId !== false
    && $requestedRecordSchoolId !== null
    && in_array((int) $requestedRecordSchoolId, $schoolIds, true)
        ? (int) $requestedRecordSchoolId
        : ($schoolIds[0] ?? 0);
$requestedSchoolId = filter_var($_POST['school_id'] ?? $_GET['school_id'] ?? null, FILTER_VALIDATE_INT);
$selectedSchoolId = $requestedSchoolId !== false
    && $requestedSchoolId !== null
    && in_array((int) $requestedSchoolId, $schoolIds, true)
        ? (int) $requestedSchoolId
        : ($schoolIds[0] ?? 0);

$recordStatement = $database->prepare(
    'SELECT * FROM staff_members WHERE id = :id AND school_id = :school_id LIMIT 1'
);
$recordStatement->execute(['id' => $staffId, 'school_id' => $recordSchoolId]);
$staffRecord = $recordStatement->fetch();
if ($staffRecord === false) {
    http_response_code(404);
    exit('The staff record could not be found in the selected school.');
}

$formValues = [
    'school_id' => $selectedSchoolId,
    'first_name' => (string) $staffRecord['first_name'],
    'last_name' => (string) $staffRecord['last_name'],
    'sdms_code' => (string) $staffRecord['sdms_code'],
    'email' => (string) ($staffRecord['email'] ?? ''),
    'phone' => (string) ($staffRecord['phone'] ?? ''),
    'department' => (string) $staffRecord['department'],
    'role' => (string) $staffRecord['role'],
    'employment_type' => (string) $staffRecord['employment_type'],
    'gender' => (string) ($staffRecord['gender'] ?? 'prefer_not_to_say'),
    'status' => (string) $staffRecord['status'],
    'hire_date' => (string) ($staffRecord['hire_date'] ?? ''),
    'salary' => (string) ($staffRecord['salary'] ?? ''),
    'address' => (string) ($staffRecord['address'] ?? ''),
];
$profileImagePath = (string) ($staffRecord['profile_image_path'] ?? 'assets/images/staff-placeholder.svg');
$errors = [];
$successMessage = isset($_GET['updated']) && $_GET['updated'] === '1'
    ? 'Staff member updated successfully.'
    : '';
$allowedRoles = ['teacher', 'head_teacher', 'administrator', 'accountant', 'school_nurse', 'librarian', 'support_staff', 'other'];
$allowedEmploymentTypes = ['full_time', 'part_time', 'contract', 'temporary'];
$allowedGenders = ['male', 'female', 'other', 'prefer_not_to_say'];
$allowedStatuses = ['active', 'on_leave', 'suspended', 'inactive'];
$profileImageMime = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!scms_csrf_is_valid($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session could not be verified. Please refresh the page and try again.';
    } else {
        foreach ($formValues as $key => $value) {
            if ($key === 'school_id') {
                continue;
            }
            if (isset($_POST[$key]) && is_string($_POST[$key])) {
                $formValues[$key] = trim($_POST[$key]);
            }
        }

        $submittedSchoolId = filter_var($_POST['school_id'] ?? null, FILTER_VALIDATE_INT);
        if ($submittedSchoolId === false || $submittedSchoolId === null || !in_array((int) $submittedSchoolId, $schoolIds, true)) {
            $errors[] = 'Please select a valid school.';
        } else {
            $selectedSchoolId = (int) $submittedSchoolId;
            $formValues['school_id'] = $selectedSchoolId;
        }

        if ($formValues['first_name'] === '' || mb_strlen($formValues['first_name']) > 80) {
            $errors[] = 'Please enter a first name of 1 to 80 characters.';
        }
        if ($formValues['last_name'] === '' || mb_strlen($formValues['last_name']) > 80) {
            $errors[] = 'Please enter a last name of 1 to 80 characters.';
        }
        if ($formValues['sdms_code'] !== '' && mb_strlen($formValues['sdms_code']) > 50) {
            $errors[] = 'Please enter an employee ID of 1 to 50 characters.';
        }
        if ($formValues['department'] === '' || mb_strlen($formValues['department']) > 100) {
            $errors[] = 'Please enter a department of 1 to 100 characters.';
        }
        if (!in_array($formValues['role'], $allowedRoles, true)) {
            $errors[] = 'Please select a valid staff role.';
        }
        if (!in_array($formValues['employment_type'], $allowedEmploymentTypes, true)) {
            $errors[] = 'Please select a valid employment type.';
        }
        if (!in_array($formValues['gender'], $allowedGenders, true)) {
            $errors[] = 'Please select a valid gender option.';
        }
        if (!in_array($formValues['status'], $allowedStatuses, true)) {
            $errors[] = 'Please select a valid status.';
        }
        if ($formValues['email'] !== '' && (!filter_var($formValues['email'], FILTER_VALIDATE_EMAIL) || mb_strlen($formValues['email']) > 255)) {
            $errors[] = 'Please enter a valid email address.';
        }
        if ($formValues['phone'] !== '' && (!preg_match('/^\+?[0-9\s()\-]{7,30}$/', $formValues['phone']) || mb_strlen($formValues['phone']) > 30)) {
            $errors[] = 'Please enter a valid phone number.';
        }
        if ($formValues['hire_date'] !== '') {
            $hireDate = DateTimeImmutable::createFromFormat('!Y-m-d', $formValues['hire_date']);
            $dateErrors = DateTimeImmutable::getLastErrors();
            if ($hireDate === false
                || $hireDate->format('Y-m-d') !== $formValues['hire_date']
                || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))) {
                $errors[] = 'Please enter a valid hire date in YYYY-MM-DD format.';
            }
        }
        if ($formValues['salary'] !== ''
            && (!preg_match('/^\d+(?:\.\d{1,2})?$/', $formValues['salary']) || (float) $formValues['salary'] > 9999999999.99)) {
            $errors[] = 'Salary must be a non-negative amount with no more than two decimal places.';
        }
        if ($formValues['address'] !== '' && mb_strlen($formValues['address']) > 65535) {
            $errors[] = 'The address is too long.';
        }

        $profileImage = $_FILES['profile_image'] ?? null;
        if (is_array($profileImage)) {
            $uploadError = $profileImage['error'] ?? UPLOAD_ERR_NO_FILE;
            if ($uploadError !== UPLOAD_ERR_NO_FILE && $uploadError !== UPLOAD_ERR_OK) {
                $errors[] = $uploadError === UPLOAD_ERR_INI_SIZE || $uploadError === UPLOAD_ERR_FORM_SIZE
                    ? 'The profile image must be no larger than 5 MB.'
                    : 'The profile image could not be uploaded.';
            } elseif ($uploadError === UPLOAD_ERR_OK) {
                if (!isset($profileImage['tmp_name'], $profileImage['size'])
                    || !is_string($profileImage['tmp_name'])
                    || !is_int($profileImage['size'])
                    || $profileImage['size'] < 1
                    || $profileImage['size'] > 5 * 1024 * 1024) {
                    $errors[] = 'The profile image must be no larger than 5 MB.';
                } elseif (!is_uploaded_file($profileImage['tmp_name'])) {
                    $errors[] = 'The uploaded profile image is invalid.';
                } else {
                    $fileInfo = new finfo(FILEINFO_MIME_TYPE);
                    $profileImageMime = $fileInfo->file($profileImage['tmp_name']);
                    if (!in_array($profileImageMime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
                        $profileImageMime = null;
                        $errors[] = 'Profile images must be JPG, PNG, or WebP files.';
                    }
                }
            }
        } elseif (isset($_FILES['profile_image'])) {
            $errors[] = 'The uploaded profile image is invalid.';
        }

        if ($errors === []) {
            $newImageAbsolutePath = null;
            $updatedImagePath = $profileImagePath;
            if ($profileImageMime !== null) {
                $extensionByMime = [
                    'image/jpeg' => 'jpg',
                    'image/png' => 'png',
                    'image/webp' => 'webp',
                ];
                $uploadDirectory = __DIR__ . '/uploads/staff-profiles';
                if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0755, true) && !is_dir($uploadDirectory)) {
                    $errors[] = 'The profile image upload folder could not be created.';
                } else {
                    $fileName = bin2hex(random_bytes(16)) . '.' . $extensionByMime[$profileImageMime];
                    $newImageAbsolutePath = $uploadDirectory . '/' . $fileName;
                    if (!move_uploaded_file($profileImage['tmp_name'], $newImageAbsolutePath)) {
                        $newImageAbsolutePath = null;
                        $errors[] = 'The profile image could not be saved.';
                    } else {
                        $updatedImagePath = 'uploads/staff-profiles/' . $fileName;
                    }
                }
            }

            if ($errors === []) {
                try {
                    $updateStatement = $database->prepare(
                        'UPDATE staff_members SET
                            school_id = :school_id,
                            first_name = :first_name,
                            last_name = :last_name,
                            sdms_code = :sdms_code,
                            profile_image_path = :profile_image_path,
                            email = :email,
                            phone = :phone,
                            department = :department,
                            role = :role,
                            employment_type = :employment_type,
                            gender = :gender,
                            status = :status,
                            hire_date = :hire_date,
                            salary = :salary,
                            address = :address,
                            updated_at = CURRENT_TIMESTAMP
                         WHERE id = :id AND school_id = :original_school_id'
                    );
                    $updateStatement->execute([
                        'school_id' => $selectedSchoolId,
                        'first_name' => $formValues['first_name'],
                        'last_name' => $formValues['last_name'],
                        'sdms_code' => $formValues['sdms_code'] !== '' ? strtoupper($formValues['sdms_code']) : null,
                        'profile_image_path' => $updatedImagePath,
                        'email' => $formValues['email'] !== '' ? strtolower($formValues['email']) : null,
                        'phone' => $formValues['phone'] !== '' ? $formValues['phone'] : null,
                        'department' => $formValues['department'],
                        'role' => $formValues['role'],
                        'employment_type' => $formValues['employment_type'],
                        'gender' => $formValues['gender'],
                        'status' => $formValues['status'],
                        'hire_date' => $formValues['hire_date'] !== '' ? $formValues['hire_date'] : null,
                        'salary' => $formValues['salary'] !== '' ? (float) $formValues['salary'] : null,
                        'address' => $formValues['address'] !== '' ? $formValues['address'] : null,
                        'id' => $staffId,
                        'original_school_id' => (int) $staffRecord['school_id'],
                    ]);

                    $verifyStatement = $database->prepare(
                        'SELECT id FROM staff_members WHERE id = :id AND school_id = :school_id LIMIT 1'
                    );
                    $verifyStatement->execute(['id' => $staffId, 'school_id' => $selectedSchoolId]);
                    if ($verifyStatement->fetchColumn() === false) {
                        if ($newImageAbsolutePath !== null && is_file($newImageAbsolutePath)) {
                            unlink($newImageAbsolutePath);
                        }
                        http_response_code(409);
                        $errors[] = 'The staff record changed while you were editing it. Reload the page and try again.';
                    } else {
                        scms_audit_log('staff_updated', 'staff_member', (int) $staffId, [
                            'school_id' => $selectedSchoolId,
                            'previous_school_id' => (int) $staffRecord['school_id'],
                            'sdms_code' => $formValues['sdms_code'] !== '' ? strtoupper($formValues['sdms_code']) : null,
                        ]);

                        if ($newImageAbsolutePath !== null
                            && str_starts_with($profileImagePath, 'uploads/staff-profiles/')) {
                            $oldImageAbsolutePath = __DIR__ . '/' . $profileImagePath;
                            $uploadRoot = realpath(__DIR__ . '/uploads/staff-profiles');
                            $oldImageDirectory = realpath(dirname($oldImageAbsolutePath));
                            if ($uploadRoot !== false
                                && $oldImageDirectory === $uploadRoot
                                && is_file($oldImageAbsolutePath)) {
                                unlink($oldImageAbsolutePath);
                            }
                        }

                        header('Location: edit_staff.php?id=' . (int) $staffId
                            . '&school_id=' . $selectedSchoolId . '&updated=1');
                        exit;
                    }
                } catch (PDOException $exception) {
                    if ($newImageAbsolutePath !== null && is_file($newImageAbsolutePath)) {
                        unlink($newImageAbsolutePath);
                    }
                    error_log('SCMS edit staff error: ' . $exception->getMessage());
                    if ((string) $exception->getCode() === '23000') {
                        $errors[] = 'That employee ID is already used by a staff member at this school.';
                    } else {
                        http_response_code(503);
                        $errors[] = 'The staff member could not be updated right now. Please try again later.';
                    }
                }
            }
        }
    }
}

$csrfToken = scms_csrf_token();
$initials = strtoupper(substr($user['first_name'], 0, 1) . substr($user['last_name'], 0, 1));
$selectedSchoolName = '';
foreach ($schools as $school) {
    if ((int) $school['id'] === $selectedSchoolId) {
        $selectedSchoolName = (string) $school['name'];
        break;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit Staff Member </title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="stylesheet" href="assets/css/staff_management.css">
</head>
<body class="staff-add-page">
    <?php include __DIR__ . '/sidebar.php'; ?>
    <div class="page-shell">
        <main class="content">
            <header class="topbar">
                <div class="search-box" role="search">
                    <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                    <input type="search" aria-label="Search" placeholder="Search schools, users, or anything..." disabled>
                    <i class="fa-solid fa-magnifying-glass search-submit" aria-hidden="true"></i>
                </div>
                <div class="topbar-actions">
                    <button class="notification" type="button" aria-label="Notifications">
                        <i class="fa-regular fa-bell" aria-hidden="true"></i>
                    </button>
                    <div class="user-pill">
                        <span class="avatar" aria-hidden="true"><?= scms_escape($initials) ?></span>
                        <div>
                            <strong><?= scms_escape($user['first_name'] . ' ' . $user['last_name']) ?></strong>
                            <small><?= scms_escape(ucfirst(str_replace('_', ' ', $user['role']))) ?></small>
                        </div>
                        <i class="fa-solid fa-chevron-down user-chevron" aria-hidden="true"></i>
                    </div>
                </div>
            </header>

            <div class="breadcrumb" aria-label="Breadcrumb">
                <i class="fa-solid fa-house" aria-hidden="true"></i>
                <span>/</span>
                <a href="staff_management.php?school_id=<?= (int) $selectedSchoolId ?>">Staff</a>
                <span>/</span>
                <span class="current">Edit Staff Member</span>
            </div>

            <div class="page-header">
                <h1><i class="fa-solid fa-user-pen" aria-hidden="true"></i> Edit Staff Member</h1>
                <p>Update staff information and save your changes.</p>
            </div>

            <?php if ($successMessage !== ''): ?>
                <div class="notice success" role="status"><?= scms_escape($successMessage) ?></div>
            <?php endif; ?>
            <?php if ($errors !== []): ?>
                <div class="notice error" role="alert">
                    <ul>
                        <?php foreach ($errors as $error): ?>
                            <li><?= scms_escape($error) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <div class="staff-add-layout">
                <form id="staff-add-form" method="post" action="edit_staff.php?id=<?= (int) $staffId ?>&amp;school_id=<?= (int) $selectedSchoolId ?>" class="staff-add-form" enctype="multipart/form-data">
                    <input type="hidden" name="csrf_token" value="<?= scms_escape($csrfToken) ?>">
                    <input type="hidden" name="record_school_id" value="<?= (int) $recordSchoolId ?>">

                    <section class="add-card" aria-labelledby="personal-info-title">
                        <h2 class="add-card-title" id="personal-info-title">
                            <i class="fa-solid fa-user" aria-hidden="true"></i> Personal Information
                        </h2>
                        <div class="add-fields">
                            <div class="add-field">
                                <label for="first_name">First Name <span class="required">*</span></label>
                                <input id="first_name" name="first_name" type="text" maxlength="80" value="<?= scms_escape($formValues['first_name']) ?>" required autocomplete="given-name">
                            </div>
                            <div class="add-field">
                                <label for="last_name">Last Name <span class="required">*</span></label>
                                <input id="last_name" name="last_name" type="text" maxlength="80" value="<?= scms_escape($formValues['last_name']) ?>" required autocomplete="family-name">
                            </div>
                            <div class="add-field">
                                <label for="sdms_code">Employee ID <span class="required">*</span></label>
                                <input id="sdms_code" name="sdms_code" type="text" maxlength="50" value="<?= scms_escape($formValues['sdms_code']) ?>" required autocomplete="off">
                                <small>Unique staff identification code.</small>
                            </div>
                            <div class="add-field">
                                <span class="add-field-label">Gender <span class="required">*</span></span>
                                <div class="gender-options" role="group" aria-label="Gender">
                                    <label><input type="radio" name="gender" value="male" <?= $formValues['gender'] === 'male' ? 'checked' : '' ?>> Male</label>
                                    <label><input type="radio" name="gender" value="female" <?= $formValues['gender'] === 'female' ? 'checked' : '' ?>> Female</label>
                                    <label><input type="radio" name="gender" value="other" <?= $formValues['gender'] === 'other' ? 'checked' : '' ?>> Other</label>
                                    <label><input type="radio" name="gender" value="prefer_not_to_say" <?= $formValues['gender'] === 'prefer_not_to_say' ? 'checked' : '' ?>> Prefer not to say</label>
                                </div>
                            </div>
                        </div>
                    </section>

                    <section class="add-card" aria-labelledby="contact-info-title">
                        <h2 class="add-card-title" id="contact-info-title">
                            <i class="fa-solid fa-phone" aria-hidden="true"></i> Contact Information
                        </h2>
                        <div class="add-fields">
                            <div class="add-field">
                                <label for="phone">Phone</label>
                                <input id="phone" name="phone" type="tel" maxlength="30" value="<?= scms_escape($formValues['phone']) ?>" autocomplete="tel">
                                <small>Include country code (e.g., +250).</small>
                            </div>
                            <div class="add-field">
                                <label for="email">Email</label>
                                <input id="email" name="email" type="email" maxlength="255" value="<?= scms_escape($formValues['email']) ?>" autocomplete="email">
                                <small>Official school email address.</small>
                            </div>
                            <div class="add-field add-field-wide">
                                <label for="address">Address</label>
                                <textarea id="address" name="address" maxlength="65535"><?= scms_escape($formValues['address']) ?></textarea>
                            </div>
                        </div>
                    </section>

                    <section class="add-card" aria-labelledby="employment-info-title">
                        <h2 class="add-card-title" id="employment-info-title">
                            <i class="fa-solid fa-briefcase" aria-hidden="true"></i> Employment Details
                        </h2>
                        <div class="add-fields">
                            <div class="add-field">
                                <label for="department">Department <span class="required">*</span></label>
                                <input id="department" name="department" type="text" maxlength="100" value="<?= scms_escape($formValues['department']) ?>" required>
                            </div>
                            <div class="add-field">
                                <label for="role">Role <span class="required">*</span></label>
                                <select id="role" name="role" required>
                                    <option value="teacher" <?= $formValues['role'] === 'teacher' ? 'selected' : '' ?>>Teacher</option>
                                    <option value="head_teacher" <?= $formValues['role'] === 'head_teacher' ? 'selected' : '' ?>>Head teacher</option>
                                    <option value="administrator" <?= $formValues['role'] === 'administrator' ? 'selected' : '' ?>>Administrator</option>
                                    <option value="accountant" <?= $formValues['role'] === 'accountant' ? 'selected' : '' ?>>Accountant</option>
                                    <option value="school_nurse" <?= $formValues['role'] === 'school_nurse' ? 'selected' : '' ?>>School nurse</option>
                                    <option value="librarian" <?= $formValues['role'] === 'librarian' ? 'selected' : '' ?>>Librarian</option>
                                    <option value="support_staff" <?= $formValues['role'] === 'support_staff' ? 'selected' : '' ?>>Support staff</option>
                                    <option value="other" <?= $formValues['role'] === 'other' ? 'selected' : '' ?>>Other</option>
                                </select>
                            </div>
                            <div class="add-field">
                                <label for="school_id">School <span class="required">*</span></label>
                                <select id="school_id" name="school_id" required>
                                    <?php foreach ($schools as $school): ?>
                                        <option value="<?= (int) $school['id'] ?>" <?= (int) $school['id'] === $selectedSchoolId ? 'selected' : '' ?>>
                                            <?= scms_escape($school['name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="add-field">
                                <label for="employment_type">Employment Type</label>
                                <select id="employment_type" name="employment_type">
                                    <option value="full_time" <?= $formValues['employment_type'] === 'full_time' ? 'selected' : '' ?>>Full-time</option>
                                    <option value="part_time" <?= $formValues['employment_type'] === 'part_time' ? 'selected' : '' ?>>Part-time</option>
                                    <option value="contract" <?= $formValues['employment_type'] === 'contract' ? 'selected' : '' ?>>Contract</option>
                                    <option value="temporary" <?= $formValues['employment_type'] === 'temporary' ? 'selected' : '' ?>>Temporary</option>
                                </select>
                            </div>
                        </div>
                    </section>

                    <section class="add-card" aria-labelledby="staff-status-title">
                        <h2 class="add-card-title" id="staff-status-title">
                            <i class="fa-solid fa-id-badge" aria-hidden="true"></i> Staff Status
                        </h2>
                        <div class="add-fields add-fields-three">
                            <div class="add-field">
                                <label for="status">Status <span class="required">*</span></label>
                                <select id="status" name="status" required>
                                    <option value="active" <?= $formValues['status'] === 'active' ? 'selected' : '' ?>>Active</option>
                                    <option value="on_leave" <?= $formValues['status'] === 'on_leave' ? 'selected' : '' ?>>On leave</option>
                                    <option value="suspended" <?= $formValues['status'] === 'suspended' ? 'selected' : '' ?>>Suspended</option>
                                    <option value="inactive" <?= $formValues['status'] === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                                </select>
                            </div>
                            <div class="add-field">
                                <label for="hire_date">Hire Date</label>
                                <input id="hire_date" name="hire_date" type="date" value="<?= scms_escape($formValues['hire_date']) ?>">
                            </div>
                            <div class="add-field">
                                <label for="salary">Salary</label>
                                <input id="salary" name="salary" type="number" min="0" max="9999999999.99" step="0.01" value="<?= scms_escape($formValues['salary']) ?>">
                            </div>
                        </div>
                    </section>

                    <div class="add-actions">
                        <a class="add-button add-button-secondary" href="staff_management.php?school_id=<?= (int) $selectedSchoolId ?>">
                            <i class="fa-solid fa-xmark" aria-hidden="true"></i> Cancel
                        </a>
                        <button class="add-button add-button-primary" type="submit">
                            <i class="fa-solid fa-floppy-disk" aria-hidden="true"></i> Save Changes
                        </button>
                    </div>
                </form>

                <aside class="staff-add-aside">
                    <section class="add-card photo-card" aria-labelledby="profile-photo-title">
                        <h2 class="add-card-title" id="profile-photo-title">
                            <i class="fa-solid fa-image" aria-hidden="true"></i> Profile Photo
                        </h2>
                        <label class="photo-upload" for="profile_image">
                            <span class="photo-upload-icon"><i class="fa-solid fa-user" aria-hidden="true"></i></span>
                            <strong>Click to change photo</strong>
                            <small>PNG, JPG or WebP (Max 5MB)</small>
                            <small>Recommended size: 400 × 400 px</small>
                        </label>
                        <input class="photo-input" id="profile_image" name="profile_image" type="file" accept="image/jpeg,image/png,image/webp" form="staff-add-form">
                        <div class="photo-preview">
                            <img src="<?= scms_escape($profileImagePath) ?>" alt="" id="profile-image-preview" onerror="this.onerror=null;this.src='assets/images/staff-placeholder.svg';">
                            <div><strong>Current Photo</strong><small id="profile-image-name"><?= scms_escape(basename($profileImagePath)) ?></small></div>
                        </div>
                    </section>

                    <section class="add-card summary-card" aria-labelledby="staff-summary-title">
                        <h2 class="add-card-title" id="staff-summary-title">
                            <i class="fa-solid fa-clipboard-list" aria-hidden="true"></i> Staff Summary
                        </h2>
                        <dl class="staff-summary-list">
                            <div><dt><i class="fa-solid fa-user" aria-hidden="true"></i> Name</dt><dd id="summary-name"><?= scms_escape(trim($formValues['first_name'] . ' ' . $formValues['last_name'])) ?></dd></div>
                            <div><dt><i class="fa-solid fa-id-card" aria-hidden="true"></i> Employee ID</dt><dd id="summary-id"><?= scms_escape($formValues['sdms_code']) ?></dd></div>
                            <div><dt><i class="fa-solid fa-briefcase" aria-hidden="true"></i> Department</dt><dd id="summary-department"><?= scms_escape($formValues['department']) ?></dd></div>
                            <div><dt><i class="fa-solid fa-user-tie" aria-hidden="true"></i> Role</dt><dd id="summary-role"><?= scms_escape(ucfirst(str_replace('_', ' ', $formValues['role']))) ?></dd></div>
                            <div><dt><i class="fa-solid fa-school" aria-hidden="true"></i> School</dt><dd id="summary-school"><?= scms_escape($selectedSchoolName) ?></dd></div>
                            <div><dt><i class="fa-solid fa-circle-check" aria-hidden="true"></i> Status</dt><dd><span class="status-pill" id="summary-status"><?= scms_escape(ucfirst(str_replace('_', ' ', $formValues['status']))) ?></span></dd></div>
                        </dl>
                        <div class="add-tip">
                            <strong><i class="fa-solid fa-shield-halved" aria-hidden="true"></i> Important</strong>
                            <p>Changes are saved to the staff record. The employee ID must remain unique within its school.</p>
                        </div>
                    </section>
                </aside>
            </div>
        </main>
    </div>
    <script>
        (function() {
            var form = document.querySelector('.staff-add-form');
            var photoInput = document.getElementById('profile_image');
            var photoPreview = document.getElementById('profile-image-preview');
            var photoName = document.getElementById('profile-image-name');
            if (!form) {
                return;
            }

            var fields = [
                ['first_name', 'summary-name', function() {
                    return (document.getElementById('first_name').value.trim() + ' '
                        + document.getElementById('last_name').value.trim()).trim() || '—';
                }],
                ['sdms_code', 'summary-id'],
                ['department', 'summary-department'],
                ['role', 'summary-role'],
                ['school_id', 'summary-school'],
                ['status', 'summary-status']
            ];
            fields.forEach(function(field) {
                var input = document.getElementById(field[0]);
                var output = document.getElementById(field[1]);
                var update = function() {
                    var value = field[2]
                        ? field[2]()
                        : (input.options ? input.options[input.selectedIndex].text : input.value.trim());
                    output.textContent = value || '—';
                };
                input.addEventListener('input', update);
                input.addEventListener('change', update);
                if (field[0] === 'first_name') {
                    document.getElementById('last_name').addEventListener('input', update);
                }
            });

            photoInput.addEventListener('change', function() {
                var file = photoInput.files && photoInput.files[0];
                if (file) {
                    photoName.textContent = file.name;
                    photoPreview.src = URL.createObjectURL(file);
                }
            });
        })();
    </script>
</body>
</html>
