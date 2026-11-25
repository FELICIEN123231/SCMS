<?php
declare(strict_types=1);

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/includes/school_branding.php';
require_once __DIR__ . '/includes/user_profile.php';

$searchedCode = trim((string) ($_GET['code'] ?? $_GET['sdms_code'] ?? $_GET['admission_number'] ?? $_GET['card_number'] ?? $_GET['card'] ?? $_POST['code'] ?? ''));

// Fallback to path info if accessed as /verify.php/{code}
if ($searchedCode === '' && !empty($_SERVER['PATH_INFO'])) {
    $searchedCode = trim((string) $_SERVER['PATH_INFO'], '/');
}

// If URL passed in query or scanned, parse it
if (filter_var($searchedCode, FILTER_VALIDATE_URL) !== false || str_starts_with($searchedCode, 'http://') || str_starts_with($searchedCode, 'https://')) {
    $parsedUrl = parse_url($searchedCode);
    if (!empty($parsedUrl['query'])) {
        parse_str($parsedUrl['query'], $q);
        if (!empty($q['code'])) {
            $searchedCode = trim((string) $q['code']);
        } elseif (!empty($q['sdms_code'])) {
            $searchedCode = trim((string) $q['sdms_code']);
        } elseif (!empty($q['admission_number'])) {
            $searchedCode = trim((string) $q['admission_number']);
        } elseif (!empty($q['card_number'])) {
            $searchedCode = trim((string) $q['card_number']);
        } elseif (!empty($q['card'])) {
            $searchedCode = trim((string) $q['card']);
        }
    } elseif (!empty($parsedUrl['path'])) {
        $pathSegments = explode('/', trim($parsedUrl['path'], '/'));
        $lastSegment = end($pathSegments);
        if ($lastSegment !== false && $lastSegment !== '' && !str_ends_with($lastSegment, '.php')) {
            $searchedCode = trim((string) $lastSegment);
        }
    }
}
if (str_starts_with($searchedCode, '{') && str_ends_with($searchedCode, '}')) {
    $decoded = json_decode($searchedCode, true);
    if (is_array($decoded)) {
        if (!empty($decoded['sdms_code'])) {
            $searchedCode = trim((string) $decoded['sdms_code']);
        } elseif (!empty($decoded['person_code'])) {
            $searchedCode = trim((string) $decoded['person_code']);
        } elseif (!empty($decoded['admission_number'])) {
            $searchedCode = trim((string) $decoded['admission_number']);
        } elseif (!empty($decoded['card_number'])) {
            $searchedCode = trim((string) $decoded['card_number']);
        }
    }
}

$cardResult = null;
$error = '';

if ($searchedCode !== '') {
    try {
        $database = scms_database();
        
        // 1. Search in id_cards table first.
        // Using distinct parameter names to comply with PDO::ATTR_EMULATE_PREPARES => false.
        $stmt = $database->prepare(
            'SELECT c.*, 
                    s.name AS school_name, s.slug AS school_slug, s.logo_url, s.logo_version,
                    s.primary_color, s.secondary_color, s.district, s.province, s.school_type, s.phone AS school_phone, s.email AS school_email
             FROM id_cards c
             JOIN schools s ON s.id = c.school_id
             WHERE c.person_code = :search_person OR c.card_number = :search_card
             ORDER BY CASE WHEN c.person_code = :order_person THEN 0 ELSE 1 END, c.id DESC
             LIMIT 1'
        );
        $stmt->execute([
            'search_person' => $searchedCode,
            'search_card' => $searchedCode,
            'order_person' => $searchedCode,
        ]);
        $card = $stmt->fetch();

        if ($card !== false) {
            $status = (string) $card['status'];
            $isExpired = false;
            if ($card['expiry_date'] !== null && $card['expiry_date'] !== '') {
                $expiryTimestamp = strtotime((string) $card['expiry_date'] . ' 23:59:59');
                if ($expiryTimestamp !== false && $expiryTimestamp < time()) {
                    $isExpired = true;
                    if ($status === 'active') {
                        $status = 'expired';
                    }
                }
            }

            $branding = [
                'name' => $card['school_name'],
                'slug' => $card['school_slug'],
                'logo_url' => $card['logo_url'],
                'logo_version' => $card['logo_version'],
                'primary_color' => $card['primary_color'],
                'secondary_color' => $card['secondary_color'],
            ];

            $cardResult = [
                'card_number' => $card['card_number'],
                'sdms_code' => $card['person_code'],
                'person_code' => $card['person_code'],
                'card_type' => $card['card_type'],
                'person_name' => $card['person_name'],
                'person_photo' => !empty($card['person_photo']) ? $card['person_photo'] : 'assets/images/user-placeholder.svg',
                'department' => $card['department'] ?? '',
                'role' => $card['role'] ?? '',
                'section' => $card['section'] ?? '',
                'school_name' => $card['school_name'],
                'school_logo' => scms_school_logo_url($branding),
                'school_location' => trim(($card['district'] ?? '') . ', ' . ($card['province'] ?? ''), ', '),
                'school_phone' => $card['school_phone'] ?? '',
                'school_email' => $card['school_email'] ?? '',
                'status' => $status,
                'is_valid' => ($status === 'active' && !$isExpired),
                'issue_date' => $card['issue_date'] ? date('M d, Y', strtotime((string) $card['issue_date'])) : 'N/A',
                'expiry_date' => $card['expiry_date'] ? date('M d, Y', strtotime((string) $card['expiry_date'])) : 'Permanent / N/A',
                'verified_at' => date('M d, Y · h:i A T'),
                'source_type' => 'id_card',
            ];

            scms_audit_log('card.verify', 'id_card', (int) $card['id'], [
                'sdms_code' => $card['person_code'],
                'card_number' => $card['card_number'],
                'status' => $status,
                'is_valid' => $cardResult['is_valid'],
            ], (int) $card['school_id']);
        } else {
            // 2. Fallback search in students table by admission_number (SDMS Code / Administration #)
            $studentStmt = $database->prepare(
                'SELECT st.id, st.school_id, st.first_name, st.last_name, st.admission_number,
                        st.profile_image_path, st.email, st.class_name, st.section, st.status,
                        s.name AS school_name, s.slug AS school_slug, s.logo_url, s.logo_version,
                        s.primary_color, s.secondary_color, s.district, s.province, s.school_type,
                        s.phone AS school_phone, s.email AS school_email, s.academic_year
                 FROM students st
                 JOIN schools s ON s.id = st.school_id
                 WHERE st.admission_number = :student_code
                 LIMIT 1'
            );
            $studentStmt->execute(['student_code' => $searchedCode]);
            $student = $studentStmt->fetch();

            if ($student !== false) {
                $status = (string) $student['status'];
                $branding = [
                    'name' => $student['school_name'],
                    'slug' => $student['school_slug'],
                    'logo_url' => $student['logo_url'],
                    'logo_version' => $student['logo_version'],
                    'primary_color' => $student['primary_color'],
                    'secondary_color' => $student['secondary_color'],
                ];

                $cardResult = [
                    'card_number' => 'Active in Student Registry',
                    'sdms_code' => $student['admission_number'],
                    'person_code' => $student['admission_number'],
                    'card_type' => 'student',
                    'person_name' => trim($student['first_name'] . ' ' . $student['last_name']),
                    'person_photo' => !empty($student['profile_image_path']) ? $student['profile_image_path'] : 'assets/images/user-placeholder.svg',
                    'department' => $student['section'] ?? '',
                    'role' => $student['class_name'],
                    'section' => $student['section'] ?? '',
                    'school_name' => $student['school_name'],
                    'school_logo' => scms_school_logo_url($branding),
                    'school_location' => trim(($student['district'] ?? '') . ', ' . ($student['province'] ?? ''), ', '),
                    'school_phone' => $student['school_phone'] ?? '',
                    'school_email' => $student['school_email'] ?? '',
                    'status' => $status,
                    'is_valid' => ($status === 'active'),
                    'issue_date' => 'Official Student Registry',
                    'expiry_date' => $student['academic_year'] ?? 'Current Academic Session',
                    'verified_at' => date('M d, Y · h:i A T'),
                    'source_type' => 'student_registry',
                ];

                scms_audit_log('student.verify', 'student', (int) $student['id'], [
                    'sdms_code' => $student['admission_number'],
                    'status' => $status,
                    'is_valid' => $cardResult['is_valid'],
                ], (int) $student['school_id']);
            } else {
                // 3. Fallback search in staff_members table by sdms_code
                $staffStmt = $database->prepare(
                    'SELECT sm.id, sm.school_id, sm.first_name, sm.last_name, sm.sdms_code,
                            sm.profile_image_path, sm.email, sm.role, sm.department, sm.status,
                            s.name AS school_name, s.slug AS school_slug, s.logo_url, s.logo_version,
                            s.primary_color, s.secondary_color, s.district, s.province, s.school_type,
                            s.phone AS school_phone, s.email AS school_email
                     FROM staff_members sm
                     JOIN schools s ON s.id = sm.school_id
                     WHERE sm.sdms_code = :staff_code
                     LIMIT 1'
                );
                $staffStmt->execute(['staff_code' => $searchedCode]);
                $staff = $staffStmt->fetch();

                if ($staff !== false) {
                    $status = (string) $staff['status'];
                    $branding = [
                        'name' => $staff['school_name'],
                        'slug' => $staff['school_slug'],
                        'logo_url' => $staff['logo_url'],
                        'logo_version' => $staff['logo_version'],
                        'primary_color' => $staff['primary_color'],
                        'secondary_color' => $staff['secondary_color'],
                    ];

                    $cardResult = [
                        'card_number' => 'Active in Staff Registry',
                        'sdms_code' => $staff['sdms_code'],
                        'person_code' => $staff['sdms_code'],
                        'card_type' => 'staff',
                        'person_name' => trim($staff['first_name'] . ' ' . $staff['last_name']),
                        'person_photo' => !empty($staff['profile_image_path']) ? $staff['profile_image_path'] : 'assets/images/staff-placeholder.svg',
                        'department' => $staff['department'] ?? '',
                        'role' => ucfirst(str_replace('_', ' ', (string) $staff['role'])),
                        'section' => '',
                        'school_name' => $staff['school_name'],
                        'school_logo' => scms_school_logo_url($branding),
                        'school_location' => trim(($staff['district'] ?? '') . ', ' . ($staff['province'] ?? ''), ', '),
                        'school_phone' => $staff['school_phone'] ?? '',
                        'school_email' => $staff['school_email'] ?? '',
                        'status' => $status,
                        'is_valid' => ($status === 'active'),
                        'issue_date' => 'Official Staff Directory',
                        'expiry_date' => 'Active Staff Appointment',
                        'verified_at' => date('M d, Y · h:i A T'),
                        'source_type' => 'staff_registry',
                    ];

                    scms_audit_log('staff.verify', 'staff_member', (int) $staff['id'], [
                        'sdms_code' => $staff['sdms_code'],
                        'status' => $status,
                        'is_valid' => $cardResult['is_valid'],
                    ], (int) $staff['school_id']);
                } else {
                    $error = 'No student or staff member matching SDMS Code or Administration Number "' . htmlspecialchars($searchedCode, ENT_QUOTES, 'UTF-8') . '" was found in the system.';
                }
            }
        }
    } catch (PDOException $e) {
        error_log('Verify page database error: ' . $e->getMessage());
        $error = 'Database query error: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8');
    } catch (Throwable $e) {
        error_log('Verify page error: ' . $e->getMessage());
        $error = 'Verification service error: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8');
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#102a43">
    <meta name="description" content="Verify School Staff and Student ID Cards online instantly using SDMS Code Numbers, Administration Numbers, or QR codes.">
    <title>SDMS ID Verification Portal | SCMS</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="stylesheet" href="styles.css">
    <link rel="stylesheet" href="assets/css/whatsapp-widget.css">
    <script src="assets/js/whatsapp-widget.js" defer></script>
    <style>
        :root {
            --scms-navy: #0f2742;
            --scms-blue: #1668d6;
            --scms-blue-hover: #1255b0;
            --scms-teal: #10857d;
            --scms-emerald: #0d9488;
            --scms-green: #16a34a;
            --scms-amber: #d97706;
            --scms-red: #dc2626;
            --scms-card-bg: #ffffff;
            --scms-bg: #f8fafc;
            --scms-border: #e2e8f0;
            --scms-text: #1e293b;
            --scms-muted: #64748b;
        }

        body.verify-page {
            background: linear-gradient(180deg, #edf4fb 0%, #f8fafc 320px);
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
            color: var(--scms-text);
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            margin: 0;
        }

        /* ---- Header ---- */
        .verify-header {
            background: #ffffff;
            border-bottom: 1px solid var(--scms-border);
            position: sticky; top: 0; z-index: 50;
            box-shadow: 0 1px 3px rgba(0,0,0,0.04);
        }
        .verify-header-inner {
            max-width: 1200px; margin: 0 auto; padding: 14px 24px;
            display: flex; align-items: center; justify-content: space-between;
        }
        .verify-brand { display: flex; align-items: center; gap: 12px; text-decoration: none; color: var(--scms-navy); }
        .verify-brand-logo {
            width: 42px; height: 42px;
            background: linear-gradient(135deg, #1877f2, #0d5abf);
            border-radius: 10px; display: grid; place-items: center;
            color: #fff; font-size: 20px;
            box-shadow: 0 4px 10px rgba(24,119,242,0.25);
        }
        .verify-brand-text strong {
            display: block; font-family: 'Plus Jakarta Sans', sans-serif;
            font-size: 18px; font-weight: 800; letter-spacing: -0.02em;
            color: var(--scms-navy); line-height: 1.1;
        }
        .verify-brand-text small { font-size: 11px; color: var(--scms-muted); font-weight: 500; }
        .verify-nav-actions { display: flex; align-items: center; gap: 12px; }
        .verify-nav-link {
            display: inline-flex; align-items: center; gap: 6px;
            font-size: 13px; font-weight: 600; color: var(--scms-navy);
            padding: 8px 14px; border-radius: 6px; transition: all 0.15s ease; text-decoration: none;
        }
        .verify-nav-link:hover { background: #f1f5f9; color: var(--scms-blue); }
        .verify-nav-btn {
            background: var(--scms-blue); color: #ffffff !important;
            padding: 8px 16px; border-radius: 8px;
            box-shadow: 0 2px 6px rgba(22,104,214,0.25);
        }
        .verify-nav-btn:hover { background: var(--scms-blue-hover); }

        /* ---- Hero ---- */
        .verify-hero { padding: 48px 24px 32px; text-align: center; max-width: 800px; margin: 0 auto; }
        .verify-badge {
            display: inline-flex; align-items: center; gap: 8px;
            background: #e0f2fe; color: #0369a1;
            font-size: 12px; font-weight: 700; padding: 6px 14px; border-radius: 999px;
            text-transform: uppercase; letter-spacing: 0.04em; margin-bottom: 16px;
        }
        .verify-hero h1 {
            font-family: 'Plus Jakarta Sans', sans-serif;
            font-size: clamp(26px,4vw,36px); font-weight: 800;
            color: var(--scms-navy); line-height: 1.2; margin: 0 0 12px; letter-spacing: -0.03em;
        }
        .verify-hero p { font-size: 16px; color: var(--scms-muted); margin: 0 auto; max-width: 580px; line-height: 1.6; }

        /* ---- Container ---- */
        .verify-container { max-width: 900px; width: 100%; margin: 0 auto 60px; padding: 0 20px; flex: 1; }

        /* ---- Search Panel ---- */
        .verification-panel {
            background: var(--scms-card-bg); border: 1px solid var(--scms-border);
            border-radius: 16px;
            box-shadow: 0 10px 25px -5px rgba(15,39,66,0.05), 0 8px 10px -6px rgba(15,39,66,0.03);
            overflow: hidden;
        }
        .verification-tabs {
            display: flex; background: #f1f5f9; border-bottom: 1px solid var(--scms-border);
            padding: 6px 8px 0; gap: 6px;
        }
        .verification-tab {
            flex: 1; display: inline-flex; align-items: center; justify-content: center; gap: 8px;
            padding: 12px 18px; font-size: 14px; font-weight: 700; color: var(--scms-muted);
            background: transparent; border: none; border-top-left-radius: 10px; border-top-right-radius: 10px;
            cursor: pointer; transition: all 0.15s ease;
        }
        .verification-tab:hover { color: var(--scms-navy); }
        .verification-tab.active { background: #fff; color: var(--scms-blue); box-shadow: 0 -2px 6px rgba(0,0,0,0.04); }
        .tab-content { display: none; padding: 32px 28px; }
        .tab-content.active { display: block; }
        .verify-form { display: flex; gap: 12px; max-width: 680px; margin: 0 auto; }
        .verify-input-wrap { position: relative; flex: 1; }
        .verify-input-wrap i { position: absolute; left: 18px; top: 50%; transform: translateY(-50%); color: #94a3b8; font-size: 16px; }
        .verify-input {
            width: 100%; box-sizing: border-box; height: 52px; padding: 0 20px 0 48px;
            font-size: 15px; font-family: inherit; border: 2px solid #cbd5e1; border-radius: 10px;
            outline: none; transition: border-color 0.15s ease, box-shadow 0.15s ease;
        }
        .verify-input:focus { border-color: var(--scms-blue); box-shadow: 0 0 0 4px rgba(22,104,214,0.12); }
        .verify-submit-btn {
            height: 52px; padding: 0 28px; background: var(--scms-blue); color: #fff;
            border: none; border-radius: 10px; font-size: 15px; font-weight: 700;
            display: inline-flex; align-items: center; gap: 8px; cursor: pointer; white-space: nowrap;
            transition: all 0.15s ease; box-shadow: 0 4px 12px rgba(22,104,214,0.25);
        }
        .verify-submit-btn:hover { background: var(--scms-blue-hover); transform: translateY(-1px); }
        .verify-hint { text-align: center; font-size: 13px; color: var(--scms-muted); margin-top: 14px; }

        /* ---- QR Scanner ---- */
        .scanner-container { max-width: 480px; margin: 0 auto; text-align: center; }
        .scanner-viewport-wrapper {
            position: relative; width: 100%; aspect-ratio: 4/3; background: #091e33;
            border-radius: 14px; overflow: hidden; display: flex; align-items: center; justify-content: center;
            box-shadow: inset 0 0 20px rgba(0,0,0,0.5);
        }
        #qr-video { width: 100%; height: 100%; object-fit: cover; }
        .scanner-reticle {
            position: absolute; width: 200px; height: 200px;
            border: 2px solid rgba(255,255,255,0.35); border-radius: 16px;
            box-shadow: 0 0 0 4000px rgba(9,30,51,0.6); pointer-events: none;
        }
        .scanner-reticle::before, .scanner-reticle::after { content: ''; position: absolute; width: 24px; height: 24px; border-color: #38bdf8; border-style: solid; }
        .scanner-reticle::before { top: -2px; left: -2px; border-width: 4px 0 0 4px; border-top-left-radius: 12px; }
        .scanner-reticle::after  { bottom: -2px; right: -2px; border-width: 0 4px 4px 0; border-bottom-right-radius: 12px; }
        .scanner-laser {
            position: absolute; top: 0; left: 0; width: 100%; height: 3px;
            background: linear-gradient(90deg, transparent, #38bdf8, #60a5fa, transparent);
            box-shadow: 0 0 12px #38bdf8; animation: scanLaser 2.2s ease-in-out infinite alternate;
        }
        @keyframes scanLaser { 0% { transform: translateY(10px); } 100% { transform: translateY(190px); } }
        .scanner-controls { display: flex; align-items: center; justify-content: center; gap: 12px; margin-top: 18px; flex-wrap: wrap; }
        .scanner-btn {
            background: #f1f5f9; color: var(--scms-navy); border: 1px solid var(--scms-border);
            border-radius: 8px; padding: 8px 14px; font-size: 13px; font-weight: 600;
            cursor: pointer; display: inline-flex; align-items: center; gap: 6px; transition: all 0.15s ease;
        }
        .scanner-btn:hover { background: #e2e8f0; }
        .dropzone-area {
            border: 2px dashed #cbd5e1; border-radius: 12px; padding: 24px 16px; margin-top: 20px;
            cursor: pointer; transition: all 0.15s ease; background: #f8fafc;
        }
        .dropzone-area:hover, .dropzone-area.dragover { border-color: var(--scms-blue); background: #f0f7ff; }
        .dropzone-area i { font-size: 28px; color: #94a3b8; margin-bottom: 8px; }
        .dropzone-area p { font-size: 13px; color: var(--scms-muted); margin: 0; }

        /* =========================================================
           REDESIGNED VERIFICATION RESULTS
        ========================================================= */
        .verification-result {
            margin-top: 40px;
            animation: vr-fade-in 0.4s cubic-bezier(0.16, 1, 0.3, 1);
        }
        @keyframes vr-fade-in { from { opacity: 0; transform: translateY(16px); } to { opacity: 1; transform: translateY(0); } }

        .vr-card {
            background: #fff; border-radius: 20px; border: 1px solid var(--scms-border);
            box-shadow: 0 20px 50px -12px rgba(15,39,66,0.12), 0 8px 16px -6px rgba(15,39,66,0.06);
            overflow: hidden;
        }

        /* Status banner */
        .vr-banner { position: relative; overflow: hidden; padding: 32px 36px; }
        .vr-banner.valid   { background: linear-gradient(135deg, #064e3b 0%, #065f46 50%, #047857 100%); }
        .vr-banner.expired { background: linear-gradient(135deg, #78350f 0%, #92400e 50%, #b45309 100%); }
        .vr-banner.revoked { background: linear-gradient(135deg, #7f1d1d 0%, #991b1b 50%, #b91c1c 100%); }
        .vr-banner::before {
            content: ''; position: absolute; right: -60px; top: -60px;
            width: 240px; height: 240px; border-radius: 50%;
            background: rgba(255,255,255,0.06); pointer-events: none;
        }
        .vr-banner::after {
            content: ''; position: absolute; right: 60px; bottom: -80px;
            width: 160px; height: 160px; border-radius: 50%;
            background: rgba(255,255,255,0.04); pointer-events: none;
        }
        .vr-banner-inner {
            position: relative; display: flex; align-items: center;
            justify-content: space-between; gap: 20px; flex-wrap: wrap;
        }
        .vr-status-left { display: flex; align-items: center; gap: 20px; }
        .vr-status-icon-wrap {
            width: 64px; height: 64px; border-radius: 50%;
            background: rgba(255,255,255,0.18); border: 2px solid rgba(255,255,255,0.3);
            display: grid; place-items: center; font-size: 28px; color: #fff;
            flex-shrink: 0; backdrop-filter: blur(4px);
        }
        .vr-status-label { color: #fff; }
        .vr-status-pill {
            display: inline-flex; align-items: center; gap: 6px;
            font-size: 11px; font-weight: 800; letter-spacing: 0.08em; text-transform: uppercase;
            background: rgba(255,255,255,0.18); border: 1px solid rgba(255,255,255,0.28);
            border-radius: 999px; padding: 3px 10px; margin-bottom: 8px;
        }
        .vr-status-label h2 {
            margin: 0 0 4px; font-family: 'Plus Jakarta Sans', sans-serif;
            font-size: clamp(18px,2.4vw,24px); font-weight: 800;
            letter-spacing: -0.02em; color: #fff; line-height: 1.2;
        }
        .vr-status-label p { margin: 0; font-size: 13px; color: rgba(255,255,255,0.82); line-height: 1.5; }
        .vr-status-right { display: flex; flex-direction: column; align-items: flex-end; gap: 8px; }
        .vr-timestamp {
            display: inline-flex; align-items: center; gap: 7px;
            font-size: 12px; font-weight: 600; color: rgba(255,255,255,0.9);
            background: rgba(0,0,0,0.2); border: 1px solid rgba(255,255,255,0.15);
            padding: 7px 14px; border-radius: 999px; white-space: nowrap;
        }

        /* Dossier body */
        .vr-body { display: grid; grid-template-columns: 220px 1fr; }

        /* Photo sidebar */
        .vr-photo-col {
            padding: 32px 24px 32px 36px; border-right: 1px solid var(--scms-border);
            display: flex; flex-direction: column; align-items: center; gap: 16px;
        }
        .vr-photo-frame { position: relative; width: 148px; }
        .vr-photo-frame img {
            width: 148px; height: 178px; object-fit: cover; border-radius: 14px;
            border: 3px solid #fff; box-shadow: 0 8px 24px rgba(0,0,0,0.14);
            display: block; background: #f1f5f9;
        }
        .vr-photo-valid-ring { position: absolute; inset: -5px; border-radius: 18px; pointer-events: none; }
        .vr-photo-valid-ring.valid   { border: 2.5px solid #10b981; box-shadow: 0 0 0 1px rgba(16,185,129,0.25); }
        .vr-photo-valid-ring.expired { border: 2.5px solid #f59e0b; box-shadow: 0 0 0 1px rgba(245,158,11,0.25); }
        .vr-photo-valid-ring.revoked { border: 2.5px solid #ef4444; box-shadow: 0 0 0 1px rgba(239,68,68,0.25); }
        .vr-photo-corner-badge {
            position: absolute; bottom: -10px; right: -10px;
            width: 32px; height: 32px; border-radius: 50%; border: 2.5px solid #fff;
            display: grid; place-items: center; font-size: 13px; color: #fff;
        }
        .vr-photo-corner-badge.valid   { background: #10b981; }
        .vr-photo-corner-badge.expired { background: #f59e0b; }
        .vr-photo-corner-badge.revoked { background: #ef4444; }
        .vr-type-badge { font-size: 11px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.06em; padding: 5px 14px; border-radius: 999px; }
        .vr-type-badge.student { background: #e0f2fe; color: #0369a1; }
        .vr-type-badge.staff   { background: #fef3c7; color: #92400e; }
        .vr-type-badge.other   { background: #f1f5f9; color: var(--scms-navy); }
        .vr-school-logo-wrap { text-align: center; }
        .vr-school-logo-wrap img {
            max-width: 68px; max-height: 68px; object-fit: contain;
            border-radius: 10px; border: 1px solid var(--scms-border); padding: 6px; background: #fff;
        }
        .vr-school-logo-wrap span {
            display: block; margin-top: 6px; font-size: 11px; font-weight: 600;
            color: var(--scms-muted); text-align: center; word-break: break-word;
        }

        /* Details column */
        .vr-details-col { padding: 32px 36px; }
        .vr-identity-header { padding-bottom: 24px; border-bottom: 1px solid var(--scms-border); margin-bottom: 24px; }
        .vr-person-name {
            font-family: 'Plus Jakarta Sans', sans-serif;
            font-size: clamp(22px,3vw,30px); font-weight: 800;
            color: var(--scms-navy); margin: 0 0 6px; letter-spacing: -0.025em; line-height: 1.1;
        }
        .vr-school-inline { display: flex; align-items: center; gap: 10px; margin-top: 10px; }
        .vr-school-inline h3 { margin: 0; font-family: 'Plus Jakarta Sans', sans-serif; font-size: 15px; font-weight: 700; color: var(--scms-navy); }
        .vr-school-inline small { display: block; font-size: 12px; color: var(--scms-muted); margin-top: 1px; }
        .vr-section-label { font-size: 10px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.08em; color: var(--scms-muted); margin-bottom: 12px; }
        .vr-credentials-section { margin-bottom: 24px; }
        .vr-cred-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(165px, 1fr)); gap: 12px; }
        .vr-cred-item {
            background: #f8fafc; border: 1px solid #edf2f7;
            border-radius: 12px; padding: 14px 16px; transition: border-color 0.15s;
        }
        .vr-cred-item:hover { border-color: #cbd5e1; }
        .vr-cred-item.highlight { background: #eff6ff; border-color: #bfdbfe; }
        .vr-cred-item dt { font-size: 10px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.07em; color: var(--scms-muted); margin-bottom: 5px; }
        .vr-cred-item.highlight dt { color: #2563eb; }
        .vr-cred-item dd { margin: 0; font-size: 14px; font-weight: 700; color: var(--scms-text); word-break: break-all; }
        .vr-cred-item.highlight dd { font-size: 15px; color: #1d4ed8; font-family: 'Plus Jakarta Sans', sans-serif; }

        /* Verification status boxes */
        .vr-verify-section { margin-bottom: 0; }
        .vr-verify-row { display: flex; align-items: stretch; gap: 12px; flex-wrap: wrap; }
        .vr-verify-box { flex: 1; min-width: 190px; border-radius: 14px; padding: 16px 20px; display: flex; align-items: center; gap: 14px; }
        .vr-verify-box.status-valid   { background: #f0fdf4; border: 1.5px solid #bbf7d0; }
        .vr-verify-box.status-expired { background: #fffbeb; border: 1.5px solid #fde68a; }
        .vr-verify-box.status-revoked { background: #fef2f2; border: 1.5px solid #fecaca; }
        .vr-verify-box-icon { width: 42px; height: 42px; border-radius: 10px; display: grid; place-items: center; font-size: 18px; flex-shrink: 0; }
        .status-valid .vr-verify-box-icon   { background: #dcfce7; color: #16a34a; }
        .status-expired .vr-verify-box-icon { background: #fef3c7; color: #d97706; }
        .status-revoked .vr-verify-box-icon { background: #fee2e2; color: #dc2626; }
        .vr-verify-box-text dt { font-size: 10px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.07em; color: var(--scms-muted); margin-bottom: 4px; }
        .vr-verify-box-text dd { margin: 0; font-size: 15px; font-weight: 800; font-family: 'Plus Jakarta Sans', sans-serif; }
        .status-valid .vr-verify-box-text dd   { color: #15803d; }
        .status-expired .vr-verify-box-text dd { color: #b45309; }
        .status-revoked .vr-verify-box-text dd { color: #b91c1c; }
        .vr-verify-box.timestamp-box { background: #f8fafc; border: 1.5px solid var(--scms-border); }
        .vr-verify-box.timestamp-box .vr-verify-box-icon { background: #e2e8f0; color: var(--scms-navy); }
        .vr-verify-box.timestamp-box .vr-verify-box-text dd { color: var(--scms-text); font-size: 13px; font-weight: 700; font-family: inherit; }

        /* Footer actions */
        .vr-footer {
            border-top: 1px solid var(--scms-border); background: #f8fafc;
            padding: 20px 36px; display: flex; align-items: center; justify-content: space-between; gap: 16px; flex-wrap: wrap;
        }
        .vr-footer-secure { display: flex; align-items: center; gap: 8px; font-size: 12px; font-weight: 600; color: #059669; }
        .vr-footer-secure i { font-size: 14px; }
        .vr-footer-actions { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
        .vr-btn { display: inline-flex; align-items: center; gap: 8px; padding: 10px 20px; border-radius: 10px; font-size: 13px; font-weight: 700; cursor: pointer; transition: all 0.15s ease; border: none; text-decoration: none; white-space: nowrap; }
        .vr-btn-primary { background: var(--scms-blue); color: #fff; box-shadow: 0 4px 12px rgba(22,104,214,0.28); }
        .vr-btn-primary:hover { background: var(--scms-blue-hover); transform: translateY(-1px); box-shadow: 0 6px 16px rgba(22,104,214,0.35); }
        .vr-btn-outline { background: #fff; color: var(--scms-text); border: 1.5px solid var(--scms-border); }
        .vr-btn-outline:hover { background: #f1f5f9; border-color: #cbd5e1; }

        /* Error */
        .verify-error-card { background: #fef2f2; border: 1px solid #fecaca; border-radius: 12px; padding: 20px; display: flex; align-items: center; gap: 16px; color: #991b1b; margin-top: 24px; }
        .verify-error-card i { font-size: 28px; color: #ef4444; flex-shrink: 0; }
        .verify-error-card h4 { margin: 0 0 4px; font-size: 15px; font-weight: 700; }
        .verify-error-card p  { margin: 0; font-size: 13px; color: #b91c1c; }

        /* Footer */
        .site-footer-compact { background: #fff; border-top: 1px solid var(--scms-border); padding: 20px 24px; font-size: 13px; color: var(--scms-muted); text-align: center; margin-top: auto; }

        /* Responsive */
        @media (max-width: 720px) {
            .vr-body { grid-template-columns: 1fr; }
            .vr-photo-col { padding: 28px 24px; border-right: none; border-bottom: 1px solid var(--scms-border); flex-direction: row; align-items: flex-start; gap: 20px; flex-wrap: wrap; }
            .vr-photo-frame { width: 110px; }
            .vr-photo-frame img { width: 110px; height: 132px; }
            .vr-details-col { padding: 24px 20px; }
            .vr-banner { padding: 24px 20px; }
            .vr-status-right { align-items: flex-start; }
            .vr-footer { padding: 16px 20px; }
            .verify-form { flex-direction: column; }
        }
        @media (max-width: 460px) {
            .vr-status-left { flex-direction: column; gap: 12px; }
            .vr-status-icon-wrap { width: 48px; height: 48px; font-size: 20px; }
        }

        /* Print */
        @media print {
            body.verify-page { background: #fff !important; }
            .verify-header, .verify-hero, .verification-panel, .verify-hint,
            .vr-footer-actions, .site-footer-compact { display: none !important; }
            .verify-container { max-width: 100%; margin: 0; padding: 0; }
            .verification-result { margin-top: 0; animation: none; }
            .vr-card { border: 1px solid #000; box-shadow: none; border-radius: 0; }
            .vr-banner, .vr-photo-valid-ring, .vr-verify-box, .vr-cred-item { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
            .vr-footer { background: #fff; }
            .vr-footer-secure { color: #059669 !important; }
            .print-only-watermark { display: block !important; }
        }
        .print-only-watermark { display: none; }
    </style>
</head>
<body class="verify-page">

    <header class="verify-header">
        <div class="verify-header-inner">
            <a class="verify-brand" href="home.php" aria-label="SCMS home">
                <div class="verify-brand-logo" aria-hidden="true"><i class="fa-solid fa-id-card"></i></div>
                <div class="verify-brand-text">
                    <strong>SCMS</strong>
                    <small>Official ID Verification</small>
                </div>
            </a>
            <div class="verify-nav-actions">
                <a class="verify-nav-link" href="home.php"><i class="fa-solid fa-house"></i> Home</a>
                <a class="verify-nav-link verify-nav-btn" href="login.php"><i class="fa-solid fa-lock"></i> Portal Login</a>
            </div>
        </div>
    </header>

    <main class="verify-container">
        <section class="verify-hero">
            <span class="verify-badge"><i class="fa-solid fa-shield-halved"></i> Institutional Identity Verification</span>
            <h1>Verify by SDMS Code or Administration Number</h1>
            <p>Verify official student and staff credentials in real time. Enter the 10-12 digit SDMS code, admission number, or scan the card&apos;s QR code.</p>
        </section>

        <div class="verification-panel">
            <div class="verification-tabs" role="tablist">
                <button type="button" class="verification-tab active" id="tab-manual"
                        role="tab" aria-selected="true" aria-controls="panel-manual"
                        onclick="switchTab('manual')">
                    <i class="fa-solid fa-id-badge"></i> SDMS Code / Administration #
                </button>
                <button type="button" class="verification-tab" id="tab-camera"
                        role="tab" aria-selected="false" aria-controls="panel-camera"
                        onclick="switchTab('camera')">
                    <i class="fa-solid fa-camera"></i> Live QR Scanner
                </button>
            </div>

            <div class="tab-content active" id="panel-manual" role="tabpanel" aria-labelledby="tab-manual">
                <form class="verify-form" action="verify.php" method="get">
                    <div class="verify-input-wrap">
                        <i class="fa-solid fa-id-card-clip" aria-hidden="true"></i>
                        <input class="verify-input" type="text" name="code"
                               value="<?= htmlspecialchars($searchedCode, ENT_QUOTES, 'UTF-8') ?>"
                               placeholder="Enter SDMS Code or card number here"
                               aria-label="SDMS Code or Administration Number" required>
                    </div>
                    <button class="verify-submit-btn" type="submit">
                        <i class="fa-solid fa-magnifying-glass"></i> Verify Identity
                    </button>
                </form>
                <p class="verify-hint">Supports 10-12 digit <strong>SDMS Codes</strong>, Student <strong>Administration Numbers</strong>, Staff Codes, or Card Numbers.</p>
            </div>

            <div class="tab-content" id="panel-camera" role="tabpanel" aria-labelledby="tab-camera">
                <div class="scanner-container">
                    <div class="scanner-viewport-wrapper">
                        <video id="qr-video" playsinline></video>
                        <canvas id="qr-canvas" style="display:none;"></canvas>
                        <div class="scanner-reticle" id="scanner-reticle">
                            <div class="scanner-laser"></div>
                        </div>
                    </div>
                    <div class="scanner-controls">
                        <button type="button" class="scanner-btn" id="btn-toggle-cam" onclick="toggleCamera()">
                            <i class="fa-solid fa-camera-rotate"></i> Switch Camera
                        </button>
                        <button type="button" class="scanner-btn" id="btn-stop-cam" onclick="stopScanner()">
                            <i class="fa-solid fa-pause"></i> Pause Camera
                        </button>
                    </div>
                    <div class="dropzone-area" id="qr-dropzone" onclick="document.getElementById('qr-file-input').click()">
                        <i class="fa-solid fa-cloud-arrow-up"></i>
                        <p><strong>Click to upload</strong> or drop a QR code image here</p>
                        <input type="file" id="qr-file-input" accept="image/*" style="display:none;" onchange="handleQrFileUpload(event)">
                    </div>
                </div>
            </div>
        </div>

        <?php if ($error !== ''): ?>
            <div class="verify-error-card" role="alert">
                <i class="fa-solid fa-triangle-exclamation"></i>
                <div>
                    <h4>Verification Query Notice</h4>
                    <p><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
                </div>
            </div>
        <?php endif; ?>

        <?php if ($cardResult !== null):
            $statusKey = match($cardResult['status']) {
                'active'  => 'valid',
                'expired' => 'expired',
                default   => 'revoked',
            };
            $statusIcon = match($statusKey) {
                'valid'   => 'fa-circle-check',
                'expired' => 'fa-clock-rotate-left',
                default   => 'fa-ban',
            };
            $statusHeadline = match($statusKey) {
                'valid'   => 'Officially Verified &amp; Active',
                'expired' => 'Record / Card Expired',
                default   => 'Record Revoked / Inactive',
            };
            $statusSubtext = match($statusKey) {
                'valid'   => 'This individual is a verified, active member of the institutional registry.',
                'expired' => 'This record or card has passed its validity window and is no longer active.',
                default   => 'This record has been suspended, archived, or revoked by school administration.',
            };
            $statusPillText = match($statusKey) {
                'valid'   => 'VALID',
                'expired' => 'EXPIRED',
                default   => 'INVALID',
            };
            $cardTypeClass = in_array($cardResult['card_type'], ['student', 'staff']) ? $cardResult['card_type'] : 'other';
        ?>
        <div class="verification-result" id="result-view">
            <div class="vr-card" id="printable-result">

                <div class="vr-banner <?= $statusKey ?>">
                    <div class="vr-banner-inner">
                        <div class="vr-status-left">
                            <div class="vr-status-icon-wrap" aria-hidden="true">
                                <i class="fa-solid <?= $statusIcon ?>"></i>
                            </div>
                            <div class="vr-status-label">
                                <div class="vr-status-pill">
                                    <i class="fa-solid fa-shield-check"></i>
                                    <?= $statusPillText ?> &middot; SCMS Portal
                                </div>
                                <h2><?= $statusHeadline ?></h2>
                                <p><?= $statusSubtext ?></p>
                            </div>
                        </div>
                        <div class="vr-status-right">
                            <div class="vr-timestamp">
                                <i class="fa-solid fa-clock"></i>
                                <?= htmlspecialchars($cardResult['verified_at'], ENT_QUOTES, 'UTF-8') ?>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="vr-body">
                    <div class="vr-photo-col">
                        <div class="vr-photo-frame">
                            <img src="<?= htmlspecialchars($cardResult['person_photo'], ENT_QUOTES, 'UTF-8') ?>"
                                 alt="Photograph of <?= htmlspecialchars($cardResult['person_name'], ENT_QUOTES, 'UTF-8') ?>"
                                 onerror="this.src='assets/images/user-placeholder.svg'">
                            <div class="vr-photo-valid-ring <?= $statusKey ?>"></div>
                            <div class="vr-photo-corner-badge <?= $statusKey ?>" title="<?= $statusPillText ?>">
                                <i class="fa-solid <?= $statusIcon ?>"></i>
                            </div>
                        </div>
                        <span class="vr-type-badge <?= $cardTypeClass ?>">
                            <?= htmlspecialchars(ucfirst($cardResult['card_type']), ENT_QUOTES, 'UTF-8') ?> ID
                        </span>
                        <?php if ($cardResult['school_logo']): ?>
                        <div class="vr-school-logo-wrap">
                            <img src="<?= htmlspecialchars($cardResult['school_logo'], ENT_QUOTES, 'UTF-8') ?>"
                                 alt="<?= htmlspecialchars($cardResult['school_name'], ENT_QUOTES, 'UTF-8') ?> logo">
                            <span>Official School Seal</span>
                        </div>
                        <?php endif; ?>
                    </div>

                    <div class="vr-details-col">
                        <div class="vr-identity-header">
                            <h1 class="vr-person-name"><?= htmlspecialchars($cardResult['person_name'], ENT_QUOTES, 'UTF-8') ?></h1>
                            <div class="vr-school-inline">
                                <div>
                                    <h3><?= htmlspecialchars($cardResult['school_name'], ENT_QUOTES, 'UTF-8') ?></h3>
                                    <?php if ($cardResult['school_location']): ?>
                                        <small><i class="fa-solid fa-location-dot"></i> <?= htmlspecialchars($cardResult['school_location'], ENT_QUOTES, 'UTF-8') ?></small>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>

                        <div class="vr-credentials-section">
                            <div class="vr-section-label">Academic Credentials</div>
                            <dl class="vr-cred-grid">
                                <div class="vr-cred-item highlight">
                                    <dt><?= $cardResult['card_type'] === 'student' ? 'Registration / SDMS Code' : 'SDMS Code' ?></dt>
                                    <dd><?= htmlspecialchars($cardResult['sdms_code'], ENT_QUOTES, 'UTF-8') ?></dd>
                                </div>
                                <?php if (!empty($cardResult['card_number']) && $cardResult['card_number'] !== $cardResult['sdms_code']): ?>
                                <div class="vr-cred-item">
                                    <dt>Card Reference #</dt>
                                    <dd><?= htmlspecialchars($cardResult['card_number'], ENT_QUOTES, 'UTF-8') ?></dd>
                                </div>
                                <?php endif; ?>
                                <?php if ($cardResult['card_type'] === 'student'): ?>
                                    <?php if (!empty($cardResult['role'])): ?>
                                    <div class="vr-cred-item">
                                        <dt>Class</dt>
                                        <dd><?= htmlspecialchars($cardResult['role'], ENT_QUOTES, 'UTF-8') ?></dd>
                                    </div>
                                    <?php endif; ?>
                                    <?php if (!empty($cardResult['section'])): ?>
                                    <div class="vr-cred-item">
                                        <dt>Section / Stream</dt>
                                        <dd><?= htmlspecialchars($cardResult['section'], ENT_QUOTES, 'UTF-8') ?></dd>
                                    </div>
                                    <?php endif; ?>
                                    <?php if (!empty($cardResult['department'])): ?>
                                    <div class="vr-cred-item">
                                        <dt>Department</dt>
                                        <dd><?= htmlspecialchars($cardResult['department'], ENT_QUOTES, 'UTF-8') ?></dd>
                                    </div>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <?php if (!empty($cardResult['department'])): ?>
                                    <div class="vr-cred-item">
                                        <dt>Department</dt>
                                        <dd><?= htmlspecialchars($cardResult['department'], ENT_QUOTES, 'UTF-8') ?></dd>
                                    </div>
                                    <?php endif; ?>
                                    <?php if (!empty($cardResult['role'])): ?>
                                    <div class="vr-cred-item">
                                        <dt>Designation / Role</dt>
                                        <dd><?= htmlspecialchars($cardResult['role'], ENT_QUOTES, 'UTF-8') ?></dd>
                                    </div>
                                    <?php endif; ?>
                                <?php endif; ?>
                                <div class="vr-cred-item">
                                    <dt>Issue / Record Date</dt>
                                    <dd><?= htmlspecialchars($cardResult['issue_date'], ENT_QUOTES, 'UTF-8') ?></dd>
                                </div>
                                <div class="vr-cred-item">
                                    <dt>Validity / Academic Year</dt>
                                    <dd><?= htmlspecialchars($cardResult['expiry_date'], ENT_QUOTES, 'UTF-8') ?></dd>
                                </div>
                            </dl>
                        </div>

                        <div class="vr-verify-section">
                            <div class="vr-section-label">Verification Details</div>
                            <div class="vr-verify-row">
                                <div class="vr-verify-box status-<?= $statusKey ?>">
                                    <div class="vr-verify-box-icon">
                                        <i class="fa-solid <?= $statusIcon ?>"></i>
                                    </div>
                                    <dl class="vr-verify-box-text">
                                        <dt>Verification Status</dt>
                                        <dd><?= $cardResult['is_valid'] ? '&#10003; VALID &mdash; Identity Confirmed' : '&#10007; ' . $statusPillText . ' &mdash; Not Active' ?></dd>
                                    </dl>
                                </div>
                                <div class="vr-verify-box timestamp-box">
                                    <div class="vr-verify-box-icon">
                                        <i class="fa-solid fa-calendar-check"></i>
                                    </div>
                                    <dl class="vr-verify-box-text">
                                        <dt>Verified At</dt>
                                        <dd><?= htmlspecialchars($cardResult['verified_at'], ENT_QUOTES, 'UTF-8') ?></dd>
                                    </dl>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="vr-footer">
                    <div class="vr-footer-secure">
                        <i class="fa-solid fa-shield-halved"></i>
                        Cryptographically verified record &middot; SCMS Portal
                    </div>
                    <div class="vr-footer-actions">
                        <button class="vr-btn vr-btn-primary" type="button" onclick="downloadPDF()">
                            <i class="fa-solid fa-file-pdf"></i> Download PDF
                        </button>
                        <button class="vr-btn vr-btn-outline" type="button" onclick="window.print()">
                            <i class="fa-solid fa-print"></i> Print Certificate
                        </button>
                        <a class="vr-btn vr-btn-outline" href="verify.php">
                            <i class="fa-solid fa-arrow-rotate-right"></i> Verify Another
                        </a>
                    </div>
                </div>

                <div class="print-only-watermark">
                    Generated by SCMS Verification Portal &middot; <?= date('Y') ?> &middot;
                    This document is only valid when produced from the official SCMS portal.
                </div>
            </div>
        </div>
        <?php endif; ?>
    </main>

    <footer class="site-footer-compact">
        <span>&copy; <?= date('Y') ?> School Staff and Student ID Card Management System (SCMS). All rights reserved.</span>
    </footer>

    <script src="https://cdn.jsdelivr.net/npm/jsqr@1.4.0/dist/jsQR.min.js"></script>
    <script>
        function switchTab(tab) {
            document.querySelectorAll('.verification-tab').forEach(b => b.classList.remove('active'));
            document.querySelectorAll('.tab-content').forEach(c => c.classList.remove('active'));
            if (tab === 'manual') {
                document.getElementById('tab-manual').classList.add('active');
                document.getElementById('panel-manual').classList.add('active');
                stopScanner();
            } else if (tab === 'camera') {
                document.getElementById('tab-camera').classList.add('active');
                document.getElementById('panel-camera').classList.add('active');
                startScanner();
            }
        }

        let video = document.getElementById('qr-video');
        let canvas = document.getElementById('qr-canvas');
        let stream = null, isScanning = false, currentFacingMode = 'environment';

        async function startScanner() {
            if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
                alert('Your browser does not support live camera access. Please use manual code entry.');
                return;
            }
            try {
                if (stream) stopScanner();
                stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: currentFacingMode } });
                video.srcObject = stream;
                video.setAttribute('playsinline', true);
                video.play();
                isScanning = true;
                requestAnimationFrame(tick);
                document.getElementById('btn-stop-cam').innerHTML = '<i class="fa-solid fa-pause"></i> Pause Camera';
            } catch (err) {
                console.error('Camera access error:', err);
                alert('Unable to access device camera. Please check camera permissions or enter the SDMS code manually.');
            }
        }

        function stopScanner() {
            isScanning = false;
            if (stream) { stream.getTracks().forEach(t => t.stop()); stream = null; }
            if (video)  { video.pause(); video.srcObject = null; }
            const btn = document.getElementById('btn-stop-cam');
            if (btn) btn.innerHTML = '<i class="fa-solid fa-play"></i> Start Camera';
        }

        function toggleCamera() {
            currentFacingMode = currentFacingMode === 'environment' ? 'user' : 'environment';
            startScanner();
        }

        function tick() {
            if (!isScanning) return;
            if (video.readyState === video.HAVE_ENOUGH_DATA) {
                canvas.height = video.videoHeight;
                canvas.width  = video.videoWidth;
                const ctx = canvas.getContext('2d');
                ctx.drawImage(video, 0, 0, canvas.width, canvas.height);
                const imgData = ctx.getImageData(0, 0, canvas.width, canvas.height);
                if (window.jsQR) {
                    const code = jsQR(imgData.data, imgData.width, imgData.height, { inversionAttempts: 'dontInvert' });
                    if (code && code.data) {
                        isScanning = false;
                        if (navigator.vibrate) navigator.vibrate(100);
                        window.location.href = 'verify.php?code=' + encodeURIComponent(code.data);
                        return;
                    }
                }
            }
            requestAnimationFrame(tick);
        }

        function handleQrFileUpload(event) {
            const file = event.target.files[0];
            if (!file) return;
            const reader = new FileReader();
            reader.onload = function(e) {
                const img = new Image();
                img.onload = function() {
                    canvas.width = img.width; canvas.height = img.height;
                    const ctx = canvas.getContext('2d');
                    ctx.drawImage(img, 0, 0);
                    const imgData = ctx.getImageData(0, 0, img.width, img.height);
                    if (window.jsQR) {
                        const code = jsQR(imgData.data, imgData.width, imgData.height);
                        if (code && code.data) {
                            window.location.href = 'verify.php?code=' + encodeURIComponent(code.data);
                        } else {
                            alert('No QR code could be detected in the uploaded image. Please try a clearer picture.');
                        }
                    }
                };
                img.src = e.target.result;
            };
            reader.readAsDataURL(file);
        }

        const dropzone = document.getElementById('qr-dropzone');
        if (dropzone) {
            ['dragenter','dragover'].forEach(n => dropzone.addEventListener(n, e => { e.preventDefault(); dropzone.classList.add('dragover'); }));
            ['dragleave','drop'].forEach(n => dropzone.addEventListener(n, e => { e.preventDefault(); dropzone.classList.remove('dragover'); }));
            dropzone.addEventListener('drop', e => {
                const files = e.dataTransfer.files;
                if (files.length > 0) {
                    document.getElementById('qr-file-input').files = files;
                    handleQrFileUpload({ target: { files } });
                }
            });
        }

        function downloadPDF() {
            const hideEls = document.querySelectorAll(
                '.verify-header, .verify-hero, .verification-panel, .verify-hint, .vr-footer-actions, .site-footer-compact'
            );
            const originalTitle = document.title;
            const nameEl = document.querySelector('.vr-person-name');
            if (nameEl) document.title = 'SCMS Verification - ' + nameEl.textContent.trim();
            hideEls.forEach(el => { el.dataset.pdfHidden = el.style.display; el.style.display = 'none'; });
            const wm = document.querySelector('.print-only-watermark');
            if (wm) wm.style.display = 'block';
            window.print();
            setTimeout(() => {
                hideEls.forEach(el => { el.style.display = el.dataset.pdfHidden || ''; delete el.dataset.pdfHidden; });
                if (wm) wm.style.display = '';
                document.title = originalTitle;
            }, 1000);
        }
    </script>

    <?php
    $waAgentName = 'Verification Support';
    $waPromptText = "Having trouble scanning a badge or verifying a student/staff credential? Reach our verification desk.";
    $waPrefillMessage = "Hello, I am using the SCMS Verification Portal and need help verifying a credential.";
    $waAutoDelay = 8000;
    require __DIR__ . '/includes/whatsapp_widget.php';
    ?>
</body>
</html>
