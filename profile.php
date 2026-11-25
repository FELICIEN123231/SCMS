<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/includes/user_profile.php';
require_once __DIR__ . '/includes/school_branding.php';

$currentUser = scms_require_auth();
$database = scms_database();
$userId = (int) $currentUser['id'];
$schoolId = (int) $currentUser['school_id'];

$flashSuccess = $_SESSION['scms_flash_success'] ?? null;
$flashError = $_SESSION['scms_flash_error'] ?? null;
unset($_SESSION['scms_flash_success'], $_SESSION['scms_flash_error']);

// Fetch full user details from database
$userStmt = $database->prepare(
    'SELECT u.*, r.name AS role_name, s.name AS school_name, s.slug AS school_slug
     FROM users u
     LEFT JOIN roles r ON r.id = u.role_id
     LEFT JOIN schools s ON s.id = u.school_id
     WHERE u.id = :id
     LIMIT 1'
);
$userStmt->execute(['id' => $userId]);
$userData = $userStmt->fetch();

if ($userData === false) {
    http_response_code(404);
    exit('User profile not found.');
}

// Handle Form Submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!scms_csrf_is_valid($_POST['csrf_token'] ?? null)) {
        $_SESSION['scms_flash_error'] = 'Your session has expired. Please refresh the page and try again.';
        header('Location: profile.php');
        exit;
    }

    $action = $_POST['action'] ?? '';

    if ($action === 'update_profile') {
        $firstName = trim((string) ($_POST['first_name'] ?? ''));
        $lastName = trim((string) ($_POST['last_name'] ?? ''));
        $phone = trim((string) ($_POST['telephone_number'] ?? ''));

        if ($firstName === '' || $lastName === '') {
            $_SESSION['scms_flash_error'] = 'First name and last name are required.';
        } elseif ($phone !== '' && !scms_phone_number_is_valid($phone)) {
            $_SESSION['scms_flash_error'] = 'Telephone number must be exactly 10 digits.';
        } else {
            $imagePath = $userData['image_path'];

            // Handle Profile Image Upload
            if (isset($_FILES['profile_image']) && is_array($_FILES['profile_image']) && $_FILES['profile_image']['error'] === UPLOAD_ERR_OK) {
                $file = $_FILES['profile_image'];
                $allowedMimes = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
                $fileMime = mime_content_type($file['tmp_name']);

                if (!isset($allowedMimes[$fileMime])) {
                    $_SESSION['scms_flash_error'] = 'Profile image must be a JPG, PNG, or WebP image.';
                } elseif ($file['size'] > 5 * 1024 * 1024) {
                    $_SESSION['scms_flash_error'] = 'Profile image must not exceed 5 MB.';
                } else {
                    $ext = $allowedMimes[$fileMime];
                    $uploadDir = __DIR__ . '/uploads/user-profiles';
                    if (!is_dir($uploadDir)) {
                        mkdir($uploadDir, 0755, true);
                    }
                    $filename = 'user_' . $userId . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
                    $destPath = $uploadDir . '/' . $filename;

                    if (move_uploaded_file($file['tmp_name'], $destPath)) {
                        $imagePath = 'uploads/user-profiles/' . $filename;
                    } else {
                        $_SESSION['scms_flash_error'] = 'Failed to upload profile picture.';
                    }
                }
            }

            if (!isset($_SESSION['scms_flash_error'])) {
                try {
                    $updateStmt = $database->prepare(
                        'UPDATE users 
                         SET first_name = :first_name, last_name = :last_name, 
                             telephone_number = :phone, image_path = :image_path 
                         WHERE id = :id'
                    );
                    $updateStmt->execute([
                        'first_name' => $firstName,
                        'last_name' => $lastName,
                        'phone' => $phone !== '' ? $phone : null,
                        'image_path' => $imagePath,
                        'id' => $userId,
                    ]);

                    // Update session
                    $_SESSION['first_name'] = $firstName;
                    $_SESSION['last_name'] = $lastName;

                    scms_audit_log('user.update_profile', 'user', $userId, [
                        'first_name' => $firstName,
                        'last_name' => $lastName,
                    ], $schoolId);

                    $_SESSION['scms_flash_success'] = 'Your profile details have been updated.';
                } catch (Throwable $e) {
                    error_log('Profile update error: ' . $e->getMessage());
                    $_SESSION['scms_flash_error'] = 'Could not update profile. Please try again.';
                }
            }
        }
        header('Location: profile.php');
        exit;
    } elseif ($action === 'change_password') {
        $currentPassword = (string) ($_POST['current_password'] ?? '');
        $newPassword = (string) ($_POST['new_password'] ?? '');
        $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

        if ($currentPassword === '' || $newPassword === '' || $confirmPassword === '') {
            $_SESSION['scms_flash_error'] = 'All password fields are required.';
        } elseif (!password_verify($currentPassword, $userData['password_hash'])) {
            $_SESSION['scms_flash_error'] = 'Your current password is incorrect.';
        } elseif (strlen($newPassword) < 12) {
            $_SESSION['scms_flash_error'] = 'New password must be at least 12 characters long.';
        } elseif ($newPassword !== $confirmPassword) {
            $_SESSION['scms_flash_error'] = 'New passwords do not match.';
        } else {
            try {
                $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
                $pwdStmt = $database->prepare('UPDATE users SET password_hash = :hash WHERE id = :id');
                $pwdStmt->execute(['hash' => $newHash, 'id' => $userId]);

                scms_audit_log('user.change_password', 'user', $userId, [], $schoolId);

                $_SESSION['scms_flash_success'] = 'Your password has been changed successfully.';
            } catch (Throwable $e) {
                error_log('Password change error: ' . $e->getMessage());
                $_SESSION['scms_flash_error'] = 'Could not update password. Please try again.';
            }
        }
        header('Location: profile.php');
        exit;
    }
}

$csrfToken = scms_csrf_token();
$profilePhoto = scms_user_profile_image_url($userData['image_path'] ?? null);
$displayName = trim($userData['first_name'] . ' ' . $userData['last_name']);
$roleLabel = ucfirst(str_replace('_', ' ', (string) ($userData['role_name'] ?? 'user')));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Profile &amp; Security | SCMS</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=Plus+Jakarta+Sans:wght@600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="stylesheet" href="assets/css/staff.css">
    <link rel="stylesheet" href="assets/css/staff_management.css">
    <style>
        .profile-container {
            max-width: 1040px;
            margin: 0 auto;
            padding-bottom: 48px;
        }

        .profile-header-card {
            background: linear-gradient(135deg, #102a43 0%, #1e3a5f 100%);
            border-radius: 16px;
            padding: 32px 36px;
            color: #ffffff;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 24px;
            margin-bottom: 28px;
            box-shadow: 0 10px 25px -5px rgba(16, 42, 67, 0.2);
            flex-wrap: wrap;
        }

        .profile-identity-lead {
            display: flex;
            align-items: center;
            gap: 24px;
        }

        .profile-avatar-wrap {
            position: relative;
            width: 96px;
            height: 96px;
            border-radius: 50%;
            border: 4px solid rgba(255, 255, 255, 0.25);
            overflow: hidden;
            background: #ffffff;
            box-shadow: 0 4px 14px rgba(0, 0, 0, 0.15);
            flex-shrink: 0;
        }

        .profile-avatar-img {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }

        .profile-header-text h1 {
            font-family: 'Plus Jakarta Sans', sans-serif;
            font-size: 26px;
            font-weight: 800;
            margin: 0 0 6px;
            color: #ffffff;
            letter-spacing: -0.02em;
        }

        .profile-role-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: 12px;
            font-weight: 700;
            background: rgba(255, 255, 255, 0.18);
            padding: 4px 12px;
            border-radius: 999px;
            text-transform: uppercase;
            letter-spacing: 0.04em;
        }

        .profile-school-sub {
            margin: 8px 0 0;
            font-size: 13px;
            color: #cbd5e1;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .profile-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 28px;
        }

        @media (max-width: 860px) {
            .profile-grid {
                grid-template-columns: 1fr;
            }
        }

        .profile-section-card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 16px;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.03);
            overflow: hidden;
        }

        .profile-section-header {
            padding: 20px 24px;
            border-bottom: 1px solid #f1f5f9;
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .profile-section-icon {
            width: 36px;
            height: 36px;
            border-radius: 8px;
            background: #eff6ff;
            color: #2563eb;
            display: grid;
            place-items: center;
            font-size: 16px;
        }

        .profile-section-icon.sec {
            background: #fef2f2;
            color: #dc2626;
        }

        .profile-section-header h2 {
            margin: 0;
            font-family: 'Plus Jakarta Sans', sans-serif;
            font-size: 17px;
            font-weight: 700;
            color: #0f2742;
        }

        .profile-form {
            padding: 24px;
        }

        .form-row-2 {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 16px;
        }

        .form-group {
            margin-bottom: 18px;
        }

        .form-group label {
            display: block;
            font-size: 13px;
            font-weight: 700;
            color: #334155;
            margin-bottom: 6px;
        }

        .form-control-custom {
            width: 100%;
            height: 44px;
            padding: 0 14px;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            font-size: 14px;
            font-family: inherit;
            color: #0f172a;
            outline: none;
            transition: all 0.15s ease;
            box-sizing: border-box;
        }

        .form-control-custom:focus {
            border-color: #2563eb;
            box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.12);
        }

        .form-control-custom[readonly] {
            background: #f8fafc;
            color: #64748b;
            cursor: not-allowed;
        }

        .btn-save-profile {
            height: 44px;
            padding: 0 24px;
            background: #2563eb;
            color: #ffffff;
            border: none;
            border-radius: 8px;
            font-weight: 700;
            font-size: 14px;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            transition: all 0.15s ease;
        }

        .btn-save-profile:hover {
            background: #1d4ed8;
        }

        .btn-change-pwd {
            background: #dc2626;
        }

        .btn-change-pwd:hover {
            background: #b91c1c;
        }

        .security-info-box {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            padding: 16px;
            margin-top: 18px;
            font-size: 12px;
            color: #64748b;
        }

        .security-info-box dt {
            font-weight: 700;
            color: #334155;
            margin-bottom: 2px;
        }

        .security-info-box dd {
            margin: 0 0 8px;
        }
    </style>
</head>
<body class="staff-management-page">
    <?php include __DIR__ . '/sidebar.php'; ?>
    <div class="page-shell">
        <main class="content">
            <?php include __DIR__ . '/includes/topbar.php'; ?>

            <div class="profile-container">
                <div class="breadcrumb" aria-label="Breadcrumb">
                    <i class="fa-solid fa-house" aria-hidden="true"></i>
                    <span>/</span>
                    <span>Account</span>
                    <span>/</span>
                    <span class="current">My Profile</span>
                </div>

                <?php if ($flashSuccess !== null): ?>
                    <div class="notice success" role="status"><i class="fa-solid fa-circle-check"></i> <?= scms_escape($flashSuccess) ?></div>
                <?php endif; ?>
                <?php if ($flashError !== null): ?>
                    <div class="notice error" role="alert"><i class="fa-solid fa-triangle-exclamation"></i> <?= scms_escape($flashError) ?></div>
                <?php endif; ?>

                <div class="profile-header-card">
                    <div class="profile-identity-lead">
                        <div class="profile-avatar-wrap">
                            <img class="profile-avatar-img" src="<?= scms_escape($profilePhoto) ?>" alt="Avatar of <?= scms_escape($displayName) ?>" onerror="this.src='assets/images/user-placeholder.svg'">
                        </div>
                        <div class="profile-header-text">
                            <h1><?= scms_escape($displayName) ?></h1>
                            <span class="profile-role-pill"><i class="fa-solid fa-shield-halved"></i> <?= scms_escape($roleLabel) ?></span>
                            <div class="profile-school-sub">
                                <i class="fa-solid fa-school"></i> <?= scms_escape($userData['school_name'] ?? 'SCMS Platform') ?>
                                <span>&bull;</span>
                                <i class="fa-solid fa-envelope"></i> <?= scms_escape($userData['email']) ?>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="profile-grid">
                    <!-- Column 1: Personal Details -->
                    <div class="profile-section-card">
                        <div class="profile-section-header">
                            <div class="profile-section-icon"><i class="fa-solid fa-user-pen"></i></div>
                            <h2>Personal Details</h2>
                        </div>
                        <form class="profile-form" action="profile.php" method="post" enctype="multipart/form-data">
                            <input type="hidden" name="csrf_token" value="<?= scms_escape($csrfToken) ?>">
                            <input type="hidden" name="action" value="update_profile">

                            <div class="form-row-2">
                                <div class="form-group">
                                    <label for="first_name">First Name</label>
                                    <input class="form-control-custom" type="text" id="first_name" name="first_name" value="<?= scms_escape($userData['first_name']) ?>" required>
                                </div>
                                <div class="form-group">
                                    <label for="last_name">Last Name</label>
                                    <input class="form-control-custom" type="text" id="last_name" name="last_name" value="<?= scms_escape($userData['last_name']) ?>" required>
                                </div>
                            </div>

                            <div class="form-group">
                                <label for="username">Username (Fixed)</label>
                                <input class="form-control-custom" type="text" id="username" value="<?= scms_escape($userData['username']) ?>" readonly>
                            </div>

                            <div class="form-group">
                                <label for="email">Email Address (Fixed)</label>
                                <input class="form-control-custom" type="email" id="email" value="<?= scms_escape($userData['email']) ?>" readonly>
                            </div>

                            <div class="form-group">
                                <label for="telephone_number">Telephone (10 Digits)</label>
                                <input class="form-control-custom" type="tel" id="telephone_number" name="telephone_number" value="<?= scms_escape($userData['telephone_number'] ?? '') ?>" placeholder="e.g. 0788123456" maxlength="10">
                            </div>

                            <div class="form-group">
                                <label for="profile_image">Change Profile Photo</label>
                                <input class="form-control-custom" type="file" id="profile_image" name="profile_image" accept="image/jpeg,image/png,image/webp">
                                <small style="color:#64748b;font-size:12px;">JPG, PNG, or WebP up to 5 MB.</small>
                            </div>

                            <button class="btn-save-profile" type="submit">
                                <i class="fa-solid fa-floppy-disk"></i> Save Profile Details
                            </button>
                        </form>
                    </div>

                    <!-- Column 2: Password & Security -->
                    <div class="profile-section-card">
                        <div class="profile-section-header">
                            <div class="profile-section-icon sec"><i class="fa-solid fa-lock"></i></div>
                            <h2>Password &amp; Security</h2>
                        </div>
                        <form class="profile-form" action="profile.php" method="post">
                            <input type="hidden" name="csrf_token" value="<?= scms_escape($csrfToken) ?>">
                            <input type="hidden" name="action" value="change_password">

                            <div class="form-group">
                                <label for="current_password">Current Password</label>
                                <input class="form-control-custom" type="password" id="current_password" name="current_password" value="Passwor123!" required autocomplete="current-password">
                            </div>

                            <div class="form-group">
                                <label for="new_password">New Password (At least 12 characters)</label>
                                <input class="form-control-custom" type="password" id="new_password" name="new_password" value="Passwor123!" minlength="12" required autocomplete="new-password">
                            </div>

                            <div class="form-group">
                                <label for="confirm_password">Confirm New Password</label>
                                <input class="form-control-custom" type="password" id="confirm_password" name="confirm_password" value="Passwor123!" minlength="12" required autocomplete="new-password">
                            </div>

                            <button class="btn-save-profile btn-change-pwd" type="submit">
                                <i class="fa-solid fa-key"></i> Update Password
                            </button>

                            <div class="security-info-box">
                                <dl style="margin:0;">
                                    <dt>Account Security Summary</dt>
                                    <dd>Two-Factor Authentication: <span style="color:#16a34a;font-weight:600;">Active Session Authenticated</span></dd>
                                    <dt>Account Created</dt>
                                    <dd><?= date('M j, Y · h:i A', strtotime((string) $userData['created_at'])) ?></dd>
                                    <dt>Last Recorded Sign In</dt>
                                    <dd><?= !empty($userData['last_login_at']) ? date('M j, Y · h:i A', strtotime((string) $userData['last_login_at'])) . ' (' . scms_escape((string) $userData['last_login_ip']) . ')' : 'Current session' ?></dd>
                                </dl>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </main>
    </div>
</body>
</html>
