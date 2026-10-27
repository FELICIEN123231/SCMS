<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
$user = scms_require_auth();

if ($user['role'] !== 'super_admin') {
    http_response_code(403);
    exit('You do not have permission to manage schools.');
}

$plans = ['free', 'standard', 'premium'];
$statuses = ['active', 'suspended', 'archived'];
$notice = '';
$error = '';
$formValues = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!scms_csrf_is_valid($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        $error = 'Your session could not be verified. Refresh the page and try again.';
    } else {
        $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
        $database = scms_database();

        if ($action === 'archive') {
            $schoolIdInput = $_POST['school_id'] ?? null;
            $schoolId = is_scalar($schoolIdInput) ? filter_var((string) $schoolIdInput, FILTER_VALIDATE_INT) : false;
            if ($schoolId === false || $schoolId < 1) {
                http_response_code(422);
                $error = 'Select a valid school to archive.';
            } else {
                try {
                    $statement = $database->prepare(
                        "UPDATE schools SET status = 'archived' WHERE id = :id AND status != 'archived'"
                    );
                    $statement->execute(['id' => $schoolId]);
                    if ($statement->rowCount() === 0) {
                        http_response_code(404);
                        $error = 'The school was not found or is already archived.';
                    } else {
                        scms_audit_log('school_archived', 'school', $schoolId);
                        header('Location: school%20management.php?school=' . $schoolId . '&notice=archived');
                        exit;
                    }
                } catch (PDOException $exception) {
                    error_log('SCMS school archive error: ' . $exception->getMessage());
                    http_response_code(503);
                    $error = 'The school could not be archived right now. Please try again later.';
                }
            }
        } elseif ($action === 'create' || $action === 'update') {
            $schoolIdInput = $_POST['school_id'] ?? null;
            $schoolId = is_scalar($schoolIdInput) ? filter_var((string) $schoolIdInput, FILTER_VALIDATE_INT) : false;
            $name = trim(is_string($_POST['name'] ?? null) ? $_POST['name'] : '');
            $slug = strtolower(trim(is_string($_POST['slug'] ?? null) ? $_POST['slug'] : ''));
            $plan = is_string($_POST['plan'] ?? null) ? $_POST['plan'] : '';
            $status = is_string($_POST['status'] ?? null) ? $_POST['status'] : '';
            $timezone = trim(is_string($_POST['timezone'] ?? null) ? $_POST['timezone'] : '');
            $maxStudentsInput = $_POST['max_students'] ?? null;
            $maxStaffInput = $_POST['max_staff'] ?? null;
            $maxStudents = is_scalar($maxStudentsInput) ? filter_var((string) $maxStudentsInput, FILTER_VALIDATE_INT) : false;
            $maxStaff = is_scalar($maxStaffInput) ? filter_var((string) $maxStaffInput, FILTER_VALIDATE_INT) : false;
            $formValues = [
                'action' => $action,
                'school_id' => $schoolId === false ? '' : (string) $schoolId,
                'name' => $name,
                'slug' => $slug,
                'plan' => $plan,
                'status' => $status,
                'timezone' => $timezone,
                'max_students' => is_scalar($maxStudentsInput) ? (string) $maxStudentsInput : '',
                'max_staff' => is_scalar($maxStaffInput) ? (string) $maxStaffInput : '',
            ];

            if ($action === 'update' && ($schoolId === false || $schoolId < 1)) {
                http_response_code(422);
                $error = 'Select a valid school to update.';
            } elseif (
                $name === ''
                || strlen($name) > 200
                || !preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug)
                || strlen($slug) > 100
                || !in_array($plan, $plans, true)
                || !in_array($status, $statuses, true)
                || strlen($timezone) > 50
                || $maxStudents === false
                || $maxStudents < 0
                || $maxStaff === false
                || $maxStaff < 0
            ) {
                http_response_code(422);
                $error = 'Check the school name, code, plan, status, timezone, and account limits.';
            } else {
                try {
                    if ($action === 'create') {
                        $statement = $database->prepare(
                            'INSERT INTO schools (name, slug, plan, status, timezone, max_students, max_staff)
                             VALUES (:name, :slug, :plan, :status, :timezone, :max_students, :max_staff)'
                        );
                        $statement->execute([
                            'name' => $name,
                            'slug' => $slug,
                            'plan' => $plan,
                            'status' => $status,
                            'timezone' => $timezone !== '' ? $timezone : 'UTC',
                            'max_students' => $maxStudents,
                            'max_staff' => $maxStaff,
                        ]);
                        $schoolId = (int) $database->lastInsertId();
                        scms_audit_log('school_created', 'school', $schoolId);
                    } else {
                        $statement = $database->prepare(
                            'UPDATE schools
                             SET name = :name, slug = :slug, plan = :plan, status = :status,
                                 timezone = :timezone, max_students = :max_students, max_staff = :max_staff
                             WHERE id = :id'
                        );
                        $statement->execute([
                            'name' => $name,
                            'slug' => $slug,
                            'plan' => $plan,
                            'status' => $status,
                            'timezone' => $timezone !== '' ? $timezone : 'UTC',
                            'max_students' => $maxStudents,
                            'max_staff' => $maxStaff,
                            'id' => $schoolId,
                        ]);
                        if ($statement->rowCount() === 0) {
                            $existsStatement = $database->prepare('SELECT id FROM schools WHERE id = :id');
                            $existsStatement->execute(['id' => $schoolId]);
                            if ($existsStatement->fetchColumn() === false) {
                                http_response_code(404);
                                $error = 'The school could not be found.';
                            }
                        }
                        if ($error === '') {
                            scms_audit_log('school_updated', 'school', $schoolId);
                        }
                    }

                    if ($error === '') {
                        header('Location: school%20management.php?school=' . $schoolId . '&notice=' . $action);
                        exit;
                    }
                } catch (PDOException $exception) {
                    error_log('SCMS school save error: ' . $exception->getMessage());
                    if ($exception->getCode() === '23000') {
                        http_response_code(409);
                        $error = 'That school code is already in use.';
                    } else {
                        http_response_code(503);
                        $error = 'School details could not be saved right now. Please try again later.';
                    }
                }
            }
        } else {
            http_response_code(400);
            $error = 'The requested school action is not supported.';
        }
    }
}

$noticeMessages = [
    'created' => 'School created successfully.',
    'update' => 'School details saved successfully.',
    'archived' => 'School archived. Its records have been retained.',
];
$noticeKey = is_string($_GET['notice'] ?? null) ? $_GET['notice'] : '';
$notice = $noticeMessages[$noticeKey] ?? '';

try {
    $database = scms_database();
    $schoolsStatement = $database->query(
        "SELECT s.id, s.name, s.slug, s.timezone, s.status, s.plan, s.max_students, s.max_staff,
                s.created_at, s.updated_at,
                COUNT(DISTINCT CASE WHEN r.name = 'student' AND u.status = 'active' THEN u.id END) AS students,
                COUNT(DISTINCT CASE WHEN r.name IN ('teacher', 'staff', 'registrar') AND u.status = 'active' THEN u.id END) AS staff
         FROM schools s
         LEFT JOIN users u ON u.school_id = s.id
         LEFT JOIN roles r ON r.id = u.role_id
         GROUP BY s.id, s.name, s.slug, s.timezone, s.status, s.plan, s.max_students, s.max_staff,
                  s.created_at, s.updated_at
         ORDER BY s.name"
    );
    $schools = $schoolsStatement->fetchAll();
} catch (PDOException $exception) {
    error_log('SCMS school management database error: ' . $exception->getMessage());
    http_response_code(503);
    exit('School management is temporarily unavailable. Please try again later.');
}

$schoolCounts = ['active' => 0, 'suspended' => 0, 'archived' => 0];
$planCounts = array_fill_keys($plans, 0);
foreach ($schools as $school) {
    $status = (string) $school['status'];
    $plan = (string) $school['plan'];
    if (isset($schoolCounts[$status])) {
        $schoolCounts[$status]++;
    }
    if (isset($planCounts[$plan])) {
        $planCounts[$plan]++;
    }
}

$requestedSchoolId = filter_var($_GET['school'] ?? null, FILTER_VALIDATE_INT);
$selectedSchool = null;
foreach ($schools as $school) {
    if ($requestedSchoolId !== false && $requestedSchoolId !== null && (int) $school['id'] === $requestedSchoolId) {
        $selectedSchool = $school;
        break;
    }
}
if ($selectedSchool === null && $schools !== []) {
    $selectedSchool = $schools[0];
}

$initials = strtoupper(substr($user['first_name'], 0, 1) . substr($user['last_name'], 0, 1));
$recentSchools = $schools;
usort($recentSchools, static fn (array $left, array $right): int => strcmp((string) $right['updated_at'], (string) $left['updated_at']));
$dateToday = new DateTimeImmutable('now');
$activeAngle = count($schools) > 0 ? (int) round($schoolCounts['active'] / count($schools) * 360) : 0;
$suspendedAngle = count($schools) > 0 ? (int) round($schoolCounts['suspended'] / count($schools) * 360) : 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#102a43">
  <title>Schools Management | SCMS</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="assets/css/normalize.css">
  <link rel="stylesheet" href="styles.css">
  <link rel="stylesheet" href="school-management.css">
</head>
<body class="school-management-body">
<div class="school-management">
  <aside class="school-sidebar" id="schoolSidebar" aria-label="Super administrator navigation">
    <a class="school-brand" href="dashboard.php">
      <svg viewBox="0 0 48 48" fill="none" aria-hidden="true"><path d="M24 4 45 15.5 24 27 3 15.5 24 4Z" fill="currentColor"/><path d="M9 19v12l15 9 15-9V19L24 28 9 19Z" fill="currentColor"/><path d="M42 18v12" stroke="#dceaff" stroke-width="2.5" stroke-linecap="round"/></svg>
      <span><strong>School ID Manager</strong><small>Super Admin Panel</small></span>
    </a>
    <nav class="school-nav" aria-label="Platform navigation">
      <a href="dashboard.php" class="school-nav-link"><span class="school-nav-icon">⌂</span>Dashboard</a>
      <a href="school%20management.php" class="school-nav-link is-current" aria-current="page"><span class="school-nav-icon">▦</span>Schools</a>
      <a href="users.php" class="school-nav-link"><span class="school-nav-icon">♙</span>Users &amp; Permissions</a>
      <span class="school-nav-link is-disabled"><span class="school-nav-icon">▣</span>Roles &amp; Access Control</span>
      <span class="school-nav-link is-disabled"><span class="school-nav-icon">▤</span>Global Card Templates</span>
      <span class="school-nav-link is-disabled"><span class="school-nav-icon">▥</span>Reports &amp; Analytics</span>
      <span class="school-nav-link is-disabled"><span class="school-nav-icon">◷</span>System-Wide Audit Logs</span>
      <span class="school-nav-link is-disabled"><span class="school-nav-icon">▦</span>Academic Years</span>
      <span class="school-nav-link is-disabled"><span class="school-nav-icon">⚙</span>System Settings</span>
      <span class="school-nav-link is-disabled"><span class="school-nav-icon">▣</span>Backup &amp; System Health</span>
    </nav>
    <div class="school-sidebar-bottom">
      <span class="school-nav-link is-disabled"><span class="school-nav-icon">♙</span>My Account</span>
      <form action="logout.php" method="post">
        <input type="hidden" name="csrf_token" value="<?= scms_escape(scms_csrf_token()) ?>">
        <button class="school-nav-link school-logout" type="submit"><span class="school-nav-icon">⇥</span>Logout</button>
      </form>
    </div>
  </aside>

  <div class="school-main">
    <header class="school-topbar">
      <button class="school-menu-toggle" id="schoolMenuToggle" type="button" aria-label="Toggle navigation" aria-expanded="false">☰</button>
      <label class="school-global-search"><span aria-hidden="true">⌕</span><input id="globalSearch" type="search" placeholder="Search schools, users, or anything..." aria-label="Search schools"><span aria-hidden="true">⌕</span></label>
      <span class="school-topbar-spacer"></span>
      <span class="school-notifications" aria-label="Notifications">♧</span>
      <span class="school-user-avatar" aria-hidden="true"><?= scms_escape($initials) ?></span>
      <span class="school-user-copy"><strong><?= scms_escape($user['first_name'] . ' ' . $user['last_name']) ?></strong><small>System Administrator</small></span>
      <span class="school-user-chevron" aria-hidden="true">⌄</span>
    </header>

    <main class="school-content">
      <header class="school-page-heading">
        <div class="school-page-title">
          <span class="school-title-icon" aria-hidden="true">▦</span>
          <div><h1>Schools Management</h1><p>Manage all registered schools in the system. Add, edit, or manage school status.</p></div>
        </div>
        <a class="school-button school-button-primary" href="add_school.php"><span aria-hidden="true">＋</span> Add New School</a>
      </header>

      <?php if ($notice !== ''): ?><div class="school-feedback is-success" role="status"><?= scms_escape($notice) ?></div><?php endif; ?>
      <?php if ($error !== ''): ?><div class="school-feedback is-error" role="alert"><?= scms_escape($error) ?></div><?php endif; ?>

      <section class="school-metrics" aria-label="School statistics">
        <article class="school-metric metric-blue"><span class="school-metric-icon">▦</span><span><small>Total Schools</small><strong><?= number_format(count($schools)) ?></strong><em><?= number_format(count($schools)) ?> registered</em></span></article>
        <article class="school-metric metric-green"><span class="school-metric-icon">✓</span><span><small>Active Schools</small><strong><?= number_format($schoolCounts['active']) ?></strong><em><?= count($schools) > 0 ? number_format((int) round($schoolCounts['active'] / count($schools) * 100)) . '% of schools' : 'No schools yet' ?></em></span></article>
        <article class="school-metric metric-orange"><span class="school-metric-icon">Ⅱ</span><span><small>Suspended Schools</small><strong><?= number_format($schoolCounts['suspended']) ?></strong><em>Currently suspended</em></span></article>
        <article class="school-metric metric-red"><span class="school-metric-icon">⊘</span><span><small>Archived Schools</small><strong><?= number_format($schoolCounts['archived']) ?></strong><em>Records retained</em></span></article>
      </section>

      <section class="school-management-grid" aria-label="School directory and selected school">
        <div class="school-directory">
          <div class="school-filters">
            <label class="school-filter-search"><span aria-hidden="true">⌕</span><input id="schoolSearch" type="search" placeholder="Search by school name, code, or timezone..." aria-label="Search schools"><span aria-hidden="true">⌕</span></label>
            <label class="school-select-label"><span class="visually-hidden">Filter by status</span><select id="statusFilter"><option value="all">All Statuses</option><option value="active">Active</option><option value="suspended">Suspended</option><option value="archived">Archived</option></select></label>
            <label class="school-select-label"><span class="visually-hidden">Filter by plan</span><select id="planFilter"><option value="all">All Plans</option><option value="free">Free</option><option value="standard">Standard</option><option value="premium">Premium</option></select></label>
            <label class="school-select-label"><span class="visually-hidden">Sort schools</span><select id="sortFilter"><option value="name">Sort: School name</option><option value="recent">Sort: Recently updated</option><option value="students">Sort: Students</option></select></label>
          </div>

          <div class="school-table-card">
            <div class="school-table-heading"><h2>Schools <span id="schoolCount">(<?= number_format(count($schools)) ?>)</span></h2><span class="school-date-label"><?= scms_escape($dateToday->format('M j, Y')) ?></span></div>
            <div class="school-table-scroll">
              <table class="school-table">
                <thead><tr><th>#</th><th>School Name</th><th>School Code</th><th>Timezone</th><th>Students</th><th>Staff</th><th>Status</th><th>Actions</th></tr></thead>
                <tbody id="schoolTableBody">
                <?php foreach ($schools as $index => $school): ?>
                  <?php
                  $schoolStatus = (string) $school['status'];
                  $schoolPlan = (string) $school['plan'];
                  $searchValue = strtolower((string) $school['name'] . ' ' . (string) $school['slug'] . ' ' . (string) $school['timezone']);
                  $rowData = [
                      'id' => (int) $school['id'],
                      'name' => (string) $school['name'],
                      'slug' => (string) $school['slug'],
                      'timezone' => (string) $school['timezone'],
                      'status' => $schoolStatus,
                      'plan' => $schoolPlan,
                      'students' => (int) $school['students'],
                      'staff' => (int) $school['staff'],
                      'max_students' => (int) $school['max_students'],
                      'max_staff' => (int) $school['max_staff'],
                      'created_at' => (string) $school['created_at'],
                      'updated_at' => (string) $school['updated_at'],
                  ];
                  ?>
                  <tr data-school-row data-id="<?= (int) $school['id'] ?>" data-name="<?= scms_escape((string) $school['name']) ?>" data-search="<?= scms_escape($searchValue) ?>" data-status="<?= scms_escape($schoolStatus) ?>" data-plan="<?= scms_escape($schoolPlan) ?>" data-students="<?= (int) $school['students'] ?>" data-updated="<?= scms_escape((string) $school['updated_at']) ?>" data-school="<?= scms_escape(json_encode($rowData, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) ?: '{}') ?>" <?= (int) $school['id'] === (int) ($selectedSchool['id'] ?? 0) ? 'data-selected="true"' : '' ?>>
                    <td class="school-row-index"><?= $index + 1 ?></td>
                    <td><span class="school-table-name"><span class="school-row-logo" aria-hidden="true"><?= scms_escape(strtoupper(substr((string) $school['name'], 0, 2))) ?></span><strong><?= scms_escape((string) $school['name']) ?></strong></span></td>
                    <td><?= scms_escape((string) $school['slug']) ?></td>
                    <td><?= scms_escape((string) $school['timezone']) ?></td>
                    <td><?= number_format((int) $school['students']) ?></td>
                    <td><?= number_format((int) $school['staff']) ?></td>
                    <td><span class="school-status status-<?= scms_escape($schoolStatus) ?>"><?= scms_escape(ucfirst($schoolStatus)) ?></span></td>
                    <td><div class="school-row-actions">
                      <a class="school-icon-button" href="school%20management.php?school=<?= (int) $school['id'] ?>" aria-label="View <?= scms_escape((string) $school['name']) ?>" title="View details">◉</a>
                      <a class="school-icon-button" href="edit_school.php?id=<?= (int) $school['id'] ?>" aria-label="Edit <?= scms_escape((string) $school['name']) ?>" title="Edit school">✎</a>
                      <?php if ($schoolStatus !== 'archived'): ?>
                      <form method="post" class="school-archive-form" data-school-name="<?= scms_escape((string) $school['name']) ?>">
                        <input type="hidden" name="csrf_token" value="<?= scms_escape(scms_csrf_token()) ?>">
                        <input type="hidden" name="action" value="archive">
                        <input type="hidden" name="school_id" value="<?= (int) $school['id'] ?>">
                        <button class="school-icon-button is-more" type="submit" aria-label="Archive <?= scms_escape((string) $school['name']) ?>" title="Archive school">⋯</button>
                      </form>
                      <?php endif; ?>
                    </div></td>
                  </tr>
                <?php endforeach; ?>
                </tbody>
              </table>
              <div class="school-empty-state" id="schoolEmptyState" <?= $schools === [] ? '' : 'hidden' ?>><strong>No schools found</strong><span>Adjust your search or filters, or add a new school.</span></div>
            </div>
            <div class="school-table-footer"><span id="schoolPageSummary">Showing 0 schools</span><div class="school-pagination"><button id="previousPage" type="button" aria-label="Previous page" disabled>‹</button><span id="pageNumber">1</span><button id="nextPage" type="button" aria-label="Next page" disabled>›</button></div></div>
          </div>
        </div>

        <aside class="school-detail-column">
          <section class="school-detail-card" aria-labelledby="school-details-heading">
            <div class="school-detail-heading"><h2 id="school-details-heading">School Details</h2><span class="school-detail-kebab" aria-hidden="true">⋯</span></div>
            <div id="schoolDetailContent">
              <?php if ($selectedSchool !== null): ?>
              <div class="school-detail-identity"><span class="school-detail-logo" aria-hidden="true"><?= scms_escape(strtoupper(substr((string) $selectedSchool['name'], 0, 2))) ?></span><div><h3 id="selectedSchoolName"><?= scms_escape((string) $selectedSchool['name']) ?></h3><span class="school-status status-<?= scms_escape((string) $selectedSchool['status']) ?>"><?= scms_escape(ucfirst((string) $selectedSchool['status'])) ?></span></div></div>
              <dl class="school-detail-list">
                <div><dt><span aria-hidden="true">▦</span>School Code</dt><dd><?= scms_escape((string) $selectedSchool['slug']) ?></dd></div>
                <div><dt><span aria-hidden="true">⌖</span>Timezone</dt><dd><?= scms_escape((string) $selectedSchool['timezone']) ?></dd></div>
                <div><dt><span aria-hidden="true">♧</span>Plan</dt><dd><?= scms_escape(ucfirst((string) $selectedSchool['plan'])) ?></dd></div>
                <div><dt><span aria-hidden="true">▣</span>Account Limits</dt><dd><?= number_format((int) $selectedSchool['max_students']) ?> students · <?= number_format((int) $selectedSchool['max_staff']) ?> staff</dd></div>
                <div><dt><span aria-hidden="true">◷</span>Last Updated</dt><dd><?= scms_escape((new DateTimeImmutable((string) $selectedSchool['updated_at']))->format('M j, Y')) ?></dd></div>
                <div><dt><span aria-hidden="true">▦</span>Academic Year</dt><dd><?= $dateToday->format('Y') ?> - <?= $dateToday->modify('+1 year')->format('Y') ?></dd></div>
              </dl>
              <div class="school-detail-buttons"><a class="school-button school-button-primary" href="edit_school.php?id=<?= (int) $selectedSchool['id'] ?>">Edit School</a><a class="school-button school-button-outline" href="#schoolDetailContent">View Details</a></div>
              <?php else: ?>
              <div class="school-empty-detail"><strong>No school selected</strong><span>Create a school or choose a record from the list.</span></div>
              <?php endif; ?>
            </div>
          </section>
          <?php if ($selectedSchool !== null): ?>
          <section class="school-statistics-card">
            <h2>School Statistics</h2>
            <div class="school-statistics-grid">
              <article class="school-stat student-stat"><span aria-hidden="true">♙</span><small>Students</small><strong><?= number_format((int) $selectedSchool['students']) ?></strong></article>
              <article class="school-stat staff-stat"><span aria-hidden="true">♧</span><small>Staff</small><strong><?= number_format((int) $selectedSchool['staff']) ?></strong></article>
              <article class="school-stat plan-stat"><span aria-hidden="true">▣</span><small>Plan</small><strong><?= scms_escape(ucfirst((string) $selectedSchool['plan'])) ?></strong></article>
              <article class="school-stat limit-stat"><span aria-hidden="true">◷</span><small>Created</small><strong><?= scms_escape((new DateTimeImmutable((string) $selectedSchool['created_at']))->format('M Y')) ?></strong></article>
            </div>
          </section>
          <?php endif; ?>
        </aside>
      </section>

      <section class="school-insights" aria-label="School overview">
        <article class="school-insight-card school-status-overview">
          <h2>School Status Overview</h2>
          <div class="school-status-overview-content">
            <div class="school-donut<?= $schools === [] ? ' is-empty' : '' ?>" role="img" aria-label="<?= count($schools) ?> schools: <?= $schoolCounts['active'] ?> active, <?= $schoolCounts['suspended'] ?> suspended, <?= $schoolCounts['archived'] ?> archived" style="--active-angle:<?= $activeAngle ?>deg;--suspended-angle:<?= $activeAngle + $suspendedAngle ?>deg"><strong><?= number_format(count($schools)) ?><small>Schools</small></strong></div>
            <ul class="school-legend">
              <?php foreach (['active' => 'Active', 'suspended' => 'Suspended', 'archived' => 'Archived'] as $statusKey => $statusLabel): ?>
              <li><i class="legend-<?= scms_escape($statusKey) ?>"></i><span><?= $statusLabel ?></span><strong><?= number_format($schoolCounts[$statusKey]) ?> <small>(<?= count($schools) > 0 ? (int) round($schoolCounts[$statusKey] / count($schools) * 100) : 0 ?>%)</small></strong></li>
              <?php endforeach; ?>
            </ul>
          </div>
        </article>
        <article class="school-insight-card school-plan-overview">
          <h2>Schools by Plan</h2>
          <div class="school-plan-bars">
            <?php foreach (['free' => 'Free', 'standard' => 'Standard', 'premium' => 'Premium'] as $planKey => $planLabel): ?>
            <?php $planPercent = count($schools) > 0 ? (int) round($planCounts[$planKey] / count($schools) * 100) : 0; ?>
            <div class="school-plan-row"><span><?= scms_escape($planLabel) ?></span><div><i style="width:<?= $planPercent ?>%"></i></div><strong><?= number_format($planCounts[$planKey]) ?></strong></div>
            <?php endforeach; ?>
          </div>
        </article>
        <article class="school-insight-card school-recent-activity">
          <div class="school-insight-heading"><h2>Recently Updated</h2><span>Latest school records</span></div>
          <ul>
            <?php foreach (array_slice($recentSchools, 0, 4) as $school): ?>
            <li><span class="school-activity-mark" aria-hidden="true">↻</span><span><strong><?= scms_escape((string) $school['name']) ?></strong><small><?= scms_escape(ucfirst((string) $school['status'])) ?> · <?= scms_escape(ucfirst((string) $school['plan'])) ?> plan</small></span><time datetime="<?= scms_escape((string) $school['updated_at']) ?>"><?= scms_escape((new DateTimeImmutable((string) $school['updated_at']))->format('M j')) ?></time></li>
            <?php endforeach; ?>
            <?php if ($schools === []): ?><li class="school-no-activity">No school records to show yet.</li><?php endif; ?>
          </ul>
        </article>
      </section>
    </main>
  </div>
</div>

<dialog class="school-modal" id="schoolModal" aria-labelledby="schoolModalTitle" data-reopen="<?= $error !== '' && $formValues !== null ? 'true' : 'false' ?>">
  <form method="post" id="schoolForm">
    <input type="hidden" name="csrf_token" value="<?= scms_escape(scms_csrf_token()) ?>">
    <input type="hidden" name="action" id="schoolFormAction" value="<?= scms_escape($formValues['action'] ?? 'create') ?>">
    <input type="hidden" name="school_id" id="schoolFormId" value="<?= scms_escape($formValues['school_id'] ?? '') ?>">
    <header class="school-modal-heading"><div><p>School record</p><h2 id="schoolModalTitle">Add New School</h2></div><button type="button" class="school-modal-close" data-close-modal aria-label="Close dialog">×</button></header>
    <div class="school-form-grid">
      <label class="school-form-field school-form-full">School name<input name="name" id="schoolNameInput" type="text" maxlength="200" value="<?= scms_escape($formValues['name'] ?? '') ?>" required></label>
      <label class="school-form-field">School code<input name="slug" id="schoolSlugInput" type="text" maxlength="100" pattern="[a-z0-9]+(-[a-z0-9]+)*" value="<?= scms_escape($formValues['slug'] ?? '') ?>" required><small>Use lowercase letters, numbers, and hyphens.</small></label>
      <label class="school-form-field">Timezone<input name="timezone" id="schoolTimezoneInput" type="text" maxlength="50" value="<?= scms_escape($formValues['timezone'] ?? 'UTC') ?>"></label>
      <label class="school-form-field">Plan<select name="plan" id="schoolPlanInput"><?php foreach ($plans as $planOption): ?><option value="<?= scms_escape($planOption) ?>" <?= ($formValues['plan'] ?? 'free') === $planOption ? 'selected' : '' ?>><?= scms_escape(ucfirst($planOption)) ?></option><?php endforeach; ?></select></label>
      <label class="school-form-field">Status<select name="status" id="schoolStatusInput"><?php foreach ($statuses as $statusOption): ?><option value="<?= scms_escape($statusOption) ?>" <?= ($formValues['status'] ?? 'active') === $statusOption ? 'selected' : '' ?>><?= scms_escape(ucfirst($statusOption)) ?></option><?php endforeach; ?></select></label>
      <label class="school-form-field">Student limit<input name="max_students" id="schoolMaxStudentsInput" type="number" min="0" step="1" value="<?= scms_escape($formValues['max_students'] ?? '500') ?>" required></label>
      <label class="school-form-field">Staff limit<input name="max_staff" id="schoolMaxStaffInput" type="number" min="0" step="1" value="<?= scms_escape($formValues['max_staff'] ?? '50') ?>" required></label>
    </div>
    <footer class="school-modal-actions"><button type="button" class="school-button school-button-outline" data-close-modal>Cancel</button><button type="submit" class="school-button school-button-primary" id="schoolSubmitButton"><?= ($formValues['action'] ?? 'create') === 'update' ? 'Save Changes' : 'Create School' ?></button></footer>
  </form>
</dialog>
<script src="school-management.js" defer></script>
</body>
</html>
