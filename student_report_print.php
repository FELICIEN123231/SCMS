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
$selectedSchoolId = $isSuperAdmin ? ($schoolIds[0] ?? 0) : (int) ($tenantSchoolId ?? 0);
$requestedSchoolId = filter_var($_GET['school_id'] ?? null, FILTER_VALIDATE_INT);
if ($requestedSchoolId !== false && $requestedSchoolId !== null && in_array((int) $requestedSchoolId, $schoolIds, true)) {
    $selectedSchoolId = (int) $requestedSchoolId;
}

$searchTerm = trim((string) ($_GET['search'] ?? ''));

// --- Fetch student rows ---
$studentQuery = 'SELECT s.*, schools.name AS school_name, schools.slug AS school_slug
                FROM students s
                INNER JOIN schools ON schools.id = s.school_id
                WHERE s.school_id = :school_id';
$studentParams = ['school_id' => $selectedSchoolId];

if ($searchTerm !== '') {
    $studentQuery .= ' AND (
        s.first_name LIKE :search OR
        s.last_name  LIKE :search OR
        s.sdms_code  LIKE :search OR
        s.department LIKE :search OR
        s.email      LIKE :search OR
        s.phone      LIKE :search
    )';
    $studentParams['search'] = '%' . $searchTerm . '%';
}
$studentQuery .= ' ORDER BY s.last_name, s.first_name';

$studentStatement = $database->prepare($studentQuery);
$studentStatement->execute($studentParams);
$studentRows = $studentStatement->fetchAll();

// --- Compute summary counts ---
$summaryCounts   = ['total' => 0, 'active' => 0, 'graduated' => 0, 'withdrawn' => 0];
$departmentCounts = [];

foreach ($studentRows as $sm) {
    $summaryCounts['total']++;
    $st = (string) $sm['status'];
    if (array_key_exists($st, $summaryCounts)) {
        $summaryCounts[$st]++;
    }
    $dept = $sm['department'] ?? '';
    $departmentCounts[$dept] = ($departmentCounts[$dept] ?? 0) + 1;
}
arsort($departmentCounts);

// --- School name ---
$schoolName = 'School';
$schoolSlug = '';
foreach ($schools as $school) {
    if ((int) $school['id'] === $selectedSchoolId) {
        $schoolName = $school['name'];
        $schoolSlug = $school['slug'] ?? '';
        break;
    }
}

// --- Fetch school branding for dynamic logo ---
$schoolBranding = scms_get_school_branding($database, (int) $selectedSchoolId);
$logoPath = scms_school_logo_url($schoolBranding);
if (!$logoPath) {
    // Fallback to default assets if no school-specific logo is set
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

// --- Academic year ---
$academicYear = scms_resolve_academic_year_range($_GET['year'] ?? null);
$yearLabel    = $academicYear['label'];
$yearStart    = $academicYear['start_year'];
$yearEnd      = $academicYear['end_year'];

// --- Report meta ---
$reportDate  = date('j F Y');
$reportId    = 'STUDENT-REPORT-' . str_pad((string) $selectedSchoolId, 3, '0', STR_PAD_LEFT);
$totalDept   = array_sum($departmentCounts);

// Building image for header
$buildingPath = 'images/hp-hero-student.jpg';
if (!file_exists(__DIR__ . '/' . $buildingPath)) {
    $buildingPath = '';
}

// Department icon map
$deptIcons = [
    'Science'           => 'fa-flask',
    'Mathematics'       => 'fa-calculator',
    'English'           => 'fa-book-open',
    'Administration'    => 'fa-building',
    'ICT'               => 'fa-laptop',
    'Physical Education'=> 'fa-person-running',
    'Arts'              => 'fa-palette',
    'Library'           => 'fa-book',
    'Guidance'          => 'fa-heart',
];
$deptColors = ['#2563eb','#16a34a','#9333ea','#ea580c','#0891b2','#be185d','#854d0e','#065f46'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Student Personnel Report — <?= scms_escape($schoolName) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:ital,wght@0,400;0,500;0,600;0,700;0,800;1,400;1,600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="stylesheet" href="assets/css/staff_registrations.css">
</head>
<body>

<!-- ── Screen controls (hidden when printing) ── -->
<div class="no-print">
    <h2><i class="fa-solid fa-file-lines"></i> &nbsp;Student Personnel Report — <?= scms_escape($schoolName) ?></h2>
    <button onclick="window.print()">
        <i class="fa-solid fa-print"></i> Print / Save PDF
    </button>
    <a href="students.php?school_id=<?= (int) $selectedSchoolId ?>">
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
                <?php if ($logoPath): ?>
                    <img src="<?= scms_escape($logoPath) ?>" alt="School logo">
                <?php else: ?>
                    <span class="logo-fallback">FHA</span>
                <?php endif; ?>
            </div>
            <!-- Vertical gold line -->
            <div class="rpt-divider-v"></div>
            <!-- School info -->
            <div class="rpt-school-info">
                <div class="rpt-school-name"><?= scms_escape($schoolName) ?></div>
                <div class="rpt-school-tagline">Excellence &bull; Discipline &bull; Knowledge</div>
                <div class="rpt-school-location">
                    <i class="fa-solid fa-location-dot"></i>
                    Kigali, Rwanda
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
            <div class="rpt-stat-icon orange"><i class="fa-regular fa-clock"></i></div>
            <div>
                <div class="rpt-stat-label">Graduated</div>
                <span class="rpt-stat-value"><?= (int) $summaryCounts['graduated'] ?></span>
            </div>
        </div>
        <!-- Withdrawn -->
        <div class="rpt-stat-card">
            <div class="rpt-stat-icon red"><i class="fa-solid fa-ban"></i></div>
            <div>
                <div class="rpt-stat-label">Withdrawn</div>
                <span class="rpt-stat-value"><?= (int) $summaryCounts['withdrawn'] ?></span>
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
                    <th>SDMS Code</th>
                    <th>Email Address</th>
                    <th>Phone</th>
                    <th>Department</th>
                    <th>Grade Level</th>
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
                        $status    = (string) $sm['status'];
                        $statusLabel = ucfirst(str_replace('_', ' ', $status));
                        $photoSrc  = !empty($sm['profile_image_path']) ? $sm['profile_image_path'] : 'assets/images/student-placeholder.svg';
                        $gradeLabel = ucfirst(str_replace('_', ' ', (string) ($sm['level'] ?? '')));
                    ?>
                    <tr>
                        <td class="col-no"><?= $i + 1 ?></td>
                        <td class="col-photo">
                            <img src="<?= scms_escape($photoSrc) ?>"
                                 alt="<?= scms_escape($sm['first_name']) ?>"
                                 onerror="this.onerror=null;this.src='assets/images/student-placeholder.svg';">
                        </td>
                        <td class="col-name">
                            <?= scms_escape(strtoupper($sm['last_name'])) ?><br>
                            <span style="font-weight:400;"><?= scms_escape($sm['first_name']) ?></span>
                        </td>
                        <td class="col-empid"><?= scms_escape($sm['sdms_code'] ?? '') ?></td>
                        <td class="col-email"><?= scms_escape($sm['email'] ?? '—') ?></td>
                        <td><?= scms_escape($sm['phone'] ?? '—') ?></td>
                        <td><?= scms_escape($sm['department'] ?? '') ?></td>
                        <td><?= scms_escape($gradeLabel) ?></td>
                        <td><?= scms_escape($sm['school_name']) ?></td>
                        <td>
                            <span class="status-badge <?= scms_escape($status) ?>">
                                <?php if ($status === 'active'): ?><i class="fa-solid fa-circle-check"></i><?php endif; ?>
                                <?php if ($status === 'graduated'): ?><i class="fa-solid fa-graduation-cap"></i><?php endif; ?>
                                <?php if ($status === 'withdrawn'): ?><i class="fa-solid fa-sign-out-alt"></i><?php endif; ?>
                                <?= scms_escape($statusLabel) ?>
                            </span>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <!-- ── Bottom panels: Department Distribution + Report Info ── -->
    <div class="rpt-lower">
        <!-- Department Distribution -->
        <div class="rpt-lower-left">
            <div class="rpt-panel">
                <div class="rpt-panel-head">
                    <i class="fa-solid fa-chart-bar"></i>
                    2. Class Distribution
                </div>
                <div class="rpt-panel-body">
                    <?php if (empty($departmentCounts)): ?>
                        <p style="color:var(--gray);font-style:italic;font-size:8.5pt;">No department data available.</p>
                    <?php endif; ?>
                    <?php $colorIdx = 0; foreach ($departmentCounts as $dept => $count): ?>
                        <?php
                            $pct    = $totalDept > 0 ? round($count / $totalDept * 100) : 0;
                            $color  = $deptColors[$colorIdx % count($deptColors)];
                            $icon   = $deptIcons[$dept] ?? 'fa-users';
                            $colorIdx++;
                        ?>
                        <div class="dept-row">
                            <div class="dept-icon"><i class="fa-solid <?= scms_escape($icon) ?>"></i></div>
                            <div class="dept-name"><?= scms_escape($dept) ?></div>
                            <div class="dept-bar-wrap">
                                <div class="dept-bar" style="width:<?= (int) $pct ?>%;background:<?= scms_escape($color) ?>;"></div>
                            </div>
                            <div class="dept-count"><?= (int) $count ?> Students<br><span style="color:var(--gray);font-size:7pt;">(<?= (int) $pct ?>%)</span></div>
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
    </div>

    <!-- ── School Seal ── -->
    <div class="rpt-seal">
        <i class="fa-solid fa-award"></i>
        <span><?= scms_escape($schoolName) ?><br>KIGALI &bull; RWANDA</span>
    </div>

    <!-- ── Page Footer ── -->
    <div class="rpt-footer">
        <span class="motto">Building a Brighter Future Together</span>
        <span class="center"><?= scms_escape(strtoupper($schoolName)) ?> &nbsp;|&nbsp; OFFICIAL STUDENT REPORT</span>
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