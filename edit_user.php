<?php
declare(strict_types=1);

/**
 * SCMS - Edit user account.
 *
 * Isolated update-only logic: authorization, role loading, CSRF validation,
 * pre-population from GET ?edit=, input validation, profile image upload,
 * update, and audit logging. Presentation matches the staff directory visual style.
 */

require_once __DIR__ . '/auth.php';

try {
    $currentUser = scms_require_auth();
} catch (PDOException $exception) {
    error_log('SCMS users database error: ' . $exception->getMessage());
    http_response_code(503);
    exit('User management is temporarily unavailable.');
}

if (!scms_has_permission('admin.users') || $currentUser['role'] !== 'super_admin') {
    http_response_code(403);
    exit('You do not have permission to manage user accounts.');
}

$database = scms_database();
$schoolId = scms_current_tenant();
$statuses = ['active', 'disabled'];

$roles = [];
$rolesStmt = $database->prepare('SELECT id, name FROM roles WHERE school_id = :school_id ORDER BY name');
$rolesStmt->execute(['school_id' => $schoolId]);
foreach ($rolesStmt->fetchAll() as $r) {
    $roles[(int) $r['id']] = $r['name'];
}

$editId = null;
if (isset($_GET['edit'])) {
    $editId = filter_input(INPUT_GET, 'edit', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($editId === false || $editId === null) {
        http_response_code(400);
        exit('Invalid account identifier.');
    }
}

$formUser = [
    'id' => '',
    'username' => '',
    'email' => '',
    'first_name' => '',
    'last_name' => '',
    'role' => '',
    'status' => 'active',
];
$imagePath = 'assets/images/user-placeholder.svg';
$errors = [];
$imageMime = null;
$editing = false;
$originalRoleId = null;
$originalStatus = null;

if ($editId !== null) {
    $editStmt = $database->prepare(
        'SELECT id, username, email, first_name, last_name, role_id, status, image_path
         FROM users
         WHERE id = :id AND school_id = :school_id'
    );
    $editStmt->execute(['id' => $editId, 'school_id' => $schoolId]);
    $editUser = $editStmt->fetch();
    if ($editUser === false) {
        http_response_code(404);
        exit('Account not found.');
    }
    $formUser = [
        'id' => (string) $editUser['id'],
        'username' => $editUser['username'],
        'email' => $editUser['email'],
        'first_name' => $editUser['first_name'],
        'last_name' => $editUser['last_name'],
        'role' => (string) $editUser['role_id'],
        'status' => $editUser['status'],
    ];
    $originalRoleId = (int) $editUser['role_id'];
    $originalStatus = $editUser['status'];
    $imagePath = is_string($editUser['image_path']) && $editUser['image_path'] !== ''
        ? $editUser['image_path']
        : 'assets/images/user-placeholder.svg';
    $editing = true;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!scms_csrf_is_valid($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session expired. Refresh the page and try again.';
    } else {
        $idInput = is_string($_POST['id'] ?? null) ? trim($_POST['id']) : '';
        $formUser['id'] = $idInput;
        $formUser['username'] = is_string($_POST['username'] ?? null) ? trim($_POST['username']) : '';
        $formUser['email'] = is_string($_POST['email'] ?? null) ? trim($_POST['email']) : '';
        $formUser['first_name'] = is_string($_POST['first_name'] ?? null) ? trim($_POST['first_name']) : '';
        $formUser['last_name'] = is_string($_POST['last_name'] ?? null) ? trim($_POST['last_name']) : '';
        $formUser['role'] = is_string($_POST['role'] ?? null) ? $_POST['role'] : '';
        $formUser['status'] = is_string($_POST['status'] ?? null) ? $_POST['status'] : '';
        $password = $_POST['password'] ?? '';

        if ($formUser['username'] === '') {
            $errors[] = 'Please enter a username.';
        } elseif (strlen($formUser['username']) > 100) {
            $errors[] = 'Username must be no more than 100 characters.';
        }
        if ($formUser['first_name'] === '') {
            $errors[] = 'Please enter a first name.';
        } elseif (strlen($formUser['first_name']) > 80) {
            $errors[] = 'First name must be no more than 80 characters.';
        }
        if ($formUser['last_name'] === '') {
            $errors[] = 'Please enter a last name.';
        } elseif (strlen($formUser['last_name']) > 80) {
            $errors[] = 'Last name must be no more than 80 characters.';
        }
        if ($formUser['email'] === '') {
            $errors[] = 'Please enter an email address.';
        } elseif (!filter_var($formUser['email'], FILTER_VALIDATE_EMAIL) || strlen($formUser['email']) > 254) {
            $errors[] = 'Please enter a valid email address.';
        }
        if (!isset($roles[(int) $formUser['role']])) {
            $errors[] = 'Please select a valid role.';
        }
        if (!in_array($formUser['status'], $statuses, true)) {
            $errors[] = 'Please select a valid status.';
        }
        if (!is_string($password) || strlen($password) > 4096 || (strlen($password) > 0 && strlen($password) < 12)) {
            $errors[] = 'Passwords must contain at least 12 characters when provided.';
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
                    $imageMime = $fileInfo->file($profileImage['tmp_name']);
                    if (!in_array($imageMime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
                        $imageMime = null;
                        $errors[] = 'Profile images must be JPG, PNG, or WebP files.';
                    }
                }
            }
        } elseif (isset($_FILES['profile_image'])) {
            $errors[] = 'The uploaded profile image is invalid.';
        }

        if ($errors === []) {
            $id = (int) $idInput;
            $isSelfEdit = $id === $currentUser['id'];
            $isAdminRole = in_array(($roles[(int) $formUser['role']] ?? ''), ['admin', 'super_admin'], true);
            $originalRoleName = $roles[$originalRoleId] ?? '';
            $isOriginalAdmin = in_array($originalRoleName, ['admin', 'super_admin'], true);

            if ($isSelfEdit
                && $isOriginalAdmin
                && ($formUser['status'] !== $originalStatus || !$isAdminRole)) {
                $errors[] = 'You cannot disable or demote your own active administrator account.';
            } else {
                $newImagePath = $imagePath;
                if ($imageMime !== null) {
                    $extensionByMime = [
                        'image/jpeg' => 'jpg',
                        'image/png' => 'png',
                        'image/webp' => 'webp',
                    ];
                    $uploadDirectory = __DIR__ . '/uploads/user-profiles';
                    if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0755, true) && !is_dir($uploadDirectory)) {
                        $errors[] = 'The profile image upload folder could not be created.';
                    } else {
                        $fileName = bin2hex(random_bytes(16)) . '.' . $extensionByMime[$imageMime];
                        $imageAbsolutePath = $uploadDirectory . '/' . $fileName;
                        if (!move_uploaded_file($profileImage['tmp_name'], $imageAbsolutePath)) {
                            $errors[] = 'The profile image could not be saved.';
                        } else {
                            $newImagePath = 'uploads/user-profiles/' . $fileName;
                        }
                    }
                }

                if ($errors === []) {
                    try {
                        $database->beginTransaction();
                        $existingStmt = $database->prepare(
                            'SELECT u.id, u.role_id, u.status
                             FROM users u
                             WHERE u.id = :id AND u.school_id = :school_id
                             FOR UPDATE'
                        );
                        $existingStmt->execute(['id' => $id, 'school_id' => $schoolId]);
                        $existingUser = $existingStmt->fetch();

                        if ($existingUser === false) {
                            $database->rollBack();
                            $errors[] = 'The account no longer exists.';
                        } elseif (
                            $existingUser['role_id'] !== null
                            && $existingUser['status'] === 'active'
                            && (($roles[(int) $formUser['role']] ?? '') !== 'admin' || $formUser['status'] !== 'active')
                        ) {
                            // Only enforce last-admin guard when demoting/disabling an active admin
                            $roleStmt = $database->prepare('SELECT name FROM roles WHERE id = :id LIMIT 1');
                            $roleStmt->execute(['id' => $existingUser['role_id']]);
                            $roleRow = $roleStmt->fetch();
                            if ($roleRow !== false && $roleRow['name'] === 'admin') {
                                $adminStmt = $database->prepare(
                                    'SELECT COUNT(*)
                                     FROM users u
                                     JOIN roles r ON r.id = u.role_id
                                     WHERE u.school_id = :school_id
                                       AND u.status = \'active\'
                                       AND r.name = \'admin\''
                                );
                                $adminStmt->execute(['school_id' => $schoolId]);
                                if ((int) $adminStmt->fetchColumn() <= 1) {
                                    $database->rollBack();
                                    $errors[] = 'The last active administrator cannot be demoted or disabled.';
                                }
                            }
                        }

                        if ($errors === []) {
                            $stmt = $database->prepare(
                                'UPDATE users
                                 SET username = :username,
                                     email = :email,
                                     first_name = :first_name,
                                     last_name = :last_name,
                                     image_path = :image_path,
                                     telephone_number = :telephone_number,
                                     role_id = :role_id,
                                     status = :status
                                 WHERE id = :id AND school_id = :school_id'
                            );
                            $stmt->execute([
                                'username' => $formUser['username'],
                                'email' => $formUser['email'],
                                'first_name' => $formUser['first_name'],
                                'last_name' => $formUser['last_name'],
                                'image_path' => $newImagePath,
                                'telephone_number' => null,
                                'role_id' => (int) $formUser['role'],
                                'status' => $formUser['status'],
                                'id' => $id,
                                'school_id' => $schoolId,
                            ]);

                            if ($password !== '') {
                                $passwordUpdate = $database->prepare('UPDATE users SET password_hash = :password_hash WHERE id = :id');
                                $passwordUpdate->execute([
                                    'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                                    'id' => $id,
                                ]);
                            }

                            scms_audit_log('user.update', 'user', $id, ['updated_by' => $currentUser['id']]);
                            $database->commit();
                            $_SESSION['scms_flash_success'] = 'The account was updated.';
                            header('Location: users.php');
                            exit;
                        }
                    } catch (PDOException $exception) {
                        if ($database->inTransaction()) {
                            $database->rollBack();
                        }
                        error_log('SCMS user update database error: ' . $exception->getMessage());
                        $errors[] = $exception->getCode() === '23000'
                            ? 'That username or email already exists.'
                            : 'The account could not be saved. Please try again.';
                    }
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
  <meta name="theme-color" content="#102a43">
  <title>Edit User | SCMS</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
  <link rel="stylesheet" href="assets/css/staff_management.css">
  <link rel="stylesheet" href="assets/css/users.css">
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
      margin: 0; min-height: 100%;
      font-family: "Inter", "Segoe UI", Arial, sans-serif;
      background: var(--bg); color: var(--text);
    }
    a, button, input, select, textarea { font: inherit; }
    .page-shell { display: flex; min-height: 100vh; }
    .content { flex: 1; min-width: 0; padding: 22px 26px 32px; }
    .topbar {
      display: flex; align-items: center; justify-content: flex-end;
      gap: 18px; min-height: 42px; margin-bottom: 22px;
    }
    .user-pill {
      display: flex; align-items: center; gap: 10px;
      padding: 6px 10px 6px 6px;
      border: 1px solid var(--line);
      border-radius: 999px;
      background: rgba(255,255,255,0.8);
    }
    .avatar {
      width: 32px; height: 32px; border-radius: 50%;
      display: grid; place-items: center;
      background: linear-gradient(135deg, #1f7cf3, #0e4ca9);
      color: #fff; font-size: 11px; font-weight: 700;
    }
    .user-pill strong, .user-pill small { display: block; }
    .user-pill strong { font-size: 12px; }
    .user-pill small { color: var(--muted); font-size: 10px; }
    .breadcrumb {
      display: flex; flex-wrap: wrap; align-items: center;
      gap: 8px; margin-bottom: 8px;
      color: var(--muted); font-size: 12px;
    }
    .breadcrumb .current { color: var(--text); font-weight: 600; }
    .page-header { margin-bottom: 18px; }
    .page-header h1 { margin: 0; font-size: clamp(28px, 2vw, 38px); letter-spacing: -0.05em; }
    .page-header p { margin: 8px 0 0; color: var(--muted); font-size: 13px; line-height: 1.55; }
    .form-card {
      max-width: 660px;
      background: var(--card); border: 1px solid var(--line);
      border-radius: 16px; box-shadow: var(--shadow);
      overflow: hidden;
    }
    .card-header {
      display: flex; align-items: center; gap: 10px;
      padding: 18px; border-bottom: 1px solid var(--line);
      background: var(--card);
    }
    .card-icon {
      width: 30px; height: 30px; border-radius: 9px;
      display: grid; place-items: center;
      background: var(--primary-soft); color: var(--primary);
    }
    .card-header h2 { margin: 0; font-size: 15px; }
    .card-header p { margin: 4px 0 0; color: var(--muted); font-size: 11px; }
    .form-body { padding: 10px; }
    .notice {
      margin: 0 20px 16px; padding: 12px 14px;
      border-radius: 10px; font-size: 12px; font-weight: 600;
    }
    .notice.success { color: var(--success); background: var(--success-bg); border: 1px solid rgba(28,157,99,0.22); }
    .notice.error { color: var(--danger); background: var(--danger-bg); border: 1px solid rgba(216,79,101,0.18); }
    .notice ul { margin: 0; padding-left: 18px; }
    .notice li + li { margin-top: 5px; }
    .form-section + .form-section { margin-top: 24px; }
    .section-title {
      margin: 0 0 14px; padding-bottom: 9px;
      border-bottom: 1px solid var(--line);
      color: var(--text); font-size: 13px; font-weight: 700;
    }
    .form-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 10px; }
    .field { display: flex; flex-direction: column; gap: 4px; min-width: 0; }
    .field.full { grid-column: 1 / -1; }
    .field label { color: var(--text); font-size: 12px; font-weight: 700; }
    .required { color: var(--danger); }
    .field input, .field select, .field textarea {
      width: 90%; min-height: 36px; padding: 7px 10px;
      border: 1px solid var(--line); border-radius: 8px;
      background: #fff; color: var(--text); outline: none;
      font-size: 13px;
    }
    .field textarea { min-height: 88px; resize: vertical; }
    .field input:focus, .field select:focus, .field textarea:focus {
      border-color: rgba(29,109,242,0.7);
      box-shadow: 0 0 0 3px rgba(29,109,242,0.12);
    }
    .field small { color: var(--muted); font-size: 10px; line-height: 1.4; }
    .form-actions {
      display: flex; justify-content: flex-end; flex-wrap: wrap;
      gap: 10px; padding-top: 16px; margin-top: 22px;
      border-top: 1px solid var(--line);
    }
    .button, .ghost-button {
      display: inline-flex; align-items: center; justify-content: center;
      min-height: 38px; padding: 0 16px; border-radius: 9px;
      text-decoration: none; font-size: 12px; font-weight: 700;
      cursor: pointer;
    }
    .button {
      border: 1px solid transparent;
      background: linear-gradient(135deg, var(--primary), var(--primary-dark));
      color: #fff; box-shadow: 0 12px 20px rgba(29,109,242,0.16);
    }
    .ghost-button { border: 1px solid var(--line); background: #fff; color: var(--text); }
    .staff-side-column { width: 160px; flex-shrink: 0; }
    .split-layout { display: flex; gap: 12px; align-items: flex-start; }
    .split-main { flex: 1; min-width: 0; }
    @media (min-width: 1025px) {
      .form-grid { grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 12px; }
      .field.full { grid-column: 1 / -1; }
      .split-layout { gap: 20px; }
      .staff-side-column { width: 200px; }
      .split-main { flex: 1; min-width: 0; }
      .form-card { max-width: 700px; border-radius: 16px; }
      .card-header { padding: 20px; }
      .form-body { padding: 20px; }
    }
    @media (max-width: 1024px) and (min-width: 761px) {
      .form-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
      .field.full { grid-column: 1 / -1; }
      .split-layout { gap: 16px; }
      .staff-side-column { width: 180px; }
      .form-card { max-width: 100%; border-radius: 14px; }
      .card-header { padding: 16px; }
      .form-body { padding: 16px; }
    }
    @media (max-width: 760px) {
      .page-shell { display: block; }
      .content { padding: 16px clamp(12px, 3vw, 20px) 16px; }
      .topbar { justify-content: flex-start; margin-bottom: 16px; }
      .form-grid { grid-template-columns: 1fr; gap: 8px; }
      .field.full { grid-column: auto; }
      .form-body { padding: 14px; }
      .field { gap: 4px; }
      .staff-side-column { width: 100%; }
      .split-layout { flex-direction: column; gap: 16px; }
      .form-card { max-width: 100%; border-radius: 12px; }
      .card-header { padding: 16px; }
      .button, .ghost-button { min-height: 48px; padding: 0 20px; font-size: 13px; }
    }
    @media (max-width: 480px) {
      .content { padding: 12px 12px 24px; }
      .form-card { border-radius: 10px; }
      .card-header { padding: 14px; gap: 8px; }
      .card-icon { width: 28px; height: 28px; }
      .card-header h2 { font-size: 15px; }
      .field input, .field select { min-height: 48px; padding: 9px 12px; font-size: 14px; }
      .field label { font-size: 12px; }
      .photo-upload { padding: 10px 8px; gap: 10px; }
      .photo-placeholder { width: 32px; height: 32px; font-size: 24px; }
      .photo-preview { width: 48px; height: 48px; }
      .summary-card-body { padding: 8px; }
      .summary-row { padding: 4px 0; gap: 8px; }
      .summary-label, .summary-value { font-size: 11px; }
    }
    /* Photo upload */
    .photo-upload {
      display: flex; flex-direction: column; align-items: center;
      gap: 10px; padding: 10px 7px;
      border: 2px dashed var(--line); border-radius: 12px;
      background: #fff; color: var(--muted);
      cursor: pointer; transition: border-color .2s, background .2s;
      text-align: center;
    }
    .photo-upload:focus-within, .photo-upload:hover {
      border-color: var(--primary); background: #f1f7ff;
    }
    .photo-placeholder {
      width: 32px; height: 32px; border-radius: 50%;
      display: grid; place-items: center;
      background: var(--primary-soft); color: var(--primary);
      font-size: 26px;
    }
    .photo-preview {
      width: 48px; height: 48px; border-radius: 50%;
      object-fit: cover; border: 2px solid var(--line);
      background: #fff;
    }
    .photo-upload strong { font-size: 11px; color: var(--text); }
    .photo-upload small { color: var(--muted); font-size: 9px; line-height: 1.4; }
    .upload-input { position: absolute; width: 1px; height: 1px; opacity: 0; pointer-events: none; }
    .photo-file-name {
      margin-top: 6px; font-size: 10px; color: var(--muted);
      min-height: 1.2em;
    }
    .photo-card {
      background: var(--card); border: 1px solid var(--line);
      border-radius: 12px; box-shadow: var(--shadow);
      overflow: hidden;
    }
    .photo-card-body { padding: 16px; }
    .photo-card h2 {
      margin: 0 0 12px; font-size: 13px; font-weight: 700;
      color: var(--text); display: flex; align-items: center; gap: 8px;
    }
    .photo-card h2 i { color: var(--primary); font-size: 14px; }
    .summary-card {
      background: var(--card); border: 1px solid var(--line);
      border-radius: 12px; box-shadow: var(--shadow);
      overflow: hidden; margin-top: 12px;
    }
    .summary-card-body { padding: 8px; }
    .summary-card h2 {
      margin: 0 0 12px; font-size: 13px; font-weight: 700;
      color: var(--text); display: flex; align-items: center; gap: 8px;
    }
    .summary-card h2 i { color: var(--primary); font-size: 14px; }
    .summary-row {
      display: flex; align-items: baseline; gap: 8px;
      padding: 4px 0; border-bottom: 1px solid var(--line);
    }
    .summary-row:last-child { border-bottom: 0; }
    .summary-icon {
      width: 24px; color: var(--primary); font-size: 12px;
      text-align: center; flex-shrink: 0;
    }
    .summary-label { color: var(--muted); font-size: 11px; font-weight: 600; }
    .summary-value {
      flex: 1; color: var(--text); font-size: 11px;
      font-weight: 600; min-width: 0;
    }
    .important {
      margin-top: 12px; padding: 10px 12px;
      background: var(--card-alt); border-radius: 9px;
      border-left: 3px solid var(--primary);
    }
    .important strong { color: var(--text); font-size: 11px; }
    .important p { color: var(--muted); font-size: 10px; line-height: 1.5; margin: 4px 0 0; }
    .btn-loading { color: transparent !important; pointer-events: none; position: relative; }
    .btn-loading::after {
      content: ''; position: absolute; width: 14px; height: 14px;
      border: 2px solid rgba(255,255,255,0.35); border-top-color: #fff;
      border-radius: 50%; animation: spin 0.6s linear infinite;
    }
    @keyframes spin { to { transform: rotate(360deg); } }
  </style>
</head>
<body class="users-page">
  <?php include __DIR__ . '/sidebar.php'; ?>

  <div class="page-shell">
    <main class="content">
      <header class="topbar">
        <div style="display:flex;align-items:center;gap:12px;">
          <span class="topbar-icon" aria-hidden="true"><i class="fa-solid fa-pen-to-square"></i></span>
          <div>
            <h1 style="margin:0;font-size:1.5rem;font-weight:700;color:var(--sm-text);letter-spacing:-0.02em;">Edit User</h1>
            <p class="topbar-subtitle">Update account details for an existing user.</p>
          </div>
        </div>
        <div class="topbar-actions">
          <a href="users.php" class="btn btn-outline btn-sm"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Back to users</a>
        </div>
      </header>

      <nav class="breadcrumb" aria-label="Breadcrumb" style="margin-bottom:16px;">
        <a href="dashboard.php"><i class="fa-solid fa-house" aria-hidden="true"></i> Dashboard</a>
        <span class="separator" style="color:var(--sm-text-light);margin:0 6px;">/</span>
        <a href="users.php">Users</a>
        <span class="separator" style="color:var(--sm-text-light);margin:0 6px;">/</span>
        <span class="current" style="color:var(--sm-text);font-weight:500;">Edit user</span>
      </nav>

      <?php if ($errors !== []): ?>
        <div class="notice error">
          <ul><?php foreach ($errors as $e): ?><li><?= scms_escape($e) ?></li><?php endforeach; ?></ul>
        </div>
      <?php endif; ?>

      <div class="split-layout">
        <div class="split-main">
          <section class="form-card">
            <div class="card-header">
              <div class="card-icon"><i class="fa-solid fa-pen-to-square" aria-hidden="true"></i></div>
              <div>
                <h2>Edit account</h2>
                <p>Update the account details below. Leave the password blank to keep the current password.</p>
              </div>
            </div>
            <div class="form-body">
              <form method="post" action="edit_user.php?edit=<?= (int) $formUser['id'] ?>" id="editUserForm" enctype="multipart/form-data" novalidate>
                <input type="hidden" name="csrf_token" value="<?= scms_escape($csrfToken) ?>">
                <input type="hidden" name="id" value="<?= scms_escape($formUser['id']) ?>">
                <div class="form-grid">
                  <div class="field">
                    <label for="first_name">First name <span class="required" title="Required">*</span></label>
                    <input id="first_name" name="first_name" maxlength="80" value="<?= scms_escape($formUser['first_name']) ?>" required autocomplete="given-name">
                  </div>
                  <div class="field">
                    <label for="last_name">Last name <span class="required" title="Required">*</span></label>
                    <input id="last_name" name="last_name" maxlength="80" value="<?= scms_escape($formUser['last_name']) ?>" required autocomplete="family-name">
                  </div>
                  <div class="field full">
                    <label for="username">Username <span class="required" title="Required">*</span></label>
                    <input id="username" name="username" maxlength="100" value="<?= scms_escape($formUser['username']) ?>" required autocomplete="username">
                  </div>
                  <div class="field full">
                    <label for="email">Email <span class="required" title="Required">*</span></label>
                    <input id="email" name="email" type="email" maxlength="254" value="<?= scms_escape($formUser['email']) ?>" required autocomplete="email">
                  </div>
                  <div class="field">
                    <label for="role">Role</label>
                    <select id="role" name="role">
                      <?php foreach ($roles as $roleId => $roleName): ?>
                        <option value="<?= (int) $roleId ?>"<?= (int) $formUser['role'] === $roleId ? ' selected' : '' ?>><?= scms_escape(ucfirst(str_replace('_', ' ', $roleName))) ?></option>
                      <?php endforeach; ?>
                    </select>
                  </div>
                  <div class="field">
                    <label for="status">Status</label>
                    <select id="status" name="status">
                      <?php foreach ($statuses as $status): ?>
                        <option value="<?= scms_escape($status) ?>"<?= $formUser['status'] === $status ? ' selected' : '' ?>><?= scms_escape(ucfirst($status)) ?></option>
                      <?php endforeach; ?>
                    </select>
                  </div>
                  <div class="field full">
                    <label for="password">Password <span style="font-weight:500;color:var(--muted);font-size:0.85rem;">(optional)</span></label>
                    <input id="password" name="password" type="password" minlength="12" maxlength="4096" autocomplete="new-password">
                    <small>Leave blank to keep the current password. If changed, must contain at least 12 characters.</small>
                  </div>
                </div>
                <div class="form-actions">
                  <a class="ghost-button" href="users.php">× &nbsp; Cancel</a>
                  <button class="button" type="submit">▣ &nbsp; Save changes</button>
                </div>
              </form>
            </div>
          </section>
        </div>

        <div class="staff-side-column">
          <section class="photo-card">
            <h2><i class="fa-solid fa-image" aria-hidden="true"></i> Profile Photo</h2>
            <div class="photo-card-body">
              <label class="photo-upload" for="profile_image">
                <img class="photo-preview" id="photoPreview" src="<?= scms_escape($imagePath) ?>" alt="Current profile photo" onerror="this.onerror=null;this.src='assets/images/user-placeholder.svg';">
                <span class="photo-placeholder" id="photoPlaceholder" style="display:none;" aria-hidden="true">
                  <i class="fa-solid fa-image"></i>
                </span>
                <strong><?= $editing ? 'Click to change photo' : 'Click to upload photo' ?></strong>
                <small>PNG, JPG or WebP (Max 5MB)</small>
                <small>Recommended size: 400 × 400 px</small>
                <input class="upload-input" id="profile_image" name="profile_image" type="file" accept="image/jpeg,image/png,image/webp">
              </label>
              <div class="photo-file-name" id="photoFileName" aria-live="polite"></div>
            </div>
          </section>

          <section class="summary-card">
            <h2><i class="fa-solid fa-clipboard-list" aria-hidden="true"></i> Account Summary</h2>
            <div class="summary-card-body">
              <div class="summary-row">
                <span class="summary-icon" aria-hidden="true"><i class="fa-solid fa-user"></i></span>
                <span class="summary-label">Name</span>
                <strong class="summary-value" id="summaryName"><?= scms_escape(trim($formUser['first_name'] . ' ' . $formUser['last_name'])) ?: '—' ?></strong>
              </div>
              <div class="summary-row">
                <span class="summary-icon" aria-hidden="true"><i class="fa-solid fa-envelope"></i></span>
                <span class="summary-label">Email</span>
                <strong class="summary-value" id="summaryEmail"><?= scms_escape($formUser['email']) ?: '—' ?></strong>
              </div>
              <div class="summary-row">
                <span class="summary-icon" aria-hidden="true"><i class="fa-solid fa-user-tag"></i></span>
                <span class="summary-label">Role</span>
                <strong class="summary-value" id="summaryRole"><?= $editing ? scms_escape(ucfirst(str_replace('_', ' ', (string) ($editUser['role_name'] ?? '')))) : '—' ?></strong>
              </div>
              <div class="summary-row">
                <span class="summary-icon" aria-hidden="true"><i class="fa-solid fa-shield-halved"></i></span>
                <span class="summary-label">Status</span>
                <strong class="summary-value" id="summaryStatus"><?= $editing ? scms_escape(ucfirst($formUser['status'])) : '—' ?></strong>
              </div>
            </div>
            <div class="important">
              <strong>✓ &nbsp;Important</strong>
              <p>Changes are saved to the user account. The username and email must remain unique within the system.</p>
            </div>
          </section>
        </div>
      </div>
    </main>
  </div>

  <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
  <script src="assets/js/users.js"></script>
  <script>
    (function() {
      var form = document.getElementById('editUserForm');
      var button = form ? form.querySelector('button[type="submit"]') : null;
      var photoInput = document.getElementById('profile_image');
      var photoPreview = document.getElementById('photoPreview');
      var photoPlaceholder = document.getElementById('photoPlaceholder');
      var photoFileName = document.getElementById('photoFileName');

      if (form && button) {
        form.addEventListener('submit', function() {
          scmsApp.setLoading(button, true);
        });
      }

      if (photoInput && photoPreview && photoPlaceholder && photoFileName) {
        photoInput.addEventListener('change', function() {
          var file = photoInput.files && photoInput.files[0];
          if (file) {
            photoFileName.textContent = file.name;
            photoPreview.src = URL.createObjectURL(file);
            photoPlaceholder.style.display = 'none';
          }
        });
      }

      var summaryName = document.getElementById('summaryName');
      var summaryEmail = document.getElementById('summaryEmail');
      var summaryRole = document.getElementById('summaryRole');
      var summaryStatus = document.getElementById('summaryStatus');
      function updateSummary() {
        var first = document.getElementById('first_name').value.trim();
        var last = document.getElementById('last_name').value.trim();
        var name = (first + ' ' + last).trim() || '—';
        if (summaryName) summaryName.textContent = name;
        if (summaryEmail) summaryEmail.textContent = document.getElementById('email').value.trim() || '—';
        var roleSelect = document.querySelector('select[name="role"]');
        if (summaryRole && roleSelect) summaryRole.textContent = roleSelect.options[roleSelect.selectedIndex].text;
        var statusSelect = document.querySelector('select[name="status"]');
        if (summaryStatus && statusSelect) summaryStatus.textContent = statusSelect.options[statusSelect.selectedIndex].text;
      }
      document.querySelectorAll('#first_name, #last_name, #email, select[name="role"], select[name="status"]').forEach(function(input) {
        input.addEventListener('input', updateSummary);
        input.addEventListener('change', updateSummary);
      });
      updateSummary();
    })();
  </script>
</body>
</html>
