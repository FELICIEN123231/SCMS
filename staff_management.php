<?php

declare(strict_types=1);

require_once __DIR__ . '/auth.php';

$user = scms_require_auth();

if (!scms_has_permission('admin.users') && $user['role'] !== 'super_admin') {
    http_response_code(403);
    exit('You do not have permission to manage staff records.');
}

$database = scms_database();
$schools = $database->query('SELECT id, name, slug FROM schools ORDER BY name')->fetchAll();

$defaultSchoolId = scms_current_tenant();
if ($defaultSchoolId === null && !empty($schools)) {
    $defaultSchoolId = (int) $schools[0]['id'];
}

$selectedSchoolId = $defaultSchoolId;
if (isset($_GET['school_id'])) {
    $parsedSchoolId = filter_var($_GET['school_id'], FILTER_VALIDATE_INT);
    if ($parsedSchoolId !== false && $parsedSchoolId > 0) {
        $selectedSchoolId = (int) $parsedSchoolId;
    }
}

$searchTerm = trim((string) ($_GET['search'] ?? ''));
$csrfToken = scms_csrf_token();

$notice = '';
$error = '';
$editingStaffId = null;
if (isset($_GET['edit'])) {
    $editingStaffId = filter_var($_GET['edit'], FILTER_VALIDATE_INT);
    if ($editingStaffId === false || $editingStaffId < 1) {
        $editingStaffId = null;
    }
}

$formData = [
    'school_id' => $selectedSchoolId,
    'staff_id' => '',
    'first_name' => '',
    'last_name' => '',
    'image' => '',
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

$editingRecord = null;
if ($editingStaffId !== null) {
    $editingStatement = $database->prepare(
        'SELECT * FROM staff_members WHERE id = :id AND school_id = :school_id LIMIT 1'
    );
    $editingStatement->execute([
        'id' => $editingStaffId,
        'school_id' => $selectedSchoolId,
    ]);
    $editingRecord = $editingStatement->fetch();
    if ($editingRecord !== false) {
        foreach ($formData as $key => $value) {
            if (array_key_exists($key, $editingRecord) && $editingRecord[$key] !== null) {
                $formData[$key] = is_scalar($editingRecord[$key]) ? (string) $editingRecord[$key] : '';
            }
        }
        $formData['staff_id'] = (string) $editingRecord['id'];
        $formData['school_id'] = (int) $editingRecord['school_id'];
    } else {
        $editingStaffId = null;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? 'save';

    if (!scms_csrf_is_valid($_POST['csrf_token'] ?? null)) {
        $error = 'Your session is invalid or expired. Please refresh the page and try again.';
    } else {
        $submittedSchoolId = filter_var($_POST['school_id'] ?? $selectedSchoolId, FILTER_VALIDATE_INT);
        if ($submittedSchoolId === false || $submittedSchoolId < 1) {
            $error = 'The selected school is invalid.';
        } else {
            $selectedSchoolId = (int) $submittedSchoolId;
            $formData = [
                'school_id' => $selectedSchoolId,
                'staff_id' => is_string($_POST['staff_id'] ?? null) ? trim($_POST['staff_id']) : '',
                'first_name' => is_string($_POST['first_name'] ?? null) ? trim($_POST['first_name']) : '',
                'last_name' => is_string($_POST['last_name'] ?? null) ? trim($_POST['last_name']) : '',
'image' => is_string($_POST['image'] ?? null) ? trim($_POST['image']) : '',
                'sdms_code' => is_string($_POST['sdms_code'] ?? null) ? trim($_POST['sdms_code']) : '',
                'email' => is_string($_POST['email'] ?? null) ? trim($_POST['email']) : '',
                'phone' => is_string($_POST['phone'] ?? null) ? trim($_POST['phone']) : '',
                'department' => is_string($_POST['department'] ?? null) ? trim($_POST['department']) : '',
                'role' => is_string($_POST['role'] ?? null) ? $_POST['role'] : 'teacher',
                'employment_type' => is_string($_POST['employment_type'] ?? null) ? $_POST['employment_type'] : 'full_time',
                'gender' => is_string($_POST['gender'] ?? null) ? $_POST['gender'] : 'prefer_not_to_say',
                'status' => is_string($_POST['status'] ?? null) ? $_POST['status'] : 'active',
                'hire_date' => is_string($_POST['hire_date'] ?? null) ? trim($_POST['hire_date']) : '',
                'salary' => is_string($_POST['salary'] ?? null) ? trim($_POST['salary']) : '',
                'address' => is_string($_POST['address'] ?? null) ? trim($_POST['address']) : '',
            ];

            $allowedRoles = ['teacher', 'head_teacher', 'administrator', 'accountant', 'school_nurse', 'librarian', 'support_staff', 'other'];
            $allowedEmploymentTypes = ['full_time', 'part_time', 'contract', 'temporary'];
            $allowedGender = ['male', 'female', 'other', 'prefer_not_to_say'];
            $allowedStatus = ['active', 'on_leave', 'suspended', 'inactive'];

            if ($action === 'delete') {
                $deleteId = filter_var($_POST['staff_id'] ?? null, FILTER_VALIDATE_INT);
                if ($deleteId === false || $deleteId < 1) {
                    $error = 'The selected staff record is invalid.';
                } else {
                    $deleteStatement = $database->prepare('DELETE FROM staff_members WHERE id = :id AND school_id = :school_id');
                    $deleteStatement->execute([
                        'id' => $deleteId,
                        'school_id' => $selectedSchoolId,
                    ]);
                    if ($deleteStatement->rowCount() > 0) {
                        $notice = 'The staff record was deleted successfully.';
                        $formData = [
                            'school_id' => $selectedSchoolId,
                            'staff_id' => '',
                            'first_name' => '',
                            'last_name' => '',
                            'image' => '',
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
                        $editingStaffId = null;
                    } else {
                        $error = 'The staff record could not be deleted.';
                    }
                }
            } else {
                if ($formData['first_name'] === '' || mb_strlen($formData['first_name']) > 80) {
                    $error = 'Please enter a valid first name.';
                } elseif ($formData['last_name'] === '' || mb_strlen($formData['last_name']) > 80) {
                    $error = 'Please enter a valid last name.';
} elseif ($formData['sdms_code'] !== '' && mb_strlen($formData['sdms_code']) > 50) {
                    $error = 'Please enter a valid employee code.';
                } elseif ($formData['department'] === '' || mb_strlen($formData['department']) > 100) {
                    $error = 'Please enter a valid department name.';
                } elseif (!in_array($formData['role'], $allowedRoles, true)) {
                    $error = 'Please select a valid staff role.';
                } elseif (!in_array($formData['employment_type'], $allowedEmploymentTypes, true)) {
                    $error = 'Please select a valid employment type.';
                } elseif (!in_array($formData['status'], $allowedStatus, true)) {
                    $error = 'Please select a valid status.';
                } elseif ($formData['gender'] !== '' && !in_array($formData['gender'], $allowedGender, true)) {
                    $error = 'Please select a valid gender option.';
                } elseif ($formData['email'] !== '' && (!filter_var($formData['email'], FILTER_VALIDATE_EMAIL) || mb_strlen($formData['email']) > 255)) {
                    $error = 'Please enter a valid email address.';
                } elseif ($formData['phone'] !== '' && (!preg_match('/^\+?[0-9\s()\-]{7,30}$/', $formData['phone']) || mb_strlen($formData['phone']) > 30)) {
                    $error = 'Please enter a valid phone number.';
                } elseif ($formData['hire_date'] !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $formData['hire_date'])) {
                    $error = 'Please use the YYYY-MM-DD format for the hire date.';
                } elseif ($formData['salary'] !== '' && (!is_numeric($formData['salary']) || (float) $formData['salary'] < 0)) {
                    $error = 'Salary must be a valid non-negative number.';
                }

                if ($error === '') {
                    $sdmsCodeValue = $formData['sdms_code'] !== '' ? strtoupper($formData['sdms_code']) : null;
                    $emailValue = $formData['email'] !== '' ? strtolower($formData['email']) : null;
                    $phoneValue = $formData['phone'] !== '' ? $formData['phone'] : null;
                    $hireDateValue = $formData['hire_date'] !== '' ? $formData['hire_date'] : null;
                    $salaryValue = $formData['salary'] !== '' ? (float) $formData['salary'] : null;

                    try {
                        $existingId = filter_var($formData['staff_id'] ?? '', FILTER_VALIDATE_INT);

                        if ($existingId !== false && $existingId > 0) {
                            $upsert = $database->prepare(
                                'UPDATE staff_members
                                 SET school_id = :school_id,
                                     first_name = :first_name,
                                     last_name = :last_name,
                                     image = :image,
                                    sdms_code = :sdms_code,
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
                                 WHERE id = :id AND school_id = :school_id'
                            );
                            $upsert->execute([
                                'school_id' => $selectedSchoolId,
                                'first_name' => $formData['first_name'],
                                'last_name' => $formData['last_name'],
                                'image' => $formData['image'],
                                'sdms_code' => $formData['sdms_code'] !== '' ? strtoupper($formData['sdms_code']) : null,
                                'email' => $emailValue,
                                'phone' => $phoneValue,
                                'department' => $formData['department'],
                                'role' => $formData['role'],
                                'employment_type' => $formData['employment_type'],
                                'gender' => $formData['gender'],
                                'status' => $formData['status'],
                                'hire_date' => $hireDateValue,
                                'salary' => $salaryValue,
                                'address' => $formData['address'] !== '' ? $formData['address'] : null,
                                'id' => $existingId,
                            ]);
                            if ($upsert->rowCount() > 0) {
                                $notice = 'The staff record was updated successfully.';
                            } else {
                                $notice = 'No changes were made to the selected record.';
                            }
                            $editingStaffId = $existingId;
                        } else {
                            $insert = $database->prepare(
                                'INSERT INTO staff_members (
                                    school_id, first_name, last_name, image, sdms_code, email, phone,
                                    department, role, employment_type, gender, status, hire_date, salary, address
                                ) VALUES (
                                    :school_id, :first_name, :last_name, :image, :sdms_code, :email, :phone,
                                    :department, :role, :employment_type, :gender, :status, :hire_date, :salary, :address
                                )'
                            );
                            $insert->execute([
                                'school_id' => $selectedSchoolId,
                                'first_name' => $formData['first_name'],
                                'last_name' => $formData['last_name'],
                                'image' => $formData['image'],
                                'sdms_code' => $formData['sdms_code'] !== '' ? strtoupper($formData['sdms_code']) : null,
                                'email' => $emailValue,
                                'phone' => $phoneValue,
                                'department' => $formData['department'],
                                'role' => $formData['role'],
                                'employment_type' => $formData['employment_type'],
                                'gender' => $formData['gender'],
                                'status' => $formData['status'],
                                'hire_date' => $hireDateValue,
                                'salary' => $salaryValue,
                                'address' => $formData['address'] !== '' ? $formData['address'] : null,
                            ]);
                            $notice = 'A new staff record was created successfully.';
                            $formData['staff_id'] = (string) $database->lastInsertId();
                            $editingStaffId = null;
                        }
                    } catch (PDOException $exception) {
                        error_log('SCMS staff management save error: ' . $exception->getMessage());
                        if ((int) $exception->getCode() === 23000) {
                            $error = 'This employee code is already assigned in the selected school.';
                        } else {
                            $error = 'The staff record could not be saved. Please try again later.';
                        }
                    }
                }
            }
        }
    }
}

$staffRows = [];
$staffQuery = 'SELECT s.*, schools.name AS school_name
               FROM staff_members s
               INNER JOIN schools ON schools.id = s.school_id
               WHERE s.school_id = :school_id';
$staffParams = ['school_id' => $selectedSchoolId];

if ($searchTerm !== '') {
    $staffQuery .= ' AND (
        s.first_name LIKE :search OR
        s.last_name LIKE :search OR
        s.sdms_code LIKE :search OR
        s.department LIKE :search OR
        s.email LIKE :search OR
        s.phone LIKE :search
    )';
    $staffParams['search'] = '%' . $searchTerm . '%';
}

$staffQuery .= ' ORDER BY s.last_name, s.first_name';
$staffStatement = $database->prepare($staffQuery);
$staffStatement->execute($staffParams);
$staffRows = $staffStatement->fetchAll();

$summaryCounts = [
    'total' => 0,
    'active' => 0,
    'teachers' => 0,
    'headteachers' => 0,
];

foreach ($staffRows as $staffMember) {
    $summaryCounts['total']++;
    if ($staffMember['status'] === 'active') {
        $summaryCounts['active']++;
    }
    if ($staffMember['role'] === 'teacher') {
        $summaryCounts['teachers']++;
    }
    if ($staffMember['role'] === 'head_teacher') {
        $summaryCounts['headteachers']++;
    }
}

$schoolName = 'School';
foreach ($schools as $school) {
    if ((int) $school['id'] === $selectedSchoolId) {
        $schoolName = $school['name'];
        break;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Staff Management</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/dataTables.bootstrap5.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="stylesheet" href="assets/css/staff.css">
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
            --warning: #d58b17;
            --warning-bg: #fff8e8;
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

        body {
            min-height: 100vh;
        }

        a, button, input, select, textarea {
            font: inherit;
        }

        .page-shell {
            display: flex;
            min-height: 100vh;
        }

        .sidebar {
            width: 240px;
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
            text-decoration: none;
            color: #fff;
        }

        .brand-mark {
            width: 34px;
            height: 34px;
            border-radius: 10px;
            display: grid;
            place-items: center;
            background: rgba(255, 255, 255, 0.08);
            font-weight: 800;
            box-shadow: inset 0 0 0 1px rgba(255,255,255,0.08);
        }

        .brand-copy {
            display: flex;
            flex-direction: column;
            line-height: 1.1;
        }

        .brand-copy strong {
            font-size: 14px;
            letter-spacing: -0.02em;
        }

        .brand-copy small {
            color: rgba(236, 244, 255, 0.72);
            font-size: 10px;
        }

        .nav {
            display: flex;
            flex-direction: column;
            gap: 8px;
            margin-top: 6px;
        }

        .nav-item {
            display: flex;
            align-items: center;
            gap: 10px;
            min-height: 42px;
            padding: 0 12px;
            border-radius: 10px;
            background: transparent;
            color: rgba(236, 244, 255, 0.9);
            text-decoration: none;
            font-size: 12px;
            font-weight: 500;
        }

        .nav-item.active {
            background: linear-gradient(90deg, rgba(29,109,242,0.95), rgba(17,92,194,0.9));
            box-shadow: inset 0 0 0 1px rgba(255,255,255,0.08);
        }

        .nav-item .icon { width: 18px; text-align: center; }

        .sidebar-spacer {
            flex: 1;
        }

        .content {
            flex: 1;
            padding: 22px 26px 32px;
        }

        .topbar {
            display: flex;
            align-items: center;
            gap: 18px;
            margin-bottom: 18px;
        }

        .search-box {
            display: flex;
            align-items: center;
            gap: 10px;
            flex: 1;
            height: 42px;
            background: rgba(255,255,255,0.7);
            border: 1px solid var(--line);
            border-radius: 10px;
            padding: 0 14px;
            color: var(--muted);
        }

        .search-box input {
            flex: 1;
            border: 0;
            outline: none;
            background: transparent;
            color: var(--text);
            font-size: 13px;
        }

        .topbar-actions {
            display: flex;
            align-items: center;
            gap: 14px;
        }

        .notification {
            position: relative;
            width: 36px;
            height: 36px;
            border-radius: 50%;
            background: rgba(255,255,255,0.8);
            border: 1px solid var(--line);
            display: grid;
            place-items: center;
            color: var(--text);
        }

        .notification::after {
            content: "";
            position: absolute;
            top: 7px;
            right: 8px;
            width: 8px;
            height: 8px;
            border-radius: 50%;
            background: var(--danger);
            border: 2px solid #fff;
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

        .user-pill strong {
            font-size: 12px;
            display: block;
        }

        .user-pill small {
            color: var(--muted);
            font-size: 10px;
            display: block;
        }

        .page-header {
            display: flex;
            align-items: flex-end;
            justify-content: space-between;
            gap: 12px;
            margin-bottom: 18px;
        }

        .breadcrumb {
            display: flex;
            align-items: center;
            gap: 8px;
            color: var(--muted);
            font-size: 12px;
            margin-bottom: 8px;
        }

        .breadcrumb .current {
            color: var(--text);
            font-weight: 600;
        }

        .page-header h1 {
            margin: 0;
            font-size: clamp(28px, 2vw, 38px);
            letter-spacing: -0.05em;
        }

        .page-header .cta {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 42px;
            padding: 0 18px;
            border: 0;
            border-radius: 10px;
            background: linear-gradient(135deg, var(--primary), var(--primary-dark));
            color: #fff;
            font-weight: 700;
            text-decoration: none;
            box-shadow: 0 14px 24px rgba(24, 97, 214, 0.18);
        }

        .summary-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 16px;
            margin-bottom: 18px;
        }

        .summary-card {
            background: var(--card);
            border: 1px solid var(--line);
            border-radius: 14px;
            box-shadow: var(--shadow);
            padding: 18px 18px 16px;
        }

        .summary-label {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            color: var(--muted);
            font-size: 12px;
            font-weight: 600;
            margin-bottom: 14px;
        }

        .summary-badge {
            width: 30px;
            height: 30px;
            border-radius: 10px;
            display: grid;
            place-items: center;
            background: var(--primary-soft);
            color: var(--primary);
            font-size: 16px;
        }

        .summary-value {
            font-size: clamp(22px, 2vw, 30px);
            font-weight: 800;
            letter-spacing: -0.05em;
        }

        .summary-footer {
            margin-top: 8px;
            color: var(--muted);
            font-size: 11px;
            font-weight: 600;
        }

        .notice {
            display: flex;
            align-items: center;
            gap: 10px;
            min-height: 48px;
            padding: 12px 14px;
            border-radius: 10px;
            margin-bottom: 18px;
            font-size: 12px;
            font-weight: 600;
        }

        .notice.success {
            background: var(--success-bg);
            color: var(--success);
            border: 1px solid rgba(28,157,99,0.22);
        }

        .notice.error {
            background: var(--danger-bg);
            color: var(--danger);
            border: 1px solid rgba(216,79,101,0.18);
        }

        .content-grid {
            display: grid;
            grid-template-columns: minmax(0, 1.7fr) minmax(320px, 0.78fr);
            gap: 18px;
        }

        .table-card, .form-card {
            background: var(--card);
            border: 1px solid var(--line);
            border-radius: 16px;
            box-shadow: var(--shadow);
            overflow: hidden;
        }

        .card-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            padding: 18px 18px 12px;
            border-bottom: 1px solid var(--line);
        }

        .card-title {
            display: flex;
            align-items: center;
            gap: 10px;
            font-size: 14px;
            font-weight: 700;
        }

        .card-title .icon {
            width: 26px;
            height: 26px;
            border-radius: 8px;
            display: grid;
            place-items: center;
            background: var(--primary-soft);
            color: var(--primary);
        }

        .filters {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 12px 18px;
            background: var(--card-alt);
            border-bottom: 1px solid var(--line);
        }

        .filter-select {
            min-width: 180px;
            height: 36px;
            border: 1px solid var(--line);
            border-radius: 8px;
            padding: 0 10px;
            background: #fff;
            color: var(--text);
        }

        .button,
        .ghost-button,
        .danger-button {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 36px;
            padding: 0 14px;
            border-radius: 9px;
            border: 1px solid transparent;
            text-decoration: none;
            font-weight: 700;
            font-size: 12px;
            cursor: pointer;
        }

        .button {
            background: linear-gradient(135deg, var(--primary), var(--primary-dark));
            color: #fff;
            box-shadow: 0 12px 20px rgba(29,109,242,0.16);
        }

        .ghost-button {
            background: #fff;
            border-color: var(--line);
            color: var(--text);
        }

        .danger-button {
            background: #fff;
            border-color: rgba(216,79,101,0.25);
            color: var(--danger);
        }

        .table-wrap {
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 760px;
        }

        th, td {
            padding: 13px 16px;
            border-bottom: 1px solid var(--line);
            text-align: left;
            vertical-align: middle;
            font-size: 12px;
        }

        th {
            background: #f8fbff;
            color: var(--muted);
            font-weight: 700;
            letter-spacing: 0.04em;
            text-transform: uppercase;
        }

        td {
            color: var(--text);
        }

        .name-cell {
            font-weight: 700;
        }

        .pill {
            display: inline-flex;
            align-items: center;
            min-height: 24px;
            padding: 0 8px;
            border-radius: 999px;
            font-size: 11px;
            font-weight: 700;
            border: 1px solid transparent;
        }

        .pill.active {
            background: var(--success-bg);
            color: var(--success);
            border-color: rgba(28,157,99,0.18);
        }

        .pill.on_leave {
            background: var(--warning-bg);
            color: var(--warning);
            border-color: rgba(213,139,23,0.20);
        }

        .pill.suspended {
            background: var(--danger-bg);
            color: var(--danger);
            border-color: rgba(216,79,101,0.18);
        }

        .pill.inactive {
            background: #eef3fb;
            color: #4d6588;
            border-color: rgba(102,128,173,0.18);
        }

        .role-text {
            font-weight: 600;
            color: var(--text);
        }

        .row-actions {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }

        .row-actions a {
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 0 10px;
            min-height: 30px;
            border-radius: 7px;
            font-size: 11px;
            font-weight: 700;
        }

        .row-actions a.edit {
            background: var(--primary-soft);
            color: var(--primary);
        }

        .row-actions form {
            display: inline-block;
            margin: 0;
        }

        .row-actions button {
            border: 0;
            background: var(--danger-bg);
            color: var(--danger);
            min-height: 30px;
            padding: 0 10px;
            border-radius: 7px;
            cursor: pointer;
            font-size: 11px;
            font-weight: 700;
        }

        .form-body {
            padding: 18px;
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 14px;
        }

        .field {
            display: flex;
            flex-direction: column;
            gap: 6px;
            min-width: 0;
        }

        .field.full {
            grid-column: 1 / -1;
        }

        .field label {
            font-size: 12px;
            font-weight: 700;
            color: var(--text);
        }

        .field input,
        .field select,
        .field textarea {
            width: 100%;
            min-height: 40px;
            padding: 9px 10px;
            border: 1px solid var(--line);
            border-radius: 9px;
            background: #fff;
            color: var(--text);
            outline: none;
        }

        .field textarea {
            min-height: 88px;
            resize: vertical;
        }

        .field input:focus,
        .field select:focus,
        .field textarea:focus {
            border-color: rgba(29,109,242,0.7);
            box-shadow: 0 0 0 3px rgba(29,109,242,0.12);
        }

        .form-actions {
            display: flex;
            justify-content: flex-end;
            gap: 10px;
            padding-top: 16px;
            margin-top: 18px;
            border-top: 1px solid var(--line);
        }

        @media (max-width: 980px) {
            .content-grid {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 760px) {
            .page-shell {
                display: block;
            }

            .sidebar {
                width: 100%;
            }

            .content {
                padding: 16px 14px 28px;
            }

            .topbar {
                flex-wrap: wrap;
            }

            .summary-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .form-grid {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>
<body>
    <div class="page-shell">
        <aside class="sidebar">
            <a href="dashboard.php" class="brand">
                <span class="brand-mark" aria-hidden="true">SC</span>
                <span class="brand-copy">
                    <strong>SCMS</strong>
                    <small>School system</small>
                </span>
            </a>

            <nav class="nav" aria-label="Main navigation">
                <a class="nav-item" href="dashboard.php"><span class="icon">âŒ‚</span>Dashboard</a>
                <a class="nav-item" href="school%20management.php"><span class="icon">ðŸ«</span>Schools</a>
                <a class="nav-item active" href="staff_management.php"><span class="icon">ðŸ‘¥</span>Staff</a>
                <a class="nav-item" href="users.php"><span class="icon">ðŸ§‘â€ðŸ’¼</span>Users</a>
            </nav>
            <div class="sidebar-spacer"></div>
        </aside>

        <main class="content">
            <header class="topbar">
                <label class="search-box" aria-label="Search staff">
                    <span aria-hidden="true">âŒ•</span>
                    <input type="search" form="staff-search-form" name="search" value="<?= scms_escape($searchTerm) ?>" placeholder="Search by staff name, code, department..." />
                </label>

                <div class="topbar-actions">
                    <div class="notification" aria-label="Notifications"></div>
                    <div class="user-pill">
                        <span class="avatar" aria-hidden="true"><?= scms_escape(substr($user['first_name'], 0, 1) . substr($user['last_name'], 0, 1)) ?></span>
                        <div>
                            <strong><?= scms_escape($user['first_name'] . ' ' . $user['last_name']) ?></strong>
                            <small><?= scms_escape(ucfirst(str_replace('_', ' ', $user['role']))) ?></small>
                        </div>
                    </div>
                </div>
            </header>

            <div class="page-header">
                <div>
                    <div class="breadcrumb" aria-label="Breadcrumb">
                        <span>Home</span>
                        <span>/</span>
                        <span>Management</span>
                        <span>/</span>
                        <span class="current">Staff</span>
                    </div>
                    <h1>Staff Management</h1>
                </div>
                <a class="cta" href="#staff-form">+ Add staff</a>
            </div>

            <div class="summary-grid">
                <div class="summary-card">
                    <div class="summary-label">
                        <span>Total staff</span>
                        <span class="summary-badge">ðŸ‘¥</span>
                    </div>
                    <div class="summary-value"><?= (int) $summaryCounts['total'] ?></div>
                    <div class="summary-footer">All registered employees</div>
                </div>
                <div class="summary-card">
                    <div class="summary-label">
                        <span>Active</span>
                        <span class="summary-badge">âœ…</span>
                    </div>
                    <div class="summary-value"><?= (int) $summaryCounts['active'] ?></div>
                    <div class="summary-footer">Currently active staff</div>
                </div>
                <div class="summary-card">
                    <div class="summary-label">
                        <span>Teachers</span>
                        <span class="summary-badge">ðŸŽ“</span>
                    </div>
                    <div class="summary-value"><?= (int) $summaryCounts['teachers'] ?></div>
                    <div class="summary-footer">Classroom teaching staff</div>
                </div>
                <div class="summary-card">
                    <div class="summary-label">
                        <span>Head teachers</span>
                        <span class="summary-badge">ðŸ†</span>
                    </div>
                    <div class="summary-value"><?= (int) $summaryCounts['headteachers'] ?></div>
                    <div class="summary-footer">Leadership and oversight</div>
                </div>
            </div>

            <?php if ($notice !== ''): ?>
                <div class="notice success" role="status"><?= scms_escape($notice) ?></div>
            <?php elseif ($error !== ''): ?>
                <div class="notice error" role="alert"><?= scms_escape($error) ?></div>
            <?php endif; ?>

            <div class="content-grid">
                <section class="table-card">
                    <div class="card-header">
                        <div class="card-title"><span class="icon">ðŸ“‹</span>Staff directory</div>
                        <span style="font-size:12px;color:var(--muted);font-weight:600;"><?= scms_escape($schoolName) ?></span>
                    </div>

                    <form id="staff-search-form" method="get" action="staff_management.php" style="margin:0;">
                        <div class="filters">
                            <select class="filter-select" name="school_id" onchange="this.form.submit()">
                                <?php foreach ($schools as $school): ?>
                                    <option value="<?= (int) $school['id'] ?>" <?= (int) $school['id'] === $selectedSchoolId ? 'selected' : '' ?>>
                                        <?= scms_escape($school['name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <button type="submit" class="ghost-button">Apply</button>
                        </div>
                    </form>

                    <div class="table-wrap">
                        <table id="staffTable" class="table table-hover staff-table" aria-label="Staff records table">
                            <thead>
                                <tr>
                                    <th>Name</th>
                                    <th>Role</th>
                                    <th>Department</th>
                                    <th>Employee code</th>
                                    <th>Contact</th>
                                    <th>Status</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($staffRows)): ?>
                                    <tr>
                                        <td colspan="7" style="text-align:center; color: var(--muted); font-weight:600; padding:28px 16px;">
                                            No staff members found for this school.
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($staffRows as $staffMember): ?>
                                        <tr>
                                            <td class="name-cell">
                                                <?= scms_escape($staffMember['first_name'] . ' ' . $staffMember['last_name']) ?><br>
                                                <small style="color: var(--muted); font-weight:600;"><?= scms_escape($staffMember['email'] ?? '-') ?></small>
                                            </td>
                                            <td><span class="role-text"><?= scms_escape(ucfirst(str_replace('_', ' ', $staffMember['role']))) ?></span></td>
                                            <td><?= scms_escape($staffMember['department']) ?></td>
                                            <td><?= scms_escape($staffMember['sdms_code'] ?? '') ?></td>
                                            <td>
                                                <?= scms_escape($staffMember['phone'] ?? '-') ?><br>
                                                <small style="color: var(--muted);"><?= scms_escape($staffMember['email'] ?? 'No email') ?></small>
                                            </td>
                                            <td>
                                                <span class="pill <?= scms_escape($staffMember['status']) ?>"><?= scms_escape(str_replace('_', ' ', ucfirst($staffMember['status']))) ?></span>
                                            </td>
                                            <td>
                                                <div class="row-actions">
                                                    <a class="edit" href="staff_management.php?school_id=<?= (int) $selectedSchoolId ?>&amp;edit=<?= (int) $staffMember['id'] ?>">Edit</a>
                                                    <form method="post" action="staff_management.php?school_id=<?= (int) $selectedSchoolId ?>" onsubmit="return confirm('Delete this staff record?');">
                                                        <input type="hidden" name="csrf_token" value="<?= scms_escape($csrfToken) ?>">
                                                        <input type="hidden" name="action" value="delete">
                                                        <input type="hidden" name="school_id" value="<?= (int) $selectedSchoolId ?>">
                                                        <input type="hidden" name="staff_id" value="<?= (int) $staffMember['id'] ?>">
                                                        <button type="submit">Delete</button>
                                                    </form>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </section>

                <aside class="form-card" id="staff-form">
                    <div class="card-header">
                        <div class="card-title"><span class="icon">âœï¸</span><?= $editingStaffId !== null ? 'Edit staff' : 'Add staff' ?></div>
                    </div>

                    <form method="post" action="staff_management.php?school_id=<?= (int) $selectedSchoolId ?>" style="margin:0;">
                        <input type="hidden" name="csrf_token" value="<?= scms_escape($csrfToken) ?>">
                        <input type="hidden" name="action" value="save">
                        <input type="hidden" name="school_id" value="<?= (int) $selectedSchoolId ?>">
                        <input type="hidden" name="staff_id" value="<?= scms_escape($formData['staff_id']) ?>">

                        <div class="form-body">
                            <div class="form-grid">
                                <div class="field">
                                    <label for="first_name">First name</label>
                                    <input id="first_name" name="first_name" type="text" maxlength="80" value="<?= scms_escape($formData['first_name']) ?>" required>
                                </div>

                                <div class="field">
                                    <label for="last_name">Last name</label>
                                    <input id="last_name" name="last_name" type="text" maxlength="80" value="<?= scms_escape($formData['last_name']) ?>" required>
                                </div>

                                <div class="field">
                                    <label for="sdms_code">SDMS Code</label>
                                    <input id="sdms_code" name="sdms_code" type="text" maxlength="50" value="<?= scms_escape($formData['sdms_code']) ?>">
                                </div>
                                <div class="field">
                                    <label for="image">Image</label>
                                    <input id="image" name="image" type="file" accept="image/*">
                                </div>

                                <div class="field">
                                    <label for="department">Department</label>
                                    <input id="department" name="department" type="text" maxlength="100" value="<?= scms_escape($formData['department']) ?>" required>
                                </div>

                                <div class="field">
                                    <label for="role">Role</label>
                                    <select id="role" name="role" required>
                                        <?php foreach (['teacher','head_teacher','administrator','accountant','school_nurse','librarian','support_staff','other'] as $roleOption): ?>
                                            <option value="<?= scms_escape($roleOption) ?>" <?= $formData['role'] === $roleOption ? 'selected' : '' ?>><?= scms_escape(ucfirst(str_replace('_', ' ', $roleOption))) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <div class="field">
                                    <label for="employment_type">Employment type</label>
                                    <select id="employment_type" name="employment_type" required>
                                        <?php foreach (['full_time','part_time','contract','temporary'] as $typeOption): ?>
                                            <option value="<?= scms_escape($typeOption) ?>" <?= $formData['employment_type'] === $typeOption ? 'selected' : '' ?>><?= scms_escape(ucfirst(str_replace('_', ' ', $typeOption))) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <div class="field">
                                    <label for="email">Email address</label>
                                    <input id="email" name="email" type="email" maxlength="255" value="<?= scms_escape($formData['email']) ?>">
                                </div>

                                <div class="field">
                                    <label for="phone">Phone</label>
                                    <input id="phone" name="phone" type="tel" maxlength="30" value="<?= scms_escape($formData['phone']) ?>">
                                </div>

                                <div class="field">
                                    <label for="gender">Gender</label>
                                    <select id="gender" name="gender">
                                        <option value="prefer_not_to_say" <?= $formData['gender'] === 'prefer_not_to_say' ? 'selected' : '' ?>>Prefer not to say</option>
                                        <option value="male" <?= $formData['gender'] === 'male' ? 'selected' : '' ?>>Male</option>
                                        <option value="female" <?= $formData['gender'] === 'female' ? 'selected' : '' ?>>Female</option>
                                        <option value="other" <?= $formData['gender'] === 'other' ? 'selected' : '' ?>>Other</option>
                                    </select>
                                </div>

                                <div class="field">
                                    <label for="status">Status</label>
                                    <select id="status" name="status" required>
                                        <?php foreach (['active','on_leave','suspended','inactive'] as $statusOption): ?>
                                            <option value="<?= scms_escape($statusOption) ?>" <?= $formData['status'] === $statusOption ? 'selected' : '' ?>><?= scms_escape(ucfirst(str_replace('_', ' ', $statusOption))) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <div class="field">
                                    <label for="hire_date">Hire date</label>
                                    <input id="hire_date" name="hire_date" type="date" value="<?= scms_escape($formData['hire_date']) ?>">
                                </div>

                                <div class="field">
                                    <label for="salary">Monthly salary</label>
                                    <input id="salary" name="salary" type="number" step="0.01" min="0" value="<?= scms_escape($formData['salary']) ?>">
                                </div>

                                <div class="field full">
                                    <label for="address">Address</label>
                                    <textarea id="address" name="address" placeholder="Street, area, district..."><?= scms_escape($formData['address']) ?></textarea>
                                </div>
                            </div>

                            <div class="form-actions">
                                <?php if ($editingStaffId !== null): ?>
                                    <a class="ghost-button" href="staff_management.php?school_id=<?= (int) $selectedSchoolId ?>">Cancel</a>
                                <?php endif; ?>
                                <button type="submit" class="button"><?= $editingStaffId !== null ? 'Update staff' : 'Save staff' ?></button>
                            </div>
                        </div>
                    </form>
                </aside>
            </div>
        </main>
    </div>
<script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.8/js/dataTables.bootstrap5.min.js"></script>
<script src="assets/js/staff.js"></script>
</body>
</html>
