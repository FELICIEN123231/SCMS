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
    <title>Edit Staff Member | SCMS</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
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
        body.staff-page {
            background: linear-gradient(135deg, #f3f8ff 0%, #f8fbff 52%, #edf5ff 100%);
            color: #0c2d5b;
        }
        .staff-content {
            min-height: 100vh;
            margin-left: var(--sidebar-width, 240px);
            padding: 0 20px 24px;
        }
        .staff-topbar {
            min-height: 58px;
            display: flex;
            align-items: center;
            justify-content: flex-end;
            margin-bottom: 12px;
            border-bottom: 1px solid rgba(198, 218, 244, .6);
        }
        .staff-topbar .user-pill { border: 0; background: transparent; }
        .staff-topbar .avatar { width: 36px; height: 36px; }
        .staff-page-header { margin: 0 0 18px; }
        .staff-breadcrumb {
            display: flex;
            align-items: center;
            gap: 9px;
            margin-bottom: 8px;
            color: #315d98;
            font-size: 11px;
        }
        .staff-breadcrumb a { color: inherit; text-decoration: none; }
        .staff-breadcrumb .current { color: #092b5d; font-weight: 600; }
        .staff-title-row { display: flex; align-items: center; gap: 12px; }
        .staff-title-icon {
            display: grid;
            place-items: center;
            width: 35px;
            height: 35px;
            border-radius: 10px;
            color: #0874f9;
            background: #e4f0ff;
            font-size: 21px;
            font-weight: 700;
        }
        .staff-page-header h1 {
            margin: 0;
            color: #08295a;
            font-size: 25px;
            line-height: 1.2;
            letter-spacing: -.035em;
        }
        .staff-page-header p {
            margin: 4px 0 0 47px;
            color: #5879a7;
            font-size: 11px;
        }
        .staff-notices { margin-bottom: 12px; }
        .staff-notices .notice { margin: 0 0 10px; }
        .staff-form-layout {
            display: grid;
            grid-template-columns: minmax(0, 2.3fr) minmax(290px, 1fr);
            align-items: start;
            gap: 11px;
        }
        .staff-main-column, .staff-side-column { min-width: 0; }
        .staff-card {
            overflow: hidden;
            margin-bottom: 11px;
            border: 1px solid #d5e5fb;
            border-radius: 7px;
            background: rgba(255,255,255,.92);
            box-shadow: 0 4px 16px rgba(32, 83, 145, .035);
        }
        .staff-card-heading {
            display: flex;
            align-items: center;
            gap: 9px;
            margin: 0;
            padding: 11px 15px 3px;
            color: #082f68;
            font-size: 13px;
            font-weight: 700;
        }
        .staff-card-heading .heading-icon {
            display: inline-grid;
            place-items: center;
            width: 22px;
            height: 22px;
            border-radius: 50%;
            color: #0874f9;
            background: #e7f2ff;
            font-size: 14px;
        }
        .staff-card-body { padding: 8px 15px 13px; }
        .staff-fields {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            column-gap: 22px;
            row-gap: 11px;
        }
        .staff-field { display: flex; flex-direction: column; min-width: 0; gap: 5px; }
        .staff-field.full { grid-column: 1 / -1; }
        .staff-field > label, .staff-field-label {
            color: #153763;
            font-size: 11px;
            font-weight: 700;
        }
        .staff-field input:not([type="radio"]):not([type="file"]),
        .staff-field select,
        .staff-field textarea {
            width: 100%;
            min-height: 34px;
            padding: 7px 10px;
            border: 1px solid #d0e0f6;
            border-radius: 5px;
            outline: 0;
            background: #fff;
            color: #163765;
            font-family: inherit;
            font-size: 10px;
        }
        .staff-field textarea { min-height: 56px; resize: vertical; }
        .staff-field input:focus, .staff-field select:focus, .staff-field textarea:focus {
            border-color: #4a95fa;
            box-shadow: 0 0 0 3px rgba(29,109,242,.1);
        }
        .staff-field small { color: #6483ad; font-size: 9px; line-height: 1.45; }
        .name-pair { display: grid; grid-template-columns: 1fr 1fr; gap: 7px; }
        .gender-options {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 14px;
            min-height: 34px;
        }
        .gender-options label {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            color: #274c7d;
            font-size: 10px;
            cursor: pointer;
        }
        .gender-options input { margin: 0; accent-color: #0874f9; }
        .upload-input { position: absolute; width: 1px; height: 1px; opacity: 0; }
        .photo-upload {
            display: flex;
            min-height: 146px;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            gap: 6px;
            border: 1px dashed #b9d5fa;
            border-radius: 6px;
            background: #f9fcff;
            color: #163d73;
            text-align: center;
            cursor: pointer;
        }
        .photo-upload:focus-within, .photo-upload:hover { background: #f1f7ff; border-color: #4b96fa; }
        .photo-placeholder {
            display: grid;
            place-items: center;
            width: 56px;
            height: 56px;
            overflow: hidden;
            border-radius: 50%;
            background: #dceaff;
            color: #387ab9;
        }
        .photo-placeholder svg { width: 34px; height: 34px; fill: currentColor; }
        .photo-preview {
            display: none;
            width: 58px;
            height: 58px;
            border: 2px solid #fff;
            border-radius: 50%;
            object-fit: cover;
            box-shadow: 0 0 0 1px #d5e5fb;
        }
        .photo-upload strong { font-size: 10px; }
        .photo-upload small { color: #5578aa; font-size: 9px; }
        .photo-file-name {
            display: none;
            margin-top: 9px;
            color: #315c91;
            font-size: 10px;
            overflow-wrap: anywhere;
        }
        .summary-list { padding: 0 15px 9px; }
        .summary-row {
            display: grid;
            grid-template-columns: 22px minmax(70px, .75fr) minmax(0, 1fr);
            align-items: center;
            min-height: 32px;
            gap: 7px;
            border-bottom: 1px solid #edf3fa;
            font-size: 9px;
        }
        .summary-row:last-child { border-bottom: 0; }
        .summary-row .summary-icon {
            display: grid;
            place-items: center;
            width: 21px;
            height: 21px;
            border-radius: 50%;
            color: #1673d1;
            background: #edf6ff;
            font-size: 10px;
        }
        .summary-row span:nth-child(2) { color: #436997; }
        .summary-row strong {
            overflow: hidden;
            color: #15509a;
            font-weight: 500;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
        .summary-status {
            display: inline-block;
            width: fit-content;
            padding: 4px 10px;
            border-radius: 20px;
            color: #07875d !important;
            background: #d9f8ed;
            font-weight: 700 !important;
        }
        .staff-important {
            margin: 4px 14px 14px;
            padding: 10px 11px;
            border: 1px solid #c8f1e2;
            border-radius: 5px;
            background: #effcf7;
            color: #158360;
            font-size: 10px;
            line-height: 1.55;
        }
        .staff-important strong { display: block; margin-bottom: 3px; }
        .staff-important p { margin: 0; }
        .staff-form-actions {
            display: flex;
            justify-content: space-between;
            gap: 10px;
            padding: 12px 14px;
            border: 1px solid #d5e5fb;
            border-radius: 6px;
            background: rgba(255,255,255,.4);
            grid-column: 1 / -1;
        }
        .staff-form-actions .button, .staff-form-actions .ghost-button {
            min-height: 37px;
            padding: 0 15px;
            border-radius: 6px;
            font-size: 11px;
        }
        .staff-form-actions .ghost-button { color: #126cf0; border-color: #70aafa; }
        .staff-form-actions .button { background: #0874f9; box-shadow: 0 4px 10px rgba(8,116,249,.18); }
        @media (max-width: 768px) {
            .staff-content { margin-left: var(--sidebar-collapsed, 60px); padding: 0 14px 20px; }
            .staff-form-layout { grid-template-columns: minmax(0, 1.7fr) minmax(255px, .9fr); }
        }
        @media (max-width: 620px) {
            .staff-form-layout { grid-template-columns: 1fr; }
            .staff-topbar { min-height: 52px; }
        }
        @media (max-width: 440px) {
            .staff-fields { grid-template-columns: 1fr; }
            .staff-field.full { grid-column: auto; }
            .staff-page-header h1 { font-size: 22px; }
            .staff-page-header p { margin-left: 0; }
            .staff-form-actions { flex-direction: column-reverse; }
            .staff-form-actions > * { width: 100%; }
        }
    </style>
</head>
<body class="staff-page">
    <?php include __DIR__ . '/sidebar.php'; ?>
    <main class="staff-content">
        <header class="staff-topbar">
            <div class="user-pill">
                <span class="avatar" aria-hidden="true"><?= scms_escape($initials) ?></span>
                <div>
                    <strong><?= scms_escape($user['first_name'] . ' ' . $user['last_name']) ?></strong>
                    <small><?= scms_escape(ucfirst(str_replace('_', ' ', $user['role']))) ?></small>
                </div>
            </div>
        </header>
        <div class="staff-page-header">
            <div class="staff-breadcrumb" aria-label="Breadcrumb">
                <span aria-hidden="true">⌂</span><span>/</span>
                <a href="staff_management.php?school_id=<?= (int) $selectedSchoolId ?>">Staff</a><span>/</span>
                <span class="current">Edit Staff Member</span>
            </div>
            <div class="staff-title-row">
                <span class="staff-title-icon" aria-hidden="true">♟</span>
                <h1>Edit Staff Member</h1>
            </div>
            <p>Update staff information and save your changes.</p>
        </div>

            <form id="staff-add-form" method="post" action="edit_staff.php?id=<?= (int) $staffId ?>&amp;school_id=<?= (int) $selectedSchoolId ?>" class="staff-form-layout" enctype="multipart/form-data">
                <input type="hidden" name="csrf_token" value="<?= scms_escape($csrfToken) ?>">
                <input type="hidden" name="record_school_id" value="<?= (int) $recordSchoolId ?>">

                <div class="staff-main-column">
                    <section class="staff-card" aria-labelledby="personal-information-title">
                        <h2 class="staff-card-heading" id="personal-information-title">
                            <span class="heading-icon" aria-hidden="true">●</span>Personal Information
                        </h2>
                        <div class="staff-card-body staff-fields">
                            <div class="staff-field">
                                <label for="first_name">First Name <span class="required">*</span></label>
                                <input id="first_name" name="first_name" type="text" maxlength="80" value="<?= scms_escape($formValues['first_name']) ?>" required autocomplete="given-name" data-summary="staff-name">
                            </div>
                            <div class="staff-field">
                                <label for="last_name">Last Name <span class="required">*</span></label>
                                <input id="last_name" name="last_name" type="text" maxlength="80" value="<?= scms_escape($formValues['last_name']) ?>" required autocomplete="family-name" data-summary="staff-name">
                            </div>
                            <div class="staff-field">
                                <label for="sdms_code">Employee ID <span class="required">*</span></label>
                                <input id="sdms_code" name="sdms_code" type="text" maxlength="50" value="<?= scms_escape($formValues['sdms_code']) ?>" required autocomplete="off" data-summary="staff-id">
                                <small>Unique staff identification code.</small>
                            </div>
                            <div class="staff-field full">
                                <span class="staff-field-label">Gender <span class="required">*</span></span>
                                <div class="gender-options" role="group" aria-label="Gender">
                                    <label><input name="gender" type="radio" value="male" <?= $formValues['gender'] === 'male' ? 'checked' : '' ?>> Male</label>
                                    <label><input name="gender" type="radio" value="female" <?= $formValues['gender'] === 'female' ? 'checked' : '' ?>> Female</label>
                                    <label><input name="gender" type="radio" value="other" <?= $formValues['gender'] === 'other' ? 'checked' : '' ?>> Other</label>
                                    <label><input name="gender" type="radio" value="prefer_not_to_say" <?= $formValues['gender'] === 'prefer_not_to_say' ? 'checked' : '' ?>> Prefer not to say</label>
                                </div>
                            </div>
                        </div>
                    </section>
                    <section class="staff-card" aria-labelledby="contact-information-title">
                        <h2 class="staff-card-heading" id="contact-information-title">
                            <span class="heading-icon" aria-hidden="true">☎</span>Contact Information
                        </h2>
                        <div class="staff-card-body staff-fields">
                            <div class="staff-field">
                                <label for="phone">Phone</label>
                                <input id="phone" name="phone" type="tel" maxlength="30" value="<?= scms_escape($formValues['phone']) ?>" autocomplete="tel">
                                <small>Include country code (e.g., +250).</small>
                            </div>
                            <div class="staff-field">
                                <label for="email">Email</label>
                                <input id="email" name="email" type="email" maxlength="255" value="<?= scms_escape($formValues['email']) ?>" autocomplete="email">
                                <small>Official school email address.</small>
                            </div>
                            <div class="staff-field full">
                                <label for="address">Address</label>
                                <textarea id="address" name="address" maxlength="65535"><?= scms_escape($formValues['address']) ?></textarea>
                            </div>
                        </div>
                    </section>
                    <section class="staff-card" aria-labelledby="employment-details-title">
                        <h2 class="staff-card-heading" id="employment-details-title">
                            <span class="heading-icon" aria-hidden="true">▣</span>Employment Details
                        </h2>
                        <div class="staff-card-body staff-fields">
                            <div class="staff-field">
                                <label for="department">Department <span class="required">*</span></label>
                                <input id="department" name="department" type="text" maxlength="100" value="<?= scms_escape($formValues['department']) ?>" required data-summary="staff-department">
                            </div>
                            <div class="staff-field">
                                <label for="role">Role <span class="required">*</span></label>
                                <select id="role" name="role" required data-summary="staff-role">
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
                            <div class="staff-field">
                                <label for="school_id">School <span class="required">*</span></label>
                                <select id="school_id" name="school_id" required data-summary="staff-school">
                                    <?php foreach ($schools as $school): ?>
                                        <option value="<?= (int) $school['id'] ?>" <?= (int) $school['id'] === $selectedSchoolId ? 'selected' : '' ?>>
                                            <?= scms_escape($school['name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="staff-field">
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
                    <section class="staff-card" aria-labelledby="account-access-title">
                        <h2 class="staff-card-heading" id="account-access-title">
                            <span class="heading-icon" aria-hidden="true">●</span>Account &amp; Access
                        </h2>
                        <div class="staff-card-body staff-fields">
                            <div class="staff-field">
                                <label for="status">Status <span class="required">*</span></label>
                                <select id="status" name="status" required data-summary="staff-status">
                                    <option value="active" <?= $formValues['status'] === 'active' ? 'selected' : '' ?>>Active</option>
                                    <option value="on_leave" <?= $formValues['status'] === 'on_leave' ? 'selected' : '' ?>>On leave</option>
                                    <option value="suspended" <?= $formValues['status'] === 'suspended' ? 'selected' : '' ?>>Suspended</option>
                                    <option value="inactive" <?= $formValues['status'] === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                                </select>
                            </div>
                            <div class="staff-field">
                                <label for="hire_date">Hire Date</label>
                                <input id="hire_date" name="hire_date" type="date" value="<?= scms_escape($formValues['hire_date']) ?>">
                            </div>
                            <div class="staff-field">
                                <label for="salary">Salary</label>
                                <input id="salary" name="salary" type="number" min="0" max="9999999999.99" step="0.01" value="<?= scms_escape($formValues['salary']) ?>">
                            </div>
                        </div>
                    </section>
                </div>

                <aside class="staff-side-column">
                    <section class="staff-card" aria-labelledby="profile-photo-title">
                        <h2 class="staff-card-heading" id="profile-photo-title">
                            <span class="heading-icon" aria-hidden="true">♟</span>Profile Photo
                        </h2>
                        <div class="staff-card-body">
                            <label class="photo-upload" for="profile_image">
                                <span class="photo-placeholder" id="photoPlaceholder" aria-hidden="true">
                                    <svg viewBox="0 0 24 24">
                                        <path d="M12 12a4.2 4.2 0 1 0 0-8.4 4.2 4.2 0 0 0 0 8.4Zm0 2c-4.1 0-7.4 2.1-7.4 4.7V21h14.8v-2.3c0-2.6-3.3-4.7-7.4-4.7Z"/>
                                    </svg>
                                </span>
                                <img class="photo-preview" id="photoPreview" src="<?= scms_escape($profileImagePath) ?>" alt="Selected staff profile photo preview">
                                <strong>Click to upload photo</strong>
                                <small>PNG, JPG or WebP (Max 5MB)</small>
                                <small>Recommended size: 400 × 400 px</small>
                                <input class="upload-input" id="profile_image" name="profile_image" type="file" accept="image/jpeg,image/png,image/webp">
                            </label>
                            <div class="photo-file-name" id="photoFileName" aria-live="polite"></div>
                        </div>
                    </section>
                    <section class="staff-card" aria-labelledby="staff-summary-title">
                        <h2 class="staff-card-heading" id="staff-summary-title">
                            <span class="heading-icon" aria-hidden="true">●</span>Staff Summary
                        </h2>
                        <div class="summary-list">
                            <div class="summary-row">
                                <span class="summary-icon" aria-hidden="true">●</span><span>Name</span>
                                <strong id="summaryName"><?= scms_escape(trim($formValues['first_name'] . ' ' . $formValues['last_name'])) ?></strong>
                            </div>
                            <div class="summary-row">
                                <span class="summary-icon" aria-hidden="true">▣</span><span>Employee ID</span>
                                <strong id="summaryId"><?= scms_escape($formValues['sdms_code']) ?></strong>
                            </div>
                            <div class="summary-row">
                                <span class="summary-icon" aria-hidden="true">▣</span><span>Department</span>
                                <strong id="summaryDepartment"><?= scms_escape($formValues['department']) ?></strong>
                            </div>
                            <div class="summary-row">
                                <span class="summary-icon" aria-hidden="true">●</span><span>Role</span>
                                <strong id="summaryRole"><?= scms_escape(ucfirst(str_replace('_', ' ', $formValues['role']))) ?></strong>
                            </div>
                            <div class="summary-row">
                                <span class="summary-icon" aria-hidden="true">▣</span><span>School</span>
                                <strong id="summarySchool"><?= scms_escape($selectedSchoolName) ?></strong>
                            </div>
                            <div class="summary-row">
                                <span class="summary-icon" aria-hidden="true">●</span><span>Status</span>
                                <strong class="summary-status" id="summaryStatus"><?= scms_escape(ucfirst(str_replace('_', ' ', $formValues['status']))) ?></strong>
                            </div>
                        </div>
                        <div class="staff-important">
                            <strong>✓ &nbsp;Important</strong>
                            <p>Changes are saved to the staff record. The employee ID must remain unique within its school.</p>
                        </div>
                    </section>
                </aside>

                <div class="staff-form-actions">
                    <a class="ghost-button" href="staff_management.php?school_id=<?= (int) $selectedSchoolId ?>">× &nbsp; Cancel</a>
                    <button class="button" type="submit">▣ &nbsp; Save Changes</button>
                </div>
            </form>
    </main>
    <script>
        (function () {
            var summaryFields = {
                'staff-name': document.getElementById('summaryName'),
                'staff-id': document.getElementById('summaryId'),
                'staff-department': document.getElementById('summaryDepartment'),
                'staff-role': document.getElementById('summaryRole'),
                'staff-school': document.getElementById('summarySchool'),
                'staff-status': document.getElementById('summaryStatus')
            };

            function updateSummary() {
                Object.keys(summaryFields).forEach(function (key) {
                    var target = summaryFields[key];
                    var controls = document.querySelectorAll('[data-summary="' + key + '"]');
                    var value;
                    if (key === 'staff-name') {
                        value = Array.prototype.map.call(controls, function (control) {
                            return control.value.trim();
                        }).filter(Boolean).join(' ');
                    } else {
                        value = controls.length ? controls[0].value.trim() : '';
                        if (key === 'staff-role' || key === 'staff-status' || key === 'staff-school') {
                            value = controls.length ? controls[0].options[controls[0].selectedIndex].text.trim() : '';
                        }
                    }
                    target.textContent = value || '—';
                    if (key === 'staff-status') {
                        target.classList.toggle('summary-status', value.toLowerCase() === 'active');
                    }
                });
            }

            document.querySelectorAll('[data-summary]').forEach(function (control) {
                control.addEventListener('input', updateSummary);
                control.addEventListener('change', updateSummary);
            });
            updateSummary();

            var imageInput = document.getElementById('profile_image');
            var preview = document.getElementById('photoPreview');
            var placeholder = document.getElementById('photoPlaceholder');
            var fileName = document.getElementById('photoFileName');
            var previewUrl = null;

            imageInput.addEventListener('change', function () {
                var file = imageInput.files && imageInput.files[0];
                if (!file) {
                    if (previewUrl !== null) URL.revokeObjectURL(previewUrl);
                    previewUrl = null;
                    preview.removeAttribute('src');
                    preview.style.display = 'none';
                    placeholder.style.display = 'grid';
                    fileName.style.display = 'none';
                    fileName.textContent = '';
                    return;
                }
                if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) return;
                if (previewUrl !== null) URL.revokeObjectURL(previewUrl);
                previewUrl = URL.createObjectURL(file);
                preview.src = previewUrl;
                preview.style.display = 'block';
                placeholder.style.display = 'none';
                fileName.textContent = file.name;
                fileName.style.display = 'block';
            });
        })();
    </script>
</body>
</html>
