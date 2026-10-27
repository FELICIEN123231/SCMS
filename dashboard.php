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
$schoolInfo = null;
$totalStudents = 0;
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
            "SELECT COUNT(*) FROM schools WHERE status != 'archived'"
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
        ? 'WHERE u.status = \'active\''
        : 'WHERE u.school_id = :school_id AND u.status = \'active\'';
    $metricsStatement = $database->prepare(
        'SELECT COUNT(*) AS total_users,
                COALESCE(SUM(CASE WHEN r.name = \'student\' THEN 1 ELSE 0 END), 0) AS total_students,
                COALESCE(SUM(CASE WHEN r.name IN (\'teacher\', \'staff\', \'registrar\') THEN 1 ELSE 0 END), 0) AS total_staff
         FROM users u
         JOIN roles r ON r.id = u.role_id
         ' . $tenantFilter
    );
    $metricsStatement->execute($isSuperAdmin ? [] : ['school_id' => scms_current_tenant()]);
    $metrics = $metricsStatement->fetch();
    if ($metrics !== false) {
        $totalUsers = (int) $metrics['total_users'];
        $totalStudents = (int) $metrics['total_students'];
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
  <?php if ($isSuperAdmin): ?>
  <div class="platform-dashboard">
    <aside class="platform-sidebar" id="sidebar" aria-label="Super administrator navigation">
      <a href="dashboard.php" class="platform-brand">
        <svg class="platform-brand-mark" viewBox="0 0 48 48" fill="none" aria-hidden="true">
          <path d="M24 4 45 15.5 24 27 3 15.5 24 4Z" fill="currentColor"/>
          <path d="M9 19v12l15 9 15-9V19L24 28 9 19Z" fill="currentColor"/>
          <path d="M42 18v12" stroke="#dceaff" stroke-width="2.5" stroke-linecap="round"/>
        </svg>
        <span class="platform-brand-copy"><strong>School ID Manager</strong><small>Super Admin Panel</small></span>
      </a>

      <nav class="platform-nav" aria-label="Platform navigation">
        <a href="dashboard.php" class="platform-nav-item is-current" aria-current="page">
          <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M3 10.5 12 3l9 7.5v10a.5.5 0 0 1-.5.5h-5.7v-6h-5.6v6H3.5a.5.5 0 0 1-.5-.5v-10Z"/></svg><span>Dashboard</span>
        </a>
        <span class="platform-nav-heading">School Management</span>
        <a href="school%20management.php" class="platform-nav-item"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 3a4 4 0 1 0 0 8 4 4 0 0 0 0-8ZM3 20v-1a6 6 0 0 1 6-6h6a6 6 0 0 1 6 6v1H3Z"/></svg><span>Schools</span><svg class="platform-nav-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m9 18 6-6-6-6"/></svg></a>
        <span class="platform-nav-item is-disabled" aria-disabled="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M12 8v4l3 2"/><circle cx="12" cy="12" r="9"/><path d="M3 5h3M18 5h3"/></svg><span>School Settings</span></span>
        <span class="platform-nav-item is-disabled" aria-disabled="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="17" rx="2"/><path d="M16 2v4M8 2v4M3 9h18"/></svg><span>Academic Years</span></span>
        <span class="platform-nav-item is-disabled" aria-disabled="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="8" height="7" rx="1"/><rect x="13" y="4" width="8" height="7" rx="1"/><rect x="3" y="13" width="8" height="7" rx="1"/><rect x="13" y="13" width="8" height="7" rx="1"/></svg><span>Classes &amp; Streams</span></span>
        <span class="platform-nav-item is-disabled" aria-disabled="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 4h16v16H4zM8 8h8M8 12h8M8 16h5"/></svg><span>Departments</span></span>
        <span class="platform-nav-heading">People Management</span>
        <span class="platform-nav-item is-disabled" aria-disabled="true"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 12a4.5 4.5 0 1 0 0-9 4.5 4.5 0 0 0 0 9Zm-8 9v-1.5A6.5 6.5 0 0 1 10.5 13h3a6.5 6.5 0 0 1 6.5 6.5V21H4Z"/></svg><span>Students</span><svg class="platform-nav-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m9 18 6-6-6-6"/></svg></span>
        <span class="platform-nav-item is-disabled" aria-disabled="true"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8ZM3 21v-1a6 6 0 0 1 6-6h6a6 6 0 0 1 6 6v1H3Z"/></svg><span>Staff</span><svg class="platform-nav-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m9 18 6-6-6-6"/></svg></span>
        <span class="platform-nav-item is-disabled" aria-disabled="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="3" width="16" height="18" rx="2"/><path d="M8 8h8M8 12h8M8 16h5"/></svg><span>Bulk Import</span></span>
        <span class="platform-nav-heading">Card Management</span>
        <span class="platform-nav-item is-disabled" aria-disabled="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="3" width="16" height="18" rx="2"/><path d="M8 8h8M8 12h5"/></svg><span>Card Templates</span><svg class="platform-nav-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m9 18 6-6-6-6"/></svg></span>
        <span class="platform-nav-item is-disabled" aria-disabled="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 9h18M8 15h3"/></svg><span>Generate Cards</span><svg class="platform-nav-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m9 18 6-6-6-6"/></svg></span>
        <span class="platform-nav-item is-disabled" aria-disabled="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 9V3h12v6M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><path d="M6 14h12v7H6z"/></svg><span>Print Cards</span><svg class="platform-nav-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m9 18 6-6-6-6"/></svg></span>
        <span class="platform-nav-item is-disabled" aria-disabled="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="3" width="16" height="18" rx="2"/><path d="M8 8h8M8 12h8M8 16h5"/></svg><span>Card Records</span></span>
        <span class="platform-nav-heading">System Administration</span>
        <a href="users.php" class="platform-nav-item"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="8.5" cy="7" r="4"/><path d="M20 8v6m3-3h-6"/></svg><span>Users &amp; Permissions</span><svg class="platform-nav-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m9 18 6-6-6-6"/></svg></a>
        <span class="platform-nav-item is-disabled" aria-disabled="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3 3 7v5c0 5 4 8 9 9 5-1 9-4 9-9V7l-9-4Z"/><path d="m9 12 2 2 4-5"/></svg><span>Roles</span><svg class="platform-nav-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m9 18 6-6-6-6"/></svg></span>
        <span class="platform-nav-item is-disabled" aria-disabled="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg><span>Audit Logs</span></span>
        <span class="platform-nav-heading">Reports &amp; Analytics</span>
        <span class="platform-nav-item is-disabled" aria-disabled="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" aria-hidden="true"><path d="M5 3h10l4 4v14H5z"/><path d="M14 3v5h5M8 16h2v2H8zm4-4h2v6h-2zm4-2h2v8h-2z"/></svg><span>Reports</span></span>
        <span class="platform-nav-item is-disabled" aria-disabled="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" aria-hidden="true"><path d="M3 20V10h5v10M10 20V4h5v16m2 0v-7h4v7M2 20h20"/></svg><span>Analytics</span></span>
      </nav>

      <div class="platform-sidebar-bottom">
        <div class="platform-user-chip">
          <span class="platform-avatar" aria-hidden="true"><?= scms_escape($initials) ?></span>
          <span class="platform-user-copy"><strong><?= scms_escape($user['first_name'] . ' ' . $user['last_name']) ?></strong><small>System Administrator</small></span>
        </div>
        <span class="platform-nav-item is-disabled" aria-disabled="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21v-2a8 8 0 0 1 16 0v2"/></svg><span>My Account</span></span>
        <form action="logout.php" method="post" class="platform-logout">
          <input type="hidden" name="csrf_token" value="<?= scms_escape(scms_csrf_token()) ?>">
          <button type="submit"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 17l5-5-5-5m5 5H3"/><path d="M12 3h7a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-7"/></svg><span>Logout</span></button>
        </form>
      </div>
    </aside>

    <div class="platform-main">
      <header class="platform-topbar">
        <button type="button" class="platform-menu-toggle" id="sidebarToggle" aria-label="Toggle navigation" aria-expanded="false">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M3 6h18M3 12h18M3 18h18"/></svg>
        </button>
        <label class="platform-search">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="10.8" cy="10.8" r="7.2"/><path d="m16 16 4.5 4.5"/></svg>
          <input id="platformSearch" type="search" placeholder="Search schools, students, staff, or card number..." aria-label="Search schools and activity">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="10.8" cy="10.8" r="7.2"/><path d="m16 16 4.5 4.5"/></svg>
        </label>
        <span class="platform-topbar-spacer"></span>
        <button type="button" class="platform-notification" aria-label="Notifications">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9"/><path d="M10 21h4"/></svg>
          <span class="platform-notification-count">!</span>
        </button>
        <div class="platform-profile">
          <span class="platform-avatar" aria-hidden="true"><?= scms_escape($initials) ?></span>
          <span class="platform-profile-copy"><strong><?= scms_escape($user['first_name'] . ' ' . $user['last_name']) ?></strong><small>System Administrator</small></span>
          <svg class="platform-profile-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m7 10 5 5 5-5"/></svg>
        </div>
      </header>

      <main class="platform-content">
        <section class="platform-page-heading">
          <div><h1>Super Admin Dashboard</h1><p>Manage all schools, users, and system settings from one place.</p></div>
          <div class="platform-heading-tools">
            <span class="platform-year"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18M8 14h3"/></svg>Academic Year: <?= scms_escape($academicYear) ?></span>
            <span class="platform-today"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18"/></svg><?= scms_escape($currentDate->format('M j, Y')) ?></span>
          </div>
        </section>

        <section class="platform-kpis" aria-label="Platform metrics">
          <article class="platform-kpi kpi-blue"><span class="platform-kpi-icon"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2 2 7v2h20V7L12 2ZM4 11v8H2v2h20v-2h-2v-8h-4v8h-2v-8h-4v8H8v-8H4Zm4-5v2h8V6h-8Z"/></svg></span><span class="platform-kpi-copy"><span class="platform-kpi-label">Total Schools</span><strong class="platform-kpi-value"><?= number_format($platformStats['schools']) ?></strong><small class="platform-kpi-note is-unavailable">Active schools</small></span></article>
          <article class="platform-kpi kpi-green"><span class="platform-kpi-icon"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 12a4.5 4.5 0 1 0 0-9 4.5 4.5 0 0 0 0 9ZM3 21v-1a6 6 0 0 1 6-6h6a6 6 0 0 1 6 6v1H3Z"/></svg></span><span class="platform-kpi-copy"><span class="platform-kpi-label">Total Students</span><strong class="platform-kpi-value"><?= number_format($platformStats['students']) ?></strong><small class="platform-kpi-note is-unavailable">Student accounts</small></span></article>
          <article class="platform-kpi kpi-purple"><span class="platform-kpi-icon"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M9 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm-6 9v-1a6 6 0 0 1 6-6h3a6 6 0 0 1 6 6v1H3Zm14-17.7a4 4 0 0 1 0 7.4 5.8 5.8 0 0 1 4 5.5v.8h-2v-.8a4 4 0 0 0-3-3.9 6 6 0 0 0 1-9Z"/></svg></span><span class="platform-kpi-copy"><span class="platform-kpi-label">Total Staff</span><strong class="platform-kpi-value"><?= number_format($platformStats['staff']) ?></strong><small class="platform-kpi-note is-unavailable">Staff accounts</small></span></article>
          <article class="platform-kpi kpi-teal"><span class="platform-kpi-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="M2 9h20M7 15h3"/></svg></span><span class="platform-kpi-copy"><span class="platform-kpi-label">Cards Issued</span><strong class="platform-kpi-value">&mdash;</strong><small class="platform-kpi-note is-unavailable">Card module not available</small></span></article>
          <article class="platform-kpi kpi-orange"><span class="platform-kpi-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 9V3h12v6M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><path d="M6 14h12v7H6z"/></svg></span><span class="platform-kpi-copy"><span class="platform-kpi-label">Pending Cards</span><strong class="platform-kpi-value">&mdash;</strong><small class="platform-kpi-note is-unavailable">Card module not available</small></span></article>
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
                      <span class="platform-bar-item" style="height:<?= $studentHeight ?>%"><b><?= number_format((int) $platformSchool['students']) ?></b></span>
                      <span class="platform-bar-item is-staff" style="height:<?= $staffHeight ?>%"><b><?= number_format((int) $platformSchool['staff']) ?></b></span>
                    </div>
                    <span class="platform-bar-label"><?= scms_escape($platformSchool['name']) ?></span>
                  </div>
                  <?php endforeach; ?>
                </div>
              </div>
              <?php endif; ?>
            </section>

            <section class="platform-panel" id="platform-schools">
              <header class="platform-panel-header"><h2>Schools Overview</h2><a href="school%20management.php" class="platform-panel-link">View All Schools <span aria-hidden="true">ÃƒÂ¢Ã¢â‚¬Â Ã¢â‚¬â„¢</span></a></header>
              <div class="platform-school-table-wrap">
                <table class="platform-school-table">
                  <thead><tr><th>#</th><th>School Name</th><th>Type</th><th>Students</th><th>Staff</th><th>Cards Issued</th><th>Status</th><th>Actions</th></tr></thead>
                  <tbody>
                    <?php if ($platformSchools === []): ?>
                    <tr><td colspan="8" class="platform-empty-row">No active schools are available.</td></tr>
                    <?php else: ?>
                    <?php foreach ($platformSchools as $index => $platformSchool): ?>
                    <tr data-platform-search="<?= scms_escape($platformSchool['name'] . ' ' . $platformSchool['status']) ?>" data-school-id="<?= (int) $platformSchool['id'] ?>">
                      <td class="school-number"><?= $index + 1 ?></td><td class="platform-school-name"><?= scms_escape($platformSchool['name']) ?></td><td>&mdash;</td><td><?= number_format((int) $platformSchool['students']) ?></td><td><?= number_format((int) $platformSchool['staff']) ?></td><td>&mdash;</td><td><span class="platform-school-status"><?= scms_escape(ucfirst($platformSchool['status'])) ?></span></td><td><a class="platform-school-view" href="school%20management.php?school=<?= (int) $platformSchool['id'] ?>">View</a></td>
                    </tr>
                    <?php endforeach; ?>
                    <?php endif; ?>
                  </tbody>
                </table>
              </div>
            </section>

            <section class="platform-panel">
              <header class="platform-panel-header"><h2>Card Issuance Trend (Last 6 Months)</h2></header>
              <div class="platform-trend-legend"><span><i></i>Generated</span><span><i class="purple"></i>Printed</span></div>
              <div class="platform-trend-placeholder"><strong>Card issuance data isn't available yet</strong><span>Card generation and print history will appear here when card management is implemented.</span></div>
            </section>
          </div>

          <div class="platform-column">
            <section class="platform-panel">
              <header class="platform-panel-header"><h2>Card Status Overview</h2></header>
              <div class="platform-donut-body">
                <div class="platform-donut is-empty"><span class="platform-donut-center"><strong>ÃƒÆ’Ã†â€™Ãƒâ€ Ã¢â‚¬â„¢ÃƒÆ’Ã¢â‚¬Å¡Ãƒâ€šÃ‚Â¢ÃƒÆ’Ã†â€™Ãƒâ€šÃ‚Â¢ÃƒÆ’Ã‚Â¢ÃƒÂ¢Ã¢â‚¬Å¡Ã‚Â¬Ãƒâ€¦Ã‚Â¡ÃƒÆ’Ã¢â‚¬Å¡Ãƒâ€šÃ‚Â¬ÃƒÆ’Ã†â€™Ãƒâ€šÃ‚Â¢ÃƒÆ’Ã‚Â¢ÃƒÂ¢Ã¢â€šÂ¬Ã…Â¡Ãƒâ€šÃ‚Â¬ÃƒÆ’Ã¢â‚¬Å¡Ãƒâ€šÃ‚Â</strong><span>Total Cards</span></span></div>
                <div class="platform-donut-legend">
                  <div><i></i><span>Active</span><small>ÃƒÆ’Ã†â€™Ãƒâ€ Ã¢â‚¬â„¢ÃƒÆ’Ã¢â‚¬Å¡Ãƒâ€šÃ‚Â¢ÃƒÆ’Ã†â€™Ãƒâ€šÃ‚Â¢ÃƒÆ’Ã‚Â¢ÃƒÂ¢Ã¢â‚¬Å¡Ã‚Â¬Ãƒâ€¦Ã‚Â¡ÃƒÆ’Ã¢â‚¬Å¡Ãƒâ€šÃ‚Â¬ÃƒÆ’Ã†â€™Ãƒâ€šÃ‚Â¢ÃƒÆ’Ã‚Â¢ÃƒÂ¢Ã¢â€šÂ¬Ã…Â¡Ãƒâ€šÃ‚Â¬ÃƒÆ’Ã¢â‚¬Å¡Ãƒâ€šÃ‚Â</small></div>
                  <div><i class="orange"></i><span>Expired</span><small>ÃƒÆ’Ã†â€™Ãƒâ€ Ã¢â‚¬â„¢ÃƒÆ’Ã¢â‚¬Å¡Ãƒâ€šÃ‚Â¢ÃƒÆ’Ã†â€™Ãƒâ€šÃ‚Â¢ÃƒÆ’Ã‚Â¢ÃƒÂ¢Ã¢â‚¬Å¡Ã‚Â¬Ãƒâ€¦Ã‚Â¡ÃƒÆ’Ã¢â‚¬Å¡Ãƒâ€šÃ‚Â¬ÃƒÆ’Ã†â€™Ãƒâ€šÃ‚Â¢ÃƒÆ’Ã‚Â¢ÃƒÂ¢Ã¢â€šÂ¬Ã…Â¡Ãƒâ€šÃ‚Â¬ÃƒÆ’Ã¢â‚¬Å¡Ãƒâ€šÃ‚Â</small></div>
                  <div><i class="red"></i><span>Revoked</span><small>ÃƒÆ’Ã†â€™Ãƒâ€ Ã¢â‚¬â„¢ÃƒÆ’Ã¢â‚¬Å¡Ãƒâ€šÃ‚Â¢ÃƒÆ’Ã†â€™Ãƒâ€šÃ‚Â¢ÃƒÆ’Ã‚Â¢ÃƒÂ¢Ã¢â‚¬Å¡Ã‚Â¬Ãƒâ€¦Ã‚Â¡ÃƒÆ’Ã¢â‚¬Å¡Ãƒâ€šÃ‚Â¬ÃƒÆ’Ã†â€™Ãƒâ€šÃ‚Â¢ÃƒÆ’Ã‚Â¢ÃƒÂ¢Ã¢â€šÂ¬Ã…Â¡Ãƒâ€šÃ‚Â¬ÃƒÆ’Ã¢â‚¬Å¡Ãƒâ€šÃ‚Â</small></div>
                  <div><i class="purple"></i><span>Lost</span><small>ÃƒÆ’Ã†â€™Ãƒâ€ Ã¢â‚¬â„¢ÃƒÆ’Ã¢â‚¬Å¡Ãƒâ€šÃ‚Â¢ÃƒÆ’Ã†â€™Ãƒâ€šÃ‚Â¢ÃƒÆ’Ã‚Â¢ÃƒÂ¢Ã¢â‚¬Å¡Ã‚Â¬Ãƒâ€¦Ã‚Â¡ÃƒÆ’Ã¢â‚¬Å¡Ãƒâ€šÃ‚Â¬ÃƒÆ’Ã†â€™Ãƒâ€šÃ‚Â¢ÃƒÆ’Ã‚Â¢ÃƒÂ¢Ã¢â€šÂ¬Ã…Â¡Ãƒâ€šÃ‚Â¬ÃƒÆ’Ã¢â‚¬Å¡Ãƒâ€šÃ‚Â</small></div>
                  <div><i class="blue"></i><span>Damaged</span><small>ÃƒÆ’Ã†â€™Ãƒâ€ Ã¢â‚¬â„¢ÃƒÆ’Ã¢â‚¬Å¡Ãƒâ€šÃ‚Â¢ÃƒÆ’Ã†â€™Ãƒâ€šÃ‚Â¢ÃƒÆ’Ã‚Â¢ÃƒÂ¢Ã¢â‚¬Å¡Ã‚Â¬Ãƒâ€¦Ã‚Â¡ÃƒÆ’Ã¢â‚¬Å¡Ãƒâ€šÃ‚Â¬ÃƒÆ’Ã†â€™Ãƒâ€šÃ‚Â¢ÃƒÆ’Ã‚Â¢ÃƒÂ¢Ã¢â€šÂ¬Ã…Â¡Ãƒâ€šÃ‚Â¬ÃƒÆ’Ã¢â‚¬Å¡Ãƒâ€šÃ‚Â</small></div>
                </div>
              </div>
              <div class="platform-empty-state"><strong>Card tracking isn't configured</strong><span>Card statuses will be summarized here when the card module is available.</span></div>
            </section>

            <section class="platform-panel">
              <header class="platform-panel-header"><h2>Recent Activities <small>(System Wide)</small></h2><a href="#platform-activity" class="platform-panel-link">View All <span aria-hidden="true">ÃƒÆ’Ã†â€™Ãƒâ€ Ã¢â‚¬â„¢ÃƒÆ’Ã¢â‚¬Å¡Ãƒâ€šÃ‚Â¢ÃƒÆ’Ã†â€™Ãƒâ€šÃ‚Â¢ÃƒÆ’Ã‚Â¢ÃƒÂ¢Ã¢â€šÂ¬Ã…Â¡Ãƒâ€šÃ‚Â¬ÃƒÆ’Ã¢â‚¬Å¡Ãƒâ€šÃ‚Â ÃƒÆ’Ã†â€™Ãƒâ€šÃ‚Â¢ÃƒÆ’Ã‚Â¢ÃƒÂ¢Ã¢â€šÂ¬Ã…Â¡Ãƒâ€šÃ‚Â¬ÃƒÆ’Ã‚Â¢ÃƒÂ¢Ã¢â€šÂ¬Ã…Â¾Ãƒâ€šÃ‚Â¢</span></a></header>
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
                      $activityDetails .= ' ÃƒÆ’Ã†â€™Ãƒâ€ Ã¢â‚¬â„¢ÃƒÆ’Ã‚Â¢ÃƒÂ¢Ã¢â‚¬Å¡Ã‚Â¬Ãƒâ€¦Ã‚Â¡ÃƒÆ’Ã†â€™ÃƒÂ¢Ã¢â€šÂ¬Ã…Â¡ÃƒÆ’Ã¢â‚¬Å¡Ãƒâ€šÃ‚Â· ' . $platformLog['school_name'];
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
              <header class="platform-panel-header"><h2>School Distribution</h2><a href="school%20management.php" class="platform-panel-link">View All <span aria-hidden="true">ÃƒÂ¢Ã¢â‚¬Â Ã¢â‚¬â„¢</span></a></header>
              <?php if ($platformSchools === []): ?>
              <div class="platform-empty-state"><strong>No school data available</strong></div>
              <?php else: ?>
              <?php $distributionMaximum = max(1, max(array_map(static fn (array $school): int => (int) $school['students'], $platformSchools))); ?>
              <div class="platform-distribution-list">
                <?php foreach ($platformSchools as $platformSchool): ?>
                <?php $distributionWidth = max(2, (int) round(((int) $platformSchool['students'] / $distributionMaximum) * 100)); ?>
                <div class="platform-distribution-row" data-platform-search="<?= scms_escape($platformSchool['name']) ?>" data-school-id="<?= (int) $platformSchool['id'] ?>">
                  <span><?= scms_escape($platformSchool['name']) ?></span><span class="platform-distribution-track"><i class="platform-distribution-fill" style="width:<?= $distributionWidth ?>%"></i></span><strong><?= number_format((int) $platformSchool['students']) ?></strong>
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
                <span class="platform-action platform-action-purple is-unavailable"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M9 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm-6 9v-1a6 6 0 0 1 6-6h3a6 6 0 0 1 6 6v1H3Z"/></svg>View All Students</span>
                <a href="staff_management.php" class="platform-action platform-action-orange"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M9 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm-6 9v-1a6 6 0 0 1 6-6h3a6 6 0 0 1 6 6v1H3Zm14-17a4 4 0 0 1 0 7.5 6 6 0 0 1 4 5.5v1h-2v-1a4 4 0 0 0-3-3.9 6 6 0 0 0 1-9.1Z"/></svg>View All Staff</a>
                <?php if ($isSuperAdmin): ?><span class="platform-action platform-action-teal is-unavailable"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="m19.4 15 .1.1a1.8 1.8 0 0 1-2.5 2.5l-.1-.1a1.8 1.8 0 0 0-3.1 1.3v.2a1.8 1.8 0 0 1-3.6 0v-.2a1.8 1.8 0 0 0-3.1-1.3l-.1.1a1.8 1.8 0 0 1-2.5-2.5l.1-.1a1.8 1.8 0 0 0-1.3-3.1h-.2a1.8 1.8 0 0 1 0-3.6h.2a1.8 1.8 0 0 0 1.3-3.1l-.1-.1a1.8 1.8 0 0 1 2.5-2.5l.1.1a1.8 1.8 0 0 0 3.1-1.3v-.2a1.8 1.8 0 0 1 3.6 0v.2a1.8 1.8 0 0 0 3.1 1.3l.1-.1a1.8 1.8 0 0 1 2.5 2.5l-.1.1a1.8 1.8 0 0 0 1.3 3.1h.2a1.8 1.8 0 0 1 0 3.6h-.2a1.8 1.8 0 0 0-1.3 3.1Z"/></svg>System Settings</span><?php endif; ?>
              </div>
            </section>

            <section class="platform-panel">
              <header class="platform-panel-header"><h2>System Information</h2></header>
              <div class="platform-system-list">
                <div class="platform-system-row"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M3 21h18M5 21V7l7-4 7 4v14M9 10h1m4 0h1m-6 4h1m4 0h1M9 21v-4h6v4"/></svg><span>Total Schools</span><strong><?= number_format($platformStats['schools']) ?></strong></div>
                <div class="platform-system-row"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="9" cy="8" r="4"/><path d="M2 21v-2a7 7 0 0 1 14 0v2m2-9a4 4 0 0 0 0-8m1 11a6 6 0 0 1 3 5v1"/></svg><span>Total Users</span><strong><?= number_format($platformStats['users']) ?></strong></div>
                <div class="platform-system-row"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M12 3 3 7v5c0 5 4 8 9 9 5-1 9-4 9-9V7l-9-4Z"/><path d="m9 12 2 2 4-5"/></svg><span>Total Roles</span><strong><?= number_format($platformStats['roles']) ?></strong></div>
                <div class="platform-system-row"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v14c0 1.7 3.6 3 8 3s8-1.3 8-3V5M4 12c0 1.7 3.6 3 8 3s8-1.3 8-3"/></svg><span>Database Size</span><strong><?= $platformStats['database_size'] > 0 ? number_format($platformStats['database_size'] / 1048576, 1) . ' MB' : 'ÃƒÆ’Ã†â€™Ãƒâ€ Ã¢â‚¬â„¢ÃƒÆ’Ã¢â‚¬Å¡Ãƒâ€šÃ‚Â¢ÃƒÆ’Ã†â€™Ãƒâ€šÃ‚Â¢ÃƒÆ’Ã‚Â¢ÃƒÂ¢Ã¢â‚¬Å¡Ã‚Â¬Ãƒâ€¦Ã‚Â¡ÃƒÆ’Ã¢â‚¬Å¡Ãƒâ€šÃ‚Â¬ÃƒÆ’Ã†â€™Ãƒâ€šÃ‚Â¢ÃƒÆ’Ã‚Â¢ÃƒÂ¢Ã¢â€šÂ¬Ã…Â¡Ãƒâ€šÃ‚Â¬ÃƒÆ’Ã¢â‚¬Å¡Ãƒâ€šÃ‚Â' ?></strong></div>
                <div class="platform-system-row"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M5 3h10l4 4v14H5z"/><path d="M14 3v5h5M8 13h8M8 17h8"/></svg><span>Application Version</span><strong>1.0.0</strong></div>
                <div class="platform-system-row"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg><span>Last Backup</span><strong>Not configured</strong></div>
              </div>
            </section>

            <section class="platform-panel">
              <header class="platform-panel-header"><h2>Pending Requests</h2><span class="platform-panel-link">View All <span aria-hidden="true">ÃƒÆ’Ã†â€™Ãƒâ€ Ã¢â‚¬â„¢ÃƒÆ’Ã¢â‚¬Å¡Ãƒâ€šÃ‚Â¢ÃƒÆ’Ã†â€™Ãƒâ€šÃ‚Â¢ÃƒÆ’Ã‚Â¢ÃƒÂ¢Ã¢â€šÂ¬Ã…Â¡Ãƒâ€šÃ‚Â¬ÃƒÆ’Ã¢â‚¬Å¡Ãƒâ€šÃ‚Â ÃƒÆ’Ã†â€™Ãƒâ€šÃ‚Â¢ÃƒÆ’Ã‚Â¢ÃƒÂ¢Ã¢â€šÂ¬Ã…Â¡Ãƒâ€šÃ‚Â¬ÃƒÆ’Ã‚Â¢ÃƒÂ¢Ã¢â€šÂ¬Ã…Â¾Ãƒâ€šÃ‚Â¢</span></span></header>
              <div class="platform-empty-state"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="3" width="16" height="18" rx="2"/><path d="M8 8h8M8 12h8M8 16h5"/></svg><strong>Request tracking isn't configured</strong><span>Requests will appear here when an approvals workflow is available.</span></div>
            </section>
          </div>
        </div>

        <footer class="platform-footer"><span class="platform-footer-copy"><span>School ID Manager</span><span>v1.0</span><span>Super Admin Panel</span></span><span class="platform-footer-right">Secure &nbsp;ÃƒÆ’Ã†â€™Ãƒâ€ Ã¢â‚¬â„¢ÃƒÆ’Ã¢â‚¬Å¡Ãƒâ€šÃ‚Â¢ÃƒÆ’Ã†â€™Ãƒâ€šÃ‚Â¢ÃƒÆ’Ã‚Â¢ÃƒÂ¢Ã¢â‚¬Å¡Ã‚Â¬Ãƒâ€¦Ã‚Â¡ÃƒÆ’Ã¢â‚¬Å¡Ãƒâ€šÃ‚Â¬ÃƒÆ’Ã†â€™ÃƒÂ¢Ã¢â€šÂ¬Ã…Â¡ÃƒÆ’Ã¢â‚¬Å¡Ãƒâ€šÃ‚Â¢&nbsp; Reliable &nbsp;ÃƒÆ’Ã†â€™Ãƒâ€ Ã¢â‚¬â„¢ÃƒÆ’Ã¢â‚¬Å¡Ãƒâ€šÃ‚Â¢ÃƒÆ’Ã†â€™Ãƒâ€šÃ‚Â¢ÃƒÆ’Ã‚Â¢ÃƒÂ¢Ã¢â‚¬Å¡Ã‚Â¬Ãƒâ€¦Ã‚Â¡ÃƒÆ’Ã¢â‚¬Å¡Ãƒâ€šÃ‚Â¬ÃƒÆ’Ã†â€™ÃƒÂ¢Ã¢â€šÂ¬Ã…Â¡ÃƒÆ’Ã¢â‚¬Å¡Ãƒâ€šÃ‚Â¢&nbsp; For a Better Tomorrow</span></footer>
      </main>
    </div>
  </div>
  <?php else: ?>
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
        <span class="scms-nav-item is-disabled" aria-disabled="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="2"/><path d="M8 8h8M8 12h8M8 16h5"/></svg><span>Classes &amp; Departments</span><svg class="scms-nav-arrow" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m9 18 6-6-6-6"/></svg></span>
        <span class="scms-nav-item is-disabled" aria-disabled="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" aria-hidden="true"><path d="M4 3h11l5 5v13H4z"/><path d="M14 3v6h6M8 13h8M8 17h8"/></svg><span>Reports</span><svg class="scms-nav-arrow" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m9 18 6-6-6-6"/></svg></span>
        <span class="scms-nav-item is-disabled" aria-disabled="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 8v4l3 2"/></svg><span>School Settings</span></span>
        <?php if ($canManageUsers): ?>
        <a href="users.php" class="scms-nav-item">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="8.5" cy="7" r="4"/><path d="M20 8v6m3-3h-6"/></svg><span>Users &amp; Permissions</span>
        </a>
        <?php else: ?>
        <span class="scms-nav-item is-disabled" aria-disabled="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="8.5" cy="7" r="4"/></svg><span>Users &amp; Permissions</span></span>
        <?php endif; ?>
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
        <button type="button" class="scms-icon-button" aria-label="Notifications are not configured">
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
            <span class="scms-metric-copy"><span class="scms-metric-label">Total Students</span><strong class="scms-metric-value"><?= number_format($totalStudents) ?></strong><small class="scms-metric-note"><?= $totalStudents > 0 ? 'Active student accounts' : 'No student accounts yet' ?></small></span>
          </article>
          <article class="scms-metric-card metric-purple">
            <span class="scms-metric-icon"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M9 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm-6 9v-1a6 6 0 0 1 6-6h3a6 6 0 0 1 6 6v1H3Zm14-17.7a4 4 0 0 1 0 7.4 5.8 5.8 0 0 1 4 5.5v.8h-2v-.8a4 4 0 0 0-3-3.9 6 6 0 0 0 1-9Z"/></svg></span>
            <span class="scms-metric-copy"><span class="scms-metric-label">Total Staff</span><strong class="scms-metric-value"><?= number_format($totalStaff) ?></strong><small class="scms-metric-note">Active staff accounts</small></span>
          </article>
          <article class="scms-metric-card metric-green">
            <span class="scms-metric-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="M2 9h20M7 15h3"/></svg></span>
            <span class="scms-metric-copy"><span class="scms-metric-label">Cards Issued</span><strong class="scms-metric-value">&mdash;</strong><small class="scms-metric-note scms-note-unavailable">Card management not available</small></span>
          </article>
          <article class="scms-metric-card metric-orange">
            <span class="scms-metric-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 8v4l3 2"/><circle cx="12" cy="12" r="9"/></svg></span>
            <span class="scms-metric-copy"><span class="scms-metric-label">Pending Cards</span><strong class="scms-metric-value">&mdash;</strong><small class="scms-metric-note scms-note-unavailable">Card workflow not available</small></span>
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
              <text x="26" y="177">Jan</text><text x="70" y="177">Feb</text><text x="114" y="177">Mar</text><text x="158" y="177">Apr</text><text x="202" y="177">May</text><text x="246" y="177">Jun</text><text x="290" y="177">Jul</text><text x="334" y="177">Aug</text><text x="378" y="177">Sep</text><text x="422" y="177">Oct</text><text x="466" y="177">Nov</text><text x="500" y="177">Dec</text>
            </svg>
            <div class="scms-chart-empty">Illustrative chart preview &middot; live registration history is not available</div>
          </article>

          <article class="scms-panel">
            <header class="scms-panel-heading"><h2>Card Issuance Statistics</h2><span class="scms-period-select">This Year <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m7 10 5 5 5-5"/></svg></span></header>
            <div class="scms-issuance-body">
              <div class="scms-donut scms-donut-unavailable" aria-label="Card statistics are not available"><span class="scms-donut-label"><strong>&mdash;</strong><span>Total Issued</span></span></div>
              <div class="scms-issuance-legend">
                <div><i class="scms-legend-dot"></i><span>Student Cards</span><small>Not available</small></div>
                <div><i class="scms-legend-dot purple"></i><span>Staff Cards</span><small>Not available</small></div>
              </div>
            </div>
          </article>

          <article class="scms-panel scms-quick-panel">
            <header class="scms-panel-heading"><h2>Quick Actions</h2></header>
            <div class="scms-quick-actions">
              <?php if (scms_has_permission("students.create")): ?><a href="register-student.php" class="scms-action scms-action-blue"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M9 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm-7 9v-1.5A5.5 5.5 0 0 1 7.5 14h3a5.5 5.5 0 0 1 5.5 5.5V21H2Zm17-10v3h-3v2h3v3h2v-3h3v-2h-3v-3h-2Z"/></svg>Register Student</a><?php else: ?><span class="scms-action scms-action-blue is-unavailable" aria-disabled="true"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M9 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm-7 9v-1.5A5.5 5.5 0 0 1 7.5 14h3a5.5 5.5 0 0 1 5.5 5.5V21H2Zm17-10v3h-3v2h3v3h2v-3h3v-2h-3v-3h-2Z"/></svg>Register Student</span><?php endif; ?>
              <?php if (scms_has_permission("staff.create")): ?><a href="staff_management.php" class="scms-action scms-action-green"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M9 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm-6 9v-1a6 6 0 0 1 6-6h3a6 6 0 0 1 6 6v1H3Zm14-17a4 4 0 0 1 0 7.5 6 6 0 0 1 4 5.5v1h-2v-1a4 4 0 0 0-3-3.9 6 6 0 0 0 1-9.1Z"/></svg>Register Staff</a><?php else: ?><span class="scms-action scms-action-green is-unavailable" aria-disabled="true"><svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M9 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm-6 9v-1a6 6 0 0 1 6-6h3a6 6 0 0 1 6 6v1H3Zm14-17a4 4 0 0 1 0 7.5 6 6 0 0 1 4 5.5v1h-2v-1a4 4 0 0 0-3-3.9 6 6 0 0 0 1-9.1Z"/></svg>Register Staff</span><?php endif; ?>
              <?php if (scms_has_permission("cards.generate")): ?><a href="generate-card.php" class="scms-action scms-action-purple"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="M2 9h20M7 15h3"/></svg>Generate Card</a><?php else: ?><span class="scms-action scms-action-purple is-unavailable" aria-disabled="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="M2 9h20M7 15h3"/></svg>Generate Card</span><?php endif; ?>
              <?php if (scms_has_permission("cards.print")): ?><a href="print-cards.php" class="scms-action scms-action-orange"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 9V3h12v6M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><path d="M6 14h12v7H6z"/></svg>Print Cards</a><?php else: ?><span class="scms-action scms-action-orange is-unavailable" aria-disabled="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 9V3h12v6M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><path d="M6 14h12v7H6z"/></svg>Print Cards</span><?php endif; ?>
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

          <article class="scms-panel scms-expiring-panel">
            <header class="scms-panel-heading"><h2>Expiring Cards</h2><span class="scms-panel-link">View All</span></header>
            <table class="scms-expiring-table">
              <thead><tr><th>Name</th><th>Type</th><th>Expiry Date</th><th>Status</th></tr></thead>
              <tbody><tr><td colspan="4"><div class="scms-expiring-empty">Card expiry details will appear here when card management is available.</div></td></tr></tbody>
            </table>
          </article>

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
        </section>

        <footer class="scms-footer">
          <span class="scms-footer-left"><span>School ID Manager</span><span>v1.0</span><span>Secure</span><span>Reliable</span><span>For a Better Tomorrow</span></span>
          <span class="scms-footer-right">Last login: <?= scms_escape($currentDate->format('M j, Y')) ?> &nbsp;|&nbsp; <?= scms_escape($currentDate->format('g:i A')) ?></span>
        </footer>
      </main>
    </div>
  </div>
  <?php endif; ?>
  <script>
    (function () {
      const toggles = document.querySelectorAll('#sidebarToggle');
      const sidebar = document.getElementById('sidebar');
      const search = document.getElementById('dashboardSearch');
      const recentAccounts = document.getElementById('recentAccounts');
      const platformSearch = document.getElementById('platformSearch');
      const schoolFilter = document.getElementById('schoolFilter');

      toggles.forEach(function (toggle) {
        if (toggle && sidebar) {
          toggle.addEventListener('click', function () {
            const isOpen = sidebar.classList.toggle('is-open');
            toggle.setAttribute('aria-expanded', String(isOpen));
          });
        }
      });

      if (search && recentAccounts) {
        search.addEventListener('input', function () {
          const query = search.value.trim().toLocaleLowerCase();
          recentAccounts.querySelectorAll('.scms-activity-row').forEach(function (row) {
            row.hidden = !row.dataset.search.toLocaleLowerCase().includes(query);
          });
        });
      }

      // Notification button handlers
      document.querySelectorAll('.scms-icon-button, .platform-notification').forEach(function (btn) {
        btn.addEventListener('click', function () {
          alert('Notifications are not configured yet.');
        });
      });

      if (platformSearch || schoolFilter) {
        const applyPlatformFilters = function () {
          const query = platformSearch ? platformSearch.value.trim().toLocaleLowerCase() : '';
          const schoolId = schoolFilter ? schoolFilter.value : 'all';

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
      }
    })();
  </script>
</body>
</html>
