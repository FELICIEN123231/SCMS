<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

$user = scms_require_auth();
$isSuperAdmin = ($user['role'] ?? '') === 'super_admin';
$canCreateStudent = $isSuperAdmin || scms_has_permission('students.create');
$canEditStudent = $isSuperAdmin || scms_has_permission('students.edit');
$canDeleteStudent = $isSuperAdmin || scms_has_permission('students.delete');

if (!$isSuperAdmin && !scms_has_permission('students.view')) {
    http_response_code(403);
    exit('You do not have permission to view student records.');
}

try {
$database = scms_database();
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

$schoolIds = array_map(static fn (array $school): int => (int) $school['id'], $schools);
$schoolValue = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'
    ? ($_POST['school_id'] ?? null)
    : ($_GET['school_id'] ?? null);
$requestedSchoolId = filter_var($schoolValue, FILTER_VALIDATE_INT);
$selectedSchoolId = $isSuperAdmin ? 0 : (int) ($tenantSchoolId ?? 0);
if ($requestedSchoolId !== false && $requestedSchoolId !== null && in_array((int) $requestedSchoolId, $schoolIds, true)) {
    $selectedSchoolId = (int) $requestedSchoolId;
}

$notice = is_string($_SESSION['scms_flash_success'] ?? null) ? $_SESSION['scms_flash_success'] : '';
$error = is_string($_SESSION['scms_flash_error'] ?? null) ? $_SESSION['scms_flash_error'] : '';
unset($_SESSION['scms_flash_success'], $_SESSION['scms_flash_error']);
$csrfToken = scms_csrf_token();
$searchTerm = is_string($_GET['search'] ?? null) ? trim($_GET['search']) : '';
if (strlen($searchTerm) > 200) {
    http_response_code(400);
    exit('The search term must not exceed 200 characters.');
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    $studentId = filter_var($_POST['student_id'] ?? null, FILTER_VALIDATE_INT);
    $postedSchoolId = filter_var($_POST['school_id'] ?? null, FILTER_VALIDATE_INT);

    if (!scms_csrf_is_valid($_POST['csrf_token'] ?? null)) {
        $error = 'Your session is invalid or expired. Please refresh the page and try again.';
    } elseif ($action !== 'delete') {
        http_response_code(400);
        exit('Unsupported student action.');
    } elseif ($postedSchoolId === false || $postedSchoolId === null || !in_array((int) $postedSchoolId, $schoolIds, true)) {
        $error = 'The selected school is invalid.';
    } elseif (!$canDeleteStudent) {
        $error = 'You do not have permission to delete student records.';
    } elseif ($studentId === false || $studentId === null || $studentId < 1) {
        $error = 'The selected student record is invalid.';
    } else {
        $selectedSchoolId = (int) $postedSchoolId;
        $deleteStatement = $database->prepare('DELETE FROM students WHERE id = :id AND school_id = :school_id');
        $deleteStatement->execute(['id' => $studentId, 'school_id' => $selectedSchoolId]);
        if ($deleteStatement->rowCount() > 0) {
            scms_audit_log('student_deleted', 'student', (int) $studentId, [
                'school_id' => $selectedSchoolId,
                'deleted_by' => $user['id'],
            ], $selectedSchoolId);
            $_SESSION['scms_flash_success'] = 'The student record was deleted successfully.';
            header('Location: students.php?school_id=' . $selectedSchoolId);
            exit;
        }
        $error = 'The student record no longer exists.';
    }
}

$schoolName = ($isSuperAdmin && $selectedSchoolId === 0) ? 'All Registered Schools' : 'School';
foreach ($schools as $school) {
    if ((int) $school['id'] === $selectedSchoolId) {
        $schoolName = (string) $school['name'];
        break;
    }
}

$studentQuery = 'SELECT s.id, s.first_name, s.last_name, s.profile_image_path, s.admission_number,
                        s.email, s.status, c.class_name, c.section, schools.name AS school_name
                 FROM students s
                 INNER JOIN schools ON schools.id = s.school_id
                 INNER JOIN school_classes c ON c.id = s.class_id AND c.school_id = s.school_id';
$studentConditions = [];
$studentParams = [];
if ($selectedSchoolId > 0) {
    $studentConditions[] = 's.school_id = :school_id';
    $studentParams['school_id'] = $selectedSchoolId;
}
if ($searchTerm !== '') {
    $studentConditions[] = '(
        s.first_name LIKE :first_name_search OR s.last_name LIKE :last_name_search OR
        s.admission_number LIKE :admission_search OR c.class_name LIKE :class_search OR
        c.section LIKE :section_search OR s.email LIKE :email_search OR s.guardian_name LIKE :guardian_search
    )';
    $searchValue = '%' . $searchTerm . '%';
    $studentParams['first_name_search'] = $searchValue;
    $studentParams['last_name_search'] = $searchValue;
    $studentParams['admission_search'] = $searchValue;
    $studentParams['class_search'] = $searchValue;
    $studentParams['section_search'] = $searchValue;
    $studentParams['email_search'] = $searchValue;
    $studentParams['guardian_search'] = $searchValue;
}
if ($studentConditions !== []) {
    $studentQuery .= ' WHERE ' . implode(' AND ', $studentConditions);
}
$studentQuery .= ' ORDER BY s.last_name, s.first_name';
$studentStatement = $database->prepare($studentQuery);
$studentStatement->execute($studentParams);
$studentRows = $studentStatement->fetchAll();

$summaryCounts = ['total' => count($studentRows), 'active' => 0, 'transferred' => 0, 'graduated' => 0];
$classCounts = [];
foreach ($studentRows as $student) {
    $status = (string) $student['status'];
    if (isset($summaryCounts[$status])) {
        $summaryCounts[$status]++;
    }
    $className = (string) $student['class_name'];
    $classCounts[$className] = ($classCounts[$className] ?? 0) + 1;
}
arsort($classCounts);

$safe = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
} catch (PDOException $exception) {
    error_log('SCMS students page database error: ' . $exception->getMessage());
    http_response_code(503);
    exit('Student information is temporarily unavailable. Please try again later.');
} catch (RuntimeException $exception) {
    error_log('SCMS students page configuration error: ' . $exception->getMessage());
    http_response_code(503);
    exit('Student information is temporarily unavailable. Please try again later.');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Students Management</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="stylesheet" href="assets/css/staff.css">
    <link rel="stylesheet" href="assets/css/staff_management.css">
</head>
<body class="staff-management-page students-page">
<?php include __DIR__ . '/sidebar.php'; ?>
<div class="page-shell">
    <main class="content" data-students-dashboard
          data-endpoint="api/students.php"
          data-csrf-token="<?= $safe($csrfToken) ?>"
          data-can-edit="<?= $canEditStudent ? 'true' : 'false' ?>"
          data-can-delete="<?= $canDeleteStudent ? 'true' : 'false' ?>">
        <?php
        $topbarSearch = [
            'id' => 'students-global-search',
            'form' => 'students-search-form',
            'name' => 'search',
            'value' => $searchTerm,
            'label' => 'Search student records',
            'placeholder' => 'Search students by name, ID, or class...',
        ];
        include __DIR__ . '/includes/topbar.php';
        ?>

        <div class="page-header">
            <div>
                <div class="breadcrumb" aria-label="Breadcrumb">
                    <i class="fa-solid fa-house" aria-hidden="true"></i><span>/</span>
                    <span>All Students &amp; Staff</span><span>/</span><span class="current">Students</span>
                </div>
                <h1>Student Management</h1>
                <p>Register and manage student records, enrollment details, classes, and guardians.</p>
            </div>
            <?php if ($canCreateStudent): ?>
                <a class="cta" href="add_students.php?school_id=<?= $selectedSchoolId ?>">
                    <i class="fa-solid fa-plus" aria-hidden="true"></i> Add New Student
                </a>
            <?php endif; ?>
        </div>

        <div class="summary-grid">
            <div class="summary-card summary-total"><span class="summary-icon"><i class="fa-solid fa-users" aria-hidden="true"></i></span><div class="summary-copy"><span class="summary-label">Total Students</span><strong class="summary-value" data-student-summary="total"><?= $summaryCounts['total'] ?></strong><span class="summary-footer">Registered at this school</span></div></div>
            <div class="summary-card summary-active"><span class="summary-icon"><i class="fa-solid fa-check" aria-hidden="true"></i></span><div class="summary-copy"><span class="summary-label">Active Students</span><strong class="summary-value" data-student-summary="active"><?= $summaryCounts['active'] ?></strong><span class="summary-footer">Currently enrolled</span></div></div>
            <div class="summary-card summary-leave"><span class="summary-icon"><i class="fa-solid fa-right-from-bracket" aria-hidden="true"></i></span><div class="summary-copy"><span class="summary-label">Transferred</span><strong class="summary-value" data-student-summary="transferred"><?= $summaryCounts['transferred'] ?></strong><span class="summary-footer">Transferred student records</span></div></div>
            <div class="summary-card summary-suspended"><span class="summary-icon"><i class="fa-solid fa-graduation-cap" aria-hidden="true"></i></span><div class="summary-copy"><span class="summary-label">Graduated</span><strong class="summary-value" data-student-summary="graduated"><?= $summaryCounts['graduated'] ?></strong><span class="summary-footer">Completed enrollment</span></div></div>
        </div>

        <?php if ($notice !== ''): ?><div class="notice success" role="status"><?= $safe($notice) ?></div><?php endif; ?>
        <?php if ($error !== ''): ?><div class="notice error" role="alert"><?= $safe($error) ?></div><?php endif; ?>

        <div class="dashboard-grid">
            <div class="staff-main-column">
                <form id="students-search-form" method="get" action="students.php">
                    <div class="filter-toolbar">
                        <label class="filter-search"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i><input id="students-table-search" type="search" name="search" data-table-search value="<?= $safe($searchTerm) ?>" placeholder="Search by name, SDMS CODE, class, or guardian" aria-label="Search student list"></label>
                        <?php if ($isSuperAdmin): ?><select class="filter-select" name="school_id" data-school-select aria-label="Filter by school"><option value="0" <?= $selectedSchoolId === 0 ? 'selected' : '' ?>>All Schools</option><?php foreach ($schools as $school): ?><option value="<?= (int) $school['id'] ?>" <?= (int) $school['id'] === $selectedSchoolId ? 'selected' : '' ?>><?= $safe($school['name']) ?></option><?php endforeach; ?></select><?php else: ?><input type="hidden" name="school_id" value="<?= $selectedSchoolId ?>"><?php endif; ?>
                        <select class="filter-select" data-table-filter="class" aria-label="Filter by class"><option value="">All Classes</option><?php foreach (array_keys($classCounts) as $className): ?><option value="<?= $safe($className) ?>"><?= $safe($className) ?></option><?php endforeach; ?></select>
                        <select class="filter-select" data-table-filter="status" aria-label="Filter by status"><option value="">All Statuses</option><?php foreach (['active', 'inactive', 'transferred', 'graduated'] as $status): ?><option value="<?= $safe($status) ?>"><?= $safe(ucfirst($status)) ?></option><?php endforeach; ?></select>
                        <button class="quick-action" type="submit" style="border:1px solid var(--sm-border);background:var(--sm-card-bg);border-radius:var(--sm-radius-sm);padding:8px 12px;"><i class="fa-solid fa-filter" aria-hidden="true"></i> Apply</button>
                        <a class="quick-action" href="students.php?school_id=<?= $selectedSchoolId ?>" style="border:1px solid var(--sm-border);background:var(--sm-card-bg);border-radius:var(--sm-radius-sm);padding:8px 12px;text-decoration:none;color:inherit;"><i class="fa-solid fa-rotate-left" aria-hidden="true"></i> Clear</a>
                    </div>
                </form>

                <section class="table-card">
                    <div class="students-print-heading" aria-hidden="true">
                        <h1>Student List</h1>
                        <p><span data-print-school-name><?= $safe($schoolName) ?></span></p>
                        <div><span data-print-student-count><?= count($studentRows) ?></span> students <span class="students-print-separator">|</span> Printed <span data-print-date></span></div>
                    </div>
                    <div class="card-header"><h2 class="card-title">Student List <span data-student-result-count>(<?= count($studentRows) ?>)</span></h2><span class="school-label"><i class="fa-solid fa-school" aria-hidden="true"></i> <span data-student-school-name><?= $safe($schoolName) ?></span></span></div>
                    <div id="students-load-status" class="notice" role="status" aria-live="polite" hidden></div>
                    <div class="table-wrap">
                        <table id="studentsTable" class="table table-hover staff-table" aria-label="Student records table">
                            <thead><tr><th>#</th><th>Photo</th><th>Name</th><th>SDMS CODE</th><th>Class</th><th>Section</th><th>School</th><th>Status</th><th>Actions</th></tr></thead>
                            <tbody id="studentsTableBody">
                            <?php foreach ($studentRows as $index => $student): ?>
                                <?php $fullName = trim((string) $student['first_name'] . ' ' . (string) $student['last_name']); ?>
                                <tr data-class-name="<?= $safe($student['class_name']) ?>" data-status="<?= $safe(strtolower((string) $student['status'])) ?>">
                                    <td class="row-number"><?= $index + 1 ?></td>
                                    <td><img class="staff-photo" src="<?= $safe($student['profile_image_path']) ?>" alt="" onerror="this.onerror=null;this.src='assets/images/user-placeholder.svg';"></td>
                                    <td class="name-cell"><strong><?= $safe($fullName) ?></strong><small><?= $safe($student['email'] ?: '-') ?></small></td>
                                    <td class="employee-code"><?= $safe($student['admission_number']) ?></td>
                                    <td><?= $safe($student['class_name']) ?></td>
                                    <td><?= $safe($student['section'] ?: '-') ?></td>
                                    <td><?= $safe($student['school_name']) ?></td>
                                    <td><span class="pill <?= $student['status'] === 'active' ? 'active' : 'inactive' ?>"><?= $safe(ucfirst((string) $student['status'])) ?></span></td>
                                    <td><div class="row-actions">
                                        <?php if ($canEditStudent): ?><a class="action-button" href="edit_students.php?school_id=<?= $selectedSchoolId ?>&amp;id=<?= (int) $student['id'] ?>" aria-label="Edit <?= $safe($fullName) ?>" title="Edit student"><i class="fa-solid fa-pen" aria-hidden="true"></i></a><?php endif; ?>
                                        <?php if ($canDeleteStudent): ?><form method="post" action="students.php?school_id=<?= $selectedSchoolId ?>" onsubmit="return confirm('Delete this student record?');"><input type="hidden" name="csrf_token" value="<?= $safe($csrfToken) ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="school_id" value="<?= $selectedSchoolId ?>"><input type="hidden" name="student_id" value="<?= (int) $student['id'] ?>"><button class="action-button action-delete" type="submit" aria-label="Delete <?= $safe($fullName) ?>" title="Delete student"><i class="fa-solid fa-trash-can" aria-hidden="true"></i></button></form><?php endif; ?>
                                    </div></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </section>
            </div>

            <aside class="staff-side-column">
                <section class="side-card quick-actions-card">
                    <h2 class="side-card-title">Quick Actions</h2>
                    <?php if ($canCreateStudent): ?><a class="quick-action primary-action" href="add_students.php?school_id=<?= $selectedSchoolId ?>"><i class="fa-solid fa-plus" aria-hidden="true"></i> Add New Student</a><?php endif; ?>
                    <?php if ($canCreateStudent): ?><a class="quick-action" href="import_students.php?school_id=<?= $selectedSchoolId ?>"><i class="fa-solid fa-file-import" aria-hidden="true"></i> Import Students CSV</a><?php endif; ?>
                    <?php if ($canEditStudent): ?><a class="quick-action" href="bulk_update_students.php?school_id=<?= $selectedSchoolId ?>"><i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i> Bulk Update Students</a><?php endif; ?>
                    <?php if ($canEditStudent): ?><a class="quick-action" href="promote_students.php?school_id=<?= $selectedSchoolId ?>"><i class="fa-solid fa-arrow-up-right-dots" aria-hidden="true"></i> Promote / Graduate Class</a><?php endif; ?>
                    <a class="quick-action" href="classes.php?school_id=<?= $selectedSchoolId ?>"><i class="fa-solid fa-chalkboard" aria-hidden="true"></i> Manage Classes</a>
                    <a class="quick-action" href="#studentsTable"><i class="fa-regular fa-address-card" aria-hidden="true"></i> Browse Student List</a>
                    <a class="quick-action" href="student_report_print.php?school_id=<?= (int) $selectedSchoolId ?><?= $searchTerm !== '' ? '&amp;search=' . urlencode($searchTerm) : '' ?>&amp;autoprint=1" target="_blank" title="Open printable Student Personnel Report"><i class="fa-solid fa-print" aria-hidden="true"></i> Print Student List</a>
                    <a class="quick-action" href="cards.php?school_id=<?= $selectedSchoolId ?>"><i class="fa-solid fa-id-card" aria-hidden="true"></i> Manage ID Cards</a>
                    <a class="quick-action" href="students.php?school_id=<?= $selectedSchoolId ?>"><i class="fa-solid fa-rotate-left" aria-hidden="true"></i> Clear Search</a>
                </section>
                <section class="side-card department-card">
                    <h2 class="side-card-title">Students by Class</h2>
                    <ul class="department-list">
                        <?php $classIndex = 0; foreach ($classCounts as $className => $count): if ($classIndex++ >= 6) { break; } ?>
                            <li><span class="department-icon department-icon-<?= $classIndex % 5 ?>"><i class="fa-solid fa-graduation-cap" aria-hidden="true"></i></span><span class="department-name"><?= $safe($className) ?></span><strong><?= (int) $count ?></strong></li>
                        <?php endforeach; ?>
                        <?php if ($classCounts === []): ?><li class="empty-state">No student classes yet.</li><?php endif; ?>
                    </ul>
                </section>
            </aside>
        </div>
    </main>
</div>

<script type="module">
    import { initStudentDataTable } from './assets/js/students-data.js';
    initStudentDataTable();
</script>

</body>
</html>
