<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
$user = scms_require_auth();

$roleLabels = [
    'super_admin' => 'Super Administrator',
    'school_admin' => 'School Administrator',
    'registrar' => 'Registrar',
    'teacher' => 'Teacher',
    'staff' => 'Staff',
];
$roleLabel = $roleLabels[$user['role']] ?? 'Authorized user';
$initials = strtoupper(substr($user['first_name'], 0, 1) . substr($user['last_name'], 0, 1));
$isSuperAdmin = $user['role'] === 'super_admin';
$canViewStudents = $isSuperAdmin || scms_has_permission('students.view');
$canViewStaff = $isSuperAdmin || scms_has_permission('staff.view');
$canViewCards = $isSuperAdmin || scms_has_permission('cards.view');

if (!$isSuperAdmin && scms_current_tenant() === null) {
    header('Location: login.php');
    exit;
}

$schoolName = $isSuperAdmin ? 'SCMS Platform' : 'Your School';
$schoolInfo = null;
$totalStudents = 0;
$activeStudents = 0;
$totalUsers = 0;
$totalStaff = 0;
$activeStaff = 0;
$cardStats = ['total' => 0, 'active' => 0, 'expired' => 0, 'revoked' => 0, 'student' => 0, 'staff' => 0];
$recentUsers = [];
$platformStats = [
    'schools' => 0,
    'students' => 0,
    'active_students' => 0,
    'staff' => 0,
    'active_staff' => 0,
    'cards' => 0,
    'active_cards' => 0,
    'users' => 0,
    'roles' => 0,
    'database_size' => null,
];
$platformSchools = [];
$platformActivity = [];

$yearParam = isset($_GET['year']) ? trim((string) $_GET['year']) : null;
$academicYearRange = scms_resolve_academic_year_range($yearParam);
$academicYear = $academicYearRange['label'];
$availableAcademicYears = scms_available_academic_years();
$selectedSchoolId = null;
if ($isSuperAdmin && isset($_GET['school_id']) && $_GET['school_id'] !== 'all' && is_numeric($_GET['school_id'])) {
    $selectedSchoolId = (int) $_GET['school_id'];
}
$yearStart = $academicYearRange['start_date'];
$yearEnd = $academicYearRange['end_date'];

try {
    $database = scms_database();

    if ($isSuperAdmin) {
        $platformStats['schools'] = (int) $database->query(
            "SELECT COUNT(*) FROM schools WHERE status != 'archived'"
        )->fetchColumn();

        $platformStudentMetrics = $database->prepare(
            "SELECT COUNT(*) AS total,
                    COALESCE(SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END), 0) AS active
             FROM students
             WHERE COALESCE(enrollment_date, created_at) BETWEEN :year_start AND :year_end"
        );
        $platformStudentMetrics->execute(['year_start' => $yearStart, 'year_end' => $yearEnd]);
        $platformStudentRow = $platformStudentMetrics->fetch();
        $platformStats['students'] = (int) ($platformStudentRow['total'] ?? 0);
        $platformStats['active_students'] = (int) ($platformStudentRow['active'] ?? 0);

        $platformStaffMetrics = $database->prepare(
            "SELECT COUNT(*) AS total,
                    COALESCE(SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END), 0) AS active
             FROM staff_members
             WHERE COALESCE(hire_date, created_at) BETWEEN :year_start AND :year_end"
        );
        $platformStaffMetrics->execute(['year_start' => $yearStart, 'year_end' => $yearEnd]);
        $platformStaffRow = $platformStaffMetrics->fetch();
        $platformStats['staff'] = (int) ($platformStaffRow['total'] ?? 0);
        $platformStats['active_staff'] = (int) ($platformStaffRow['active'] ?? 0);

        $platformStats['users'] = (int) $database->query(
            "SELECT COUNT(*) FROM users WHERE status = 'active'"
        )->fetchColumn();
        $platformStats['roles'] = (int) $database->query(
            'SELECT COUNT(DISTINCT name) FROM roles'
        )->fetchColumn();

        $platformSchoolsStatement = $database->prepare(
            "SELECT s.id, s.name, s.status,
                    (SELECT COUNT(*) FROM students st WHERE st.school_id = s.id AND COALESCE(st.enrollment_date, st.created_at) BETWEEN :st_start AND :st_end) AS students,
                    (SELECT COUNT(*) FROM staff_members sm WHERE sm.school_id = s.id AND COALESCE(sm.hire_date, sm.created_at) BETWEEN :sm_start AND :sm_end) AS staff,
                    (SELECT COUNT(*) FROM id_cards c WHERE c.school_id = s.id AND COALESCE(c.issue_date, c.created_at) BETWEEN :c_start AND :c_end) AS cards
             FROM schools s
             WHERE s.status != 'archived'
             ORDER BY s.name
             LIMIT 6"
        );
        $platformSchoolsStatement->execute([
            'st_start' => $yearStart,
            'st_end'   => $yearEnd,
            'sm_start' => $yearStart,
            'sm_end'   => $yearEnd,
            'c_start'  => $yearStart,
            'c_end'    => $yearEnd,
        ]);
        $platformSchools = $platformSchoolsStatement->fetchAll();

        $allSchoolsStatement = $database->query(
            "SELECT id, name, status FROM schools WHERE status != 'archived' ORDER BY name"
        );
        $allSchools = $allSchoolsStatement->fetchAll();

        $activityStatement = $database->query(
            'SELECT a.action, a.entity_type, a.created_at, a.school_id, s.name AS school_name,
                    u.first_name, u.last_name
             FROM audit_logs a
             LEFT JOIN schools s ON s.id = a.school_id
             LEFT JOIN users u ON u.id = a.user_id
             ORDER BY a.created_at DESC, a.id DESC
             LIMIT 5'
        );
        $platformActivity = $activityStatement->fetchAll();

        $databaseSize = $database->query(
            'SELECT COALESCE(SUM(data_length + index_length), 0)
             FROM information_schema.tables
             WHERE table_schema = DATABASE()'
        )->fetchColumn();
        $platformStats['database_size'] = (int) $databaseSize;
    } else {
        $schoolStatement = $database->prepare(
            'SELECT name, slug, plan, timezone, logo_url, primary_color, secondary_color
             FROM schools WHERE id = :school_id LIMIT 1'
        );
        $schoolStatement->execute(['school_id' => scms_current_tenant()]);
        $school = $schoolStatement->fetch();
        if ($school !== false) {
            $schoolInfo = $school;
            $schoolName = $school['name'];
        }
    }

    $tenantFilter = $isSuperAdmin
        ? 'WHERE status = \'active\''
        : 'WHERE school_id = :school_id AND status = \'active\'';
    $metricsStatement = $database->prepare(
        'SELECT COUNT(*) AS total_users
         FROM users
         ' . $tenantFilter
    );
    $metricsStatement->execute($isSuperAdmin ? [] : ['school_id' => scms_current_tenant()]);
    $metrics = $metricsStatement->fetch();
    if ($metrics !== false) {
        $totalUsers = (int) $metrics['total_users'];
    }

    $targetTenantId = $isSuperAdmin ? $selectedSchoolId : scms_current_tenant();
    $recordScope = $targetTenantId !== null ? 'school_id = :school_id AND ' : '';
    $recordParams = $targetTenantId !== null ? ['school_id' => $targetTenantId] : [];
    $dateParams = ['year_start' => $yearStart, 'year_end' => $yearEnd];
    $combinedParams = $recordParams + $dateParams;

    if ($canViewStudents) {
        $studentCount = $database->prepare(
            'SELECT COUNT(*) AS total,
                    COALESCE(SUM(CASE WHEN status = \'active\' THEN 1 ELSE 0 END), 0) AS active
             FROM students
             WHERE ' . $recordScope . 'COALESCE(enrollment_date, created_at) BETWEEN :year_start AND :year_end'
        );
        $studentCount->execute($combinedParams);
        $studentMetrics = $studentCount->fetch();
        $totalStudents = (int) ($studentMetrics['total'] ?? 0);
        $activeStudents = (int) ($studentMetrics['active'] ?? 0);
        if ($isSuperAdmin && $targetTenantId === null) {
            $platformStats['students'] = $totalStudents;
            $platformStats['active_students'] = $activeStudents;
        }
    }
    if ($canViewStaff) {
        $staffCount = $database->prepare(
            'SELECT COUNT(*) AS total,
                    COALESCE(SUM(CASE WHEN status = \'active\' THEN 1 ELSE 0 END), 0) AS active
             FROM staff_members
             WHERE ' . $recordScope . 'COALESCE(hire_date, created_at) BETWEEN :year_start AND :year_end'
        );
        $staffCount->execute($combinedParams);
        $staffMetrics = $staffCount->fetch();
        $totalStaff = (int) ($staffMetrics['total'] ?? 0);
        $activeStaff = (int) ($staffMetrics['active'] ?? 0);
        if ($isSuperAdmin && $targetTenantId === null) {
            $platformStats['staff'] = $totalStaff;
            $platformStats['active_staff'] = $activeStaff;
        }
    }
    if ($canViewCards) {
        $cardMetricsQuery = $database->prepare(
            "SELECT COUNT(*) AS total,
                    COALESCE(SUM(CASE
                        WHEN status = 'active' AND (expiry_date IS NULL OR expiry_date >= CURRENT_DATE())
                        THEN 1 ELSE 0 END), 0) AS active,
                    COALESCE(SUM(CASE
                        WHEN status = 'expired' OR (status = 'active' AND expiry_date < CURRENT_DATE())
                        THEN 1 ELSE 0 END), 0) AS expired,
                    COALESCE(SUM(CASE WHEN status = 'revoked' THEN 1 ELSE 0 END), 0) AS revoked,
                    COALESCE(SUM(CASE WHEN card_type = 'student' THEN 1 ELSE 0 END), 0) AS student,
                    COALESCE(SUM(CASE WHEN card_type = 'staff' THEN 1 ELSE 0 END), 0) AS staff
             FROM id_cards
             WHERE " . $recordScope . "COALESCE(issue_date, created_at) BETWEEN :year_start AND :year_end"
        );
        $cardMetricsQuery->execute($combinedParams);
        $cardMetrics = $cardMetricsQuery->fetch();
        foreach (array_keys($cardStats) as $metric) {
            $cardStats[$metric] = (int) ($cardMetrics[$metric] ?? 0);
        }
        if ($isSuperAdmin && $targetTenantId === null) {
            $platformStats['cards'] = $cardStats['total'];
            $platformStats['active_cards'] = $cardStats['active'];
        }
    }

    $recentStatement = $database->prepare(
        'SELECT u.first_name, u.last_name, r.name AS role_name, u.created_at
         FROM users u
         JOIN roles r ON r.id = u.role_id
         ' . ($isSuperAdmin
             ? 'WHERE u.status = \'active\''
             : 'WHERE u.school_id = :school_id AND u.status = \'active\'') . '
         ORDER BY u.created_at DESC, u.id DESC
         LIMIT 5'
    );
    $recentStatement->execute($isSuperAdmin ? [] : ['school_id' => scms_current_tenant()]);
    $recentUsers = $recentStatement->fetchAll();

    // Registration pipeline stats (for dashboard widget)
    $registrationPipelineStats = ['pending' => 0, 'action_required' => 0, 'total' => 0];
    $registrationQueueItems = [];
    if ($canViewStaff && !$isSuperAdmin) {
        $pipelineScope = $isSuperAdmin ? '' : ' WHERE school_id = :school_id AND status IN (\'pending\', \'action_required\')';
        $pipelineParams = $isSuperAdmin ? [] : ['school_id' => scms_current_tenant()];
        $pipelineStmt = $database->prepare(
            'SELECT
               COALESCE(SUM(CASE WHEN status = \'pending\' THEN 1 ELSE 0 END), 0) AS pending,
               COALESCE(SUM(CASE WHEN status = \'action_required\' THEN 1 ELSE 0 END), 0) AS action_required,
               COUNT(*) AS total
             FROM staff_registrations' . $pipelineScope
        );
        $pipelineStmt->execute($pipelineParams);
        $pipelineRow = $pipelineStmt->fetch();
        if ($pipelineRow !== false) {
            $registrationPipelineStats = [
                'pending'         => (int) $pipelineRow['pending'],
                'action_required' => (int) $pipelineRow['action_required'],
                'total'           => (int) $pipelineRow['total'],
            ];
        }

        $queueStmt = $database->prepare(
            'SELECT id, first_name, last_name, department, role, status, created_at,
                    TIMESTAMPDIFF(HOUR, created_at, NOW()) AS hours_in_queue
             FROM staff_registrations
             WHERE school_id = :school_id AND status IN (\'pending\', \'action_required\')
             ORDER BY created_at ASC
             LIMIT 3'
        );
        $queueStmt->execute(['school_id' => scms_current_tenant()]);
        $registrationQueueItems = $queueStmt->fetchAll();
    }
} catch (PDOException $exception) {
    error_log('SCMS dashboard data error: ' . $exception->getMessage());
    http_response_code(503);
    exit('The dashboard is temporarily unavailable. Please try again later.');
}

$canManageUsers = $user['role'] === 'school_admin' || $isSuperAdmin;
$currentDate = new DateTimeImmutable('now');
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#102a43">
  <title><?= $isSuperAdmin ? 'Platform Dashboard' : 'School Dashboard' ?> | SCMS</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="assets/css/normalize.css">
  <link rel="stylesheet" href="styles.css">
  <link rel="stylesheet" href="login.css">
  <style>
    .scms-registration-pipeline-panel .scms-pipeline-kpis{display:flex;gap:1rem;padding:0.75rem 0;border-bottom:1px solid var(--border-subtle,#e2e8f0);margin-bottom:0.25rem}
    .scms-pipeline-kpi{flex:1;text-align:center;padding:0.5rem;border-radius:8px;background:var(--bg-subtle,#f8fafc)}
    .scms-pipeline-kpi strong{display:block;font-size:1.5rem;font-weight:700;color:var(--primary,#2563eb);line-height:1.2}
    .scms-pipeline-kpi span{font-size:0.75rem;color:var(--text-muted,#64748b)}
    .scms-pipeline-kpi-orange strong{color:#d97706}
    .scms-pipeline-kpi-muted strong{color:var(--text-body,#334155)}

    /* Real-time Visualization transitions & Live indicator */
    .scms-chart path.chart-blue,
    .scms-chart path.chart-purple,
    .scms-chart path.chart-fill {
      transition: d 0.5s cubic-bezier(0.4, 0, 0.2, 1);
    }
    .platform-donut, .scms-donut {
      transition: background 0.6s ease;
    }
    .platform-bar-item {
      transition: height 0.5s ease-out;
    }
    .dashboard-live-indicator {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      font-size: 0.78rem;
      font-weight: 500;
      color: var(--text-muted, #64748b);
      padding: 3px 8px;
      background: var(--bg-subtle, rgba(0, 0, 0, 0.04));
      border-radius: 999px;
    }
    .dashboard-live-dot {
      width: 7px;
      height: 7px;
      border-radius: 50%;
      background: #10b981;
      display: inline-block;
      box-shadow: 0 0 0 0 rgba(16, 185, 129, 0.7);
      animation: pulse-live 2s infinite;
    }
    .dashboard-live-dot.is-offline {
      background: #f59e0b;
      animation: none;
      box-shadow: none;
    }
    @keyframes pulse-live {
      0% { box-shadow: 0 0 0 0 rgba(16, 185, 129, 0.5); }
      70% { box-shadow: 0 0 0 6px rgba(16, 185, 129, 0); }
      100% { box-shadow: 0 0 0 0 rgba(16, 185, 129, 0); }
    }
    .dashboard-row-fresh {
      animation: highlight-fresh 1.8s ease-out;
    }
    @keyframes highlight-fresh {
      from { background-color: rgba(37, 99, 235, 0.15); }
      to { background-color: transparent; }
    }
    .scms-filter-control {
      display: inline-flex;
      align-items: center;
      gap: 4px;
    }
    .platform-select-filter, .scms-select-filter {
      height: 30px;
      padding: 0 8px;
      font-size: 0.78rem;
      font-weight: 500;
      color: var(--text-title, #0f172a);
      background: var(--bg-card, #ffffff);
      border: 1px solid var(--border-subtle, #cbd5e1);
      border-radius: 6px;
      cursor: pointer;
      outline: none;
      transition: border-color 0.15s ease, box-shadow 0.15s ease;
    }
    .platform-select-filter:hover, .scms-select-filter:hover {
      border-color: var(--primary, #2563eb);
    }
    .platform-select-filter:focus, .scms-select-filter:focus {
      border-color: var(--primary, #2563eb);
      box-shadow: 0 0 0 2px rgba(37, 99, 235, 0.2);
    }
  </style>
</head>
<body class="dashboard-body">
    <?php include __DIR__ . '/sidebar.php'; ?>
  <?php if ($isSuperAdmin): ?>
  <div class="platform-dashboard">

    <div class="platform-main">
      <?php
      $topbarSearch = [
          'id' => 'platformSearch',
          'label' => 'Search schools and activity',
          'placeholder' => 'Search schools, students, staff, or card number...',
      ];
      include __DIR__ . '/includes/topbar.php';
      ?>

      <main class="platform-content" data-dashboard-live data-endpoint="api/dashboard_data.php" data-sse-endpoint="api/dashboard_stream.php">
        <section class="platform-page-heading">
          <div><h1>Super Admin Dashboard</h1><p>Manage all schools, users, and system settings from one place.</p></div>
          <div class="platform-heading-tools">
            <span class="dashboard-live-indicator" data-dashboard-live-badge title="Real-time sync status"><i class="dashboard-live-dot"></i><span>Connecting...</span></span>
            <div class="scms-filter-control">
              <label for="globalSchoolFilter" class="visually-hidden">Filter School</label>
              <select id="globalSchoolFilter" class="platform-select-filter" aria-label="Filter School">
                <option value="all" <?= ($selectedSchoolId === null) ? 'selected' : '' ?>>All Schools</option>
                <?php if (isset($allSchools)): ?>
                <?php foreach ($allSchools as $schoolItem): ?>
                <option value="<?= (int) $schoolItem['id'] ?>" <?= ($selectedSchoolId === (int) $schoolItem['id']) ? 'selected' : '' ?>><?= scms_escape($schoolItem['name']) ?></option>
                <?php endforeach; ?>
                <?php endif; ?>
              </select>
            </div>
            <div class="scms-filter-control">
              <label for="academicYearSelect" class="visually-hidden">Select Academic Year</label>
              <select id="academicYearSelect" class="platform-select-filter" aria-label="Academic Year">
                <?php foreach ($availableAcademicYears as $ay): ?>
                <option value="<?= scms_escape($ay) ?>" <?= ($academicYear === $ay) ? 'selected' : '' ?>><?= scms_escape($ay) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <span class="platform-today"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18"/></svg><?= scms_escape($currentDate->format('M j, Y')) ?></span>
          </div>
        </section>

        <section class="platform-kpis" aria-label="Platform metrics">
          <article class="platform-kpi kpi-blue"><span class="platform-kpi-icon"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2 2 7v2h20V7L12 2ZM4 11v8H2v2h20v-2h-2v-8h-4v8h-2v-8h-4v8H8v-8H4Zm4-5v2h8V6h-8Z"/></svg></span><span class="platform-kpi-copy"><span class="platform-kpi-label">Total Schools</span><strong class="platform-kpi-value"><?= number_format($platformStats['schools']) ?></strong><small class="platform-kpi-note is-unavailable">Active schools</small></span></article>
          <article class="platform-kpi kpi-green"><span class="platform-kpi-icon"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 12a4.5 4.5 0 1 0 0-9 4.5 4.5 0 0 0 0 9ZM3 21v-1a6 6 0 0 1 6-6h6a6 6 0 0 1 6 6v1H3Z"/></svg></span><span class="platform-kpi-copy"><span class="platform-kpi-label">Total Students</span><strong class="platform-kpi-value" data-dashboard-metric="students-total"><?= number_format($platformStats['students']) ?></strong><small class="platform-kpi-note" data-dashboard-metric="students-active"><?= number_format($platformStats['active_students']) ?> active</small></span></article>
          <article class="platform-kpi kpi-purple"><span class="platform-kpi-icon"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M9 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm-6 9v-1a6 6 0 0 1 6-6h3a6 6 0 0 1 6 6v1H3Zm14-17.7a4 4 0 0 1 0 7.4 5.8 5.8 0 0 1 4 5.5v.8h-2v-.8a4 4 0 0 0-3-3.9 6 6 0 0 0 1-9.1Z"/></svg></span><span class="platform-kpi-copy"><span class="platform-kpi-label">Total Staff</span><strong class="platform-kpi-value" data-dashboard-metric="staff-total"><?= number_format($platformStats['staff']) ?></strong><small class="platform-kpi-note" data-dashboard-metric="staff-active"><?= number_format($platformStats['active_staff']) ?> active</small></span></article>
          <article class="platform-kpi kpi-teal"><span class="platform-kpi-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="M2 9h20M7 15h3"/></svg></span><span class="platform-kpi-copy"><span class="platform-kpi-label">Cards Issued</span><strong class="platform-kpi-value" data-dashboard-card-total><?= number_format($platformStats['cards']) ?></strong><small class="platform-kpi-note" data-dashboard-card-active-note><?= number_format($platformStats['active_cards']) ?> active</small></span></article>
          <article class="platform-kpi kpi-orange"><span class="platform-kpi-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m5 12 4 4L19 6"/></svg></span><span class="platform-kpi-copy"><span class="platform-kpi-label">Expired Cards</span><strong class="platform-kpi-value" data-dashboard-card-status="expired"><?= number_format($cardStats['expired']) ?></strong><small class="platform-kpi-note">Require renewal</small></span></article>
        </section>

        <div class="platform-dashboard-grid">
          <div class="platform-column platform-column-left">
            <section class="platform-panel">
              <header class="platform-panel-header"><h2>Students &amp; Staff by School</h2><select class="platform-school-filter" id="schoolFilter" aria-label="Filter schools"><option value="all">All Schools</option><?php foreach ($platformSchools as $platformSchool): ?><option value="<?= (int) $platformSchool['id'] ?>"><?= scms_escape($platformSchool['name']) ?></option><?php endforeach; ?></select></header>
              <div class="platform-chart-legend"><span><i></i>Students</span><span><i class="purple"></i>Staff</span></div>
              <?php if ($platformSchools === []): ?>
              <div class="platform-chart-empty"><strong>No school data available</strong><span>School account totals will be charted here.</span></div>
              <?php else: ?>
              <?php $barMaximum = max(1, max(array_map(static fn (array $school): int => max((int) $school['students'], (int) $school['staff']), $platformSchools))); ?>
              <div class="platform-bars" role="img" aria-label="Active student and staff accounts by school">
                <div class="platform-y-axis"><span><?= number_format($barMaximum) ?></span><span><?= number_format((int) round($barMaximum * .75)) ?></span><span><?= number_format((int) round($barMaximum * .5)) ?></span><span><?= number_format((int) round($barMaximum * .25)) ?></span><span>0</span></div>
                <div class="platform-bar-grid">
                  <?php foreach ($platformSchools as $index => $platformSchool): ?>
                  <?php $studentHeight = max(1, (int) round(((int) $platformSchool['students'] / $barMaximum) * 100)); $staffHeight = max(1, (int) round(((int) $platformSchool['staff'] / $barMaximum) * 100)); ?>
                  <div class="platform-bar-group" data-platform-search="<?= scms_escape($platformSchool['name']) ?>" data-school-id="<?= (int) $platformSchool['id'] ?>">
                    <div class="platform-bar-pair">
                      <span class="platform-bar-item" data-dashboard-bar="students" style="height:<?= $studentHeight ?>%"><b data-platform-school-metric="students"><?= number_format((int) $platformSchool['students']) ?></b></span>
                      <span class="platform-bar-item is-staff" data-dashboard-bar="staff" style="height:<?= $staffHeight ?>%"><b data-platform-school-metric="staff"><?= number_format((int) $platformSchool['staff']) ?></b></span>
                    </div>
                    <span class="platform-bar-label"><?= scms_escape($platformSchool['name']) ?></span>
                  </div>
                  <?php endforeach; ?>
                </div>
              </div>
              <?php endif; ?>
            </section>

            <section class="platform-panel" id="platform-schools">
              <header class="platform-panel-header"><h2>Schools Overview</h2><a href="school%20management.php" class="platform-panel-link">View All Schools <span aria-hidden="true"></span></a></header>
              <div class="platform-school-table-wrap">
                <table class="platform-school-table">
                  <thead><tr><th>#</th><th>School Name</th><th>Type</th><th>Students</th><th>Staff</th><th>Cards Issued</th><th>Status</th><th>Actions</th></tr></thead>
                  <tbody>
                    <?php if ($platformSchools === []): ?>
                    <tr><td colspan="8" class="platform-empty-row">No active schools are available.</td></tr>
                    <?php else: ?>
                    <?php foreach ($platformSchools as $index => $platformSchool): ?>
                    <tr data-platform-search="<?= scms_escape($platformSchool['name'] . ' ' . $platformSchool['status']) ?>" data-school-id="<?= (int) $platformSchool['id'] ?>">
                      <td class="school-number"><?= $index + 1 ?></td><td class="platform-school-name"><?= scms_escape($platformSchool['name']) ?></td><td>&mdash;</td><td data-platform-school-metric="students"><?= number_format((int) $platformSchool['students']) ?></td><td data-platform-school-metric="staff"><?= number_format((int) $platformSchool['staff']) ?></td><td data-platform-school-metric="cards"><?= number_format((int) $platformSchool['cards']) ?></td><td><span class="platform-school-status"><?= scms_escape(ucfirst($platformSchool['status'])) ?></span></td><td><a class="platform-school-view" href="school%20management.php?school=<?= (int) $platformSchool['id'] ?>">View</a></td>
                    </tr>
                    <?php endforeach; ?>
                    <?php endif; ?>
                  </tbody>
                </table>
              </div>
            </section>

            <section class="platform-panel">
              <header class="platform-panel-header"><h2>Student &amp; Staff Registration Trend</h2><span class="scms-period-select">This Year</span></header>
              <div class="platform-trend-legend">
                <span class="scms-legend-item" data-trend-legend="students"><i class="scms-legend-mark"></i>Students</span>
                <span class="scms-legend-item" data-trend-legend="staff"><i class="scms-legend-mark purple"></i>Staff</span>
              </div>
              <svg class="scms-chart" id="dashboardRegistrationChart" viewBox="0 0 520 190" preserveAspectRatio="none" role="img" aria-label="Monthly student and staff registrations this year">
                <defs><linearGradient id="chartFill" x1="0" x2="0" y1="0" y2="1"><stop offset="0" stop-color="#3b82f6" stop-opacity=".12"/><stop offset="1" stop-color="#3b82f6" stop-opacity=".01"/></linearGradient></defs>
                <path class="gridline" d="M30 10H510M30 46H510M30 82H510M30 118H510M30 154H510M30 10V154M78 10V154M126 10V154M174 10V154M222 10V154M270 10V154M318 10V154M366 10V154M414 10V154M462 10V154M510 10V154"/>
                <text x="0" y="157" data-trend-tick="0">0</text><text x="0" y="121" data-trend-tick="25">0</text><text x="0" y="85" data-trend-tick="50">0</text><text x="0" y="49" data-trend-tick="75">0</text><text x="0" y="13" data-trend-tick="100">0</text>
                <path class="chart-fill" id="dashboardTrendFill" d=""/>
                <path class="chart-blue" id="dashboardTrendStudents" d=""/>
                <path class="chart-purple" id="dashboardTrendStaff" d=""/>
                <text x="26" y="177">Jan</text><text x="70" y="177">Feb</text><text x="114" y="177">Mar</text><text x="158" y="177">Apr</text><text x="202" y="177">May</text><text x="246" y="177">Jun</text><text x="290" y="177">Jul</text><text x="334" y="177">Aug</text><text x="378" y="177">Sep</text><text x="422" y="177">Oct</text><text x="466" y="177">Nov</text><text x="500" y="177">Dec</text>
              </svg>
              <div class="scms-chart-empty" id="dashboardRegistrationStatus" role="status" aria-live="polite">Loading registration history…</div>
            </section>

            <section class="platform-panel">
              <header class="platform-panel-header"><h2 id="platformCardTrendTitle">Card Issuance Trend (<?= scms_escape($academicYear) ?>)</h2></header>
              <div class="platform-trend-legend"><span><i></i>Student cards</span><span><i class="purple"></i>Staff cards</span></div>
              <div class="platform-card-trend" id="platformCardTrend" aria-live="polite"><div class="platform-trend-placeholder"><strong>Loading card issuance history…</strong></div></div>
            </section>
          </div>

          <div class="platform-column">
            <section class="platform-panel">
              <header class="platform-panel-header"><h2>Card Status Overview</h2></header>
              <div class="platform-donut-body">
                <div class="platform-donut is-empty" id="platformCardDonut" data-dashboard-card-donut><span class="platform-donut-center"><strong data-dashboard-card-total><?= number_format($platformStats['cards']) ?></strong><span>Total Cards</span></span></div>
                <div class="platform-donut-legend">
                  <div><i></i><span>Active</span><small data-dashboard-card-status="active"><?= number_format($platformStats['active_cards']) ?></small></div>
                  <div><i class="orange"></i><span>Expired</span><small data-dashboard-card-status="expired"><?= number_format($cardStats['expired']) ?></small></div>
                  <div><i class="red"></i><span>Revoked</span><small data-dashboard-card-status="revoked"><?= number_format($cardStats['revoked']) ?></small></div>
                </div>
              </div>
              <div class="platform-empty-state" data-dashboard-card-empty hidden><strong>No cards have been issued</strong><span>Newly issued cards will appear in this overview.</span></div>
            </section>

            <?php if ($canViewCards): ?>
            <section class="platform-panel dashboard-students-panel" data-dashboard-panel="cards">
              <header class="platform-panel-header"><h2>Recently Issued Cards</h2><a href="cards.php" class="platform-panel-link">View All <span aria-hidden="true"></span></a></header>
              <div class="dashboard-student-list" id="recentCards" aria-live="polite"><div class="dashboard-student-state">Loading recent cards…</div></div>
              <div class="dashboard-student-refresh" id="recentCardsStatus" role="status">Waiting for the latest update</div>
            </section>
            <?php endif; ?>

            <section class="platform-panel">
              <header class="platform-panel-header"><h2>Recent Activities <small>(System Wide)</small></h2><a href="#platform-activity" class="platform-panel-link">View All <span aria-hidden="true"></span></a></header>
              <div class="platform-activity-list" id="platformActivity" aria-live="polite">
                <?php if ($platformActivity === []): ?>
                <div class="platform-empty-state"><strong>No system activity recorded</strong><span>Activity appears here when platform actions are logged.</span></div>
                <?php else: ?>
                <?php foreach ($platformActivity as $platformLog): ?>
                <?php
                  $eventDate = new DateTimeImmutable($platformLog['created_at']);
                  $elapsedSeconds = max(0, $currentDate->getTimestamp() - $eventDate->getTimestamp());
                  $elapsedMinutes = (int) floor($elapsedSeconds / 60);
                  $elapsedHours = (int) floor($elapsedMinutes / 60);
                  $elapsedDays = (int) floor($elapsedHours / 24);
                  $relativeTime = $elapsedMinutes < 1 ? 'Just now' : ($elapsedHours < 1 ? $elapsedMinutes . ' min ago' : ($elapsedDays < 1 ? $elapsedHours . ' hours ago' : $elapsedDays . ' days ago'));
                  $activityText = ucwords(str_replace(['_', '.'], ' ', (string) $platformLog['action']));
                  $activityDetails = trim(($platformLog['first_name'] ?? '') . ' ' . ($platformLog['last_name'] ?? ''));
                  if ($activityDetails === '') {
                      $activityDetails = $platformLog['school_name'] ?? 'Platform event';
                  } elseif (!empty($platformLog['school_name'])) {
                      $activityDetails .= '  ' . $platformLog['school_name'];
                  }
                ?>
                <div class="platform-activity-row" data-platform-search="<?= scms_escape($activityText . ' ' . $activityDetails) ?>" data-school-id="<?= (int) ($platformLog['school_id'] ?? 0) ?>">
                  <span class="platform-activity-icon"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 3a4 4 0 1 0 0 8 4 4 0 0 0 0-8ZM3 21v-1a6 6 0 0 1 6-6h6a6 6 0 0 1 6 6v1H3Z"/></svg></span>
                  <span class="platform-activity-copy"><strong><?= scms_escape($activityText . ': ' . ($platformLog['entity_type'] ?: 'Platform')) ?></strong><small><?= scms_escape($activityDetails) ?></small></span>
                  <time class="platform-activity-time" datetime="<?= scms_escape($eventDate->format(DateTimeInterface::ATOM)) ?>"><?= scms_escape($relativeTime) ?></time>
                </div>
                <?php endforeach; ?>
                <?php endif; ?>
              </div>
            </section>

            <section class="platform-panel">
              <header class="platform-panel-header"><h2>School Distribution</h2><a href="school%20management.php" class="platform-panel-link">View All <span aria-hidden="true"></span></a></header>
              <?php if ($platformSchools === []): ?>
              <div class="platform-empty-state"><strong>No school data available</strong></div>
              <?php else: ?>
              <?php $distributionMaximum = max(1, max(array_map(static fn (array $school): int => (int) $school['students'], $platformSchools))); ?>
              <div class="platform-distribution-list">
                <?php foreach ($platformSchools as $platformSchool): ?>
                <?php $distributionWidth = max(2, (int) round(((int) $platformSchool['students'] / $distributionMaximum) * 100)); ?>
                <div class="platform-distribution-row" data-platform-search="<?= scms_escape($platformSchool['name']) ?>" data-school-id="<?= (int) $platformSchool['id'] ?>">
                  <span><?= scms_escape($platformSchool['name']) ?></span><span class="platform-distribution-track"><i class="platform-distribution-fill" data-dashboard-distribution style="width:<?= $distributionWidth ?>%"></i></span><strong data-platform-school-metric="students"><?= number_format((int) $platformSchool['students']) ?></strong>
                </div>
                <?php endforeach; ?>
              </div>
              <?php endif; ?>
            </section>
          </div>

          <div class="platform-column platform-column-right">
            <section class="platform-panel">
              <header class="platform-panel-header"><h2>Quick Actions</h2></header>
              <div class="platform-actions">
                <?php if (scms_has_permission("admin.settings")): ?><a href="school%20management.php" class="platform-action platform-action-blue"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2 2 7v2h20V7L12 2ZM4 11v8H2v2h20v-2h-2v-8h-4v8h-2v-8h-4v8H8v-8H4Z"/></svg>Manage Schools</a><?php endif; ?>
                <?php if ($isSuperAdmin): ?><a href="add_school.php" class="platform-action platform-action-green"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 8v8m-4-4h8"/></svg>Add School</a><?php endif; ?>
                <a href="students.php" class="platform-action platform-action-purple"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M9 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm-6 9v-1a6 6 0 0 1 6-6h3a6 6 0 0 1 6 6v1H3Z"/></svg>View All Students</a>
                <a href="staff_management.php" class="platform-action platform-action-orange"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M9 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm-6 9v-1a6 6 0 0 1 6-6h3a6 6 0 0 1 6 6v1H3Zm14-17a4 4 0 0 1 0 7.5 6 6 0 0 1 4 5.5v1h-2v-1a4 4 0 0 0-3-3.9 6 6 0 0 0 1-9.1Z"/></svg>View All Staff</a>
                <?php if ($isSuperAdmin): ?><span class="platform-action platform-action-teal is-unavailable"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="m19.4 15 .1.1a1.8 1.8 0 0 1-2.5 2.5l-.1-.1a1.8 1.8 0 0 0-3.1 1.3v.2a1.8 1.8 0 0 1-3.6 0v-.2a1.8 1.8 0 0 0-3.1-1.3l-.1.1a1.8 1.8 0 0 1-2.5-2.5l.1-.1a1.8 1.8 0 0 0-1.3-3.1h-.2a1.8 1.8 0 0 1 0-3.6h.2a1.8 1.8 0 0 0 1.3-3.1l-.1-.1a1.8 1.8 0 0 1 2.5-2.5l.1.1a1.8 1.8 0 0 0 3.1-1.3v-.2a1.8 1.8 0 0 1 3.6 0v.2a1.8 1.8 0 0 0 3.1 1.3l.1-.1a1.8 1.8 0 0 1 2.5 2.5l-.1.1a1.8 1.8 0 0 0 1.3 3.1h.2a1.8 1.8 0 0 1 0 3.6h-.2a1.8 1.8 0 0 0-1.3 3.1Z"/></svg>System Settings</span><?php endif; ?>
              </div>
            </section>

            <section class="platform-panel dashboard-students-panel" data-dashboard-panel="students">
              <header class="platform-panel-header"><h2>Latest Student Information</h2><a href="students.php" class="platform-panel-link">View All <span aria-hidden="true"></span></a></header>
              <div class="dashboard-student-list" id="recentStudents" aria-live="polite"><div class="dashboard-student-state">Loading recent students…</div></div>
              <div class="dashboard-student-refresh" id="recentStudentsStatus" role="status">Waiting for the latest update</div>
            </section>

            <section class="platform-panel dashboard-students-panel" data-dashboard-panel="staff">
              <header class="platform-panel-header"><h2>Latest Staff Information</h2><a href="staff_management.php" class="platform-panel-link">View All <span aria-hidden="true"></span></a></header>
              <div class="dashboard-student-list" id="recentStaff" aria-live="polite"><div class="dashboard-student-state">Loading recent staff…</div></div>
              <div class="dashboard-student-refresh" id="recentStaffStatus" role="status">Waiting for the latest update</div>
            </section>

            <section class="platform-panel">
              <header class="platform-panel-header"><h2>System Information</h2></header>
              <div class="platform-system-list">
                <div class="platform-system-row"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M3 21h18M5 21V7l7-4 7 4v14M9 10h1m4 0h1m-6 4h1m4 0h1M9 21v-4h6v4"/></svg><span>Total Schools</span><strong><?= number_format($platformStats['schools']) ?></strong></div>
                <div class="platform-system-row"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="9" cy="8" r="4"/><path d="M2 21v-2a7 7 0 0 1 14 0v2m2-9a4 4 0 0 0 0-8m1 11a6 6 0 0 1 3 5v1"/></svg><span>Total Users</span><strong><?= number_format($platformStats['users']) ?></strong></div>
                <div class="platform-system-row"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M12 3 3 7v5c0 5 4 8 9 9 5-1 9-4 9-9V7l-9-4Z"/><path d="m9 12 2 2 4-5"/></svg><span>Total Roles</span><strong><?= number_format($platformStats['roles']) ?></strong></div>
                <div class="platform-system-row"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v14c0 1.7 3.6 3 8 3s8-1.3 8-3V5M4 12c0 1.7 3.6 3 8 3s8-1.3 8-3"/></svg><span>Database Size</span><strong><?= $platformStats['database_size'] > 0 ? number_format($platformStats['database_size'] / 1048576, 1) . ' MB' : '' ?></strong></div>
                <div class="platform-system-row"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M5 3h10l4 4v14H5z"/><path d="M14 3v5h5M8 13h8M8 17h8"/></svg><span>Application Version</span><strong>1.0.0</strong></div>
                <div class="platform-system-row"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg><span>Last Backup</span><strong>Not configured</strong></div>
              </div>
            </section>

            <section class="platform-panel">
              <header class="platform-panel-header"><h2>Pending Requests</h2><span class="platform-panel-link">View All <span aria-hidden="true"></span></span></header>
              <div class="platform-empty-state"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="3" width="16" height="18" rx="2"/><path d="M8 8h8M8 12h8M8 16h5"/></svg><strong>Request tracking isn't configured</strong><span>Requests will appear here when an approvals workflow is available.</span></div>
            </section>
          </div>
        </div>

        <footer class="platform-footer"><span class="platform-footer-copy"><span>School ID Manager</span><span>v1.0</span><span>Super Admin Panel</span></span><span class="platform-footer-right">Secure &nbsp;&nbsp; Reliable &nbsp;&nbsp; For a Better Tomorrow</span></footer>
      </main>
    </div>
  </div>
  <?php else: ?>
  <div class="scms-dashboard">

    <div class="scms-main">
      <?php
      $topbarSearch = [
          'id' => 'dashboardSearch',
          'label' => 'Search recent accounts',
          'placeholder' => 'Search students, staff, or card number...',
      ];
      include __DIR__ . '/includes/topbar.php';
      ?>

      <main class="scms-content" data-dashboard-live data-endpoint="api/dashboard_data.php" data-sse-endpoint="api/dashboard_stream.php">
        <section class="scms-page-heading">
          <div>
            <h1>Dashboard</h1>
            <p>Welcome back, <?= scms_escape($user['first_name']) ?>! Here's what's happening at your school today.</p>
          </div>
          <div class="scms-heading-controls">
            <span class="dashboard-live-indicator" data-dashboard-live-badge title="Real-time sync status"><i class="dashboard-live-dot"></i><span>Connecting...</span></span>
            <div class="scms-filter-control">
              <label for="tenantAcademicYearSelect" class="visually-hidden">Select Academic Year</label>
              <select id="tenantAcademicYearSelect" class="scms-select-filter" aria-label="Academic Year">
                <?php foreach ($availableAcademicYears as $ay): ?>
                <option value="<?= scms_escape($ay) ?>" <?= ($academicYear === $ay) ? 'selected' : '' ?>><?= scms_escape($ay) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <span class="scms-date"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18"/></svg><?= scms_escape($currentDate->format('M j, Y')) ?></span>
          </div>
        </section>

        <section class="scms-metric-grid" aria-label="Key metrics">
          <article class="scms-metric-card metric-blue">
            <span class="scms-metric-icon"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M9 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm-7 9v-1.5A5.5 5.5 0 0 1 7.5 14h3a5.5 5.5 0 0 1 5.5 5.5V21H2Zm17-10v3h-3v2h3v3h2v-3h3v-2h-3v-3h-2Z"/></svg></span>
            <span class="scms-metric-copy"><span class="scms-metric-label">Total Students</span><strong class="scms-metric-value" data-dashboard-metric="students-total"><?= $canViewStudents ? number_format($totalStudents) : '—' ?></strong><small class="scms-metric-note" data-dashboard-metric="students-active"><?= $canViewStudents ? number_format($activeStudents) . ' active' : 'Access restricted' ?></small></span>
          </article>
          <article class="scms-metric-card metric-purple">
            <span class="scms-metric-icon"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M9 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm-6 9v-1a6 6 0 0 1 6-6h3a6 6 0 0 1 6 6v1H3Zm14-17.7a4 4 0 0 1 0 7.4 5.8 5.8 0 0 1 4 5.5v.8h-2v-.8a4 4 0 0 0-3-3.9 6 6 0 0 0 1-9Z"/></svg></span>
            <span class="scms-metric-copy"><span class="scms-metric-label">Total Staff</span><strong class="scms-metric-value" data-dashboard-metric="staff-total"><?= $canViewStaff ? number_format($totalStaff) : '—' ?></strong><small class="scms-metric-note" data-dashboard-metric="staff-active"><?= $canViewStaff ? number_format($activeStaff) . ' active' : 'Access restricted' ?></small></span>
          </article>
          <article class="scms-metric-card metric-green">
            <span class="scms-metric-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="M2 9h20M7 15h3"/></svg></span>
            <span class="scms-metric-copy"><span class="scms-metric-label">Cards Issued</span><strong class="scms-metric-value" data-dashboard-card-total><?= $canViewCards ? number_format($cardStats['total']) : '—' ?></strong><small class="scms-metric-note" data-dashboard-card-active-note><?= $canViewCards ? number_format($cardStats['active']) . ' active' : 'Access restricted' ?></small></span>
          </article>
          <article class="scms-metric-card metric-orange">
            <span class="scms-metric-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 8v4l3 2"/><circle cx="12" cy="12" r="9"/></svg></span>
            <span class="scms-metric-copy"><span class="scms-metric-label">Expired Cards</span><strong class="scms-metric-value" data-dashboard-card-status="expired"><?= $canViewCards ? number_format($cardStats['expired']) : '—' ?></strong><small class="scms-metric-note"><?= $canViewCards ? 'Require renewal' : 'Access restricted' ?></small></span>
          </article>
        </section>

        <section class="scms-panel-grid" aria-label="School overview">
          <article class="scms-panel">
            <header class="scms-panel-heading"><h2>Student &amp; Staff Registration Trend</h2><span class="scms-period-select">This Year <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m7 10 5 5 5-5"/></svg></span></header>
            <div class="scms-chart-legend"><?php if ($canViewStudents): ?><span class="scms-legend-item" data-trend-legend="students"><i class="scms-legend-mark"></i>Students</span><?php endif; ?><?php if ($canViewStaff): ?><span class="scms-legend-item" data-trend-legend="staff"><i class="scms-legend-mark purple"></i>Staff</span><?php endif; ?></div>
            <svg class="scms-chart" id="dashboardRegistrationChart" viewBox="0 0 520 190" preserveAspectRatio="none" role="img" aria-label="Monthly student and staff registrations this year">
              <defs><linearGradient id="chartFill" x1="0" x2="0" y1="0" y2="1"><stop offset="0" stop-color="#3b82f6" stop-opacity=".12"/><stop offset="1" stop-color="#3b82f6" stop-opacity=".01"/></linearGradient></defs>
              <path class="gridline" d="M30 10H510M30 46H510M30 82H510M30 118H510M30 154H510M30 10V154M78 10V154M126 10V154M174 10V154M222 10V154M270 10V154M318 10V154M366 10V154M414 10V154M462 10V154M510 10V154"/>
              <text x="0" y="157" data-trend-tick="0">0</text><text x="0" y="121" data-trend-tick="25">0</text><text x="0" y="85" data-trend-tick="50">0</text><text x="0" y="49" data-trend-tick="75">0</text><text x="0" y="13" data-trend-tick="100">0</text>
              <path class="chart-fill" id="dashboardTrendFill" d=""/>
              <path class="chart-blue" id="dashboardTrendStudents" d=""/>
              <path class="chart-purple" id="dashboardTrendStaff" d=""/>
              <text x="26" y="177">Jan</text><text x="70" y="177">Feb</text><text x="114" y="177">Mar</text><text x="158" y="177">Apr</text><text x="202" y="177">May</text><text x="246" y="177">Jun</text><text x="290" y="177">Jul</text><text x="334" y="177">Aug</text><text x="378" y="177">Sep</text><text x="422" y="177">Oct</text><text x="466" y="177">Nov</text><text x="500" y="177">Dec</text>
            </svg>
            <div class="scms-chart-empty" id="dashboardRegistrationStatus" role="status" aria-live="polite"><?= ($canViewStudents || $canViewStaff) ? 'Loading registration history…' : 'Registration history access is restricted.' ?></div>
          </article>

          <article class="scms-panel">
            <header class="scms-panel-heading"><h2>Card Issuance Statistics</h2><span class="scms-period-select">This Year <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m7 10 5 5 5-5"/></svg></span></header>
            <div class="scms-issuance-body">
              <div class="scms-donut scms-donut-unavailable" id="dashboardCardDonut" data-dashboard-card-donut aria-label="Card statistics are loading"><span class="scms-donut-label"><strong data-dashboard-card-total><?= $canViewCards ? number_format($cardStats['total']) : '—' ?></strong><span>Total Issued</span></span></div>
              <div class="scms-issuance-legend">
                <div><i class="scms-legend-dot"></i><span>Active</span><small data-dashboard-card-status="active"><?= $canViewCards ? number_format($cardStats['active']) : '—' ?></small></div>
                <div><i class="scms-legend-dot purple"></i><span>Expired / revoked</span><small><span data-dashboard-card-status="expired"><?= $canViewCards ? number_format($cardStats['expired']) : '—' ?></span> / <span data-dashboard-card-status="revoked"><?= $canViewCards ? number_format($cardStats['revoked']) : '—' ?></span></small></div>
              </div>
            </div>
          </article>

          <article class="scms-panel scms-quick-panel">
            <header class="scms-panel-heading"><h2>Quick Actions</h2></header>
            <div class="scms-quick-actions">
              <?php if (scms_has_permission("students.create")): ?><a href="register-student.php" class="scms-action scms-action-blue"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M9 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm-7 9v-1.5A5.5 5.5 0 0 1 7.5 14h3a5.5 5.5 0 0 1 5.5 5.5V21H2Zm17-10v3h-3v2h3v3h2v-3h3v-2h-3v-3h-2Z"/></svg>Register Student</a><?php else: ?><span class="scms-action scms-action-blue is-unavailable" aria-disabled="true"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M9 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm-7 9v-1.5A5.5 5.5 0 0 1 7.5 14h3a5.5 5.5 0 0 1 5.5 5.5V21H2Zm17-10v3h-3v2h3v3h2v-3h3v-2h-3v-3h-2Z"/></svg>Register Student</span><?php endif; ?>
              <?php if (scms_has_permission("staff.create")): ?><a href="staff_management.php" class="scms-action scms-action-green"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M9 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm-6 9v-1a6 6 0 0 1 6-6h3a6 6 0 0 1 6 6v1H3Zm14-17a4 4 0 0 1 0 7.5 6 6 0 0 1 4 5.5v1h-2v-1a4 4 0 0 0-3-3.9 6 6 0 0 0 1-9.1Z"/></svg>Register Staff</a><?php else: ?><span class="scms-action scms-action-green is-unavailable" aria-disabled="true"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M9 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm-6 9v-1a6 6 0 0 1 6-6h3a6 6 0 0 1 6 6v1H3Zm14-17a4 4 0 0 1 0 7.5 6 6 0 0 1 4 5.5v1h-2v-1a4 4 0 0 0-3-3.9 6 6 0 0 0 1-9.1Z"/></svg>Register Staff</span><?php endif; ?>
              <?php if (scms_has_permission("cards.generate")): ?><a href="card_generator.php" class="scms-action scms-action-purple"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="M2 9h20M7 15h3"/></svg>Generate Cards</a><?php else: ?><span class="scms-action scms-action-purple is-unavailable" aria-disabled="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="M2 9h20M7 15h3"/></svg>Generate Cards</span><?php endif; ?>
              <?php if (scms_has_permission("cards.print")): ?><a href="cards.php" class="scms-action scms-action-orange"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 9V3h12v6M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><path d="M6 14h12v7H6z"/></svg>Manage &amp; Print Cards</a><?php else: ?><span class="scms-action scms-action-orange is-unavailable" aria-disabled="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 9V3h12v6M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1 2-2h-2"/><path d="M6 14h12v7H6z"/></svg>Manage &amp; Print Cards</span><?php endif; ?>
            </div>
          </article>
        </section>

        <section class="scms-lower-grid" aria-label="Recent records and school information">
          <article class="scms-panel scms-list-panel">
            <header class="scms-panel-heading"><h2>Recent Activities</h2><a href="<?= $canManageUsers ? 'users.php' : 'dashboard.php' ?>" class="scms-panel-link">View All</a></header>
            <div class="scms-activity-list" id="recentAccounts">
              <?php if ($recentUsers === []): ?>
              <div class="scms-empty-state"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21v-2a8 8 0 0 1 16 0v2"/></svg><strong>No recent account activity</strong><span>New staff and account activity will appear here.</span></div>
              <?php else: ?>
              <?php foreach ($recentUsers as $recentUser): ?>
              <?php
                $createdAt = new DateTimeImmutable($recentUser['created_at']);
                $minutesSinceCreation = max(0, (int) floor(($currentDate->getTimestamp() - $createdAt->getTimestamp()) / 60));
                $timeSinceCreation = $minutesSinceCreation < 1
                    ? 'Just now'
                    : ($minutesSinceCreation < 60
                        ? $minutesSinceCreation . ' min ago'
                        : (int) floor($minutesSinceCreation / 60) . ' hours ago');
                $recentRole = ucwords(str_replace('_', ' ', $recentUser['role_name']));
              ?>
              <div class="scms-activity-row" data-search="<?= scms_escape($recentUser['first_name'] . ' ' . $recentUser['last_name'] . ' ' . $recentUser['role_name']) ?>">
                <span class="scms-activity-icon"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8ZM3 21v-1a6 6 0 0 1 6-6h6a6 6 0 0 1 6 6v1H3Zm16-13v3h-3v2h3v3h2v-3h3v-2h-3V8h-2Z"/></svg></span>
                <span class="scms-activity-copy"><strong>New <?= scms_escape(strtolower($recentRole)) ?> registered</strong><small><?= scms_escape($recentUser['first_name'] . ' ' . $recentUser['last_name']) ?> &middot; <?= scms_escape($schoolName) ?></small></span>
                <time class="scms-activity-time" datetime="<?= scms_escape($createdAt->format(DateTimeInterface::ATOM)) ?>"><?= scms_escape($timeSinceCreation) ?></time>
              </div>
              <?php endforeach; ?>
              <?php endif; ?>
            </div>
          </article>

          <?php if ($canViewCards): ?>
          <article class="scms-panel scms-list-panel dashboard-students-panel" data-dashboard-panel="cards">
            <header class="scms-panel-heading"><h2>Recently Issued Cards</h2><a href="cards.php?school_id=<?= (int) scms_current_tenant() ?>" class="scms-panel-link">View All</a></header>
            <div class="dashboard-student-list" id="recentCards" aria-live="polite"><div class="dashboard-student-state">Loading recent cards…</div></div>
            <div class="dashboard-student-refresh" id="recentCardsStatus" role="status">Waiting for the latest update</div>
          </article>
          <?php endif; ?>

          <?php if ($canViewStudents): ?>
          <article class="scms-panel scms-list-panel dashboard-students-panel" data-dashboard-panel="students">
            <header class="scms-panel-heading"><h2>Latest Student Information</h2><a href="students.php?school_id=<?= (int) scms_current_tenant() ?>" class="scms-panel-link">View All</a></header>
            <div class="dashboard-student-list" id="recentStudents" aria-live="polite"><div class="dashboard-student-state">Loading recent students…</div></div>
            <div class="dashboard-student-refresh" id="recentStudentsStatus" role="status">Waiting for the latest update</div>
          </article>
          <?php endif; ?>

          <?php if ($canViewStaff): ?>
          <article class="scms-panel scms-list-panel dashboard-students-panel" data-dashboard-panel="staff">
            <header class="scms-panel-heading"><h2>Latest Staff Information</h2><a href="staff_management.php?school_id=<?= (int) scms_current_tenant() ?>" class="scms-panel-link">View All</a></header>
            <div class="dashboard-student-list" id="recentStaff" aria-live="polite"><div class="dashboard-student-state">Loading recent staff…</div></div>
            <div class="dashboard-student-refresh" id="recentStaffStatus" role="status">Waiting for the latest update</div>
          </article>
          <?php endif; ?>

          <?php if (!$canViewStudents && !$canViewStaff && !$canViewCards): ?>
          <article class="scms-panel scms-expiring-panel">
            <header class="scms-panel-heading"><h2>Expiring Cards</h2><span class="scms-panel-link">View All</span></header>
            <table class="scms-expiring-table">
              <thead><tr><th>Name</th><th>Type</th><th>Expiry Date</th><th>Status</th></tr></thead>
              <tbody><tr><td colspan="4"><div class="scms-expiring-empty">Card expiry details will appear here when card management is available.</div></td></tr></tbody>
            </table>
          </article>
          <?php endif; ?>

          <article class="scms-panel scms-school-panel">
            <div class="scms-school-card">
              <div class="scms-school-image" aria-hidden="true">
                <svg viewBox="0 0 600 180" preserveAspectRatio="xMidYMid slice" fill="none"><defs><linearGradient id="schoolSky" x1="300" y1="0" x2="300" y2="180" gradientUnits="userSpaceOnUse"><stop stop-color="#83b9fa"/><stop offset="1" stop-color="#e8f4ff"/></linearGradient><linearGradient id="schoolBuilding" x1="300" y1="42" x2="300" y2="165" gradientUnits="userSpaceOnUse"><stop stop-color="#f6c28c"/><stop offset="1" stop-color="#d4894e"/></linearGradient></defs><path fill="url(#schoolSky)" d="M0 0h600v180H0z"/><circle cx="510" cy="33" r="20" fill="#fff7d2" fill-opacity=".8"/><path d="M0 129h600v51H0z" fill="#6b9c61"/><path d="M128 58h354v107H128z" fill="url(#schoolBuilding)"/><path d="M108 55h392l-25-22H133l-25 22Z" fill="#f9dfc2"/><path d="M151 70h34v32h-34zm55 0h34v32h-34zm55 0h34v32h-34zm55 0h34v32h-34zm55 0h34v32h-34zm55 0h34v32h-34zM151 113h34v32h-34zm55 0h34v32h-34zm55 0h34v32h-34zm55 0h34v32h-34zm55 0h34v32h-34zm55 0h34v32h-34z" fill="#91c2e8"/><path d="M275 125h58v40h-58z" fill="#b97949"/><path d="M0 166h600" stroke="#f5fafc" stroke-width="5"/><path d="M65 92c12-30 23-30 35 0m-27 0V68m15 24V64m355 27c11-28 22-28 33 0m-25 0V68m16 23V63" stroke="#4c8055" stroke-width="8" stroke-linecap="round"/></svg>
              </div>
              <div class="scms-school-title">
                <span class="scms-school-crest"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m12 2 9 4v6c0 5-3.8 8.5-9 10-5.2-1.5-9-5-9-10V6l9-4Z" fill="currentColor"/><path d="m12 6 1.5 4.2 4.5.2-3.5 2.8 1.2 4.3-3.7-2.5-3.7 2.5 1.2-4.3L6 10.4l4.5-.2L12 6Z" fill="#d8e8ff"/></svg></span>
                <span class="scms-school-title-copy"><strong><?= scms_escape($schoolName) ?></strong><small><?= scms_escape($schoolInfo['slug'] ?? 'School workspace') ?></small></span>
              </div>
            </div>
            <div class="scms-school-details">
              <div class="scms-school-detail"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 10c0 5-8 12-8 12S4 15 4 10a8 8 0 1 1 16 0Z"/><circle cx="12" cy="10" r="2.5"/></svg><span><strong>School ID</strong><small><?= scms_escape($schoolInfo['slug'] ?? 'Not configured') ?></small></span></div>
              <div class="scms-school-detail"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 5h16v14H4zM8 9h8M8 13h8M8 17h4"/></svg><span><strong>Plan</strong><small><?= scms_escape(ucfirst($schoolInfo['plan'] ?? 'Not configured')) ?></small></span></div>
              <div class="scms-school-detail"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3a15 15 0 0 1 0 18m0-18a15 15 0 0 0 0 18"/></svg><span><strong>Time Zone</strong><small><?= scms_escape($schoolInfo['timezone'] ?? 'Not configured') ?></small></span></div>
              <div class="scms-school-detail"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="m9 12 2 2 4-4"/></svg><span><strong>Active Accounts</strong><small><?= number_format($totalUsers) ?> in this workspace</small></span></div>
            </div>
          </article>

          <?php if ($canViewStaff && !$isSuperAdmin): ?>
          <article class="scms-panel scms-registration-pipeline-panel">
            <header class="scms-panel-heading">
              <h2>
                <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" style="width:18px;height:18px;vertical-align:-3px;margin-right:6px"><path d="M17 12h-5v5h5v-5zM16 1v2H8V1H6v2H5c-1.11 0-1.99.9-1.99 2L3 19c0 1.1.89 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2h-1V1h-2zm3 18H5V8h14v11z"/></svg>
                Registration Pipeline
              </h2>
              <a href="staff_registrations.php" class="scms-panel-link">View Queue</a>
            </header>

            <div class="scms-pipeline-kpis">
              <div class="scms-pipeline-kpi">
                <strong data-pipeline-metric="pending"><?= number_format($registrationPipelineStats['pending']) ?></strong>
                <span>Pending</span>
              </div>
              <div class="scms-pipeline-kpi scms-pipeline-kpi-orange">
                <strong data-pipeline-metric="action_required"><?= number_format($registrationPipelineStats['action_required']) ?></strong>
                <span>Action Required</span>
              </div>
              <div class="scms-pipeline-kpi scms-pipeline-kpi-muted">
                <strong data-pipeline-metric="total"><?= number_format($registrationPipelineStats['total']) ?></strong>
                <span>Active Total</span>
              </div>
            </div>

            <div id="registrationQueueContainer">
            <?php if ($registrationQueueItems !== []): ?>
            <div class="scms-activity-list" id="registrationQueueList" style="margin-top:0.75rem">
              <?php foreach ($registrationQueueItems as $queueItem): ?>
              <?php
                $qHours = (int) $queueItem['hours_in_queue'];
                $qWait = $qHours < 1 ? 'Just now' : ($qHours < 24 ? $qHours . 'h waiting' : floor($qHours / 24) . 'd waiting');
                $qStatus = $queueItem['status'];
                $qStatusColor = $qStatus === 'action_required' ? '#d97706' : '#2563eb';
                $qStatusBg = $qStatus === 'action_required' ? '#fffbeb' : '#eff6ff';
              ?>
              <a href="review_staff_registration.php?id=<?= (int) $queueItem['id'] ?>" class="scms-activity-row" style="text-decoration:none;color:inherit;display:flex;align-items:center;gap:0.75rem">
                <span class="scms-activity-icon" style="background:<?= $qStatusBg ?>;color:<?= $qStatusColor ?>">
                  <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M9 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm-6 9v-1a6 6 0 0 1 6-6h3a6 6 0 0 1 6 6v1H3Z"/></svg>
                </span>
                <span class="scms-activity-copy">
                  <strong><?= scms_escape($queueItem['first_name'] . ' ' . $queueItem['last_name']) ?></strong>
                  <?= scms_escape(ucwords($queueItem['department'] ?? '') . ' · ' . ucwords(str_replace('_', ' ', $queueItem['role'] ?? ''))) ?>
                </span>
                <time class="scms-activity-time" style="margin-left:auto;white-space:nowrap"><?= scms_escape($qWait) ?></time>
              </a>
              <?php endforeach; ?>
            </div>
            <?php else: ?>
            <div class="scms-activity-empty" id="registrationQueueEmpty" style="padding:1.5rem;text-align:center;color:var(--text-muted,#64748b)">
              <div style="font-size:1.5rem;margin-bottom:0.35rem">✨</div>
              <strong style="display:block;color:var(--text-title,#0f172a);font-size:0.9rem">No pending registrations</strong>
              <small>All incoming applications have been actioned.</small>
            </div>
            <?php endif; ?>
            </div>
          </article>
          <?php endif; ?>
        </section>

        <footer class="scms-footer">
          <span class="scms-footer-left"><span>School ID Manager</span><span>v1.0</span><span>Secure</span><span>Reliable</span><span>For a Better Tomorrow</span></span>
          <span class="scms-footer-right">Last login: <?= scms_escape($currentDate->format('M j, Y')) ?> &nbsp;|&nbsp; <?= scms_escape($currentDate->format('g:i A')) ?></span>
        </footer>
      </main>
    </div>
  </div>
  <?php endif; ?>
  <?php if ($isSuperAdmin || $canViewStudents || $canViewStaff || $canViewCards): ?><script src="assets/js/dashboard-students.js" defer></script><?php endif; ?>
  <script>
    (function () {
      const search = document.getElementById('dashboardSearch');
      const recentAccounts = document.getElementById('recentAccounts');
      const platformSearch = document.getElementById('platformSearch');
      const schoolFilter = document.getElementById('schoolFilter');
      const globalSchoolFilter = document.getElementById('globalSchoolFilter');

      if (search && recentAccounts) {
        search.addEventListener('input', function () {
          const query = search.value.trim().toLocaleLowerCase();
          recentAccounts.querySelectorAll('.scms-activity-row').forEach(function (row) {
            row.hidden = !row.dataset.search.toLocaleLowerCase().includes(query);
          });
        });
      }

      if (platformSearch || schoolFilter || globalSchoolFilter) {
        const applyPlatformFilters = function () {
          const query = platformSearch ? platformSearch.value.trim().toLocaleLowerCase() : '';
          const schoolId = (globalSchoolFilter && globalSchoolFilter.value) 
            ? globalSchoolFilter.value 
            : (schoolFilter ? schoolFilter.value : 'all');

          document.querySelectorAll('[data-platform-search]').forEach(function (item) {
            const matchesSearch = item.dataset.platformSearch.toLocaleLowerCase().includes(query);
            const matchesSchool = schoolId === 'all' || item.dataset.schoolId === schoolId;
            item.hidden = !matchesSearch || !matchesSchool;
          });
        };

        if (platformSearch) {
          platformSearch.addEventListener('input', applyPlatformFilters);
        }
        if (schoolFilter) {
          schoolFilter.addEventListener('change', applyPlatformFilters);
        }
        if (globalSchoolFilter) {
          globalSchoolFilter.addEventListener('change', applyPlatformFilters);
        }
      }
    })();

  </script>
</body>
</html>
