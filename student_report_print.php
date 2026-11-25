<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/includes/school_branding.php';

$user = scms_require_auth();

if (!scms_has_permission('students.view')) {
    http_response_code(403);
    exit('You do not have permission to view student reports.');
}

$database = scms_database();
$isSuperAdmin = $user['role'] === 'super_admin';
$tenantSchoolId = scms_current_tenant();

if ($isSuperAdmin) {
    $schools = $database->query('SELECT id, name, slug FROM schools ORDER BY name')->fetchAll();
} else {
    if ($tenantSchoolId === null) {
        http_response_code(403);
        exit('Your account is not assigned to a school.');
    }
    $schoolStatement = $database->prepare('SELECT id, name, slug FROM schools WHERE id = :id LIMIT 1');
    $schoolStatement->execute(['id' => $tenantSchoolId]);
    $schools = $schoolStatement->fetchAll();
}

$schoolIds = array_map(static fn (array $s): int => (int) $s['id'], $schools);
$selectedSchoolId = $isSuperAdmin ? 0 : (int) ($tenantSchoolId ?? 0);
$requestedSchoolId = filter_var($_GET['school_id'] ?? null, FILTER_VALIDATE_INT);
if ($requestedSchoolId !== false && $requestedSchoolId !== null && in_array((int) $requestedSchoolId, $schoolIds, true)) {
    $selectedSchoolId = (int) $requestedSchoolId;
}
$isSystemBrand = $isSuperAdmin && $selectedSchoolId === 0;

$searchTerm = trim((string) ($_GET['search'] ?? ''));

// --- Fetch student rows with class details ---
$studentQuery = 'SELECT s.*, 
                        COALESCE(c.class_name, s.class_name, \'Unassigned\') AS display_class,
                        COALESCE(c.section, s.section, \'\') AS display_section,
                        schools.name AS school_name, 
                        schools.slug AS school_slug
                 FROM students s
                 INNER JOIN schools ON schools.id = s.school_id
                 LEFT JOIN school_classes c ON c.id = s.class_id AND c.school_id = s.school_id';
$studentConditions = [];
$studentParams = [];

if ($selectedSchoolId > 0) {
    $studentConditions[] = 's.school_id = :school_id';
    $studentParams['school_id'] = $selectedSchoolId;
}

if ($searchTerm !== '') {
    $studentConditions[] = '(
        s.first_name        LIKE :search OR
        s.last_name         LIKE :search OR
        s.admission_number  LIKE :search OR
        c.class_name        LIKE :search OR
        s.class_name        LIKE :search OR
        c.section           LIKE :search OR
        s.section           LIKE :search OR
        s.email             LIKE :search OR
        s.phone             LIKE :search OR
        s.guardian_name     LIKE :search
    )';
    $studentParams['search'] = '%' . $searchTerm . '%';
}
if ($studentConditions !== []) {
    $studentQuery .= ' WHERE ' . implode(' AND ', $studentConditions);
}
$studentQuery .= ' ORDER BY s.last_name, s.first_name';

$studentStatement = $database->prepare($studentQuery);
$studentStatement->execute($studentParams);
$studentRows = $studentStatement->fetchAll();

// --- Compute summary counts ---
$summaryCounts = [
    'total'       => 0,
    'active'      => 0,
    'graduated'   => 0,
    'transferred' => 0,
    'inactive'    => 0,
];
$classCounts = [];

foreach ($studentRows as $sm) {
    $summaryCounts['total']++;
    $st = (string) ($sm['status'] ?? 'active');
    if (array_key_exists($st, $summaryCounts)) {
        $summaryCounts[$st]++;
    } else {
        $summaryCounts['inactive']++;
    }

    $cName = trim((string) ($sm['display_class'] ?? ''));
    if ($cName === '') {
        $cName = 'Unassigned';
    }
    $classCounts[$cName] = ($classCounts[$cName] ?? 0) + 1;
}
arsort($classCounts);

// --- School / System branding ---
$schoolName = 'School';
$schoolSlug = '';
if (!$isSystemBrand) {
    foreach ($schools as $school) {
        if ((int) $school['id'] === $selectedSchoolId) {
            $schoolName = $school['name'];
            $schoolSlug = $school['slug'] ?? '';
            break;
        }
    }
}

$brandTitle    = $isSystemBrand ? 'SCMS' : $schoolName;
$brandTagline  = $isSystemBrand ? 'School Card & Management System' : 'Excellence • Discipline • Knowledge';
$brandLocation = $isSystemBrand ? 'All Schools' : 'Kigali, Rwanda';
$sealLine1     = $isSystemBrand ? 'SCMS SYSTEM' : $schoolName;
$sealLine2     = $isSystemBrand ? 'ALL SCHOOLS' : 'KIGALI • RWANDA';

// --- Fetch school branding for dynamic logo, omitted for multi-school system reports ---
$logoPath = '';
if (!$isSystemBrand) {
    $schoolBranding = scms_get_school_branding($database, (int) $selectedSchoolId);
    $logoPath = scms_school_logo_url($schoolBranding);
    if (!$logoPath) {
        $logoPath = 'assets/images/logo.png';
        if (!file_exists(__DIR__ . '/' . $logoPath)) {
            $logoPath = '';
            foreach (['assets/images/school_logo.png', 'assets/images/logo.svg', 'images/logo.png'] as $candidate) {
                if (file_exists(__DIR__ . '/' . $candidate)) {
                    $logoPath = $candidate;
                    break;
                }
            }
        }
    }
}

// --- Academic year ---
$academicYear = scms_resolve_academic_year_range($_GET['year'] ?? null);
$yearLabel    = $academicYear['label'];
$yearStart    = $academicYear['start_year'];
$yearEnd      = $academicYear['end_year'];

// --- Report meta ---
$reportDate  = date('j F Y');
$reportId    = $isSystemBrand
    ? 'STUDENT-REPORT-ALL'
    : 'STUDENT-REPORT-' . str_pad((string) $selectedSchoolId, 3, '0', STR_PAD_LEFT);
$totalClassStudents = array_sum($classCounts);

// Building image for header
$buildingPath = 'images/hp-hero-student.jpg';
if (!file_exists(__DIR__ . '/' . $buildingPath)) {
    $buildingPath = '';
}

// Class color palette
$classColors = ['#2563eb', '#16a34a', '#9333ea', '#ea580c', '#0891b2', '#be185d', '#854d0e', '#065f46'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Student Personnel Report — <?= scms_escape($brandTitle) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:ital,wght@0,400;0,500;0,600;0,700;0,800;1,400;1,600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <style>
        /* ── Reset & Base ─────────────────────────────────────────── */
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

        :root {
            --navy:   #0d2a6b;
            --navy2:  #1a3f8a;
            --gold:   #c9a227;
            --gold2:  #e6b830;
            --green:  #16a34a;
            --orange: #d97706;
            --red:    #dc2626;
            --blue:   #2563eb;
            --purple: #9333ea;
            --gray:   #64748b;
            --light:  #f1f5f9;
            --white:  #ffffff;
        }

        body {
            font-family: 'Inter', Arial, sans-serif;
            background: #e2e8f0;
            color: #0f172a;
            font-size: 10pt;
            line-height: 1.4;
        }

        /* ── Print controls bar (screen-only) ───────────────────── */
        .no-print {
            background: var(--navy);
            color: var(--white);
            padding: 10px 24px;
            display: flex;
            align-items: center;
            gap: 12px;
        }
        .no-print h2 { font-size: 14px; font-weight: 600; flex: 1; }
        .no-print button {
            background: var(--gold);
            color: var(--navy);
            border: none;
            padding: 8px 20px;
            border-radius: 6px;
            font-weight: 700;
            font-size: 13px;
            cursor: pointer;
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .no-print button:hover {
            background: var(--gold2);
        }
        .no-print a {
            color: #93c5fd;
            font-size: 13px;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .no-print a:hover { text-decoration: underline; }

        /* ── Report Page Wrapper ─────────────────────────────────── */
        .report-page {
            background: var(--white);
            width: 297mm;
            min-height: 210mm;
            margin: 20px auto;
            box-shadow: 0 4px 32px rgba(0,0,0,.18);
            overflow: hidden;
        }

        /* ── Header ─────────────────────────────────────────────── */
        .rpt-header {
            background: var(--navy);
            position: relative;
            overflow: hidden;
            padding: 0;
            display: flex;
            align-items: stretch;
            min-height: 110px;
        }

        /* Gold wave accents */
        .rpt-header::before {
            content: '';
            position: absolute;
            bottom: -18px;
            left: 0;
            width: 100%;
            height: 36px;
            background: var(--gold);
            clip-path: ellipse(55% 100% at 30% 100%);
            z-index: 1;
        }
        .rpt-header::after {
            content: '';
            position: absolute;
            bottom: 0;
            right: 0;
            width: 160px;
            height: 100%;
            background: var(--navy2);
            clip-path: polygon(30% 0, 100% 0, 100% 100%, 0 100%);
            z-index: 0;
        }

        .rpt-header-left {
            display: flex;
            align-items: center;
            gap: 16px;
            padding: 16px 20px 28px 20px;
            flex: 1;
            position: relative;
            z-index: 2;
        }

        .rpt-logo-box {
            width: 72px;
            height: 72px;
            border-radius: 10px;
            background: rgba(255,255,255,.12);
            border: 2px solid var(--gold);
            display: flex;
            align-items: center;
            justify-content: center;
            overflow: hidden;
            flex-shrink: 0;
        }
        .rpt-logo-box img {
            width: 100%;
            height: 100%;
            object-fit: contain;
        }
        .rpt-logo-box .logo-fallback {
            font-size: 28px;
            color: var(--gold);
            font-weight: 800;
        }

        .rpt-divider-v {
            width: 2px;
            background: var(--gold);
            align-self: stretch;
            margin: 14px 0 20px 0;
            border-radius: 2px;
            flex-shrink: 0;
        }

        .rpt-school-info { padding-left: 4px; }
        .rpt-school-name {
            font-size: 22pt;
            font-weight: 800;
            color: var(--white);
            letter-spacing: .5px;
            line-height: 1.1;
            text-transform: uppercase;
        }
        .rpt-school-tagline {
            font-size: 10pt;
            font-style: italic;
            color: #93c5fd;
            margin-top: 3px;
        }
        .rpt-school-location {
            font-size: 9pt;
            color: #bfdbfe;
            margin-top: 5px;
            display: flex;
            align-items: center;
            gap: 5px;
        }
        .rpt-school-location i { color: var(--gold2); }

        .rpt-header-right {
            width: 180px;
            position: relative;
            z-index: 2;
            overflow: hidden;
            flex-shrink: 0;
        }
        .rpt-header-right img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            opacity: .75;
        }
        .rpt-header-right-placeholder {
            width: 100%;
            height: 100%;
            background: linear-gradient(135deg, var(--navy2) 0%, #1e40af 100%);
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .rpt-header-right-placeholder i {
            font-size: 48px;
            color: rgba(255,255,255,.18);
        }

        /* ── Title Banner ────────────────────────────────────────── */
        .rpt-title-banner {
            background: var(--navy);
            text-align: center;
            padding: 10px 20px 8px;
            margin-top: 10px;
        }
        .rpt-title-banner h1 {
            font-size: 18pt;
            font-weight: 800;
            color: var(--white);
            letter-spacing: 2px;
            text-transform: uppercase;
        }
        .rpt-title-banner p {
            font-size: 9.5pt;
            font-style: italic;
            color: #bfdbfe;
            margin-top: 3px;
        }

        /* ── Summary Cards ───────────────────────────────────────── */
        .rpt-summary {
            display: flex;
            gap: 14px;
            padding: 14px 18px;
            background: #f8fafc;
            border-bottom: 1px solid #e2e8f0;
        }

        .rpt-stat-card {
            flex: 1;
            border-radius: 10px;
            background: var(--white);
            border: 1.5px solid #e2e8f0;
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 10px 14px;
            box-shadow: 0 1px 4px rgba(0,0,0,.06);
        }

        .rpt-stat-icon {
            width: 46px;
            height: 46px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 18px;
            flex-shrink: 0;
        }
        .rpt-stat-icon.blue   { background: #dbeafe; color: var(--blue); }
        .rpt-stat-icon.green  { background: #dcfce7; color: var(--green); }
        .rpt-stat-icon.purple { background: #f3e8ff; color: var(--purple); }
        .rpt-stat-icon.orange { background: #fef3c7; color: var(--orange); }
        .rpt-stat-icon.red    { background: #fee2e2; color: var(--red); }

        .rpt-stat-label {
            font-size: 9pt;
            font-weight: 600;
            color: var(--gray);
        }
        .rpt-stat-value {
            font-size: 22pt;
            font-weight: 800;
            color: #0f172a;
            line-height: 1;
            display: block;
            margin-top: 2px;
        }

        /* ── Section header ──────────────────────────────────────── */
        .rpt-section-head {
            background: var(--navy);
            color: var(--white);
            padding: 7px 14px;
            font-size: 10pt;
            font-weight: 700;
            letter-spacing: .5px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            border-radius: 6px 6px 0 0;
        }
        .rpt-section-head span.records-badge {
            background: rgba(255,255,255,.18);
            border-radius: 20px;
            padding: 2px 10px;
            font-size: 8.5pt;
            font-weight: 600;
        }

        /* ── Main Table ──────────────────────────────────────────── */
        .rpt-table-wrap {
            padding: 0 18px 14px;
        }
        .rpt-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 8pt;
            margin-top: 0;
        }
        .rpt-table thead th {
            background: var(--navy);
            color: var(--white);
            font-weight: 700;
            font-size: 7.5pt;
            text-transform: uppercase;
            letter-spacing: .4px;
            padding: 7px 7px;
            text-align: left;
            border: 1px solid #1a3f8a;
        }
        .rpt-table tbody tr:nth-child(even) { background: #f8fafc; }
        .rpt-table tbody tr:hover           { background: #eff6ff; }
        .rpt-table tbody td {
            padding: 6px 7px;
            border: 1px solid #e2e8f0;
            vertical-align: middle;
            color: #1e293b;
        }
        .rpt-table .col-no    { text-align: center; width: 28px; font-weight: 700; color: var(--gray); }
        .rpt-table .col-photo { text-align: center; width: 44px; }
        .rpt-table .col-photo img {
            width: 34px;
            height: 34px;
            border-radius: 50%;
            object-fit: cover;
            border: 1.5px solid #cbd5e1;
        }
        .rpt-table .col-name  { font-weight: 700; min-width: 110px; }
        .rpt-table .col-empid { font-family: 'Courier New', monospace; font-weight: 700; font-size: 7.5pt; }
        .rpt-table .col-email { font-size: 7.5pt; }

        .status-badge {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            border-radius: 20px;
            padding: 2px 8px;
            font-size: 7.5pt;
            font-weight: 700;
            white-space: nowrap;
        }
        .status-badge.active      { background: #dcfce7; color: #15803d; border: 1px solid #86efac; }
        .status-badge.graduated   { background: #dbeafe; color: #1d4ed8; border: 1px solid #93c5fd; }
        .status-badge.transferred { background: #fef3c7; color: #b45309; border: 1px solid #fcd34d; }
        .status-badge.inactive    { background: #f1f5f9; color: var(--gray);  border: 1px solid #cbd5e1; }

        /* ── Bottom two-column panels ────────────────────────────── */
        .rpt-lower {
            display: flex;
            gap: 14px;
            padding: 0 18px 14px;
        }
        .rpt-lower-left  { flex: 1; }
        .rpt-lower-right { width: 260px; flex-shrink: 0; }

        .rpt-panel {
            border: 1.5px solid #e2e8f0;
            border-radius: 8px;
            overflow: hidden;
        }
        .rpt-panel-head {
            background: var(--navy);
            color: var(--white);
            padding: 7px 12px;
            font-size: 9pt;
            font-weight: 700;
            letter-spacing: .4px;
            display: flex;
            align-items: center;
            gap: 7px;
        }
        .rpt-panel-body { padding: 12px 14px; background: var(--white); }

        /* Class distribution bars */
        .dept-row {
            display: flex;
            align-items: center;
            gap: 10px;
            margin-bottom: 10px;
        }
        .dept-row:last-child { margin-bottom: 0; }
        .dept-icon {
            width: 28px;
            height: 28px;
            border-radius: 6px;
            background: #eff6ff;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            font-size: 11px;
            color: var(--blue);
        }
        .dept-name { font-size: 8.5pt; font-weight: 600; width: 110px; flex-shrink: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .dept-bar-wrap { flex: 1; height: 10px; background: #e2e8f0; border-radius: 20px; overflow: hidden; }
        .dept-bar { height: 100%; border-radius: 20px; }
        .dept-count { font-size: 8pt; font-weight: 700; white-space: nowrap; color: #1e293b; }

        /* Report info */
        .rpt-info-row {
            display: flex;
            gap: 8px;
            align-items: flex-start;
            margin-bottom: 10px;
        }
        .rpt-info-row:last-child { margin-bottom: 0; }
        .rpt-info-icon {
            width: 28px;
            height: 28px;
            border-radius: 6px;
            background: #eff6ff;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            font-size: 11px;
            color: var(--blue);
        }
        .rpt-info-label { font-size: 7.5pt; color: var(--gray); font-weight: 600; }
        .rpt-info-value { font-size: 9pt; font-weight: 700; color: #0f172a; }

        /* ── Signature / footer section ──────────────────────────── */
        .rpt-sig-row {
            display: flex;
            gap: 14px;
            padding: 0 18px 14px;
            align-items: flex-end;
        }
        .rpt-sig-box {
            flex: 1;
            border: 1.5px solid #e2e8f0;
            border-radius: 8px;
            padding: 12px 16px;
            background: var(--white);
        }
        .rpt-sig-box-title {
            font-size: 9pt;
            font-weight: 700;
            color: var(--navy);
            display: flex;
            align-items: center;
            gap: 7px;
            margin-bottom: 12px;
            border-bottom: 1.5px solid #e2e8f0;
            padding-bottom: 7px;
        }
        .rpt-sig-line {
            border-bottom: 1.5px solid #94a3b8;
            margin: 16px 0 4px;
        }
        .rpt-sig-label { font-size: 7.5pt; color: var(--gray); }

        /* School seal */
        .rpt-seal {
            width: 100px;
            height: 100px;
            border-radius: 50%;
            border: 3px dashed var(--navy);
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            color: var(--navy);
            text-align: center;
            padding: 10px;
            flex-shrink: 0;
        }
        .rpt-seal i { font-size: 24px; color: var(--navy2); margin-bottom: 4px; }
        .rpt-seal span { font-size: 6.5pt; font-weight: 700; text-transform: uppercase; letter-spacing: .5px; line-height: 1.3; }

        /* ── Page footer ─────────────────────────────────────────── */
        .rpt-footer {
            background: var(--navy);
            color: #93c5fd;
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 8px 20px;
            font-size: 8.5pt;
        }
        .rpt-footer .motto { font-style: italic; color: var(--gold2); font-weight: 600; }
        .rpt-footer .center { display: flex; align-items: center; gap: 10px; }
        .rpt-footer .center::before,
        .rpt-footer .center::after {
            content: '';
            height: 1px;
            width: 40px;
            background: var(--gold2);
            display: inline-block;
        }

        /* ── Print media ─────────────────────────────────────────── */
        @page {
            size: A4 landscape;
            margin: 8mm 10mm 10mm 10mm;
        }

        @media print {
            * {
                -webkit-print-color-adjust: exact !important;
                print-color-adjust: exact !important;
            }
            body { background: var(--white) !important; margin: 0; padding: 0; }
            .no-print { display: none !important; }
            .report-page {
                width: 100% !important;
                margin: 0 !important;
                box-shadow: none !important;
            }
        }
    </style>
</head>
<body>

<!-- ── Screen controls (hidden when printing) ── -->
<div class="no-print">
    <h2><i class="fa-solid fa-file-lines"></i> &nbsp;Student Personnel Report — <?= scms_escape($brandTitle) ?></h2>
    <button onclick="window.print()">
        <i class="fa-solid fa-print"></i> Print / Save PDF
    </button>
    <a href="students.php<?= $selectedSchoolId > 0 ? '?school_id=' . (int) $selectedSchoolId : '' ?>">
        <i class="fa-solid fa-arrow-left"></i> Back to Student Directory
    </a>
</div>

<!-- ══════════════════════════════════════════════════════════════ -->
<!--  REPORT PAGE                                                  -->
<!-- ══════════════════════════════════════════════════════════════ -->
<div class="report-page">

    <!-- ── Header ── -->
    <div class="rpt-header">
        <div class="rpt-header-left">
            <!-- Logo -->
            <div class="rpt-logo-box">
                <?php if ($isSystemBrand): ?>
                    <svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true" style="color:var(--gold2);">
                        <path d="M12 2 2 7v2h20V7L12 2ZM4 11v8H2v2h20v-2h-2v-8h-4v8h-2v-8h-4v8H8v-8H4Z"/>
                    </svg>
                <?php elseif ($logoPath): ?>
                    <img src="<?= scms_escape($logoPath) ?>" alt="School logo">
                <?php else: ?>
                    <span class="logo-fallback">SCMS</span>
                <?php endif; ?>
            </div>
            <!-- Vertical gold line -->
            <div class="rpt-divider-v"></div>
            <!-- School / System info -->
            <div class="rpt-school-info">
                <div class="rpt-school-name"><?= scms_escape($brandTitle) ?></div>
                <div class="rpt-school-tagline"><?= scms_escape($brandTagline) ?></div>
                <div class="rpt-school-location">
                    <i class="fa-solid <?= $isSystemBrand ? 'fa-building-columns' : 'fa-location-dot' ?>"></i>
                    <?= scms_escape($brandLocation) ?>
                </div>
            </div>
        </div>
        <!-- Building image right -->
        <div class="rpt-header-right">
            <?php if ($buildingPath): ?>
                <img src="<?= scms_escape($buildingPath) ?>" alt="School building">
            <?php else: ?>
                <div class="rpt-header-right-placeholder">
                    <i class="fa-solid fa-school"></i>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- ── Title Banner ── -->
    <div class="rpt-title-banner">
        <h1>Student Personnel Report</h1>
        <p>Official Student Register &nbsp;|&nbsp; Academic Year <?= scms_escape($yearLabel) ?></p>
    </div>

    <!-- ── Summary Stats ── -->
    <div class="rpt-summary">
        <!-- Total Students -->
        <div class="rpt-stat-card">
            <div class="rpt-stat-icon blue"><i class="fa-solid fa-users"></i></div>
            <div>
                <div class="rpt-stat-label">Total Students</div>
                <span class="rpt-stat-value"><?= (int) $summaryCounts['total'] ?></span>
            </div>
        </div>
        <!-- Active Students -->
        <div class="rpt-stat-card">
            <div class="rpt-stat-icon green"><i class="fa-solid fa-circle-check"></i></div>
            <div>
                <div class="rpt-stat-label">Active Students</div>
                <span class="rpt-stat-value"><?= (int) $summaryCounts['active'] ?></span>
            </div>
        </div>
        <!-- Graduated -->
        <div class="rpt-stat-card">
            <div class="rpt-stat-icon purple"><i class="fa-solid fa-graduation-cap"></i></div>
            <div>
                <div class="rpt-stat-label">Graduated</div>
                <span class="rpt-stat-value"><?= (int) $summaryCounts['graduated'] ?></span>
            </div>
        </div>
        <!-- Transferred / Inactive -->
        <div class="rpt-stat-card">
            <div class="rpt-stat-icon orange"><i class="fa-solid fa-arrow-right-from-bracket"></i></div>
            <div>
                <div class="rpt-stat-label">Transferred / Other</div>
                <span class="rpt-stat-value"><?= (int) ($summaryCounts['transferred'] + $summaryCounts['inactive']) ?></span>
            </div>
        </div>
    </div>

    <!-- ── Student Personnel Records Table ── -->
    <div class="rpt-table-wrap" style="padding-top:14px;">
        <div class="rpt-section-head">
            <span><i class="fa-solid fa-users" style="margin-right:7px;"></i>1. Student Personnel Records</span>
            <span class="records-badge"><i class="fa-solid fa-file-lines" style="margin-right:5px;"></i>Total Records: <?= (int) $summaryCounts['total'] ?></span>
        </div>
        <table class="rpt-table">
            <thead>
                <tr>
                    <th class="col-no">No.</th>
                    <th class="col-photo">Photo</th>
                    <th>Full Name</th>
                    <th>Admission No.</th>
                    <th>Class / Stream</th>
                    <th>Gender</th>
                    <th>Email Address</th>
                    <th>Guardian / Contact</th>
                    <th>School</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($studentRows)): ?>
                    <tr>
                        <td colspan="10" style="text-align:center;padding:20px;color:var(--gray);font-style:italic;">
                            No student records found for this school.
                        </td>
                    </tr>
                <?php endif; ?>
                <?php foreach ($studentRows as $i => $sm): ?>
                    <?php
                        $status      = (string) ($sm['status'] ?? 'active');
                        $statusLabel = ucfirst(str_replace('_', ' ', $status));
                        $photoSrc    = !empty($sm['profile_image_path']) ? $sm['profile_image_path'] : 'assets/images/user-placeholder.svg';
                        
                        $className   = (string) ($sm['display_class'] ?? 'Unassigned');
                        $section     = trim((string) ($sm['display_section'] ?? ''));
                        $classLabel  = $section !== '' ? $className . ' (' . $section . ')' : $className;

                        $genderLabel = !empty($sm['gender']) ? ucfirst((string) $sm['gender']) : '—';

                        $guardianParts = array_filter([$sm['guardian_name'] ?? null, $sm['guardian_phone'] ?? null]);
                        $guardianDisplay = !empty($guardianParts) ? implode(' • ', array_map('scms_escape', $guardianParts)) : '—';
                    ?>
                    <tr>
                        <td class="col-no"><?= $i + 1 ?></td>
                        <td class="col-photo">
                            <img src="<?= scms_escape($photoSrc) ?>"
                                 alt="<?= scms_escape($sm['first_name']) ?>"
                                 onerror="this.onerror=null;this.src='assets/images/user-placeholder.svg';">
                        </td>
                        <td class="col-name">
                            <?= scms_escape(strtoupper($sm['last_name'])) ?><br>
                            <span style="font-weight:400;"><?= scms_escape($sm['first_name']) ?></span>
                        </td>
                        <td class="col-empid"><?= scms_escape($sm['admission_number'] ?? '—') ?></td>
                        <td><?= scms_escape($classLabel) ?></td>
                        <td><?= scms_escape($genderLabel) ?></td>
                        <td class="col-email"><?= scms_escape($sm['email'] ?? '—') ?></td>
                        <td><?= $guardianDisplay ?></td>
                        <td><?= scms_escape($sm['school_name']) ?></td>
                        <td>
                            <span class="status-badge <?= scms_escape($status) ?>">
                                <?php if ($status === 'active'): ?><i class="fa-solid fa-circle-check"></i><?php endif; ?>
                                <?php if ($status === 'graduated'): ?><i class="fa-solid fa-graduation-cap"></i><?php endif; ?>
                                <?php if ($status === 'transferred'): ?><i class="fa-solid fa-arrow-right-from-bracket"></i><?php endif; ?>
                                <?php if ($status === 'inactive'): ?><i class="fa-solid fa-circle-xmark"></i><?php endif; ?>
                                <?= scms_escape($statusLabel) ?>
                            </span>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <!-- ── Bottom panels: Class Distribution + Report Info ── -->
    <div class="rpt-lower">
        <!-- Class Distribution -->
        <div class="rpt-lower-left">
            <div class="rpt-panel">
                <div class="rpt-panel-head">
                    <i class="fa-solid fa-chart-bar"></i>
                    2. Class Distribution
                </div>
                <div class="rpt-panel-body">
                    <?php if (empty($classCounts)): ?>
                        <p style="color:var(--gray);font-style:italic;font-size:8.5pt;">No class distribution data available.</p>
                    <?php endif; ?>
                    <?php $colorIdx = 0; foreach ($classCounts as $cName => $count): ?>
                        <?php
                            $pct   = $totalClassStudents > 0 ? round($count / $totalClassStudents * 100) : 0;
                            $color = $classColors[$colorIdx % count($classColors)];
                            $colorIdx++;
                        ?>
                        <div class="dept-row">
                            <div class="dept-icon"><i class="fa-solid fa-graduation-cap"></i></div>
                            <div class="dept-name"><?= scms_escape($cName) ?></div>
                            <div class="dept-bar-wrap">
                                <div class="dept-bar" style="width:<?= (int) $pct ?>%;background:<?= scms_escape($color) ?>;"></div>
                            </div>
                            <div class="dept-count"><?= (int) $count ?> Students <span style="color:var(--gray);font-size:7pt;">(<?= (int) $pct ?>%)</span></div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <!-- Report Information -->
        <div class="rpt-lower-right">
            <div class="rpt-panel">
                <div class="rpt-panel-head">
                    <i class="fa-solid fa-circle-info"></i>
                    3. Report Information
                </div>
                <div class="rpt-panel-body">
                    <div class="rpt-info-row">
                        <div class="rpt-info-icon"><i class="fa-regular fa-calendar"></i></div>
                        <div>
                            <div class="rpt-info-label">Generated On:</div>
                            <div class="rpt-info-value"><?= scms_escape($reportDate) ?></div>
                        </div>
                    </div>
                    <div class="rpt-info-row">
                        <div class="rpt-info-icon"><i class="fa-solid fa-graduation-cap"></i></div>
                        <div>
                            <div class="rpt-info-label">Academic Year:</div>
                            <div class="rpt-info-value"><?= scms_escape($yearLabel) ?></div>
                        </div>
                    </div>
                    <div class="rpt-info-row">
                        <div class="rpt-info-icon"><i class="fa-solid fa-file-lines"></i></div>
                        <div>
                            <div class="rpt-info-label">Report ID:</div>
                            <div class="rpt-info-value"><?= scms_escape($reportId) ?></div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- ── Signature Section ── -->
    <div class="rpt-sig-row">
        <!-- Prepared By -->
        <div class="rpt-sig-box">
            <div class="rpt-sig-box-title">
                <i class="fa-solid fa-pen-nib" style="color:var(--navy);"></i> Prepared By
            </div>
            <div class="rpt-sig-label">Name: <span style="display:inline-block;border-bottom:1px solid #94a3b8;width:160px;"><?= scms_escape($user['first_name'] . ' ' . $user['last_name']) ?></span></div>
            <div class="rpt-sig-line"></div>
            <div style="display:flex;justify-content:space-between;">
                <span class="rpt-sig-label">Signature: ___________________</span>
                <span class="rpt-sig-label">Date: <?= date('d/m/Y') ?></span>
            </div>
        </div>

        <!-- Approved By -->
        <div class="rpt-sig-box">
            <div class="rpt-sig-box-title">
                <i class="fa-solid fa-shield-halved" style="color:var(--navy);"></i> Approved By
            </div>
            <div class="rpt-sig-label">Name: MBONIMPA FELICIEN</div>
            <div class="rpt-sig-line"></div>
            <div style="display:flex;justify-content:space-between;">
                <span class="rpt-sig-label">Signature: ___________________</span>
                <span class="rpt-sig-label">Date: <?= date('d/m/Y') ?></span>
            </div>
        </div>

        <!-- School / System Seal -->
        <div class="rpt-seal">
            <i class="fa-solid fa-award"></i>
            <span><?= scms_escape($sealLine1) ?><br><?= scms_escape($sealLine2) ?></span>
        </div>
    </div>

    <!-- ── Page Footer ── -->
    <div class="rpt-footer">
        <span class="motto">Building a Brighter Future Together</span>
        <span class="center"><?= scms_escape(strtoupper($brandTitle)) ?> &nbsp;|&nbsp; OFFICIAL STUDENT REPORT</span>
        <span>Academic Year <?= scms_escape($yearLabel) ?></span>
    </div>

</div><!-- .report-page -->

<script>
    // Auto-trigger print dialog if ?autoprint=1 is set
    (function () {
        const params = new URLSearchParams(window.location.search);
        if (params.get('autoprint') === '1') {
            window.addEventListener('load', function () {
                setTimeout(function () { window.print(); }, 600);
            });
        }
    })();
</script>
</body>
</html>
