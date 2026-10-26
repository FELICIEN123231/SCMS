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

if (!$isSuperAdmin && scms_current_tenant() === null) {
    header('Location: login.php');
    exit;
}

$schoolName = $isSuperAdmin ? 'SCMS Platform' : 'Your School';
$totalUsers = 0;
$totalStaff = 0;
$recentUsers = [];
$platformStats = [
    'schools' => 0,
    'students' => 0,
    'staff' => 0,
    'users' => 0,
    'roles' => 0,
    'database_size' => null,
];
$platformSchools = [];
$platformActivity = [];

try {
    $database = scms_database();

    if ($isSuperAdmin) {
        $platformStats['schools'] = (int) $database->query(
            "SELECT COUNT(*) FROM schools WHERE status = 'active'"
        )->fetchColumn();

        $platformStatsStatement = $database->query(
            "SELECT
                COUNT(DISTINCT CASE WHEN r.name = 'student' THEN u.id END) AS students,
                COUNT(DISTINCT CASE WHEN r.name IN ('teacher', 'staff', 'registrar') THEN u.id END) AS staff,
                COUNT(DISTINCT u.id) AS users
             FROM users u
             JOIN roles r ON r.id = u.role_id
             WHERE u.status = 'active'"
        );
        $platformCounts = $platformStatsStatement->fetch();
        if ($platformCounts !== false) {
            $platformStats['students'] = (int) $platformCounts['students'];
            $platformStats['staff'] = (int) $platformCounts['staff'];
            $platformStats['users'] = (int) $platformCounts['users'];
        }

        $platformStats['roles'] = (int) $database->query(
            'SELECT COUNT(DISTINCT name) FROM roles'
        )->fetchColumn();

        $platformSchoolsStatement = $database->query(
            "SELECT s.id, s.name, s.status,
                    COUNT(DISTINCT CASE WHEN r.name = 'student' AND u.status = 'active' THEN u.id END) AS students,
                    COUNT(DISTINCT CASE WHEN r.name IN ('teacher', 'staff', 'registrar') AND u.status = 'active' THEN u.id END) AS staff
             FROM schools s
             LEFT JOIN users u ON u.school_id = s.id
             LEFT JOIN roles r ON r.id = u.role_id
             WHERE s.status != 'archived'
             GROUP BY s.id, s.name, s.status
             ORDER BY s.name
             LIMIT 6"
        );
        $platformSchools = $platformSchoolsStatement->fetchAll();

        $activityStatement = $database->query(
            'SELECT a.action, a.entity_type, a.created_at, s.name AS school_name,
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
        $schoolStatement = $database->prepare('SELECT name FROM schools WHERE id = :school_id LIMIT 1');
        $schoolStatement->execute(['school_id' => scms_current_tenant()]);
        $school = $schoolStatement->fetch();
        if ($school !== false) {
            $schoolName = $school['name'];
        }
    }

    $tenantFilter = $isSuperAdmin
        ? 'WHERE u.status = \'active\''
        : 'WHERE u.school_id = :school_id AND u.status = \'active\'';
    $metricsStatement = $database->prepare(
        'SELECT COUNT(*) AS total_users,
                COALESCE(SUM(CASE WHEN r.name IN (\'teacher\', \'staff\', \'registrar\') THEN 1 ELSE 0 END), 0) AS total_staff
         FROM users u
         JOIN roles r ON r.id = u.role_id
         ' . $tenantFilter
    );
    $metricsStatement->execute($isSuperAdmin ? [] : ['school_id' => scms_current_tenant()]);
    $metrics = $metricsStatement->fetch();
    if ($metrics !== false) {
        $totalUsers = (int) $metrics['total_users'];
        $totalStaff = (int) $metrics['total_staff'];
    }

    $recentStatement = $database->prepare(
        'SELECT u.first_name, u.last_name, r.name AS role_name, u.created_at
         FROM users u
         JOIN roles r ON r.id = u.role_id
         ' . $tenantFilter . '
         ORDER BY u.created_at DESC, u.id DESC
         LIMIT 5'
    );
    $recentStatement->execute($isSuperAdmin ? [] : ['school_id' => scms_current_tenant()]);
    $recentUsers = $recentStatement->fetchAll();
} catch (PDOException $exception) {
    error_log('SCMS dashboard data error: ' . $exception->getMessage());
    http_response_code(503);
    exit('The dashboard is temporarily unavailable. Please try again later.');
}

$canManageUsers = $user['role'] === 'school_admin' || $isSuperAdmin;
$currentDate = new DateTimeImmutable('now');
$academicYear = $currentDate->format('Y') . ' - ' . $currentDate->modify('+1 year')->format('Y');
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
  </head>
<body class="dashboard-body">
  <div class="scms-dashboard">
    <aside class="scms-sidebar" id="sidebar" aria-label="Dashboard sidebar">
      <a href="dashboard.php" class="scms-brand" aria-label="School ID Manager dashboard">
        <svg class="scms-brand-mark" viewBox="0 0 48 48" fill="none" aria-hidden="true">
          <path d="M24 3 46 15 24 27 2 15 24 3Z" fill="currentColor"/>
          <path d="M8 19v12l16 9 16-9V19L24 30 8 19Z" fill="currentColor"/>
          <path d="M42 17v13" stroke="#d8e8ff" stroke-width="2.5" stroke-linecap="round"/>
        </svg>
        <span class="scms-brand-copy"><strong>School ID Manager</strong><small>Student &amp; Staff ID Card System</small></span>
      </a>

      <nav class="scms-navigation" aria-label="Main navigation">
        <a href="dashboard.php" class="scms-nav-item is-active" aria-current="page">
          <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M3 10.8 12 3l9 7.8v9.7a.5.5 0 0 1-.5.5h-5.8v-6.2H9.3V21H3.5a.5.5 0 0 1-.5-.5v-9.7Z"/></svg>
          <span>Dashboard</span>
        </a>
        <span class="scms-nav-group">People Management</span>
        <span class="scms-nav-item is-disabled" aria-disabled="true"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 12a4.5 4.5 0 1 0 0-9 4.5 4.5 0 0 0 0 9Zm-8 9v-1.6A6.4 6.4 0 0 1 10.4 13h3.2a6.4 6.4 0 0 1 6.4 6.4V21H4Z"/></svg><span>Students</span><svg class="scms-nav-arrow" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m9 18 6-6-6-6"/></svg></span>
        <span class="scms-nav-item is-disabled" aria-disabled="true"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8ZM3 21v-1a6 6 0 0 1 6-6h6a6 6 0 0 1 6 6v1H3Z"/></svg><span>Staff</span><svg class="scms-nav-arrow" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m9 18 6-6-6-6"/></svg></span>
        <span class="scms-nav-item is-disabled" aria-disabled="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="3" width="16" height="18" rx="2"/><path d="M8 8h8M8 12h8M8 16h5"/></svg><span>Bulk Import</span></span>
        <span class="scms-nav-group">Card Management</span>
        <span class="scms-nav-item is-disabled" aria-disabled="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="3" width="16" height="18" rx="2"/><path d="M8 8h8M8 12h5"/></svg><span>Card Templates</span><svg class="scms-nav-arrow" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m9 18 6-6-6-6"/></svg></span>
        <span class="scms-nav-item is-disabled" aria-disabled="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 9h18M8 15h3"/></svg><span>Generate Cards</span><svg class="scms-nav-arrow" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m9 18 6-6-6-6"/></svg></span>
        <span class="scms-nav-item is-disabled" aria-disabled="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" aria-hidden="true"><path d="M6 9V3h12v6M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><path d="M6 14h12v7H6z"/></svg><span>Print Cards</span><svg class="scms-nav-arrow" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m9 18 6-6-6-6"/></svg></span>
        <span class="scms-nav-item is-disabled" aria-disabled="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="3" width="16" height="18" rx="2"/><path d="M8 8h8M8 12h8M8 16h5"/></svg><span>Card Records</span></span>
        <span class="scms-nav-group">Verification</span>
        <span class="scms-nav-item is-disabled" aria-disabled="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><path d="M14 14h3v3h-3zM20 14v2M17 20h4M20 18v3"/></svg><span>QR Verification</span></span>
        <span class="scms-nav-group">Administration</span>
        <?php if ($canManageUsers): ?>
        <a href="users.php" class="scms-nav-item">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="8.5" cy="7" r="4"/><path d="M20 8v6m3-3h-6"/></svg><span>Users &amp; Permissions</span>
        </a>
        <?php else: ?>
        <span class="scms-nav-item is-disabled" aria-disabled="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="8.5" cy="7" r="4"/></svg><span>Users &amp; Permissions</span></span>
        <?php endif; ?>
        <span class="scms-nav-item is-disabled" aria-disabled="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M12 3v3m0 12v3m9-9h-3M6 12H3m15.4-6.4-2.1 2.1M7.7 16.3l-2.1 2.1m12.8 0-2.1-2.1M7.7 7.7 5.6 5.6"/><circle cx="12" cy="12" r="4"/></svg><span>School Settings</span></span>
        <span class="scms-nav-item is-disabled" aria-disabled="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 8v4l3 2"/><circle cx="12" cy="12" r="9"/></svg><span>Audit Logs</span></span>
        <a href="home.php" class="scms-nav-item"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1h-5v-7h-6v7H4a1 1 0 0 1-1-1V10Z"/></svg><span>Public Home</span></a>
      </nav>

      <div class="scms-sidebar-footer">
        <div class="scms-user-chip">
          <span class="scms-avatar" aria-hidden="true"><?= scms_escape($initials) ?></span>
          <span class="scms-user-copy"><strong><?= scms_escape($user['first_name'] . ' ' . $user['last_name']) ?></strong><small><?= scms_escape($roleLabel) ?></small></span>
        </div>
        <span class="scms-nav-item is-disabled" aria-disabled="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21v-2a8 8 0 0 1 16 0v2"/></svg><span>My Account</span></span>
        <form action="logout.php" method="post" class="scms-logout">
          <input type="hidden" name="csrf_token" value="<?= scms_escape(scms_csrf_token()) ?>">
          <button type="submit"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 17l5-5-5-5m5 5H3"/><path d="M12 3h7a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-7"/></svg><span>Logout</span></button>
        </form>
      </div>
    </aside>

    <div class="scms-main">
      <header class="scms-topbar">
        <button class="scms-sidebar-toggle" id="sidebarToggle" type="button" aria-label="Toggle navigation" aria-expanded="false">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M3 6h18M3 12h18M3 18h18"/></svg>
        </button>
        <label class="scms-search">
          <input type="search" id="dashboardSearch" placeholder="Search students, staff, or card number..." aria-label="Search recent accounts">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7.5"/><path d="m16.5 16.5 4 4"/></svg>
        </label>
        <span class="scms-topbar-spacer"></span>
        <button type="button" class="scms-icon-button" aria-label="Notifications">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9"/><path d="M10 21h4"/></svg>
        </button>
        <div class="scms-top-profile">
          <span class="scms-avatar" aria-hidden="true"><?= scms_escape($initials) ?></span>
          <span class="scms-profile-copy"><strong><?= scms_escape($user['first_name'] . ' ' . $user['last_name']) ?></strong><small><?= scms_escape($roleLabel) ?></small></span>
          <svg class="scms-profile-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m7 10 5 5 5-5"/></svg>
        </div>
      </header>

      <main class="scms-content">
        <section class="scms-page-heading">
          <div>
            <h1>Dashboard</h1>
            <p>Welcome back, <?= scms_escape($user['first_name']) ?>! Here's what's happening at your school today.</p>
          </div>
          <div class="scms-heading-controls">
            <span class="scms-academic-year"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18M8 14h3"/></svg>Academic Year: <?= scms_escape($academicYear) ?></span>
            <span class="scms-date"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18"/></svg><?= scms_escape($currentDate->format('M j, Y')) ?></span>
          </div>
        </section>

        <section class="scms-metric-grid" aria-label="Key metrics">
          <article class="scms-metric-card metric-blue">
            <span class="scms-metric-icon"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M9 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm-7 9v-1.5A5.5 5.5 0 0 1 7.5 14h3a5.5 5.5 0 0 1 5.5 5.5V21H2Zm17-10v3h-3v2h3v3h2v-3h3v-2h-3v-3h-2Z"/></svg></span>
            <span class="scms-metric-copy"><span class="scms-metric-label">Total Students</span><strong class="scms-metric-value">â€”</strong><small class="scms-metric-note">Student records not available</small></span>
          </article>
          <article class="scms-metric-card metric-purple">
            <span class="scms-metric-icon"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M9 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm-6 9v-1a6 6 0 0 1 6-6h3a6 6 0 0 1 6 6v1H3Zm14-17.7a4 4 0 0 1 0 7.4 5.8 5.8 0 0 1 4 5.5v.8h-2v-.8a4 4 0 0 0-3-3.9 6 6 0 0 0 1-9Z"/></svg></span>
            <span class="scms-metric-copy"><span class="scms-metric-label">Total Staff</span><strong class="scms-metric-value"><?= number_format($totalStaff) ?></strong><small class="scms-metric-note">Staff and educator accounts</small></span>
          </article>
          <article class="scms-metric-card metric-green">
            <span class="scms-metric-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="M2 9h20M7 15h3"/></svg></span>
            <span class="scms-metric-copy"><span class="scms-metric-label">Cards Issued</span><strong class="scms-metric-value">â€”</strong><small class="scms-metric-note">Card records not available</small></span>
          </article>
          <article class="scms-metric-card metric-orange">
            <span class="scms-metric-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 8v4l3 2"/><circle cx="12" cy="12" r="9"/></svg></span>
            <span class="scms-metric-copy"><span class="scms-metric-label">Pending Cards</span><strong class="scms-metric-value">â€”</strong><small class="scms-metric-note">Card workflow not available</small></span>
          </article>
        </section>

        <section class="scms-panel-grid" aria-label="School overview">
          <article class="scms-panel">
            <header class="scms-panel-heading"><h2>Student &amp; Staff Registration Trend</h2><span class="scms-period-select">This Year <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m7 10 5 5 5-5"/></svg></span></header>
            <div class="scms-chart-legend"><span class="scms-legend-item"><i class="scms-legend-mark"></i>Students</span><span class="scms-legend-item"><i class="scms-legend-mark purple"></i>Staff</span></div>
            <svg class="scms-chart" viewBox="0 0 520 190" preserveAspectRatio="none" role="img" aria-label="Illustrative registration chart; no student records are available">
              <defs><linearGradient id="chartFill" x1="0" x2="0" y1="0" y2="1"><stop offset="0" stop-color="#3b82f6" stop-opacity=".12"/><stop offset="1" stop-color="#3b82f6" stop-opacity=".01"/></linearGradient></defs>
              <path class="gridline" d="M30 10H510M30 46H510M30 82H510M30 118H510M30 154H510M30 10V154M78 10V154M126 10V154M174 10V154M222 10V154M270 10V154M318 10V154M366 10V154M414 10V154M462 10V154M510 10V154"/>
              <text x="0" y="157">0</text><text x="0" y="121">50</text><text x="0" y="85">100</text><text x="0" y="49">150</text><text x="0" y="13">200</text>
              <path class="chart-fill" d="M30 111 62 108 94 99 126 103 158 91 190 78 222 78 254 77 286 62 318 48 350 34 382 61 414 70 446 68 478 65 510 65V154H30Z"/>
              <path class="chart-blue" d="M30 111 62 108 94 99 126 103 158 91 190 78 222 78 254 77 286 62 318 48 350 34 382 61 414 70 446 68 478 65 510 65"/>
              <path class="chart-purple" d="M30 136 62 132 94 128 126 133 158 123 190 121 222 125 254 117 286 108 318 98 350 88 382 92 414 101 446 96 478 91 510 86"/>
              <g><circle class="point-blue" cx="30" cy="111" r="3"/><circle class="point-blue" cx="94" cy="99" r="3"/><circle class="point-blue" cx="158" cy="91" r="3"/><circle class="point-blue" cx="222" cy="78" r="3"/><circle class="point-blue" cx="286" cy="62" r="3"/><circle class="point-blue" cx="350" cy="34" r="3"/><circle class="point-blue" cx="414" cy="70" r="3"/><circle class="point-blue" cx="478" cy="65" r="3"/></g>
              <g><circle class="point-purple" cx="30" cy="136" r="3"/><circle class="point-purple" cx="94" cy="128" r="3"/><circle class="point-purple" cx="158" cy="123" r="3"/><circle class="point-purple" cx="222" cy="125" r="3"/><circle class="point-purple" cx="286" cy="108" r="3"/><circle class="point-purple" cx="350" cy="88" r="3"/><circle class="point-purple" cx="414" cy="101" r="3"/><circle class="point-purple" cx="478" cy="91" r="3"/></g>
              <text x="26" y="177">Jan</text><text x="74" y="177">Feb</text><text x="122" y="177">Mar</text><text x="170" y="177">Apr</text><text x="218" y="177">May</text><text x="266" y="177">Jun</text><text x="314" y="177">Jul</text><text x="362" y="177">Aug</text><text x="410" y="177">Sep</text><text x="458" y="177">Oct</text><text x="498" y="177">Dec</text>
            </svg>
            <div class="scms-chart-empty">Illustrative layout preview Â· live registration history is not available</div>
          </article>

          <article class="scms-panel">
            <header class="scms-panel-heading"><h2>Card Issuance Statistics</h2><span class="scms-period-select">This Year <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m7 10 5 5 5-5"/></svg></span></header>
            <div class="scms-issuance-body">
              <div class="scms-donut" aria-label="Illustrative card statistics preview"><span class="scms-donut-label"><strong>â€”</strong><span>Total Issued</span></span></div>
              <div class="scms-issuance-legend">
                <div><i class="scms-legend-dot"></i><span>Student Cards</span><small>Not available</small></div>
                <div><i class="scms-legend-dot purple"></i><span>Staff Cards</span><small>Not available</small></div>
              </div>
            </div>
          </article>

          <article class="scms-panel scms-quick-panel">
            <header class="scms-panel-heading"><h2>Quick Actions</h2></header>
            <div class="scms-quick-actions">
              <?php if ($canManageUsers): ?>
              <a href="users.php" class="scms-action scms-action-blue"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M9 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm-7 9v-1.5A5.5 5.5 0 0 1 7.5 14h3a5.5 5.5 0 0 1 5.5 5.5V21H2Zm17-10v3h-3v2h3v3h2v-3h3v-2h-3v-3h-2Z"/></svg>Manage Users</a>
              <?php else: ?>
              <span class="scms-action scms-action-blue is-unavailable"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M9 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm-6 9a6 6 0 0 1 6-6h3a6 6 0 0 1 6 6H3Z"/></svg>User Management</span>
              <?php endif; ?>
              <a href="home.php" class="scms-action scms-action-green"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1h-5v-7h-6v7H4a1 1 0 0 1-1-1V10Z"/></svg>Public Home</a>
              <a href="forgot-password.php" class="scms-action scms-action-purple"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>Account Help</a>
              <span class="scms-action scms-action-orange is-unavailable"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 9V3h12v6M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><path d="M6 14h12v7H6z"/></svg>Print Cards</span>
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
              <?php foreach ($recentUsers as $index => $recentUser): ?>
              <div class="scms-activity-row" data-search="<?= scms_escape($recentUser['first_name'] . ' ' . $recentUser['last_name'] . ' ' . $recentUser['role_name']) ?>">
                <span class="scms-activity-icon"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8ZM3 21v-1a6 6 0 0 1 6-6h6a6 6 0 0 1 6 6v1H3Zm16-13v3h-3v2h3v3h2v-3h3v-2h-3V8h-2Z"/></svg></span>
                <span class="scms-activity-copy"><strong><?= scms_escape($recentUser['first_name'] . ' ' . $recentUser['last_name']) ?> added</strong><small><?= scms_escape(ucwords(str_replace('_', ' ', $recentUser['role_name']))) ?> account</small></span>
                <time class="scms-activity-time" datetime="<?= scms_escape((new DateTimeImmutable($recentUser['created_at']))->format(DateTimeInterface::ATOM)) ?>"><?= scms_escape((new DateTimeImmutable($recentUser['created_at']))->format('M j')) ?></time>
              </div>
              <?php endforeach; ?>
              <?php endif; ?>
            </div>
          </article>

          <article class="scms-panel scms-expiring-panel">
            <header class="scms-panel-heading"><h2>Expiring Cards</h2><span class="scms-panel-link">View All</span></header>
            <div class="scms-empty-state"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 9h18M8 14h3"/></svg><strong>Card records aren't available yet</strong><span>Expiry dates will appear here when card management is added.</span></div>
          </article>

          <article class="scms-panel scms-school-panel">
            <div class="scms-school-card">
              <div class="scms-school-image" aria-hidden="true">
                <svg viewBox="0 0 80 80" fill="none"><path d="m8 33 32-20 32 20v36H8V33Z" fill="#eaf4ff"/><path d="M17 36h46v33H17V36Z" fill="#f9fcff"/><path d="M27 43h8v9h-8zm18 0h8v9h-8zM27 57h8v12h-8zm18 0h8v12h-8z" fill="#83a9d2"/><path d="m4 33 36-23 36 23" stroke="#fff" stroke-width="4" stroke-linecap="round" stroke-linejoin="round"/><path d="M13 69h54" stroke="#fff" stroke-width="3"/></svg>
              </div>
              <div class="scms-school-title">
                <span class="scms-school-crest"><svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m12 2 9 4v6c0 5-3.8 8.5-9 10-5.2-1.5-9-5-9-10V6l9-4Z" fill="currentColor"/><path d="m12 6 1.5 4.2 4.5.2-3.5 2.8 1.2 4.3-3.7-2.5-3.7 2.5 1.2-4.3L6 10.4l4.5-.2L12 6Z" fill="#d8e8ff"/></svg></span>
                <span class="scms-school-title-copy"><strong><?= scms_escape($schoolName) ?></strong><small>School identity management</small></span>
              </div>
            </div>
            <div class="scms-school-details">
              <div class="scms-school-detail"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 10c0 5-8 12-8 12S4 15 4 10a8 8 0 1 1 16 0Z"/><circle cx="12" cy="10" r="2.5"/></svg><span><strong>School</strong><small><?= scms_escape($schoolName) ?></small></span></div>
              <div class="scms-school-detail"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3a15 15 0 0 1 0 18m0-18a15 15 0 0 0 0 18"/></svg><span><strong>Workspace</strong><small><?= $isSuperAdmin ? 'Platform administration' : 'Secure school workspace' ?></small></span></div>
              <div class="scms-school-detail"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6Z"/><path d="m19.4 15 .1.1a1.8 1.8 0 0 1-2.5 2.5l-.1-.1a1.8 1.8 0 0 0-3.1 1.3v.2a1.8 1.8 0 0 1-3.6 0v-.2a1.8 1.8 0 0 0-3.1-1.3l-.1.1a1.8 1.8 0 0 1-2.5-2.5l.1-.1a1.8 1.8 0 0 0-1.3-3.1h-.2a1.8 1.8 0 0 1 0-3.6h.2a1.8 1.8 0 0 0 1.3-3.1l-.1-.1a1.8 1.8 0 0 1 2.5-2.5l.1.1a1.8 1.8 0 0 0 3.1-1.3v-.2a1.8 1.8 0 0 1 3.6 0v.2a1.8 1.8 0 0 0 3.1 1.3l.1-.1a1.8 1.8 0 0 1 2.5 2.5l-.1.1a1.8 1.8 0 0 0 1.3 3.1h.2a1.8 1.8 0 0 1 0 3.6h-.2a1.8 1.8 0 0 0-1.3 3.1Z"/></svg><span><strong>Accounts</strong><small><?= number_format($totalUsers) ?> active workspace accounts</small></span></div>
            </div>
          </article>
        </section>

        <footer class="scms-footer">
          <span class="scms-footer-left"><span>School ID Manager</span><span>v1.0</span><span>Secure</span><span>Reliable</span><span>For a Better Tomorrow</span></span>
          <span class="scms-footer-right">Last login: <?= scms_escape($currentDate->format('M j, Y')) ?> &nbsp;|&nbsp; <?= scms_escape($currentDate->format('g:i A')) ?></span>
        </footer>
      </main>
    </div>
  </div>
  <script>
    (function () {
      const toggle = document.getElementById('sidebarToggle');
      const sidebar = document.getElementById('sidebar');
      const search = document.getElementById('dashboardSearch');
      const recentAccounts = document.getElementById('recentAccounts');

      if (toggle && sidebar) {
        toggle.addEventListener('click', function () {
          const isOpen = sidebar.classList.toggle('is-open');
          toggle.setAttribute('aria-expanded', String(isOpen));
        });
      }

      if (search && recentAccounts) {
        search.addEventListener('input', function () {
          const query = search.value.trim().toLocaleLowerCase();
          recentAccounts.querySelectorAll('.scms-activity-row').forEach(function (row) {
            row.hidden = !row.dataset.search.toLocaleLowerCase().includes(query);
          });
        });
      }
    })();
  </script>
</body>
</html>
