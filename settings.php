<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/includes/school_branding.php';
require_once __DIR__ . '/includes/user_profile.php';

$currentUser = scms_require_auth();
scms_require_permission('admin.settings');

$database = scms_database();
$isSuperAdmin = ($currentUser['role'] === 'super_admin');
$sessionSchoolId = scms_current_tenant();

$flashSuccess = $_SESSION['scms_flash_success'] ?? null;
$flashError = $_SESSION['scms_flash_error'] ?? null;
unset($_SESSION['scms_flash_success'], $_SESSION['scms_flash_error']);

// Resolve target school
$schools = [];
if ($isSuperAdmin) {
    $schoolsStmt = $database->query('SELECT id, name, slug FROM schools ORDER BY name');
    $schools = $schoolsStmt->fetchAll();
} else {
    $schoolsStmt = $database->prepare('SELECT id, name, slug FROM schools WHERE id = :id');
    $schoolsStmt->execute(['id' => $sessionSchoolId]);
    $schools = $schoolsStmt->fetchAll();
}

$schoolIds = array_map(fn($s) => (int) $s['id'], $schools);
$selectedSchoolId = $isSuperAdmin ? ($schoolIds[0] ?? 0) : (int) ($sessionSchoolId ?? 0);
$reqSchoolId = filter_var($_GET['school_id'] ?? null, FILTER_VALIDATE_INT);
if ($reqSchoolId !== false && $reqSchoolId !== null && in_array((int) $reqSchoolId, $schoolIds, true)) {
    $selectedSchoolId = (int) $reqSchoolId;
}

if ($selectedSchoolId < 1) {
    http_response_code(400);
    exit('No school available for settings.');
}

// Fetch current school record
$schoolStmt = $database->prepare('SELECT * FROM schools WHERE id = :id LIMIT 1');
$schoolStmt->execute(['id' => $selectedSchoolId]);
$school = $schoolStmt->fetch();

if ($school === false) {
    http_response_code(404);
    exit('School record not found.');
}

// Handle Settings Form Submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!scms_csrf_is_valid($_POST['csrf_token'] ?? null)) {
        $_SESSION['scms_flash_error'] = 'Your session expired. Please refresh the page and try again.';
        header('Location: settings.php?school_id=' . $selectedSchoolId);
        exit;
    }

    $action = $_POST['action'] ?? '';

    if ($action === 'save_branding') {
        $schoolName = trim((string) ($_POST['school_name'] ?? ''));
        $schoolType = trim((string) ($_POST['school_type'] ?? ''));
        $academicYear = trim((string) ($_POST['academic_year'] ?? ''));
        $phone = trim((string) ($_POST['phone'] ?? ''));
        $email = trim((string) ($_POST['email'] ?? ''));
        $website = trim((string) ($_POST['website'] ?? ''));
        $district = trim((string) ($_POST['district'] ?? ''));
        $province = trim((string) ($_POST['province'] ?? ''));
        $primaryColor = trim((string) ($_POST['primary_color'] ?? '#102a43'));
        $secondaryColor = trim((string) ($_POST['secondary_color'] ?? '#138a83'));

        // Validate hex colors
        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $primaryColor)) {
            $primaryColor = '#102a43';
        }
        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $secondaryColor)) {
            $secondaryColor = '#138a83';
        }

        if ($schoolName === '') {
            $_SESSION['scms_flash_error'] = 'School name is required.';
        } elseif ($phone !== '' && !scms_phone_number_is_valid($phone)) {
            $_SESSION['scms_flash_error'] = 'School phone number must be exactly 10 digits.';
        } else {
            $logoUrl = $school['logo_url'];
            $logoVersion = (int) ($school['logo_version'] ?? 1);

            // Handle Logo Upload
            if (isset($_FILES['school_logo']) && is_array($_FILES['school_logo']) && $_FILES['school_logo']['error'] === UPLOAD_ERR_OK) {
                $file = $_FILES['school_logo'];
                $allowed = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];
                $mime = mime_content_type($file['tmp_name']);

                if (!isset($allowed[$mime])) {
                    $_SESSION['scms_flash_error'] = 'Logo must be a PNG, JPG, or WebP image.';
                } elseif ($file['size'] > 2 * 1024 * 1024) {
                    $_SESSION['scms_flash_error'] = 'Logo file size must not exceed 2 MB.';
                } else {
                    $uploadDir = __DIR__ . '/uploads/school-logos';
                    if (!is_dir($uploadDir)) {
                        mkdir($uploadDir, 0755, true);
                    }
                    $filename = 'logo_' . $selectedSchoolId . '_' . bin2hex(random_bytes(6)) . '.' . $allowed[$mime];
                    $targetPath = $uploadDir . '/' . $filename;
                    if (move_uploaded_file($file['tmp_name'], $targetPath)) {
                        $logoUrl = 'uploads/school-logos/' . $filename;
                        $logoVersion++;
                    } else {
                        $_SESSION['scms_flash_error'] = 'Failed to upload school logo.';
                    }
                }
            }

            if (!isset($_SESSION['scms_flash_error'])) {
                try {
                    $updateStmt = $database->prepare(
                        'UPDATE schools
                         SET name = :name, school_type = :school_type, academic_year = :academic_year,
                             phone = :phone, email = :email, website = :website,
                             district = :district, province = :province,
                             primary_color = :primary_color, secondary_color = :secondary_color,
                             logo_url = :logo_url, logo_version = :logo_version
                         WHERE id = :id'
                    );
                    $updateStmt->execute([
                        'name' => $schoolName,
                        'school_type' => $schoolType,
                        'academic_year' => $academicYear,
                        'phone' => $phone,
                        'email' => $email,
                        'website' => $website,
                        'district' => $district,
                        'province' => $province,
                        'primary_color' => $primaryColor,
                        'secondary_color' => $secondaryColor,
                        'logo_url' => $logoUrl,
                        'logo_version' => $logoVersion,
                        'id' => $selectedSchoolId,
                    ]);

                    scms_audit_log('school.update_settings', 'school', $selectedSchoolId, [
                        'name' => $schoolName,
                        'primary_color' => $primaryColor,
                    ], $selectedSchoolId);

                    $_SESSION['scms_flash_success'] = 'School branding and details have been updated successfully.';
                } catch (Throwable $e) {
                    error_log('Settings save error: ' . $e->getMessage());
                    $_SESSION['scms_flash_error'] = 'Failed to update settings. Please check values and try again.';
                }
            }
        }
        header('Location: settings.php?school_id=' . $selectedSchoolId);
        exit;
    }
}

// Fetch migration history for system info tab
$migrations = [];
try {
    $migStmt = $database->query('SELECT version, applied_at FROM schema_migrations ORDER BY version DESC');
    $migrations = $migStmt->fetchAll();
} catch (Throwable $e) {
    // schema_migrations might not be created yet in fresh setup
}

$csrfToken = scms_csrf_token();
$branding = [
    'name' => $school['name'],
    'slug' => $school['slug'],
    'logo_url' => $school['logo_url'],
    'logo_version' => $school['logo_version'],
    'primary_color' => $school['primary_color'],
    'secondary_color' => $school['secondary_color'],
];
$logoUrl = scms_school_logo_url($branding);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>School &amp; System Settings | SCMS</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=Plus+Jakarta+Sans:wght@600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="stylesheet" href="assets/css/staff.css">
    <link rel="stylesheet" href="assets/css/staff_management.css">
    <style>
        .settings-container {
            max-width: 1080px;
            margin: 0 auto;
            padding-bottom: 50px;
        }

        .settings-header-banner {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 24px;
            flex-wrap: wrap;
            gap: 16px;
        }

        .settings-tabs-nav {
            display: flex;
            gap: 8px;
            background: #e2e8f0;
            padding: 6px;
            border-radius: 12px;
            margin-bottom: 24px;
            flex-wrap: wrap;
        }

        .settings-tab-btn {
            background: transparent;
            border: none;
            padding: 10px 20px;
            font-size: 14px;
            font-weight: 700;
            color: #475569;
            border-radius: 8px;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            transition: all 0.15s ease;
        }

        .settings-tab-btn:hover {
            color: #0f172a;
        }

        .settings-tab-btn.active {
            background: #ffffff;
            color: #1e40af;
            box-shadow: 0 2px 6px rgba(0, 0, 0, 0.08);
        }

        .settings-tab-content {
            display: none;
            animation: fadeIn 0.2s ease-out;
        }

        .settings-tab-content.active {
            display: block;
        }

        .settings-panel {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 16px;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.03);
            overflow: hidden;
            padding: 32px;
        }

        .panel-heading {
            margin: 0 0 24px;
            font-family: 'Plus Jakarta Sans', sans-serif;
            font-size: 20px;
            font-weight: 800;
            color: #0f2742;
            padding-bottom: 12px;
            border-bottom: 1px solid #f1f5f9;
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .panel-heading i {
            color: #2563eb;
        }

        .settings-grid-2 {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 20px;
        }

        @media (max-width: 768px) {
            .settings-grid-2 {
                grid-template-columns: 1fr;
            }
        }

        .form-group {
            margin-bottom: 20px;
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

        .color-picker-wrap {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .color-input-swatch {
            width: 44px;
            height: 44px;
            padding: 2px;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            cursor: pointer;
            background: #ffffff;
        }

        .logo-preview-box {
            display: flex;
            align-items: center;
            gap: 20px;
            padding: 16px;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            margin-bottom: 16px;
        }

        .logo-preview-img {
            max-width: 80px;
            max-height: 80px;
            object-fit: contain;
            background: #ffffff;
            padding: 6px;
            border-radius: 8px;
            border: 1px solid #e2e8f0;
        }

        .btn-submit-settings {
            height: 46px;
            padding: 0 28px;
            background: #2563eb;
            color: #ffffff;
            border: none;
            border-radius: 8px;
            font-size: 14px;
            font-weight: 700;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            transition: all 0.15s ease;
        }

        .btn-submit-settings:hover {
            background: #1d4ed8;
        }

        .sys-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 13px;
        }

        .sys-table th, .sys-table td {
            padding: 10px 14px;
            border-bottom: 1px solid #e2e8f0;
            text-align: left;
        }

        .sys-table th {
            background: #f8fafc;
            font-weight: 700;
            color: #475569;
        }

        .badge-migration {
            background: #e0f2fe;
            color: #0369a1;
            padding: 3px 8px;
            border-radius: 4px;
            font-weight: 600;
            font-family: monospace;
        }
    </style>
</head>
<body class="staff-management-page">
    <?php include __DIR__ . '/sidebar.php'; ?>
    <div class="page-shell">
        <main class="content">
            <?php include __DIR__ . '/includes/topbar.php'; ?>

            <div class="settings-container">
                <div class="breadcrumb" aria-label="Breadcrumb">
                    <i class="fa-solid fa-house" aria-hidden="true"></i>
                    <span>/</span>
                    <span>Administration</span>
                    <span>/</span>
                    <span class="current">Settings</span>
                </div>

                <div class="settings-header-banner">
                    <div>
                        <h1 style="font-family:'Plus Jakarta Sans',sans-serif;font-size:26px;font-weight:800;color:#0f2742;margin:0 0 6px;">School &amp; System Settings</h1>
                        <p style="margin:0;color:#64748b;font-size:14px;">Manage identity branding, issuance configurations, and platform status.</p>
                    </div>

                    <?php if ($isSuperAdmin && count($schools) > 1): ?>
                        <div>
                            <form method="get" action="settings.php" style="display:flex;align-items:center;gap:8px;">
                                <label for="school_select" style="font-size:13px;font-weight:700;color:#334155;">School:</label>
                                <select class="form-control-custom" id="school_select" name="school_id" onchange="this.form.submit()" style="height:38px;padding:0 10px;">
                                    <?php foreach ($schools as $s): ?>
                                        <option value="<?= (int) $s['id'] ?>" <?= (int) $s['id'] === $selectedSchoolId ? 'selected' : '' ?>>
                                            <?= scms_escape($s['name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </form>
                        </div>
                    <?php endif; ?>
                </div>

                <?php if ($flashSuccess !== null): ?>
                    <div class="notice success" role="status"><i class="fa-solid fa-circle-check"></i> <?= scms_escape($flashSuccess) ?></div>
                <?php endif; ?>
                <?php if ($flashError !== null): ?>
                    <div class="notice error" role="alert"><i class="fa-solid fa-triangle-exclamation"></i> <?= scms_escape($flashError) ?></div>
                <?php endif; ?>

                <div class="settings-tabs-nav" role="tablist">
                    <button type="button" class="settings-tab-btn active" id="tab-brand" role="tab" onclick="switchSettingsTab('brand')">
                        <i class="fa-solid fa-palette"></i> School Branding
                    </button>
                    <button type="button" class="settings-tab-btn" id="tab-cards" role="tab" onclick="switchSettingsTab('cards')">
                        <i class="fa-solid fa-id-card"></i> ID Card Policies
                    </button>
                    <button type="button" class="settings-tab-btn" id="tab-sys" role="tab" onclick="switchSettingsTab('sys')">
                        <i class="fa-solid fa-server"></i> System Health &amp; DB
                    </button>
                </div>

                <!-- Tab 1: School Branding -->
                <div class="settings-tab-content active" id="content-brand">
                    <div class="settings-panel">
                        <h2 class="panel-heading"><i class="fa-solid fa-school"></i> School Profile &amp; Visual Identity</h2>
                        <form action="settings.php?school_id=<?= $selectedSchoolId ?>" method="post" enctype="multipart/form-data">
                            <input type="hidden" name="csrf_token" value="<?= scms_escape($csrfToken) ?>">
                            <input type="hidden" name="action" value="save_branding">

                            <div class="settings-grid-2">
                                <div class="form-group">
                                    <label for="school_name">Official School Name</label>
                                    <input class="form-control-custom" type="text" id="school_name" name="school_name" value="<?= scms_escape($school['name']) ?>" required>
                                </div>
                                <div class="form-group">
                                    <label for="school_type">School Category / Type</label>
                                    <input class="form-control-custom" type="text" id="school_type" name="school_type" value="<?= scms_escape($school['school_type'] ?? 'Secondary School') ?>" placeholder="e.g. Secondary School, Academy">
                                </div>
                            </div>

                            <div class="settings-grid-2">
                                <div class="form-group">
                                    <label for="academic_year">Active Academic Year</label>
                                    <input class="form-control-custom" type="text" id="academic_year" name="academic_year" value="<?= scms_escape($school['academic_year'] ?? '2025 - 2026') ?>" placeholder="e.g. 2025 - 2026">
                                </div>
                                <div class="form-group">
                                    <label for="phone">Official Telephone (10 Digits)</label>
                                    <input class="form-control-custom" type="tel" id="phone" name="phone" value="<?= scms_escape($school['phone'] ?? '') ?>" placeholder="e.g. 0788123456" maxlength="10">
                                </div>
                            </div>

                            <div class="settings-grid-2">
                                <div class="form-group">
                                    <label for="email">Contact Email</label>
                                    <input class="form-control-custom" type="email" id="email" name="email" value="<?= scms_escape($school['email'] ?? '') ?>" placeholder="info@school.edu">
                                </div>
                                <div class="form-group">
                                    <label for="website">Website Address</label>
                                    <input class="form-control-custom" type="text" id="website" name="website" value="<?= scms_escape($school['website'] ?? '') ?>" placeholder="https://school.edu">
                                </div>
                            </div>

                            <div class="settings-grid-2">
                                <div class="form-group">
                                    <label for="district">District / City</label>
                                    <input class="form-control-custom" type="text" id="district" name="district" value="<?= scms_escape($school['district'] ?? '') ?>">
                                </div>
                                <div class="form-group">
                                    <label for="province">Province / Region</label>
                                    <input class="form-control-custom" type="text" id="province" name="province" value="<?= scms_escape($school['province'] ?? '') ?>">
                                </div>
                            </div>

                            <div class="settings-grid-2">
                                <div class="form-group">
                                    <label for="primary_color">Primary Brand Color (Card Headers / Accents)</label>
                                    <div class="color-picker-wrap">
                                        <input class="color-input-swatch" type="color" id="primary_swatch" value="<?= scms_escape($school['primary_color'] ?? '#102a43') ?>" oninput="document.getElementById('primary_color').value = this.value">
                                        <input class="form-control-custom" type="text" id="primary_color" name="primary_color" value="<?= scms_escape($school['primary_color'] ?? '#102a43') ?>" oninput="document.getElementById('primary_swatch').value = this.value">
                                    </div>
                                </div>
                                <div class="form-group">
                                    <label for="secondary_color">Secondary Brand Color</label>
                                    <div class="color-picker-wrap">
                                        <input class="color-input-swatch" type="color" id="secondary_swatch" value="<?= scms_escape($school['secondary_color'] ?? '#138a83') ?>" oninput="document.getElementById('secondary_color').value = this.value">
                                        <input class="form-control-custom" type="text" id="secondary_color" name="secondary_color" value="<?= scms_escape($school['secondary_color'] ?? '#138a83') ?>" oninput="document.getElementById('secondary_swatch').value = this.value">
                                    </div>
                                </div>
                            </div>

                            <div class="form-group">
                                <label>Official School Crest / Logo</label>
                                <div class="logo-preview-box">
                                    <?php if ($logoUrl): ?>
                                        <img class="logo-preview-img" src="<?= scms_escape($logoUrl) ?>" alt="Current School Logo">
                                    <?php endif; ?>
                                    <div>
                                        <strong>Current Logo File</strong>
                                        <p style="margin:2px 0 0;font-size:12px;color:#64748b;">Logo Version: v<?= (int) ($school['logo_version'] ?? 1) ?></p>
                                    </div>
                                </div>
                                <input class="form-control-custom" type="file" name="school_logo" accept="image/png,image/jpeg,image/webp">
                                <small style="color:#64748b;font-size:12px;">Upload PNG, JPEG, or WebP up to 2 MB. Changing the logo automatically increments the cache-busting version.</small>
                            </div>

                            <button class="btn-submit-settings" type="submit">
                                <i class="fa-solid fa-floppy-disk"></i> Save School Settings
                            </button>
                        </form>
                    </div>
                </div>

                <!-- Tab 2: ID Card Policies -->
                <div class="settings-tab-content" id="content-cards">
                    <div class="settings-panel">
                        <h2 class="panel-heading"><i class="fa-solid fa-id-card-clip"></i> ID Card Generation Policies</h2>
                        <div class="settings-grid-2">
                            <div class="form-group">
                                <label>Card Numbering Sequence</label>
                                <input class="form-control-custom" type="text" value="<?= strtoupper(substr($school['slug'] ?? 'SCM', 0, 7)) ?>-SD-XXXX / -ST-XXXX" readonly>
                                <small style="color:#64748b;font-size:12px;">Format generated sequentially under transaction lock per school.</small>
                            </div>
                            <div class="form-group">
                                <label>Standard Expiration Interval</label>
                                <input class="form-control-custom" type="text" value="End of Academic Year (Annual)" readonly>
                                <small style="color:#64748b;font-size:12px;">Default card duration matches academic session.</small>
                            </div>
                        </div>

                        <div style="background:#f8fafc;padding:18px;border-radius:10px;border:1px solid #e2e8f0;margin-top:16px;">
                            <h3 style="margin:0 0 8px;font-size:15px;font-weight:700;color:#0f2742;">Template Synchronization</h3>
                            <p style="margin:0 0 14px;font-size:13px;color:#64748b;">Active student and staff templates are loaded dynamically from the Card Templates gallery.</p>
                            <a href="templates.php" class="btn-submit-settings" style="text-decoration:none;">
                                <i class="fa-solid fa-layer-group"></i> Manage Card Templates
                            </a>
                        </div>
                    </div>
                </div>

                <!-- Tab 3: System Health -->
                <div class="settings-tab-content" id="content-sys">
                    <div class="settings-panel">
                        <h2 class="panel-heading"><i class="fa-solid fa-server"></i> System Health &amp; Database Migrations</h2>
                        
                        <div class="settings-grid-2" style="margin-bottom:24px;">
                            <div style="background:#f8fafc;padding:16px;border-radius:10px;border:1px solid #e2e8f0;">
                                <div style="font-size:12px;font-weight:700;color:#64748b;text-transform:uppercase;">Application Platform</div>
                                <div style="font-size:16px;font-weight:800;color:#0f2742;margin-top:4px;">SCMS v2.0 Enterprise</div>
                            </div>
                            <div style="background:#f8fafc;padding:16px;border-radius:10px;border:1px solid #e2e8f0;">
                                <div style="font-size:12px;font-weight:700;color:#64748b;text-transform:uppercase;">PHP Runtime</div>
                                <div style="font-size:16px;font-weight:800;color:#0f2742;margin-top:4px;">PHP <?= PHP_VERSION ?></div>
                            </div>
                        </div>

                        <h3 style="font-size:15px;font-weight:700;margin:0 0 12px;color:#0f2742;">Applied Database Migrations (<?= count($migrations) ?>)</h3>
                        <div style="max-height:360px;overflow-y:auto;border:1px solid #e2e8f0;border-radius:8px;">
                            <table class="sys-table">
                                <thead>
                                    <tr>
                                        <th>Migration Version</th>
                                        <th>Applied Date / Time</th>
                                        <th>Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if ($migrations === []): ?>
                                        <tr><td colspan="3" style="text-align:center;color:#64748b;">No recorded migrations found.</td></tr>
                                    <?php else: ?>
                                        <?php foreach ($migrations as $m): ?>
                                            <tr>
                                                <td><span class="badge-migration"><?= scms_escape($m['version']) ?></span></td>
                                                <td><?= scms_escape($m['applied_at']) ?></td>
                                                <td><span style="color:#16a34a;font-weight:700;"><i class="fa-solid fa-check"></i> Applied</span></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </main>
    </div>

    <script>
        function switchSettingsTab(tab) {
            document.querySelectorAll('.settings-tab-btn').forEach(b => b.classList.remove('active'));
            document.querySelectorAll('.settings-tab-content').forEach(c => c.classList.remove('active'));

            document.getElementById('tab-' + tab).classList.add('active');
            document.getElementById('content-' + tab).classList.add('active');
        }
    </script>
</body>
</html>
