<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

$user = scms_require_auth();
$isSuperAdmin = ($user['role'] ?? '') === 'super_admin';
$canCreateClass = $isSuperAdmin || scms_has_permission('students.create');
$canEditClass = $isSuperAdmin || scms_has_permission('students.edit');
$canDeleteClass = $isSuperAdmin || scms_has_permission('students.delete');

if (!$isSuperAdmin && !scms_has_permission('students.view')) {
    http_response_code(403);
    exit('You do not have permission to manage school classes.');
}

$database = scms_database();
$tenantSchoolId = scms_current_tenant();
if (!$isSuperAdmin && $tenantSchoolId === null) {
    http_response_code(403);
    exit('Your account is not assigned to a school.');
}

/**
 * Resolve the list of schools accessible to the current user.
 *
 * @return array<int, array<string, mixed>>
 */
function scms_classes_resolve_schools(PDO $database, bool $isSuperAdmin, ?int $tenantSchoolId): array
{
    if ($isSuperAdmin) {
        return $database->query('SELECT id, name FROM schools ORDER BY name')->fetchAll();
    }
    $statement = $database->prepare('SELECT id, name FROM schools WHERE id = :id LIMIT 1');
    $statement->execute(['id' => $tenantSchoolId]);
    return $statement->fetchAll();
}

/**
 * Handle creating or updating a school class (with student class_name/section sync on update).
 *
 * @return array<int, string> Validation or persistence errors (redirects on success).
 */
function scms_classes_handle_save(PDO $database, array $user, int $schoolId, bool $canCreate, bool $canEdit): array
{
    $errors = [];
    $rawClassId = $_POST['class_id'] ?? null;
    $classId = filter_var($rawClassId, FILTER_VALIDATE_INT);
    $hasClassIdKey = array_key_exists('class_id', $_POST) && trim((string) $rawClassId) !== '';

    if ($hasClassIdKey && ($classId === false || $classId === null || $classId < 1)) {
        return ['The selected class is invalid.'];
    }

    $isUpdate = $hasClassIdKey && $classId !== false && $classId !== null && $classId > 0;
    if (($isUpdate && !$canEdit) || (!$isUpdate && !$canCreate)) {
        http_response_code(403);
        exit($isUpdate
            ? 'You do not have permission to edit school classes.'
            : 'You do not have permission to create school classes.');
    }

    $className = is_string($_POST['class_name'] ?? null) ? trim($_POST['class_name']) : '';
    $section = is_string($_POST['section'] ?? null) ? trim($_POST['section']) : '';

    if ($className === '' || mb_strlen($className) > 100) {
        $errors[] = 'Class name must contain 1 to 100 characters.';
    }
    if (mb_strlen($section) > 50) {
        $errors[] = 'Section must be 50 characters or fewer.';
    }
    if ($errors !== []) {
        return $errors;
    }

    try {
        if ($isUpdate) {
            $database->beginTransaction();
            $statement = $database->prepare(
                'UPDATE school_classes SET class_name = :class_name, section = :section
                 WHERE id = :id AND school_id = :school_id'
            );
            $statement->execute([
                'class_name' => $className,
                'section' => $section,
                'id' => (int) $classId,
                'school_id' => $schoolId,
            ]);
            $savedClassId = (int) $classId;

            $syncStudents = $database->prepare(
                'UPDATE students SET class_name = :class_name, section = :section
                 WHERE class_id = :class_id AND school_id = :school_id'
            );
            $syncStudents->execute([
                'class_name' => $className,
                'section' => $section !== '' ? $section : null,
                'class_id' => $savedClassId,
                'school_id' => $schoolId,
            ]);
            $database->commit();
        } else {
            $statement = $database->prepare(
                'INSERT INTO school_classes (school_id, class_name, section)
                 VALUES (:school_id, :class_name, :section)'
            );
            $statement->execute([
                'school_id' => $schoolId,
                'class_name' => $className,
                'section' => $section,
            ]);
            $savedClassId = (int) $database->lastInsertId();
        }

        scms_audit_log(
            $isUpdate ? 'school_class_updated' : 'school_class_created',
            'school_class',
            $savedClassId,
            ['school_id' => $schoolId, 'name' => $className, 'section' => $section],
            $schoolId
        );
        $_SESSION['school_class_notice'] = $isUpdate
            ? 'The class was updated successfully.'
            : 'The class was created successfully.';
        header('Location: classes.php?school_id=' . $schoolId);
        exit;
    } catch (PDOException $exception) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        error_log('SCMS class save error: ' . $exception->getMessage());
        return [(string) $exception->getCode() === '23000'
            ? 'A class with this name and section already exists at this school.'
            : 'The class could not be saved. Please try again.'];
    }
}

/**
 * Handle deleting an empty school class.
 *
 * @return array<int, string>
 */
function scms_classes_handle_delete(PDO $database, array $user, int $schoolId, bool $canDelete): array
{
    if (!$canDelete) {
        http_response_code(403);
        exit('You do not have permission to delete school classes.');
    }

    $classId = filter_var($_POST['class_id'] ?? null, FILTER_VALIDATE_INT);
    if ($classId === false || $classId === null || $classId < 1) {
        return ['The selected class is invalid.'];
    }

    try {
        $delete = $database->prepare('DELETE FROM school_classes WHERE id = :id AND school_id = :school_id');
        $delete->execute(['id' => $classId, 'school_id' => $schoolId]);
        if ($delete->rowCount() > 0) {
            scms_audit_log('school_class_deleted', 'school_class', (int) $classId, [
                'school_id' => $schoolId,
                'deleted_by' => $user['id'],
            ], $schoolId);
            $_SESSION['school_class_notice'] = 'The class was deleted successfully.';
            header('Location: classes.php?school_id=' . $schoolId);
            exit;
        }
        return ['The selected class could not be found.'];
    } catch (PDOException $exception) {
        if ((string) $exception->getCode() === '23000') {
            return ['This class has students assigned to it and cannot be deleted.'];
        }
        error_log('SCMS class deletion error: ' . $exception->getMessage());
        return ['The class could not be deleted. Please try again.'];
    }
}

/**
 * Handle transferring a single student between two classes at the same school.
 *
 * @return array<int, string>
 */
function scms_classes_handle_transfer(PDO $database, array $user, int $schoolId, bool $canEdit): array
{
    if (!$canEdit) {
        http_response_code(403);
        exit('You do not have permission to transfer students between classes.');
    }

    $classId = filter_var($_POST['class_id'] ?? null, FILTER_VALIDATE_INT);
    $studentId = filter_var($_POST['student_id'] ?? null, FILTER_VALIDATE_INT);
    $targetClassId = filter_var($_POST['target_class_id'] ?? null, FILTER_VALIDATE_INT);

    if ($classId === false || $classId === null || $classId < 1
        || $studentId === false || $studentId === null || $studentId < 1
        || $targetClassId === false || $targetClassId === null || $targetClassId < 1) {
        return ['Select a valid student and destination class.'];
    }
    if ($targetClassId === $classId) {
        return ['Choose a different destination class.'];
    }

    try {
        $database->beginTransaction();

        $studentStatement = $database->prepare(
            'SELECT id FROM students
             WHERE id = :student_id AND school_id = :school_id AND class_id = :class_id
             LIMIT 1 FOR UPDATE'
        );
        $studentStatement->execute([
            'student_id' => $studentId,
            'school_id' => $schoolId,
            'class_id' => $classId,
        ]);
        if ($studentStatement->fetchColumn() === false) {
            throw new RuntimeException('The student is no longer enrolled in this class.');
        }

        $targetStatement = $database->prepare(
            'SELECT id, class_name, section FROM school_classes
             WHERE id = :id AND school_id = :school_id LIMIT 1'
        );
        $targetStatement->execute(['id' => $targetClassId, 'school_id' => $schoolId]);
        $targetClass = $targetStatement->fetch();
        if ($targetClass === false) {
            throw new RuntimeException('Choose a destination class registered at this school.');
        }

        $transfer = $database->prepare(
            'UPDATE students
             SET class_id = :target_class_id, class_name = :class_name,
                 section = :section, updated_at = CURRENT_TIMESTAMP
             WHERE id = :student_id AND school_id = :school_id AND class_id = :source_class_id'
        );
        $transfer->execute([
            'target_class_id' => (int) $targetClass['id'],
            'class_name' => $targetClass['class_name'],
            'section' => $targetClass['section'] !== '' ? $targetClass['section'] : null,
            'student_id' => $studentId,
            'school_id' => $schoolId,
            'source_class_id' => $classId,
        ]);
        if ($transfer->rowCount() !== 1) {
            throw new RuntimeException('The student transfer could not be completed. Refresh and try again.');
        }

        $database->commit();

        scms_audit_log('student_class_transferred', 'student', (int) $studentId, [
            'school_id' => $schoolId,
            'from_class_id' => (int) $classId,
            'to_class_id' => (int) $targetClass['id'],
            'transferred_by' => $user['id'],
        ], $schoolId);

        $_SESSION['school_class_notice'] = 'The student was transferred successfully.';
        header('Location: classes.php?school_id=' . $schoolId . '&class_id=' . (int) $targetClass['id']);
        exit;
    } catch (RuntimeException $exception) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        return [$exception->getMessage()];
    } catch (PDOException $exception) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        error_log('SCMS student class transfer error: ' . $exception->getMessage());
        return ['The student transfer could not be completed. Please try again.'];
    }
}

/**
 * Stream a CSV export of students enrolled in the selected class.
 *
 * @param array<string, mixed> $selectedClass
 * @param array<int, array<string, mixed>> $classStudents
 */
function scms_classes_export_csv(array $selectedClass, array $classStudents): never
{
    $classId = (int) $selectedClass['id'];
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="class_students_' . $classId . '.csv"');
    header('Cache-Control: no-store, no-cache, must-revalidate');

    $output = fopen('php://output', 'wb');
    if ($output === false) {
        http_response_code(500);
        exit('The student report could not be generated.');
    }

    fputcsv($output, [
        'sdms_code',
        'first_name',
        'last_name',
        'email',
        'phone',
        'class_name',
        'section',
        'guardian_name',
        'guardian_phone',
        'status',
        'enrollment_date',
    ]);

    foreach ($classStudents as $student) {
        $values = [
            $student['admission_number'],
            $student['first_name'],
            $student['last_name'],
            $student['email'],
            $student['phone'],
            $selectedClass['class_name'],
            $selectedClass['section'],
            $student['guardian_name'],
            $student['guardian_phone'],
            $student['status'],
            $student['enrollment_date'],
        ];
        foreach ($values as &$value) {
            $value = (string) ($value ?? '');
            if ($value !== '' && preg_match('/^[\x00-\x20]*[=+\-@]/', $value)) {
                $value = "'" . $value;
            }
        }
        unset($value);
        fputcsv($output, $values);
    }

    fclose($output);
    exit;
}

$schools = scms_classes_resolve_schools($database, $isSuperAdmin, $tenantSchoolId);
$schoolIds = array_map(static fn (array $school): int => (int) $school['id'], $schools);
$requestedSchoolId = filter_var($_POST['school_id'] ?? $_GET['school_id'] ?? null, FILTER_VALIDATE_INT);
$selectedSchoolId = $requestedSchoolId !== false
    && $requestedSchoolId !== null
    && in_array((int) $requestedSchoolId, $schoolIds, true)
        ? (int) $requestedSchoolId
        : ($schoolIds[0] ?? 0);

$errors = [];
$success = '';
$csrfToken = scms_csrf_token();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    $postedSchoolId = filter_var($_POST['school_id'] ?? null, FILTER_VALIDATE_INT);

    if (!scms_csrf_is_valid($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session is invalid or expired. Please refresh the page and try again.';
    } elseif ($postedSchoolId === false || $postedSchoolId === null || !in_array((int) $postedSchoolId, $schoolIds, true)) {
        $errors[] = 'Select a valid school.';
    } else {
        $selectedSchoolId = (int) $postedSchoolId;
        $errors = match ($action) {
            'save' => scms_classes_handle_save($database, $user, $selectedSchoolId, $canCreateClass, $canEditClass),
            'delete' => scms_classes_handle_delete($database, $user, $selectedSchoolId, $canDeleteClass),
            'transfer' => scms_classes_handle_transfer($database, $user, $selectedSchoolId, $canEditClass),
            default => (function (): array {
                http_response_code(400);
                exit('Unsupported class action.');
            })(),
        };
    }
}

if (isset($_SESSION['school_class_notice']) && is_string($_SESSION['school_class_notice'])) {
    $success = $_SESSION['school_class_notice'];
    unset($_SESSION['school_class_notice']);
}

$classes = [];
if ($selectedSchoolId > 0) {
    $classStatement = $database->prepare(
        "SELECT c.id, c.class_name, c.section,
                COUNT(s.id) AS student_count,
                SUM(CASE WHEN s.status = 'active' THEN 1 ELSE 0 END) AS active_count
         FROM school_classes c
         LEFT JOIN students s ON s.class_id = c.id AND s.school_id = c.school_id
         WHERE c.school_id = :school_id
         GROUP BY c.id, c.class_name, c.section
         ORDER BY c.class_name, c.section"
    );
    $classStatement->execute(['school_id' => $selectedSchoolId]);
    $classes = $classStatement->fetchAll();
}

$summary = [
    'classes' => count($classes),
    'students' => 0,
    'active_students' => 0,
    'empty_classes' => 0,
];
foreach ($classes as $classRow) {
    $totalInClass = (int) $classRow['student_count'];
    $activeInClass = (int) $classRow['active_count'];
    $summary['students'] += $totalInClass;
    $summary['active_students'] += $activeInClass;
    if ($totalInClass === 0) {
        $summary['empty_classes']++;
    }
}

$requestedClassValue = $_GET['class_id'] ?? (
    ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'transfer'
        ? ($_POST['class_id'] ?? null)
        : null
);
$requestedClassId = filter_var($requestedClassValue, FILTER_VALIDATE_INT);
if ($requestedClassValue !== null && ($requestedClassId === false || $requestedClassId < 1)) {
    http_response_code(400);
    exit('The selected class ID is invalid.');
}
$selectedClassId = $requestedClassId !== false && $requestedClassId !== null && $requestedClassId > 0
    ? (int) $requestedClassId
    : null;

$selectedClass = null;
$classStudents = [];
if ($selectedClassId !== null) {
    $selectedClassStatement = $database->prepare(
        'SELECT id, class_name, section FROM school_classes WHERE id = :id AND school_id = :school_id LIMIT 1'
    );
    $selectedClassStatement->execute(['id' => $selectedClassId, 'school_id' => $selectedSchoolId]);
    $selectedClass = $selectedClassStatement->fetch();
    if ($selectedClass === false) {
        http_response_code(404);
        exit('The selected class could not be found at this school.');
    }

    $classStudentsStatement = $database->prepare(
        'SELECT id, first_name, last_name, admission_number, email, phone,
                guardian_name, guardian_phone, status, enrollment_date
         FROM students
         WHERE school_id = :school_id AND class_id = :class_id
         ORDER BY last_name, first_name'
    );
    $classStudentsStatement->execute([
        'school_id' => $selectedSchoolId,
        'class_id' => $selectedClassId,
    ]);
    $classStudents = $classStudentsStatement->fetchAll();

    if (($_GET['report'] ?? '') === 'csv') {
        scms_classes_export_csv($selectedClass, $classStudents);
    }
}

$schoolName = 'School';
foreach ($schools as $school) {
    if ((int) $school['id'] === $selectedSchoolId) {
        $schoolName = (string) $school['name'];
        break;
    }
}
$safe = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Classes | SCMS</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="stylesheet" href="assets/css/staff.css">
    <link rel="stylesheet" href="assets/css/staff_management.css">
    <style>
        .classes-header-actions { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; }
        .classes-grid { display: grid; grid-template-columns: minmax(0, 1fr) 330px; gap: 20px; align-items: start; }
        .classes-section-badge { display: inline-flex; align-items: center; padding: 3px 10px; border-radius: 999px; background: var(--sm-primary-light, #dbeafe); color: var(--sm-primary-dark, #1d4ed8); font-size: 0.78rem; font-weight: 700; }
        .classes-section-badge.is-empty { background: var(--sm-border-light, #f1f5f9); color: var(--sm-text-muted, #64748b); font-weight: 500; }
        .classes-count-pill { display: inline-flex; align-items: center; gap: 6px; padding: 4px 10px; border-radius: 999px; font-size: 0.8rem; font-weight: 600; background: #ecfdf5; color: #047857; }
        .classes-count-pill.is-zero { background: #f8fafc; color: #64748b; border: 1px solid var(--sm-border, #e2e8f0); }
        .classes-row-actions { display: inline-flex; gap: 6px; align-items: center; flex-wrap: wrap; }
        .classes-row-actions form { margin: 0; display: inline-flex; }
        .classes-add-card { background: var(--sm-card-bg, #fff); border: 1px solid var(--sm-border, #e2e8f0); border-radius: var(--sm-radius-md, 10px); padding: 18px; box-shadow: var(--sm-shadow-sm); }
        .classes-add-card h2 { font-size: 1rem; font-weight: 700; margin: 0 0 12px; color: var(--sm-text, #1e293b); display: flex; align-items: center; gap: 8px; }
        .classes-form-stack { display: grid; gap: 12px; }
        .classes-field label { display: block; font-size: 0.82rem; font-weight: 600; color: var(--sm-text-muted, #64748b); margin-bottom: 5px; }
        .classes-field input, .classes-field select { width: 100%; padding: 9px 11px; border: 1px solid var(--sm-border, #e2e8f0); border-radius: 8px; font: inherit; font-size: 0.92rem; background: var(--sm-card-bg, #fff); color: var(--sm-text, #1e293b); }
        .classes-field input:focus, .classes-field select:focus { outline: none; border-color: var(--sm-primary, #2563eb); box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.12); }
        .classes-transfer-form { display: flex; gap: 6px; align-items: center; min-width: 240px; }
        .classes-transfer-form select { flex: 1; min-width: 140px; padding: 6px 8px; border: 1px solid var(--sm-border, #e2e8f0); border-radius: 6px; font-size: 0.85rem; }
        .classes-roster-toolbar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; justify-content: space-between; margin-bottom: 14px; }
        .classes-roster-actions { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
        .classes-modal-backdrop { position: fixed; inset: 0; background: rgba(15, 23, 42, 0.52); display: none; align-items: center; justify-content: center; padding: 16px; z-index: 1200; }
        .classes-modal-backdrop.is-open { display: flex; }
        .classes-modal { width: 100%; max-width: 440px; background: var(--sm-card-bg, #fff); border-radius: 14px; padding: 22px; box-shadow: var(--sm-shadow-xl); border: 1px solid var(--sm-border, #e2e8f0); }
        .classes-modal-header { display: flex; align-items: center; justify-content: space-between; margin-bottom: 14px; }
        .classes-modal-header h3 { margin: 0; font-size: 1.08rem; font-weight: 700; }
        .classes-modal-close { border: 0; background: transparent; font-size: 1.2rem; color: var(--sm-text-muted, #64748b); cursor: pointer; padding: 4px 8px; border-radius: 6px; }
        .classes-modal-close:hover { background: var(--sm-border-light, #f1f5f9); }
        .classes-modal-footer { display: flex; justify-content: flex-end; gap: 8px; margin-top: 16px; }
        @media (max-width: 1080px) {
            .classes-grid { grid-template-columns: 1fr; }
        }
        @media print {
            .scms-sidebar, .app-topbar, .page-header, .summary-grid, .classes-grid,
            .classes-roster-toolbar, .classes-action-col, .notice { display: none !important; }
            .content { margin-left: 0 !important; padding: 0 !important; }
            .table-card { border: 0 !important; box-shadow: none !important; }
        }
    </style>
</head>
<body class="staff-management-page">
<?php include __DIR__ . '/sidebar.php'; ?>
<div class="page-shell">
    <main class="content">
        <?php include __DIR__ . '/includes/topbar.php'; ?>

        <div class="page-header">
            <div>
                <div class="breadcrumb" aria-label="Breadcrumb">
                    <i class="fa-solid fa-house" aria-hidden="true"></i><span>/</span>
                    <a href="students.php?school_id=<?= $selectedSchoolId ?>" style="color:inherit;text-decoration:none;">Students</a><span>/</span>
                    <span class="current">Classes</span>
                </div>
                <h1>Manage Classes</h1>
                <p>Organize grades, sections, and class rosters for <?= $safe($schoolName) ?>.</p>
            </div>
            <div class="classes-header-actions">
                <a class="quick-action" href="students.php?school_id=<?= $selectedSchoolId ?>" style="border:1px solid var(--sm-border);background:var(--sm-card-bg);border-radius:var(--sm-radius-sm);padding:9px 14px;text-decoration:none;color:inherit;">
                    <i class="fa-solid fa-users" aria-hidden="true"></i> Student Directory
                </a>
                <?php if ($canEditClass): ?>
                <a class="cta" href="promote_students.php?school_id=<?= $selectedSchoolId ?>">
                    <i class="fa-solid fa-arrow-up-right-dots" aria-hidden="true"></i> Promote / Graduate Students
                </a>
                <?php endif; ?>
            </div>
        </div>

        <div class="summary-grid">
            <div class="summary-card summary-total">
                <span class="summary-icon"><i class="fa-solid fa-chalkboard" aria-hidden="true"></i></span>
                <div class="summary-copy">
                    <span class="summary-label">Total Classes</span>
                    <strong class="summary-value"><?= (int) $summary['classes'] ?></strong>
                    <span class="summary-footer">Registered at <?= $safe($schoolName) ?></span>
                </div>
            </div>
            <div class="summary-card summary-active">
                <span class="summary-icon"><i class="fa-solid fa-graduation-cap" aria-hidden="true"></i></span>
                <div class="summary-copy">
                    <span class="summary-label">Total Enrolled</span>
                    <strong class="summary-value"><?= (int) $summary['students'] ?></strong>
                    <span class="summary-footer">Students assigned to classes</span>
                </div>
            </div>
            <div class="summary-card summary-leave">
                <span class="summary-icon"><i class="fa-solid fa-user-check" aria-hidden="true"></i></span>
                <div class="summary-copy">
                    <span class="summary-label">Active Students</span>
                    <strong class="summary-value"><?= (int) $summary['active_students'] ?></strong>
                    <span class="summary-footer">Currently active enrollment</span>
                </div>
            </div>
            <div class="summary-card summary-suspended">
                <span class="summary-icon"><i class="fa-regular fa-folder-open" aria-hidden="true"></i></span>
                <div class="summary-copy">
                    <span class="summary-label">Empty Classes</span>
                    <strong class="summary-value"><?= (int) $summary['empty_classes'] ?></strong>
                    <span class="summary-footer">Classes with 0 students</span>
                </div>
            </div>
        </div>

        <?php if ($success !== ''): ?>
            <div class="notice success" role="status"><?= $safe($success) ?></div>
        <?php endif; ?>
        <?php if ($errors !== []): ?>
            <div class="notice error" role="alert">
                <ul style="margin:0;padding-left:18px;">
                    <?php foreach ($errors as $error): ?><li><?= $safe($error) ?></li><?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <div class="classes-grid">
            <div class="staff-main-column">
                <div class="filter-toolbar">
                    <label class="filter-search">
                        <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                        <input type="search" id="classesSearchInput" placeholder="Filter classes by grade or section..." aria-label="Filter classes">
                    </label>
                    <?php if ($isSuperAdmin): ?>
                    <form method="get" action="classes.php" style="margin:0;">
                        <select class="filter-select" name="school_id" onchange="this.form.submit()" aria-label="Select school">
                            <?php foreach ($schools as $school): ?>
                                <option value="<?= (int) $school['id'] ?>" <?= (int) $school['id'] === $selectedSchoolId ? 'selected' : '' ?>>
                                    <?= $safe($school['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </form>
                    <?php endif; ?>
                    <select class="filter-select" id="classesOccupancyFilter" aria-label="Filter by occupancy">
                        <option value="all">All Classes</option>
                        <option value="populated">With Students</option>
                        <option value="empty">Empty Only</option>
                    </select>
                </div>

                <section class="table-card">
                    <div class="card-header">
                        <h2 class="card-title">Class Registry <span id="classesVisibleCount">(<?= count($classes) ?>)</span></h2>
                        <span class="school-label"><i class="fa-solid fa-school" aria-hidden="true"></i> <?= $safe($schoolName) ?></span>
                    </div>
                    <div class="table-wrap">
                        <table class="table table-hover staff-table" id="classesTable" aria-label="School classes table">
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th>Class / Grade</th>
                                    <th>Section</th>
                                    <th>Enrolled</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($classes as $index => $classRow): ?>
                                <?php
                                $rowClassId = (int) $classRow['id'];
                                $rowTotal = (int) $classRow['student_count'];
                                $rowActive = (int) $classRow['active_count'];
                                $isSelectedRow = $selectedClassId === $rowClassId;
                                ?>
                                <tr class="<?= $isSelectedRow ? 'table-primary' : '' ?>"
                                    data-class-row
                                    data-search="<?= $safe(strtolower($classRow['class_name'] . ' ' . $classRow['section'])) ?>"
                                    data-occupancy="<?= $rowTotal > 0 ? 'populated' : 'empty' ?>">
                                    <td class="row-number"><?= $index + 1 ?></td>
                                    <td><strong><?= $safe($classRow['class_name']) ?></strong></td>
                                    <td>
                                        <?php if ($classRow['section'] !== ''): ?>
                                            <span class="classes-section-badge"><?= $safe($classRow['section']) ?></span>
                                        <?php else: ?>
                                            <span class="classes-section-badge is-empty">None</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="classes-count-pill <?= $rowTotal === 0 ? 'is-zero' : '' ?>">
                                            <i class="fa-solid fa-users" aria-hidden="true"></i>
                                            <?= $rowActive ?> active / <?= $rowTotal ?> total
                                        </span>
                                    </td>
                                    <td>
                                        <div class="classes-row-actions">
                                            <a class="action-button" href="classes.php?school_id=<?= $selectedSchoolId ?>&amp;class_id=<?= $rowClassId ?>#class-roster" title="View class roster" aria-label="View students in <?= $safe($classRow['class_name']) ?>">
                                                <i class="fa-solid fa-users-viewfinder" aria-hidden="true"></i>
                                            </a>
                                            <?php if ($canEditClass): ?>
                                            <button type="button"
                                                    class="action-button"
                                                    data-edit-class
                                                    data-class-id="<?= $rowClassId ?>"
                                                    data-class-name="<?= $safe($classRow['class_name']) ?>"
                                                    data-section="<?= $safe($classRow['section']) ?>"
                                                    title="Edit class"
                                                    aria-label="Edit <?= $safe($classRow['class_name']) ?>">
                                                <i class="fa-solid fa-pen" aria-hidden="true"></i>
                                            </button>
                                            <a class="action-button" href="promote_students.php?school_id=<?= $selectedSchoolId ?>&amp;class_id=<?= $rowClassId ?>" title="Promote or graduate students" aria-label="Promote <?= $safe($classRow['class_name']) ?>">
                                                <i class="fa-solid fa-arrow-up-right-dots" aria-hidden="true"></i>
                                            </a>
                                            <?php endif; ?>
                                            <?php if ($canDeleteClass): ?>
                                            <form method="post" onsubmit="return confirm('Delete this class? Classes with assigned students cannot be deleted.');">
                                                <input type="hidden" name="csrf_token" value="<?= $safe($csrfToken) ?>">
                                                <input type="hidden" name="school_id" value="<?= $selectedSchoolId ?>">
                                                <input type="hidden" name="class_id" value="<?= $rowClassId ?>">
                                                <input type="hidden" name="action" value="delete">
                                                <button class="action-button action-delete" type="submit" <?= $rowTotal > 0 ? 'disabled title="Cannot delete a class with enrolled students"' : 'title="Delete class"' ?> aria-label="Delete <?= $safe($classRow['class_name']) ?>">
                                                    <i class="fa-solid fa-trash-can" aria-hidden="true"></i>
                                                </button>
                                            </form>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            <?php if ($classes === []): ?>
                                <tr><td colspan="5" class="empty-state">No classes have been registered for this school yet.</td></tr>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </section>
            </div>

            <aside class="staff-side-column">
                <?php if ($canCreateClass): ?>
                <section class="classes-add-card">
                    <h2><i class="fa-solid fa-plus-circle" style="color:var(--sm-primary);" aria-hidden="true"></i> Add New Class</h2>
                    <form method="post" class="classes-form-stack">
                        <input type="hidden" name="csrf_token" value="<?= $safe($csrfToken) ?>">
                        <input type="hidden" name="school_id" value="<?= $selectedSchoolId ?>">
                        <input type="hidden" name="action" value="save">
                        <div class="classes-field">
                            <label for="newClassName">Class / Grade Name</label>
                            <input id="newClassName" name="class_name" maxlength="100" required placeholder="e.g. Grade 8">
                        </div>
                        <div class="classes-field">
                            <label for="newClassSection">Section (optional)</label>
                            <input id="newClassSection" name="section" maxlength="50" placeholder="e.g. A">
                        </div>
                        <button class="cta" type="submit" style="width:100%;justify-content:center;">
                            <i class="fa-solid fa-plus" aria-hidden="true"></i> Create Class
                        </button>
                    </form>
                </section>
                <?php endif; ?>

                <section class="side-card quick-actions-card">
                    <h2 class="side-card-title">Quick Actions</h2>
                    <?php if ($canEditClass): ?>
                        <a class="quick-action primary-action" href="promote_students.php?school_id=<?= $selectedSchoolId ?>"><i class="fa-solid fa-arrow-up-right-dots" aria-hidden="true"></i> Promote / Graduate Class</a>
                        <a class="quick-action" href="bulk_update_students.php?school_id=<?= $selectedSchoolId ?>"><i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i> Bulk Update Students</a>
                    <?php endif; ?>
                    <?php if ($canCreateClass): ?>
                        <a class="quick-action" href="add_students.php?school_id=<?= $selectedSchoolId ?>"><i class="fa-solid fa-user-plus" aria-hidden="true"></i> Add New Student</a>
                        <a class="quick-action" href="import_students.php?school_id=<?= $selectedSchoolId ?>"><i class="fa-solid fa-file-import" aria-hidden="true"></i> Import Students CSV</a>
                    <?php endif; ?>
                    <a class="quick-action" href="students.php?school_id=<?= $selectedSchoolId ?>"><i class="fa-solid fa-users" aria-hidden="true"></i> Back to Students</a>
                </section>
            </aside>
        </div>

        <?php if ($selectedClass !== null): ?>
        <?php $selectedClassTitle = $selectedClass['class_name'] . ($selectedClass['section'] !== '' ? ' - ' . $selectedClass['section'] : ''); ?>
        <section class="table-card" id="class-roster" style="margin-top:24px;" aria-labelledby="class-roster-title">
            <div class="card-header">
                <h2 class="card-title" id="class-roster-title">
                    Class Roster: <?= $safe($selectedClassTitle) ?>
                    <span>(<?= count($classStudents) ?> enrolled)</span>
                </h2>
                <span class="school-label"><?= $safe($schoolName) ?></span>
            </div>
            <div style="padding:16px 20px 0;">
                <div class="classes-roster-toolbar">
                    <label class="filter-search" style="max-width:320px;margin:0;">
                        <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                        <input type="search" id="rosterSearchInput" placeholder="Search students in this class..." aria-label="Search class roster">
                    </label>
                    <div class="classes-roster-actions">
                        <?php if ($canEditClass): ?>
                        <a class="cta" href="promote_students.php?school_id=<?= $selectedSchoolId ?>&amp;class_id=<?= (int) $selectedClass['id'] ?>" style="padding:8px 14px;font-size:0.86rem;">
                            <i class="fa-solid fa-arrow-up-right-dots" aria-hidden="true"></i> Promote / Graduate
                        </a>
                        <?php endif; ?>
                        <a class="quick-action" href="classes.php?school_id=<?= $selectedSchoolId ?>&amp;class_id=<?= (int) $selectedClass['id'] ?>&amp;report=csv" style="border:1px solid var(--sm-border);background:var(--sm-card-bg);border-radius:var(--sm-radius-sm);padding:8px 12px;text-decoration:none;color:inherit;">
                            <i class="fa-solid fa-download" aria-hidden="true"></i> CSV
                        </a>
                        <button class="quick-action" type="button" onclick="window.print()" style="border:1px solid var(--sm-border);background:var(--sm-card-bg);border-radius:var(--sm-radius-sm);padding:8px 12px;">
                            <i class="fa-solid fa-print" aria-hidden="true"></i> Print / PDF
                        </button>
                        <a class="quick-action" href="classes.php?school_id=<?= $selectedSchoolId ?>" style="border:1px solid var(--sm-border);background:var(--sm-card-bg);border-radius:var(--sm-radius-sm);padding:8px 12px;text-decoration:none;color:inherit;">
                            <i class="fa-solid fa-xmark" aria-hidden="true"></i> Close
                        </a>
                    </div>
                </div>
            </div>
            <div class="table-wrap">
                <table class="table table-hover staff-table" id="classRosterTable" aria-label="Class student roster">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>SDMS CODE</th>
                            <th>Student Name</th>
                            <th>Email</th>
                            <th>Phone</th>
                            <th>Status</th>
                            <th>Enrolled</th>
                            <?php if ($canEditClass): ?><th class="classes-action-col">Transfer To</th><?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($classStudents as $studentIndex => $student): ?>
                        <?php $studentName = trim($student['first_name'] . ' ' . $student['last_name']); ?>
                        <tr data-roster-row data-search="<?= $safe(strtolower($studentName . ' ' . $student['admission_number'] . ' ' . ($student['email'] ?? ''))) ?>">
                            <td class="row-number"><?= $studentIndex + 1 ?></td>
                            <td class="employee-code"><?= $safe($student['admission_number']) ?></td>
                            <td><strong><?= $safe($studentName) ?></strong></td>
                            <td><?= $safe($student['email'] ?: '-') ?></td>
                            <td><?= $safe($student['phone'] ?: '-') ?></td>
                            <td><span class="pill <?= $safe(strtolower((string) $student['status'])) ?>"><?= $safe(ucfirst((string) $student['status'])) ?></span></td>
                            <td><?= $safe($student['enrollment_date'] ?: '-') ?></td>
                            <?php if ($canEditClass): ?>
                            <td class="classes-action-col">
                                <form method="post" class="classes-transfer-form" onsubmit="return confirm('Transfer this student to the selected class?');">
                                    <input type="hidden" name="csrf_token" value="<?= $safe($csrfToken) ?>">
                                    <input type="hidden" name="school_id" value="<?= $selectedSchoolId ?>">
                                    <input type="hidden" name="action" value="transfer">
                                    <input type="hidden" name="class_id" value="<?= (int) $selectedClass['id'] ?>">
                                    <input type="hidden" name="student_id" value="<?= (int) $student['id'] ?>">
                                    <select name="target_class_id" required aria-label="Destination class for <?= $safe($studentName) ?>">
                                        <option value="">Select class…</option>
                                        <?php foreach ($classes as $targetClass): ?>
                                            <?php if ((int) $targetClass['id'] !== (int) $selectedClass['id']): ?>
                                            <option value="<?= (int) $targetClass['id'] ?>"><?= $safe($targetClass['class_name'] . ($targetClass['section'] !== '' ? ' - ' . $targetClass['section'] : '')) ?></option>
                                            <?php endif; ?>
                                        <?php endforeach; ?>
                                    </select>
                                    <button class="action-button" type="submit" <?= count($classes) < 2 ? 'disabled title="Add another class before transferring students"' : 'title="Transfer student"' ?>>
                                        <i class="fa-solid fa-right-left" aria-hidden="true"></i>
                                    </button>
                                </form>
                            </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ($classStudents === []): ?>
                        <tr><td colspan="<?= $canEditClass ? 8 : 7 ?>" class="empty-state">No students are enrolled in this class.</td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
        <?php endif; ?>
    </main>
</div>

<?php if ($canEditClass): ?>
<div class="classes-modal-backdrop" id="editClassModal" role="dialog" aria-modal="true" aria-labelledby="editClassModalTitle">
    <div class="classes-modal">
        <div class="classes-modal-header">
            <h3 id="editClassModalTitle">Edit Class</h3>
            <button type="button" class="classes-modal-close" id="closeEditClassModal" aria-label="Close edit class dialog">&times;</button>
        </div>
        <form method="post" class="classes-form-stack">
            <input type="hidden" name="csrf_token" value="<?= $safe($csrfToken) ?>">
            <input type="hidden" name="school_id" value="<?= $selectedSchoolId ?>">
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="class_id" id="editClassId" value="">
            <div class="classes-field">
                <label for="editClassName">Class / Grade Name</label>
                <input id="editClassName" name="class_name" maxlength="100" required>
            </div>
            <div class="classes-field">
                <label for="editClassSection">Section (optional)</label>
                <input id="editClassSection" name="section" maxlength="50" placeholder="Leave blank for no section">
            </div>
            <div class="classes-modal-footer">
                <button type="button" class="quick-action" id="cancelEditClassModal" style="border:1px solid var(--sm-border);background:var(--sm-card-bg);border-radius:8px;padding:8px 14px;">Cancel</button>
                <button type="submit" class="cta" style="padding:8px 16px;">Save Changes</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
(() => {
    const classSearch = document.getElementById('classesSearchInput');
    const occupancyFilter = document.getElementById('classesOccupancyFilter');
    const classRows = Array.from(document.querySelectorAll('[data-class-row]'));
    const visibleCountEl = document.getElementById('classesVisibleCount');

    function filterClasses() {
        const term = classSearch ? classSearch.value.trim().toLowerCase() : '';
        const occupancy = occupancyFilter ? occupancyFilter.value : 'all';
        let visible = 0;
        classRows.forEach((row) => {
            const matchesSearch = term === '' || (row.dataset.search || '').includes(term);
            const matchesOccupancy = occupancy === 'all' || row.dataset.occupancy === occupancy;
            const show = matchesSearch && matchesOccupancy;
            row.style.display = show ? '' : 'none';
            if (show) visible++;
        });
        if (visibleCountEl) {
            visibleCountEl.textContent = '(' + visible + ')';
        }
    }

    if (classSearch) classSearch.addEventListener('input', filterClasses);
    if (occupancyFilter) occupancyFilter.addEventListener('change', filterClasses);

    const rosterSearch = document.getElementById('rosterSearchInput');
    const rosterRows = Array.from(document.querySelectorAll('[data-roster-row]'));
    if (rosterSearch) {
        rosterSearch.addEventListener('input', () => {
            const term = rosterSearch.value.trim().toLowerCase();
            rosterRows.forEach((row) => {
                const matches = term === '' || (row.dataset.search || '').includes(term);
                row.style.display = matches ? '' : 'none';
            });
        });
    }

    const modal = document.getElementById('editClassModal');
    const editId = document.getElementById('editClassId');
    const editName = document.getElementById('editClassName');
    const editSection = document.getElementById('editClassSection');
    const closeModal = () => {
        if (modal) modal.classList.remove('is-open');
    };

    document.querySelectorAll('[data-edit-class]').forEach((btn) => {
        btn.addEventListener('click', () => {
            if (!modal || !editId || !editName || !editSection) return;
            editId.value = btn.dataset.classId || '';
            editName.value = btn.dataset.className || '';
            editSection.value = btn.dataset.section || '';
            modal.classList.add('is-open');
            editName.focus();
        });
    });

    document.getElementById('closeEditClassModal')?.addEventListener('click', closeModal);
    document.getElementById('cancelEditClassModal')?.addEventListener('click', closeModal);
    modal?.addEventListener('click', (event) => {
        if (event.target === modal) closeModal();
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') closeModal();
    });
})();
</script>
</body>
</html>
