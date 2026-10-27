<?php

declare(strict_types=1);

require_once __DIR__ . '/auth.php';

$user = scms_require_auth();
$isSuperAdmin = $user['role'] === 'super_admin';

if (!$isSuperAdmin && !scms_has_permission('staff.create')) {
    http_response_code(403);
    exit('You do not have permission to add staff members.');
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
$requestedSchoolId = filter_var($_POST['school_id'] ?? $_GET['school_id'] ?? null, FILTER_VALIDATE_INT);
$selectedSchoolId = $requestedSchoolId !== false && $requestedSchoolId !== null && in_array((int) $requestedSchoolId, $schoolIds, true)
    ? (int) $requestedSchoolId
    : ($schoolIds[0] ?? 0);

$formValues = [
    'school_id' => $selectedSchoolId,
    'first_name' => '',
    'last_name' => '',
    'sdms_code' => '',
    'email' => '',
    'phone' => '',
    'department' => '',
    'role' => 'teacher',
    'employment_type' => 'full_time',
    'gender' => 'prefer_not_to_say',
    'status' => 'active',
    'hire_date' => '',
    'salary' => '',
    'address' => '',
];

$errors = $schools === [] ? ['Create a school before adding staff members.'] : [];
$successMessage = isset($_GET['created']) && $_GET['created'] === '1'
    ? 'Staff member added successfully.'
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
            $errors[] = 'SDMS code must be 50 characters or fewer.';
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
        if ($formValues['salary'] !== '' && (!is_numeric($formValues['salary']) || (float) $formValues['salary'] < 0)) {
            $errors[] = 'Salary must be a non-negative number.';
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
            $profileImagePath = 'assets/images/staff-placeholder.svg';
            $profileImageAbsolutePath = null;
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
                    $profileImageAbsolutePath = $uploadDirectory . '/' . $fileName;
                    if (!move_uploaded_file($profileImage['tmp_name'], $profileImageAbsolutePath)) {
                        $profileImageAbsolutePath = null;
                        $errors[] = 'The profile image could not be saved.';
                    } else {
                        $profileImagePath = 'uploads/staff-profiles/' . $fileName;
                    }
                }
            }
        }

        if ($errors === []) {
            try {
                $statement = $database->prepare(
                    'INSERT INTO staff_members (
                        school_id, first_name, last_name, profile_image_path, sdms_code, email, phone,
                        department, role, employment_type, gender, status, hire_date, salary, address
                    ) VALUES (
                        :school_id, :first_name, :last_name, :profile_image_path, :sdms_code, :email, :phone,
                        :department, :role, :employment_type, :gender, :status, :hire_date, :salary, :address
                    )'
                );
                $statement->execute([
                    'school_id' => $selectedSchoolId,
                    'first_name' => $formValues['first_name'],
                    'last_name' => $formValues['last_name'],
                    'profile_image_path' => $profileImagePath,
                    'sdms_code' => $formValues['sdms_code'] !== '' ? strtoupper($formValues['sdms_code']) : null,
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
                ]);

                $staffId = (int) $database->lastInsertId();
                scms_audit_log('staff_created', 'staff_member', $staffId, [
                    'school_id' => $selectedSchoolId,
                    'sdms_code' => $formValues['sdms_code'] !== '' ? strtoupper($formValues['sdms_code']) : null,
                ]);

                header('Location: add_staff.php?created=1&school_id=' . $selectedSchoolId);
                exit;
            } catch (PDOException $exception) {
                if ($profileImageAbsolutePath !== null && is_file($profileImageAbsolutePath)) {
                    unlink($profileImageAbsolutePath);
                }
                error_log('SCMS add staff error: ' . $exception->getMessage());
                if ((string) $exception->getCode() === '23000') {
                    $errors[] = 'That SDMS code is already used by a staff member at this school.';
                } else {
                    http_response_code(503);
                    $errors[] = 'The staff member could not be added right now. Please try again later.';
                }
            }
        }
    }
}

$csrfToken = scms_csrf_token();
$initials = strtoupper(substr($user['first_name'], 0, 1) . substr($user['last_name'], 0, 1));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Add Staff | SCMS</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --bg: #f5f8ff;
            --card: #ffffff;
            --card-alt: #f7faff;
            --line: #dde8f5;
            --primary: #1d6df2;
            --primary-dark: #114fb3;
            --primary-soft: rgba(29, 109, 242, 0.1);
            --text: #112b4f;
            --muted: #657ea8;
            --success: #1c9d63;
            --success-bg: #eafaf2;
            --danger: #d84f65;
            --danger-bg: #fff1f3;
            --shadow: 0 18px 38px rgba(17, 43, 79, 0.08);
        }

        * { box-sizing: border-box; }
        html, body {
            margin: 0;
            min-height: 100%;
            font-family: "Inter", "Segoe UI", Arial, sans-serif;
            background: var(--bg);
            color: var(--text);
        }
        a, button, input, select, textarea { font: inherit; }
        .page-shell { display: flex; min-height: 100vh; }
        .sidebar {
            width: 240px;
            flex: 0 0 240px;
            background: linear-gradient(180deg, #0b2f57 0%, #0d243d 100%);
            color: #edf4ff;
            padding: 16px 12px 18px;
            display: flex;
            flex-direction: column;
        }
        .brand {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 8px 12px 18px;
            color: #fff;
            text-decoration: none;
        }
        .brand-mark {
            width: 34px;
            height: 34px;
            border-radius: 10px;
            display: grid;
            place-items: center;
            background: rgba(255,255,255,0.08);
            font-weight: 800;
        }
        .brand-copy { display: flex; flex-direction: column; line-height: 1.1; }
        .brand-copy strong { font-size: 14px; letter-spacing: -0.02em; }
        .brand-copy small { color: rgba(236,244,255,0.72); font-size: 10px; }
        .nav { display: flex; flex-direction: column; gap: 8px; margin-top: 6px; }
        .nav-item {
            display: flex;
            align-items: center;
            gap: 10px;
            min-height: 42px;
            padding: 0 12px;
            border-radius: 10px;
            color: rgba(236,244,255,0.9);
            text-decoration: none;
            font-size: 12px;
            font-weight: 500;
        }
        .nav-item.active { background: linear-gradient(90deg, rgba(29,109,242,0.95), rgba(17,92,194,0.9)); }
        .nav-item .icon { width: 18px; text-align: center; }
        .sidebar-spacer { flex: 1; }
        .content { flex: 1; min-width: 0; padding: 22px 26px 32px; }
        .topbar {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: 18px;
            min-height: 42px;
            margin-bottom: 22px;
        }
        .user-pill {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 6px 10px 6px 6px;
            border: 1px solid var(--line);
            border-radius: 999px;
            background: rgba(255,255,255,0.8);
        }
        .avatar {
            width: 32px;
            height: 32px;
            border-radius: 50%;
            display: grid;
            place-items: center;
            background: linear-gradient(135deg, #1f7cf3, #0e4ca9);
            color: #fff;
            font-size: 11px;
            font-weight: 700;
        }
        .user-pill strong, .user-pill small { display: block; }
        .user-pill strong { font-size: 12px; }
        .user-pill small { color: var(--muted); font-size: 10px; }
        .breadcrumb {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 8px;
            margin-bottom: 8px;
            color: var(--muted);
            font-size: 12px;
        }
        .breadcrumb .current { color: var(--text); font-weight: 600; }
        .page-header { margin-bottom: 18px; }
        .page-header h1 { margin: 0; font-size: clamp(28px, 2vw, 38px); letter-spacing: -0.05em; }
        .page-header p { margin: 8px 0 0; color: var(--muted); font-size: 13px; line-height: 1.55; }
        .form-card {
            max-width: 980px;
            background: var(--card);
            border: 1px solid var(--line);
            border-radius: 16px;
            box-shadow: var(--shadow);
            overflow: hidden;
        }
        .card-header {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 18px;
            border-bottom: 1px solid var(--line);
            background: var(--card);
        }
        .card-icon {
            width: 30px;
            height: 30px;
            border-radius: 9px;
            display: grid;
            place-items: center;
            background: var(--primary-soft);
            color: var(--primary);
        }
        .card-header h2 { margin: 0; font-size: 15px; }
        .card-header p { margin: 4px 0 0; color: var(--muted); font-size: 11px; }
        .form-body { padding: 20px; }
        .notice {
            margin: 0 20px 16px;
            padding: 12px 14px;
            border-radius: 10px;
            font-size: 12px;
            font-weight: 600;
        }
        .notice.success { color: var(--success); background: var(--success-bg); border: 1px solid rgba(28,157,99,0.22); }
        .notice.error { color: var(--danger); background: var(--danger-bg); border: 1px solid rgba(216,79,101,0.18); }
        .notice ul { margin: 0; padding-left: 18px; }
        .notice li + li { margin-top: 5px; }
        .form-section + .form-section { margin-top: 24px; }
        .section-title {
            margin: 0 0 14px;
            padding-bottom: 9px;
            border-bottom: 1px solid var(--line);
            color: var(--text);
            font-size: 13px;
            font-weight: 700;
        }
        .form-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; }
        .field { display: flex; flex-direction: column; gap: 6px; min-width: 0; }
        .field.full { grid-column: 1 / -1; }
        .field label { color: var(--text); font-size: 12px; font-weight: 700; }
        .required { color: var(--danger); }
        .field input, .field select, .field textarea {
            width: 100%;
            min-height: 40px;
            padding: 9px 10px;
            border: 1px solid var(--line);
            border-radius: 9px;
            background: #fff;
            color: var(--text);
            outline: none;
            font-size: 12px;
        }
        .field textarea { min-height: 88px; resize: vertical; }
        .field input:focus, .field select:focus, .field textarea:focus {
            border-color: rgba(29,109,242,0.7);
            box-shadow: 0 0 0 3px rgba(29,109,242,0.12);
        }
        .field small { color: var(--muted); font-size: 10px; line-height: 1.4; }
        .form-actions {
            display: flex;
            justify-content: flex-end;
            flex-wrap: wrap;
            gap: 10px;
            padding-top: 16px;
            margin-top: 22px;
            border-top: 1px solid var(--line);
        }
        .button, .ghost-button {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 38px;
            padding: 0 16px;
            border-radius: 9px;
            text-decoration: none;
            font-size: 12px;
            font-weight: 700;
            cursor: pointer;
        }
        .button {
            border: 1px solid transparent;
            background: linear-gradient(135deg, var(--primary), var(--primary-dark));
            color: #fff;
            box-shadow: 0 12px 20px rgba(29,109,242,0.16);
        }
        .ghost-button { border: 1px solid var(--line); background: #fff; color: var(--text); }
        @media (max-width: 760px) {
            .page-shell { display: block; }
            .sidebar { width: 100%; padding: 12px; }
            .nav { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 6px; }
            .nav-item { min-width: 0; padding: 0 10px; }
            .content { padding: 16px clamp(12px, 3vw, 20px) 28px; }
            .topbar { justify-content: flex-start; margin-bottom: 16px; }
            .form-grid { grid-template-columns: 1fr; }
            .field.full { grid-column: auto; }
            .form-body { padding: 16px; }
        }
        @media (max-width: 440px) {
            .user-pill > div { display: none; }
            .form-actions { display: grid; grid-template-columns: 1fr; }
            .form-actions > * { width: 100%; }
        }
    </style>
</head>
<body>
    <?php include __DIR__ . '/sidebar.php'; ?>
    <div class="page-shell">

        <main class="content">
            <header class="topbar">
                <div class="user-pill">
                    <span class="avatar" aria-hidden="true"><?= scms_escape($initials) ?></span>
                    <div>
                        <strong><?= scms_escape($user['first_name'] . ' ' . $user['last_name']) ?></strong>
                        <small><?= scms_escape(ucfirst(str_replace('_', ' ', $user['role']))) ?></small>
                    </div>
                </div>
            </header>

            <div class="page-header">
                <div class="breadcrumb" aria-label="Breadcrumb">
                    <span>Home</span><span>/</span><a href="staff_management.php?school_id=<?= (int) $selectedSchoolId ?>" style="color:inherit;text-decoration:none;">Staff</a><span>/</span><span class="current">Add staff</span>
                </div>
                <h1>Add staff member</h1>
                <p>Register a staff member and assign their role, department, and school information.</p>
            </div>

            <section class="form-card" aria-labelledby="staff-form-title">
                <div class="card-header">
                    <span class="card-icon" aria-hidden="true">＋</span>
                    <div>
                        <h2 id="staff-form-title">Staff details</h2>
                        <p>Fields marked <span class="required">*</span> are required.</p>
                    </div>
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

                <form method="post" action="add_staff.php" class="form-body" enctype="multipart/form-data">
                    <input type="hidden" name="csrf_token" value="<?= scms_escape($csrfToken) ?>">

                    <section class="form-section" aria-labelledby="employment-details">
                        <h3 class="section-title" id="employment-details">Employment details</h3>
                        <div class="form-grid">
                            <div class="field full">
                                <label for="profile_image">Profile image</label>
                                <input id="profile_image" name="profile_image" type="file" accept="image/jpeg,image/png,image/webp">
                                <small>Optional. JPG, PNG, or WebP, up to 5 MB. A default avatar is used if no image is selected.</small>
                            </div>
                            <div class="field">
                                <label for="school_id">School <span class="required">*</span></label>
                                <select id="school_id" name="school_id" required <?= $schools === [] ? 'disabled' : '' ?>>
                                    <?php foreach ($schools as $school): ?>
                                        <option value="<?= (int) $school['id'] ?>" <?= (int) $school['id'] === $selectedSchoolId ? 'selected' : '' ?>>
                                            <?= scms_escape($school['name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="field">
                                <label for="sdms_code">SDMS Code</label>
                                <input id="sdms_code" name="sdms_code" type="text" maxlength="50" value="<?= scms_escape($formValues['sdms_code']) ?>" required autocomplete="off">
                            </div>
                            <div class="field">
                                <label for="department">Department <span class="required">*</span></label>
                                <input id="department" name="department" type="text" maxlength="100" value="<?= scms_escape($formValues['department']) ?>" required>
                            </div>
                            <div class="field">
                                <label for="role">Staff role <span class="required">*</span></label>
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
                            <div class="field">
                                <label for="employment_type">Employment type</label>
                                <select id="employment_type" name="employment_type">
                                    <option value="full_time" <?= $formValues['employment_type'] === 'full_time' ? 'selected' : '' ?>>Full-time</option>
                                    <option value="part_time" <?= $formValues['employment_type'] === 'part_time' ? 'selected' : '' ?>>Part-time</option>
                                    <option value="contract" <?= $formValues['employment_type'] === 'contract' ? 'selected' : '' ?>>Contract</option>
                                    <option value="temporary" <?= $formValues['employment_type'] === 'temporary' ? 'selected' : '' ?>>Temporary</option>
                                </select>
                            </div>
                            <div class="field">
                                <label for="status">Status</label>
                                <select id="status" name="status">
                                    <option value="active" <?= $formValues['status'] === 'active' ? 'selected' : '' ?>>Active</option>
                                    <option value="on_leave" <?= $formValues['status'] === 'on_leave' ? 'selected' : '' ?>>On leave</option>
                                    <option value="suspended" <?= $formValues['status'] === 'suspended' ? 'selected' : '' ?>>Suspended</option>
                                    <option value="inactive" <?= $formValues['status'] === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                                </select>
                            </div>
                            <div class="field">
                                <label for="hire_date">Hire date</label>
                                <input id="hire_date" name="hire_date" type="date" max="2026-10-27" value="<?= scms_escape($formValues['hire_date']) ?>">
                            </div>
                            <div class="field">
                                <label for="salary">Salary</label>
                                <input id="salary" name="salary" type="number" min="0" step="0.01" value="<?= scms_escape($formValues['salary']) ?>">
                            </div>
                        </div>
                    </section>

                    <section class="form-section" aria-labelledby="personal-details">
                        <h3 class="section-title" id="personal-details">Personal information</h3>
                        <div class="form-grid">
                            <div class="field">
                                <label for="first_name">First name <span class="required">*</span></label>
                                <input id="first_name" name="first_name" type="text" maxlength="80" value="<?= scms_escape($formValues['first_name']) ?>" required autocomplete="given-name">
                            </div>
                            <div class="field">
                                <label for="last_name">Last name <span class="required">*</span></label>
                                <input id="last_name" name="last_name" type="text" maxlength="80" value="<?= scms_escape($formValues['last_name']) ?>" required autocomplete="family-name">
                            </div>
                            <div class="field">
                                <label for="email">Email address</label>
                                <input id="email" name="email" type="email" maxlength="255" value="<?= scms_escape($formValues['email']) ?>" autocomplete="email">
                            </div>
                            <div class="field">
                                <label for="phone">Phone number</label>
                                <input id="phone" name="phone" type="tel" maxlength="30" value="<?= scms_escape($formValues['phone']) ?>" autocomplete="tel">
                            </div>
                            <div class="field">
                                <label for="gender">Gender</label>
                                <select id="gender" name="gender">
                                    <option value="prefer_not_to_say" <?= $formValues['gender'] === 'prefer_not_to_say' ? 'selected' : '' ?>>Prefer not to say</option>
                                    <option value="female" <?= $formValues['gender'] === 'female' ? 'selected' : '' ?>>Female</option>
                                    <option value="male" <?= $formValues['gender'] === 'male' ? 'selected' : '' ?>>Male</option>
                                    <option value="other" <?= $formValues['gender'] === 'other' ? 'selected' : '' ?>>Other</option>
                                </select>
                            </div>
                            <div class="field full">
                                <label for="address">Address</label>
                                <textarea id="address" name="address" maxlength="65535"><?= scms_escape($formValues['address']) ?></textarea>
                            </div>
                        </div>
                    </section>

                    <div class="form-actions">
                        <a class="ghost-button" href="staff_management.php?school_id=<?= (int) $selectedSchoolId ?>">Cancel</a>
                        <button class="button" type="submit" <?= $schools === [] ? 'disabled' : '' ?>>Add staff member</button>
                    </div>
                </form>
            </section>
        </main>
    </div>
</body>
</html>
