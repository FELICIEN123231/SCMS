<?php

declare(strict_types=1);

require_once __DIR__ . '/auth.php';

$user = scms_require_auth();
if ($user['role'] !== 'super_admin') {
    http_response_code(403);
    exit('You do not have permission to manage schools.');
}

$schoolIdInput = $_GET['id'] ?? null;
$schoolId = is_scalar($schoolIdInput) ? filter_var((string) $schoolIdInput, FILTER_VALIDATE_INT) : false;
if ($schoolId === false || $schoolId < 1) {
    http_response_code(400);
    exit('A valid school ID is required.');
}

try {
    $database = scms_database();
    $schoolStatement = $database->prepare('SELECT * FROM schools WHERE id = :id LIMIT 1');
    $schoolStatement->execute(['id' => $schoolId]);
    $school = $schoolStatement->fetch();
} catch (PDOException $exception) {
    error_log('SCMS edit school load error: ' . $exception->getMessage());
    http_response_code(503);
    exit('School details are temporarily unavailable. Please try again later.');
} catch (RuntimeException $exception) {
    error_log('SCMS edit school configuration error: ' . $exception->getMessage());
    http_response_code(503);
    exit('The school management service is not configured. Please contact the system administrator.');
}
if ($school === false) {
    http_response_code(404);
    exit('The school could not be found.');
}

$errors = [];
$successMessage = '';
$formValues = [
    'name' => (string) $school['name'],
    'slug' => (string) $school['slug'],
    'school_type' => (string) ($school['school_type'] ?? ''),
    'academic_year' => (string) ($school['academic_year'] ?? ''),
    'phone' => (string) ($school['phone'] ?? ''),
    'email' => (string) ($school['email'] ?? ''),
    'website' => (string) ($school['website'] ?? ''),
    'location' => (string) ($school['location'] ?? ''),
    'district' => (string) ($school['district'] ?? ''),
    'province' => (string) ($school['province'] ?? ''),
    'description' => (string) ($school['description'] ?? ''),
    'status' => (string) $school['status'],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!scms_csrf_is_valid($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session could not be verified. Please refresh the page and try again.';
    } else {
        $postedSchoolId = filter_var($_POST['school_id'] ?? null, FILTER_VALIDATE_INT);
        if ($postedSchoolId === false || $postedSchoolId !== $schoolId) {
            http_response_code(400);
            exit('The school ID could not be verified.');
        }

        foreach ($formValues as $key => $value) {
            if (array_key_exists($key, $_POST) && is_string($_POST[$key])) {
                $formValues[$key] = trim($_POST[$key]);
            }
        }

        $schoolName = $formValues['name'];
        $schoolSlug = strtolower($formValues['slug']);
        $schoolType = $formValues['school_type'];
        $academicYear = $formValues['academic_year'];
        $phone = $formValues['phone'];
        $email = strtolower($formValues['email']);
        $website = strtolower($formValues['website']);
        $location = $formValues['location'];
        $district = $formValues['district'];
        $province = $formValues['province'];
        $description = $formValues['description'];
        $status = $formValues['status'];

        if ($schoolName === '' || strlen($schoolName) > 200) {
            $errors[] = 'Enter a school name no longer than 200 characters.';
        }
        if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $schoolSlug) || strlen($schoolSlug) > 100) {
            $errors[] = 'Enter a valid school code using lowercase letters, numbers, and hyphens only.';
        }
        if ($schoolType === '' || strlen($schoolType) > 80) {
            $errors[] = 'Enter a school type no longer than 80 characters.';
        }
        if ($academicYear === '' || strlen($academicYear) > 20) {
            $errors[] = 'Enter an academic year no longer than 20 characters.';
        }
        if ($phone !== '' && (!preg_match('/^\+?[0-9\s()\-]{7,20}$/', $phone) || strlen($phone) > 30)) {
            $errors[] = 'Enter a valid phone number no longer than 30 characters.';
        }
        if ($email !== '' && (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255)) {
            $errors[] = 'Enter a valid email address no longer than 255 characters.';
        }
        if ($website !== '' && (!filter_var($website, FILTER_VALIDATE_URL) || strlen($website) > 255)) {
            $errors[] = 'Enter a valid website URL no longer than 255 characters.';
        }
        if ($location === '' || strlen($location) > 255) {
            $errors[] = 'Enter a location no longer than 255 characters.';
        }
        if ($district === '' || strlen($district) > 100) {
            $errors[] = 'Enter a district no longer than 100 characters.';
        }
        if ($province === '' || strlen($province) > 100) {
            $errors[] = 'Enter a province no longer than 100 characters.';
        }
        if (!in_array($status, ['active', 'suspended', 'archived'], true)) {
            $errors[] = 'Select a valid school status.';
        }

        $logoPath = $school['logo_url'] !== null ? (string) $school['logo_url'] : null;
        $uploadedLogoPath = null;
        $uploadError = $_FILES['logo']['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($uploadError !== UPLOAD_ERR_NO_FILE && $uploadError !== UPLOAD_ERR_OK) {
            $errors[] = $uploadError === UPLOAD_ERR_INI_SIZE || $uploadError === UPLOAD_ERR_FORM_SIZE
                ? 'The logo file must be no larger than 2 MB.'
                : 'The logo could not be uploaded. Please try again.';
        }
        if ($uploadError === UPLOAD_ERR_OK && isset($_FILES['logo']) && is_array($_FILES['logo'])) {
            $uploadDir = __DIR__ . '/uploads/school-logos';
            if ((int) $_FILES['logo']['size'] > 2 * 1024 * 1024) {
                $errors[] = 'The logo file must be no larger than 2 MB.';
            } elseif (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
                $errors[] = 'The upload folder could not be created.';
            }

            if (empty($errors) && is_uploaded_file($_FILES['logo']['tmp_name'])) {
                $fileName = bin2hex(random_bytes(12)) . '-' . preg_replace('/[^a-zA-Z0-9._-]+/', '-', basename($_FILES['logo']['name']));
                $targetPath = $uploadDir . '/' . $fileName;
                $finfo = new finfo(FILEINFO_MIME_TYPE);
                $mimeType = $finfo->file($_FILES['logo']['tmp_name']);
                $allowedTypes = ['image/jpeg', 'image/png', 'image/webp', 'image/svg+xml'];

                if (!in_array($mimeType, $allowedTypes, true)) {
                    $errors[] = 'Only JPG, PNG, WebP, or SVG logo files are allowed.';
                } elseif (!move_uploaded_file($_FILES['logo']['tmp_name'], $targetPath)) {
                    $errors[] = 'The logo file could not be uploaded.';
                } else {
                    $uploadedLogoPath = '/uploads/school-logos/' . $fileName;
                    $logoPath = $uploadedLogoPath;
                }
            } elseif (empty($errors)) {
                $errors[] = 'The uploaded logo could not be verified.';
            }
        }

        if (empty($errors)) {
            try {
                $statement = $database->prepare(
                    'UPDATE schools
                     SET name = :name, slug = :slug, school_type = :school_type,
                         academic_year = :academic_year, phone = :phone, email = :email,
                         website = :website, location = :location, district = :district,
                         province = :province, description = :description, status = :status,
                         logo_url = :logo_url
                     WHERE id = :id'
                );
                $statement->execute([
                    'name' => $schoolName,
                    'slug' => $schoolSlug,
                    'school_type' => $schoolType,
                    'academic_year' => $academicYear,
                    'phone' => $phone,
                    'email' => $email,
                    'website' => $website,
                    'location' => $location,
                    'district' => $district,
                    'province' => $province,
                    'description' => $description,
                    'status' => $status,
                    'logo_url' => $logoPath,
                    'id' => $schoolId,
                ]);
                scms_audit_log('school_updated', 'school', $schoolId, [
                    'school_name' => $schoolName,
                    'school_code' => $schoolSlug,
                ]);
                header('Location: school%20management.php?school=' . $schoolId . '&notice=update');
                exit;
            } catch (PDOException $exception) {
                error_log('SCMS edit school error: ' . $exception->getMessage());
                if ($exception->getCode() === '23000') {
                    http_response_code(409);
                    $errors[] = 'This school code is already in use. Please choose another code.';
                } else {
                    http_response_code(503);
                    $errors[] = 'The school could not be updated right now. Please try again later.';
                }
                if ($uploadedLogoPath !== null) {
                    $uploadedFilePath = __DIR__ . $uploadedLogoPath;
                    if (is_file($uploadedFilePath) && !unlink($uploadedFilePath)) {
                        error_log('SCMS edit school error: could not remove an unused uploaded logo.');
                    }
                }
            }
        }
    }
}

$csrfToken = scms_csrf_token();
$initials = strtoupper(substr($user['first_name'], 0, 1) . substr($user['last_name'], 0, 1));
$logoPreviewText = strtoupper(substr($formValues['name'] ?: 'School', 0, 16));
$summarySchoolName = $formValues['name'] !== '' ? $formValues['name'] : 'Greenwood High School';
$summarySchoolCode = $formValues['slug'] !== '' ? strtoupper($formValues['slug']) : 'GHS001';
$summaryType = $formValues['school_type'] !== '' ? $formValues['school_type'] : 'Secondary School';
$summaryYear = $formValues['academic_year'] !== '' ? $formValues['academic_year'] : '2025 - 2026';
$summaryStatus = ucfirst($formValues['status']);
$currentLogoUrl = is_string($school['logo_url']) && str_starts_with($school['logo_url'], '/uploads/school-logos/')
    ? $school['logo_url']
    : '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit <?= scms_escape((string) $school['name']) ?> | SCMS</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --navy-900: #0b2f57;
            --navy-800: #103b6e;
            --navy-700: #18539e;
            --blue-500: #1a86ff;
            --blue-600: #0d6ae2;
            --blue-100: #eaf3ff;
            --border: #dfeaf7;
            --muted: #6a86ac;
            --text: #102f57;
            --success-bg: #eafaf2;
            --success-text: #0d7a52;
            --success-border: #bfe7d0;
            --error-bg: #fff0f2;
            --error-text: #b12d49;
            --error-border: #f5cbcf;
            --panel-bg: #ffffff;
            --page-bg: #f5f9ff;
            --shadow: 0 8px 24px rgba(19, 58, 105, 0.06);
        }

        * { box-sizing: border-box; }

        html, body {
            margin: 0;
            min-height: 100%;
            font-family: "Inter", "Segoe UI", Arial, sans-serif;
            background: var(--page-bg);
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
            background: var(--page-bg);
        }

        .sidebar {
            flex: 0 0 250px;
            background: linear-gradient(180deg, #0d2d4e 0%, #072443 100%);
            color: #edf4ff;
            padding: 12px 12px 14px;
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
            width: 32px;
            height: 32px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            border-radius: 9px;
            background: rgba(255, 255, 255, 0.08);
            padding: 5px;
        }

        .brand-mark svg { width: 100%; height: 100%; }

        .brand-copy {
            display: flex;
            flex-direction: column;
            gap: 2px;
            line-height: 1.15;
        }

        .brand-copy strong {
            font-size: 12px;
            font-weight: 700;
            letter-spacing: -0.02em;
        }

        .brand-copy small {
            font-size: 10px;
            color: rgba(223, 234, 255, 0.8);
        }

        .nav {
            display: flex;
            flex-direction: column;
            gap: 7px;
            padding-top: 8px;
        }

        .nav-item {
            display: flex;
            align-items: center;
            gap: 12px;
            min-height: 40px;
            padding: 0 12px;
            border-radius: 9px;
            color: #e5f0ff;
            text-decoration: none;
            font-size: 11px;
            font-weight: 500;
            opacity: 0.92;
        }

        .nav-item .nav-icon {
            width: 18px;
            text-align: center;
            font-size: 16px;
        }

        .nav-item.active {
            background: linear-gradient(90deg, rgba(35, 144, 255, 0.95), rgba(17, 109, 234, 0.95));
            box-shadow: inset 0 0 0 1px rgba(255, 255, 255, 0.04);
        }

        .nav-item.disabled {
            color: rgba(211, 226, 255, 0.78);
            cursor: default;
        }

        .nav-spacer { flex: 1; }

        .account-actions {
            border-top: 1px solid rgba(255, 255, 255, 0.1);
            padding-top: 12px;
            display: flex;
            flex-direction: column;
            gap: 8px;
        }

        .content {
            flex: 1;
            min-width: 0;
            padding: 12px 18px 28px;
        }

        .topbar {
            display: flex;
            align-items: center;
            gap: 18px;
            height: 56px;
            padding: 0 12px 0 10px;
            margin-left: -4px;
        }

        .search {
            display: flex;
            align-items: center;
            gap: 10px;
            width: min(560px, 52%);
            height: 38px;
            padding: 0 14px;
            background: rgba(255, 255, 255, 0.8);
            border: 1px solid var(--border);
            border-radius: 8px;
            color: var(--muted);
        }

        .search input {
            background: transparent;
            border: 0;
            outline: none;
            width: 100%;
            color: var(--text);
            font-size: 12px;
        }

        .search input::placeholder { color: var(--muted); }

        .topbar-spacer { flex: 1; }

        .notifications {
            position: relative;
            width: 32px;
            height: 32px;
            display: grid;
            place-items: center;
            border-radius: 50%;
            color: #183d68;
            font-size: 17px;
        }

        .notifications .dot {
            position: absolute;
            top: 3px;
            right: 2px;
            width: 10px;
            height: 10px;
            border-radius: 50%;
            background: #ea4a58;
            border: 2px solid #fff;
        }

        .user-profile {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 4px 0 4px 6px;
        }

        .avatar {
            width: 32px;
            height: 32px;
            border-radius: 50%;
            background: linear-gradient(135deg, #4f9be9 0%, #234b93 100%);
            color: #fff;
            display: grid;
            place-items: center;
            font-size: 11px;
            font-weight: 700;
            border: 2px solid #edf5ff;
        }

        .user-meta {
            display: flex;
            flex-direction: column;
            line-height: 1.2;
        }

        .user-meta strong {
            font-size: 11px;
            color: var(--text);
        }

        .user-meta small {
            font-size: 9px;
            color: var(--muted);
        }

        .page-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 14px;
            padding: 8px 6px 14px;
        }

        .breadcrumb {
            display: flex;
            align-items: center;
            gap: 8px;
            color: #5c7aa5;
            font-size: 12px;
            margin-bottom: 6px;
        }

        .breadcrumb .current {
            color: var(--text);
            font-weight: 600;
        }

        .page-header h1 {
            margin: 0;
            font-size: 23px;
            letter-spacing: -0.04em;
            font-weight: 800;
            color: var(--navy-900);
        }

        .subtitle {
            margin: 0;
            color: #58739a;
            font-size: 11px;
        }

        .page-layout {
            display: grid;
            grid-template-columns: minmax(0, 1.8fr) minmax(260px, 0.72fr);
            gap: 18px;
        }

        .main-panel {
            min-width: 0;
        }

        .content-card {
            background: rgba(255,255,255,0.9);
            border: 1px solid var(--border);
            border-radius: 12px;
            box-shadow: var(--shadow);
            padding: 0;
        }

        .card-header {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 16px 20px 12px;
            border-bottom: 1px solid rgba(220, 232, 248, 0.8);
            font-size: 13px;
            font-weight: 700;
            color: var(--navy-800);
        }

        .card-header .icon {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 22px;
            height: 22px;
            border-radius: 6px;
            background: linear-gradient(135deg, rgba(26,134,255,0.12), rgba(26,134,255,0.22));
            color: var(--blue-600);
            font-size: 14px;
        }

        .form-body {
            padding: 18px 18px 12px;
        }

        .field-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 18px 16px;
        }

        .field {
            display: flex;
            flex-direction: column;
            gap: 5px;
            min-width: 0;
        }

        .field label {
            color: var(--text);
            font-size: 13px;
            font-weight: 600;
        }

        .required {
            color: #eb3d4d;
            margin-left: 2px;
        }

        .field input,
        .field select,
        .field textarea {
            width: 100%;
            min-height: 40px;
            padding: 10px 12px;
            border-radius: 8px;
            border: 1px solid #d7e4f6;
            background: rgba(248, 250, 255, 0.8);
            color: var(--text);
            outline: none;
            transition: border-color 0.2s ease, box-shadow 0.2s ease;
        }

        .field textarea {
            min-height: 88px;
            resize: vertical;
        }

        .field input:focus,
        .field select:focus,
        .field textarea:focus {
            border-color: rgba(31, 126, 255, 0.7);
            box-shadow: 0 0 0 3px rgba(26, 134, 255, 0.12);
            background: #fff;
        }

        .field-help {
            margin-top: -2px;
            color: #7089af;
            font-size: 10px;
            line-height: 1.5;
        }

        .contact-row {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 18px 16px;
            margin-top: 18px;
        }

        .extras-row {
            margin-top: 18px;
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 18px 16px;
        }

        .status-inline {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .status-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            min-height: 30px;
            padding: 5px 10px;
            border-radius: 999px;
            border: 1px solid rgba(27, 168, 113, 0.25);
            background: rgba(18, 177, 115, 0.09);
            color: #0d7a52;
            font-size: 11px;
            font-weight: 600;
        }

        .status-badge::before {
            content: "";
            display: inline-block;
            width: 8px;
            height: 8px;
            border-radius: 50%;
            background: #26b86d;
        }

        .actions-row {
            display: flex;
            justify-content: flex-end;
            gap: 12px;
            padding: 18px 18px 20px;
            border-top: 1px solid rgba(220, 232, 248, 0.8);
        }

        .button {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            min-height: 38px;
            padding: 0 18px;
            border-radius: 8px;
            border: 1px solid transparent;
            background: #fff;
            color: var(--blue-600);
            cursor: pointer;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: 0.01em;
            text-decoration: none;
            transition: transform 0.16s ease, filter 0.16s ease, box-shadow 0.16s ease;
        }

        .button:hover {
            transform: translateY(-1px);
            filter: brightness(0.99);
        }

        .button.secondary {
            border-color: rgba(26, 134, 255, 0.5);
            background: #fff;
        }

        .button.primary {
            border-color: transparent;
            background: linear-gradient(135deg, #1d87ff 0%, #0d69e5 100%);
            color: #fff;
            box-shadow: 0 10px 20px rgba(17, 103, 219, 0.18);
        }

        .sidebar-panel {
            display: flex;
            flex-direction: column;
            gap: 16px;
        }

        .upload-panel {
            padding: 0 18px 18px;
        }

        .upload-card {
            background: rgba(255,255,255,0.92);
            border: 1px solid var(--border);
            border-radius: 12px;
            box-shadow: var(--shadow);
            overflow: hidden;
        }

        .upload-header {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 16px 18px 12px;
            border-bottom: 1px solid rgba(220, 232, 248, 0.8);
            color: var(--navy-800);
            font-size: 13px;
            font-weight: 700;
        }

        .upload-header .icon {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 22px;
            height: 22px;
            border-radius: 6px;
            background: linear-gradient(135deg, rgba(26,134,255,0.12), rgba(26,134,255,0.22));
            color: var(--blue-600);
        }

        .upload-content {
            padding: 18px 16px 16px;
        }

        .logo-dropzone {
            position: relative;
            display: grid;
            place-items: center;
            min-height: 74px;
            padding: 12px;
            border: 1.5px dashed #cfe0f7;
            border-radius: 9px;
            background: #f8fbff;
            color: var(--blue-600);
        }

        .logo-dropzone input[type="file"] {
            position: absolute;
            inset: 0;
            opacity: 0;
            cursor: pointer;
        }

        .logo-dropzone .drop-text {
            display: flex;
            align-items: center;
            gap: 8px;
            font-size: 11px;
            font-weight: 600;
        }

        .logo-preview {
            border-radius: 12px;
            background: #f7fbff;
            border: 1px solid var(--border);
            padding: 20px 16px 16px;
            margin-top: 18px;
            min-height: 220px;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .preview-badge {
            width: 190px;
            height: 190px;
            border-radius: 16px;
            border: 2px solid rgba(11, 47, 87, 0.12);
            background: linear-gradient(180deg, #ffffff 0%, #edf5ff 100%);
            display: grid;
            place-items: center;
            color: #163d72;
            overflow: hidden;
        }

        .preview-mark {
            width: 118px;
            height: 118px;
            border-radius: 18px;
            display: grid;
            place-items: center;
            background: linear-gradient(135deg, #0d73df 0%, #0a4c9a 100%);
            color: #fff;
            font-weight: 800;
            font-size: 44px;
            letter-spacing: 0.04em;
            text-transform: uppercase;
            box-shadow: inset 0 0 0 1px rgba(255,255,255,0.14);
        }

        .preview-name {
            margin-top: 10px;
            text-align: center;
            font-weight: 800;
            font-size: 18px;
            letter-spacing: 0.04em;
            color: var(--navy-900);
            text-transform: uppercase;
        }

        .summary-card {
            background: rgba(255,255,255,0.92);
            border: 1px solid var(--border);
            border-radius: 12px;
            box-shadow: var(--shadow);
            padding: 0;
            overflow: hidden;
        }

        .summary-card .card-header {
            padding-top: 14px;
            padding-bottom: 12px;
            border-bottom: 1px solid rgba(220, 232, 248, 0.8);
        }

        .summary-body {
            padding: 14px 18px 18px;
            display: grid;
            gap: 12px;
        }

        .summary-item {
            display: flex;
            align-items: center;
            gap: 10px;
            color: var(--text);
            font-size: 11px;
            font-weight: 600;
        }

        .summary-item .icon-box {
            width: 18px;
            text-align: center;
            color: var(--blue-600);
            font-size: 12px;
        }

        .summary-item span:last-child {
            color: #2a4e79;
            font-weight: 700;
        }

        .flash {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            border-radius: 9px;
            padding: 10px 12px;
            margin-bottom: 14px;
            font-size: 11px;
            font-weight: 600;
        }

        .flash.success {
            background: var(--success-bg);
            color: var(--success-text);
            border: 1px solid var(--success-border);
        }

        .flash.error {
            background: var(--error-bg);
            color: var(--error-text);
            border: 1px solid var(--error-border);
        }

        @media (max-width: 1100px) {
            .page-layout {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 760px) {
            .page-shell {
                display: block;
            }

            .sidebar {
                width: 100%;
                flex-basis: auto;
                padding-bottom: 8px;
            }

            .content {
                padding: 8px 12px 24px;
            }

            .topbar {
                gap: 10px;
                flex-wrap: wrap;
                height: auto;
                padding: 10px 0;
            }

            .search {
                width: 100%;
                min-width: 0;
            }

            .field-grid,
            .contact-row,
            .extras-row {
                grid-template-columns: 1fr;
            }

            .actions-row {
                justify-content: stretch;
                flex-wrap: wrap;
            }

            .button {
                flex: 1;
            }
        }
    </style>
</head>
<body>
    <div class="page-shell">
        <aside class="sidebar">
            <a class="brand" href="dashboard.php">
                <span class="brand-mark" aria-hidden="true">
                    <svg viewBox="0 0 48 48" fill="none"><path d="M24 4 45 15.5 24 27 3 15.5 24 4Z" fill="currentColor"/><path d="M9 19v12l15 9 15-9V19L24 28 9 19Z" fill="currentColor"/><path d="M42 18v12" stroke="#dceaff" stroke-width="2.5" stroke-linecap="round"/></svg>
                </span>
                <span class="brand-copy"><strong>SCMS</strong><small>Super Admin Panel</small></span>
            </a>

            <nav class="nav" aria-label="Main navigation">
                <a href="dashboard.php" class="nav-item"><span class="nav-icon">⌂</span>Dashboard</a>
                <a href="school%20management.php" class="nav-item active"><span class="nav-icon">▣</span>Schools</a>
                <a href="users.php" class="nav-item"><span class="nav-icon">◉</span>All Students &amp; Staff</a>
                <a href="users.php" class="nav-item"><span class="nav-icon">👥</span>Users &amp; Permissions</a>
                <a href="#" class="nav-item disabled"><span class="nav-icon">⚙</span>Roles &amp; Access Control</a>
                <a href="#" class="nav-item disabled"><span class="nav-icon">▤</span>Global Card Templates</a>
                <a href="#" class="nav-item disabled"><span class="nav-icon">▥</span>Reports &amp; Analytics</a>
                <a href="#" class="nav-item disabled"><span class="nav-icon">◷</span>System-Wide Audit Logs</a>
                <a href="#" class="nav-item disabled"><span class="nav-icon">▦</span>Academic Years</a>
                <a href="#" class="nav-item disabled"><span class="nav-icon">⚙</span>System Settings</a>
                <a href="#" class="nav-item disabled"><span class="nav-icon">⌁</span>Backup &amp; System Health</a>
            </nav>

            <div class="nav-spacer"></div>

            <div class="account-actions">
                <a href="#" class="nav-item disabled"><span class="nav-icon">☰</span>My Account</a>
                <form action="logout.php" method="post" style="margin:0;">
                    <input type="hidden" name="csrf_token" value="<?= scms_escape($csrfToken) ?>">
                    <button type="submit" class="nav-item" style="width:100%; border:0; background:transparent; text-align:left; cursor:pointer; padding-left:12px;">
                        <span class="nav-icon">⇥</span>Logout
                    </button>
                </form>
            </div>
        </aside>

        <main class="content">
            <header class="topbar" aria-label="Top navigation">
                <label class="search" aria-label="Search">
                    <span aria-hidden="true">⌕</span>
                    <input type="search" placeholder="Search schools, users, or anything..." aria-label="Search schools" />
                </label>
                <div class="topbar-spacer"></div>
                <div class="notifications" aria-label="Notifications">
                    <span aria-hidden="true">🔔</span>
                    <span class="dot" aria-hidden="true"></span>
                </div>
                <div class="user-profile" aria-label="Current user">
                    <span class="avatar" aria-hidden="true"><?= scms_escape($initials) ?></span>
                    <div class="user-meta">
                        <strong><?= scms_escape($user['first_name'] . ' ' . $user['last_name']) ?></strong>
                        <small>Super Admin</small>
                    </div>
                </div>
            </header>

            <div class="page-header">
                <div>
                    <div class="breadcrumb" aria-label="Breadcrumb">
                        <span>Home</span>
                        <span aria-hidden="true">/</span>
                        <span>Schools</span>
                        <span aria-hidden="true">/</span>
                        <span class="current">Edit School</span>
                    </div>
                    <h1>Edit School</h1>
                    <p class="subtitle">Update <?= scms_escape((string) $school['name']) ?>’s details and save your changes.</p>
                </div>
            </div>

            <?php if ($successMessage !== ''): ?>
                <div class="flash success" role="status"><?= scms_escape($successMessage) ?></div>
            <?php elseif (!empty($errors)): ?>
                <div class="flash error" role="alert">
                    <span><?= scms_escape(implode(' ', $errors)) ?></span>
                </div>
            <?php endif; ?>

            <div class="page-layout">
                <section class="main-panel">
                    <form id="school-form" method="post" enctype="multipart/form-data" novalidate>
                        <input type="hidden" name="csrf_token" value="<?= scms_escape($csrfToken) ?>">
                        <input type="hidden" name="school_id" value="<?= (int) $schoolId ?>">

                        <div class="content-card" style="margin-bottom:18px;">
                            <div class="card-header">
                                <span class="icon" aria-hidden="true">🏫</span>
                                <span>Basic Information</span>
                            </div>

                            <div class="form-body">
                                <div class="field-grid">
                                    <div class="field">
                                        <label for="school_name">School Name <span class="required">*</span></label>
                                        <input id="school_name" name="name" type="text" placeholder="Greenwood High School" value="<?= scms_escape($formValues['name']) ?>" required>
                                        <div class="field-help">Enter the official name of the school.</div>
                                    </div>

                                    <div class="field">
                                        <label for="school_code">School Code <span class="required">*</span></label>
                                        <input id="school_code" name="slug" type="text" placeholder="GHS001" value="<?= scms_escape($formValues['slug']) ?>" maxlength="100" required>
                                        <div class="field-help">Unique code for the school (e.g., GHS001).</div>
                                    </div>

                                    <div class="field">
                                        <label for="school_type">School Type <span class="required">*</span></label>
                                        <select id="school_type" name="school_type" required>
                                            <option value="">Select type</option>
                                            <?php if ($formValues['school_type'] !== '' && !in_array($formValues['school_type'], ['Primary School', 'Secondary School', 'College', 'University', 'Vocational School'], true)): ?>
                                                <option value="<?= scms_escape($formValues['school_type']) ?>" selected><?= scms_escape($formValues['school_type']) ?></option>
                                            <?php endif; ?>
                                            <option value="Primary School" <?= $formValues['school_type'] === 'Primary School' ? 'selected' : '' ?>>Primary School</option>
                                            <option value="Secondary School" <?= $formValues['school_type'] === 'Secondary School' ? 'selected' : '' ?>>Secondary School</option>
                                            <option value="College" <?= $formValues['school_type'] === 'College' ? 'selected' : '' ?>>College</option>
                                            <option value="University" <?= $formValues['school_type'] === 'University' ? 'selected' : '' ?>>University</option>
                                            <option value="Vocational School" <?= $formValues['school_type'] === 'Vocational School' ? 'selected' : '' ?>>Vocational School</option>
                                        </select>
                                    </div>

                                    <div class="field">
                                        <label for="academic_year">Academic Year (Current) <span class="required">*</span></label>
                                        <select id="academic_year" name="academic_year" required>
                                            <?php if ($formValues['academic_year'] !== '' && !in_array($formValues['academic_year'], ['2024 - 2025', '2025 - 2026', '2026 - 2027', '2027 - 2028'], true)): ?>
                                                <option value="<?= scms_escape($formValues['academic_year']) ?>" selected><?= scms_escape($formValues['academic_year']) ?></option>
                                            <?php endif; ?>
                                            <option value="2024 - 2025" <?= $formValues['academic_year'] === '2024 - 2025' ? 'selected' : '' ?>>2024 - 2025</option>
                                            <option value="2025 - 2026" <?= $formValues['academic_year'] === '2025 - 2026' ? 'selected' : '' ?>>2025 - 2026</option>
                                            <option value="2026 - 2027" <?= $formValues['academic_year'] === '2026 - 2027' ? 'selected' : '' ?>>2026 - 2027</option>
                                            <option value="2027 - 2028" <?= $formValues['academic_year'] === '2027 - 2028' ? 'selected' : '' ?>>2027 - 2028</option>
                                        </select>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="content-card" style="margin-bottom:18px;">
                            <div class="card-header">
                                <span class="icon" aria-hidden="true">☎</span>
                                <span>Contact Information</span>
                            </div>

                            <div class="form-body">
                                <div class="contact-row">
                                    <div class="field">
                                        <label for="phone">Phone <span class="required">*</span></label>
                                        <input id="phone" name="phone" type="tel" placeholder="+250 788 123456" value="<?= scms_escape($formValues['phone']) ?>">
                                        <div class="field-help">Include country code (e.g., +250).</div>
                                    </div>

                                    <div class="field">
                                        <label for="email">Email <span class="required">*</span></label>
                                        <input id="email" name="email" type="email" placeholder="info@greenwoodhigh.edu.rw" value="<?= scms_escape($formValues['email']) ?>">
                                        <div class="field-help">Official school email address.</div>
                                    </div>

                                    <div class="field">
                                        <label for="website">Website</label>
                                        <input id="website" name="website" type="url" placeholder="www.greenwoodhigh.edu.rw" value="<?= scms_escape($formValues['website']) ?>">
                                        <div class="field-help">School website (optional).</div>
                                    </div>

                                    <div class="field">
                                        <label for="location">Location / Address <span class="required">*</span></label>
                                        <input id="location" name="location" type="text" placeholder="123 Education Road, Kigali, Rwanda" value="<?= scms_escape($formValues['location']) ?>">
                                        <div class="field-help">Physical address of the school.</div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="content-card" style="margin-bottom:18px;">
                            <div class="card-header">
                                <span class="icon" aria-hidden="true">📝</span>
                                <span>Additional Details</span>
                            </div>

                            <div class="form-body">
                                <div class="extras-row">
                                    <div class="field">
                                        <label for="district">District <span class="required">*</span></label>
                                        <input id="district" name="district" type="text" placeholder="Kicukiro" value="<?= scms_escape($formValues['district']) ?>">
                                    </div>

                                    <div class="field">
                                        <label for="province">Province <span class="required">*</span></label>
                                        <input id="province" name="province" type="text" placeholder="Kigali City" value="<?= scms_escape($formValues['province']) ?>">
                                    </div>

                                    <div class="field" style="grid-column:1/-1;">
                                        <label for="description">Description</label>
                                        <textarea id="description" name="description" placeholder="A leading school committed to academic excellence, character development and innovation."><?= scms_escape($formValues['description']) ?></textarea>
                                        <div class="field-help">Brief description about the school.</div>
                                    </div>

                                    <div class="field">
                                        <label for="status">Status <span class="required">*</span></label>
                                        <select id="status" name="status">
                                            <option value="active" <?= $formValues['status'] === 'active' ? 'selected' : '' ?>>Active</option>
                                            <option value="suspended" <?= $formValues['status'] === 'suspended' ? 'selected' : '' ?>>Suspended</option>
                                            <option value="archived" <?= $formValues['status'] === 'archived' ? 'selected' : '' ?>>Archived</option>
                                        </select>
                                        <div class="field-help">Set the school status.</div>
                                    </div>
                                </div>
                            </div>

                            <div class="actions-row">
                                <a class="button secondary" href="school%20management.php?school=<?= (int) $schoolId ?>">✕ Cancel</a>
                                <button class="button primary" type="submit">💾 Update School</button>
                            </div>
                        </div>
                    </form>
                </section>

                <aside class="sidebar-panel">
                    <div class="upload-card">
                        <div class="upload-header">
                            <span class="icon" aria-hidden="true">🏫</span>
                            <span>School Logo</span>
                        </div>
                        <div class="upload-content">
                            <label class="logo-dropzone">
                                <input type="file" name="logo" form="school-form" accept="image/png,image/jpeg,image/webp,image/svg+xml">
                                <span class="drop-text">⬆ Upload Logo</span>
                            </label>
                            <div class="logo-preview">
                                <div class="preview-badge">
                                    <?php if ($currentLogoUrl !== ''): ?>
                                        <img src="<?= scms_escape($currentLogoUrl) ?>" alt="<?= scms_escape((string) $school['name']) ?> logo" style="max-width:100%;max-height:100%;object-fit:contain;">
                                    <?php else: ?>
                                        <div class="preview-mark" id="logoInitials"><?= scms_escape(substr($summarySchoolCode, 0, 2) ?: 'GH') ?></div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="summary-card">
                        <div class="card-header">
                            <span class="icon" aria-hidden="true">✦</span>
                            <span>Quick Summary</span>
                        </div>
                        <div class="summary-body">
                            <div class="summary-item"><span class="icon-box">🏫</span><span>School Name</span><span id="summary-name"><?= scms_escape($summarySchoolName) ?></span></div>
                            <div class="summary-item"><span class="icon-box">🔑</span><span>School Code</span><span id="summary-code"><?= scms_escape($summarySchoolCode) ?></span></div>
                            <div class="summary-item"><span class="icon-box">🏷️</span><span>School Type</span><span id="summary-type"><?= scms_escape($summaryType) ?></span></div>
                            <div class="summary-item"><span class="icon-box">📅</span><span>Academic Year</span><span id="summary-year"><?= scms_escape($summaryYear) ?></span></div>
                            <div class="summary-item"><span class="icon-box">📌</span><span>Status</span><span id="summary-status"><?= scms_escape($summaryStatus) ?></span></div>
                        </div>
                    </div>
                </aside>
            </div>
        </main>
    </div>

    <script>
        const schoolNameInput = document.getElementById('school_name');
        const schoolCodeInput = document.getElementById('school_code');
        const schoolTypeInput = document.getElementById('school_type');
        const academicYearInput = document.getElementById('academic_year');
        const statusInput = document.getElementById('status');
        const logoInitials = document.getElementById('logoInitials');
        const summaryName = document.getElementById('summary-name');
        const summaryCode = document.getElementById('summary-code');
        const summaryType = document.getElementById('summary-type');
        const summaryYear = document.getElementById('summary-year');
        const summaryStatus = document.getElementById('summary-status');

        function updateSummary() {
            const nameValue = schoolNameInput.value.trim() || 'Greenwood High School';
            const codeValue = (schoolCodeInput.value.trim() || 'GHS001').toUpperCase();
            const typeValue = schoolTypeInput.value || 'Secondary School';
            const academicValue = academicYearInput.value || '2025 - 2026';
            const statusValue = statusInput.value || 'active';

            summaryName.textContent = nameValue;
            summaryCode.textContent = codeValue;
            summaryType.textContent = typeValue;
            summaryYear.textContent = academicValue;
            summaryStatus.textContent = statusValue.charAt(0).toUpperCase() + statusValue.slice(1);
            if (logoInitials) {
                logoInitials.textContent = codeValue.slice(0, 2);
            }
        }

        [schoolNameInput, schoolCodeInput, schoolTypeInput, academicYearInput, statusInput].forEach((field) => {
            if (field) {
                field.addEventListener('input', updateSummary);
                field.addEventListener('change', updateSummary);
            }
        });

        updateSummary();
    </script>
</body>
</html>
