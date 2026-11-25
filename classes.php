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
if ($isSuperAdmin) {
    $schools = $database->query('SELECT id, name FROM schools ORDER BY name')->fetchAll();
} else {
    $schoolStatement = $database->prepare('SELECT id, name FROM schools WHERE id = :id LIMIT 1');
    $schoolStatement->execute(['id' => $tenantSchoolId]);
    $schools = $schoolStatement->fetchAll();
}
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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    $postedSchoolId = filter_var($_POST['school_id'] ?? null, FILTER_VALIDATE_INT);
    if (!scms_csrf_is_valid($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session is invalid or expired. Please refresh the page and try again.';
    } elseif ($postedSchoolId === false || $postedSchoolId === null || !in_array((int) $postedSchoolId, $schoolIds, true)) {
        $errors[] = 'Select a valid school.';
    } else {
        $selectedSchoolId = (int) $postedSchoolId;
        $classId = filter_var($_POST['class_id'] ?? null, FILTER_VALIDATE_INT);
        $className = is_string($_POST['class_name'] ?? null) ? trim($_POST['class_name']) : '';
        $section = is_string($_POST['section'] ?? null) ? trim($_POST['section']) : '';

        if ($action === 'transfer') {
            if (!$canEditClass) {
                http_response_code(403);
                exit('You do not have permission to transfer students between classes.');
            }
            $studentId = filter_var($_POST['student_id'] ?? null, FILTER_VALIDATE_INT);
            $targetClassId = filter_var($_POST['target_class_id'] ?? null, FILTER_VALIDATE_INT);
            if ($classId === false || $classId === null || $classId < 1
                || $studentId === false || $studentId === null || $studentId < 1
                || $targetClassId === false || $targetClassId === null || $targetClassId < 1) {
                $errors[] = 'Select a valid student and destination class.';
            } elseif ($targetClassId === $classId) {
                $errors[] = 'Choose a different destination class.';
            } else {
                try {
                    $database->beginTransaction();
                    $studentStatement = $database->prepare(
                        'SELECT id FROM students
                         WHERE id = :student_id AND school_id = :school_id AND class_id = :class_id
                         LIMIT 1 FOR UPDATE'
                    );
                    $studentStatement->execute([
                        'student_id' => $studentId,
                        'school_id' => $selectedSchoolId,
                        'class_id' => $classId,
                    ]);
                    if ($studentStatement->fetchColumn() === false) {
                        throw new RuntimeException('The student is no longer enrolled in this class.');
                    }

                    $targetStatement = $database->prepare(
                        'SELECT id, class_name, section FROM school_classes
                         WHERE id = :id AND school_id = :school_id LIMIT 1'
                    );
                    $targetStatement->execute(['id' => $targetClassId, 'school_id' => $selectedSchoolId]);
                    $targetClass = $targetStatement->fetch();
                    if ($targetClass === false) {
                        throw new RuntimeException('Choose a destination class registered at this school.');
                    }

                    $transfer = $database->prepare(
                        'UPDATE students SET class_id = :target_class_id, class_name = :class_name,
                            section = :section, updated_at = CURRENT_TIMESTAMP
                         WHERE id = :student_id AND school_id = :school_id AND class_id = :source_class_id'
                    );
                    $transfer->execute([
                        'target_class_id' => (int) $targetClass['id'],
                        'class_name' => $targetClass['class_name'],
                        'section' => $targetClass['section'] !== '' ? $targetClass['section'] : null,
                        'student_id' => $studentId,
                        'school_id' => $selectedSchoolId,
                        'source_class_id' => $classId,
                    ]);
                    if ($transfer->rowCount() !== 1) {
                        throw new RuntimeException('The student transfer could not be completed. Refresh and try again.');
                    }
                    $database->commit();
                    scms_audit_log('student_class_transferred', 'student', (int) $studentId, [
                        'school_id' => $selectedSchoolId,
                        'from_class_id' => (int) $classId,
                        'to_class_id' => (int) $targetClass['id'],
                        'transferred_by' => $user['id'],
                    ], $selectedSchoolId);
                    $_SESSION['school_class_notice'] = 'The student was transferred successfully.';
                    header('Location: classes.php?school_id=' . $selectedSchoolId . '&class_id=' . (int) $targetClass['id']);
                    exit;
                } catch (RuntimeException $exception) {
                    if ($database->inTransaction()) {
                        $database->rollBack();
                    }
                    $errors[] = $exception->getMessage();
                } catch (PDOException $exception) {
                    if ($database->inTransaction()) {
                        $database->rollBack();
                    }
                    error_log('SCMS student class transfer error: ' . $exception->getMessage());
                    $errors[] = 'The student transfer could not be completed. Please try again.';
                }
            }
        } elseif ($action === 'delete') {
            if (!$canDeleteClass) {
                http_response_code(403);
                exit('You do not have permission to delete school classes.');
            } elseif ($classId === false || $classId === null || $classId < 1) {
                $errors[] = 'The selected class is invalid.';
            } else {
                try {
                    $delete = $database->prepare('DELETE FROM school_classes WHERE id = :id AND school_id = :school_id');
                    $delete->execute(['id' => $classId, 'school_id' => $selectedSchoolId]);
                    if ($delete->rowCount() > 0) {
                        scms_audit_log('school_class_deleted', 'school_class', (int) $classId, [
                            'school_id' => $selectedSchoolId,
                            'deleted_by' => $user['id'],
                        ], $selectedSchoolId);
                        $_SESSION['school_class_notice'] = 'The class was deleted successfully.';
                        header('Location: classes.php?school_id=' . $selectedSchoolId);
                        exit;
                    }
                    $errors[] = 'The selected class could not be found.';
                } catch (PDOException $exception) {
                    if ((string) $exception->getCode() === '23000') {
                        $errors[] = 'This class has students assigned to it and cannot be deleted.';
                    } else {
                        error_log('SCMS class deletion error: ' . $exception->getMessage());
                        $errors[] = 'The class could not be deleted. Please try again.';
                    }
                }
            }
        } elseif ($action === 'save') {
            if (array_key_exists('class_id', $_POST)
                && ($classId === false || $classId === null || $classId < 1)) {
                $errors[] = 'The selected class is invalid.';
            }
            $isClassUpdate = $classId !== false && $classId !== null && $classId > 0;
            if (($isClassUpdate && !$canEditClass) || (!$isClassUpdate && !$canCreateClass)) {
                http_response_code(403);
                exit($isClassUpdate
                    ? 'You do not have permission to edit school classes.'
                    : 'You do not have permission to create school classes.');
            }
            if ($className === '' || mb_strlen($className) > 100) {
                $errors[] = 'Class name must contain 1 to 100 characters.';
            }
            if (mb_strlen($section) > 50) {
                $errors[] = 'Section must be 50 characters or fewer.';
            }
            if ($classId !== false && $classId !== null && $classId > 0) {
                $update = $database->prepare(
                    'UPDATE school_classes SET class_name = :class_name, section = :section
                     WHERE id = :id AND school_id = :school_id'
                );
                $parameters = [
                    'class_name' => $className,
                    'section' => $section,
                    'id' => $classId,
                    'school_id' => $selectedSchoolId,
                ];
                $statement = $update;
                $isUpdate = true;
            } else {
                $statement = $database->prepare(
                    'INSERT INTO school_classes (school_id, class_name, section)
                     VALUES (:school_id, :class_name, :section)'
                );
                $parameters = [
                    'school_id' => $selectedSchoolId,
                    'class_name' => $className,
                    'section' => $section,
                ];
                $isUpdate = false;
            }

            if ($errors === []) {
                try {
                    if ($isUpdate) {
                        $database->beginTransaction();
                    }
                    $statement->execute($parameters);
                    $savedClassId = $classId !== false && $classId !== null && $classId > 0
                        ? (int) $classId
                        : (int) $database->lastInsertId();
                    if ($isUpdate) {
                        $syncStudents = $database->prepare(
                            'UPDATE students SET class_name = :class_name, section = :section
                             WHERE class_id = :class_id AND school_id = :school_id'
                        );
                        $syncStudents->execute([
                            'class_name' => $className,
                            'section' => $section !== '' ? $section : null,
                            'class_id' => $savedClassId,
                            'school_id' => $selectedSchoolId,
                        ]);
                        $database->commit();
                    }
                    scms_audit_log(
                        $classId !== false && $classId !== null && $classId > 0 ? 'school_class_updated' : 'school_class_created',
                        'school_class',
                        $savedClassId,
                        ['school_id' => $selectedSchoolId, 'name' => $className, 'section' => $section],
                        $selectedSchoolId
                    );
                    $_SESSION['school_class_notice'] = 'The class was saved successfully.';
                    header('Location: classes.php?school_id=' . $selectedSchoolId);
                    exit;
                } catch (PDOException $exception) {
                    if ($database->inTransaction()) {
                        $database->rollBack();
                    }
                    error_log('SCMS class save error: ' . $exception->getMessage());
                    $errors[] = (string) $exception->getCode() === '23000'
                        ? 'A class with this name and section already exists at this school.'
                        : 'The class could not be saved. Please try again.';
                }
            }
        } else {
            http_response_code(400);
            exit('Unsupported class action.');
        }
    }
}

if (isset($_SESSION['school_class_notice']) && is_string($_SESSION['school_class_notice'])) {
    $success = $_SESSION['school_class_notice'];
    unset($_SESSION['school_class_notice']);
}
$classes = [];
if ($selectedSchoolId > 0) {
    $classStatement = $database->prepare(
        'SELECT c.id, c.class_name, c.section, COUNT(s.id) AS student_count
         FROM school_classes c
         LEFT JOIN students s ON s.class_id = c.id AND s.school_id = c.school_id
         WHERE c.school_id = :school_id
         GROUP BY c.id, c.class_name, c.section
         ORDER BY c.class_name, c.section'
    );
    $classStatement->execute(['school_id' => $selectedSchoolId]);
    $classes = $classStatement->fetchAll();
}
$requestedClassValue = $_GET['class_id'] ?? (
    $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'transfer'
        ? ($_POST['class_id'] ?? null)
        : null
);
$requestedClassId = filter_var($requestedClassValue, FILTER_VALIDATE_INT);
if ($requestedClassValue !== null && ($requestedClassId === false || $requestedClassId < 1)) {
    http_response_code(400);
    exit('The selected class ID is invalid.');
}
$selectedClassId = $requestedClassId !== false
    && $requestedClassId !== null
    && $requestedClassId > 0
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
        'SELECT id, first_name, last_name, admission_number, email, phone, guardian_name,
                guardian_phone, status, enrollment_date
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
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="class_students_' . $selectedClassId . '.csv"');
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
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="stylesheet" href="assets/css/staff_management.css">
    <style>
        .staff-tool-inline-input { width: 100%; min-height: 36px; padding: 7px 9px; border: 1px solid #d5e3f5; border-radius: 6px; background: #fff; color: #244b7d; font: inherit; }
        .class-actions { display: flex; gap: 6px; align-items: center; }
        .class-report-actions { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 14px; }
        .class-report-actions form { display: inline-flex; align-items: center; gap: 6px; }
        .transfer-form { display: flex; gap: 6px; align-items: center; min-width: 260px; }
        .transfer-form select { min-width: 150px; }
        .class-view-link { white-space: nowrap; }
        @media print {
            .scms-sidebar, .app-topbar, .staff-tool-header, .class-toolbar, .class-registry,
            .class-report-actions, .transfer-form, .class-action-column { display: none !important; }
            .staff-tool-content { width: 100% !important; margin: 0 !important; padding: 0 !important; }
            .staff-tool-card { border: 0 !important; box-shadow: none !important; }
            .class-report { display: block !important; }
        }
    </style>
</head>
<body class="staff-tool-page">
<?php include __DIR__ . '/sidebar.php'; ?>
<main class="staff-tool-content">
    <?php include __DIR__ . '/includes/topbar.php'; ?>
    <header class="staff-tool-header">
        <div>
            <a class="staff-tool-back" href="students.php?school_id=<?= $selectedSchoolId ?>"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Student Management</a>
            <h1>Manage Classes</h1>
            <p>Create and update the class and section registry for <?= $safe($schoolName) ?>.</p>
        </div>
        <?php if ($canEditClass): ?>
        <div>
            <a class="staff-tool-button primary" href="promote_students.php?school_id=<?= $selectedSchoolId ?>">
                <i class="fa-solid fa-arrow-up-right-dots" aria-hidden="true"></i> Promote / Graduate Students
            </a>
        </div>
        <?php endif; ?>
    </header>

    <?php if ($success !== ''): ?><div class="staff-tool-alert success" role="status"><?= $safe($success) ?></div><?php endif; ?>
    <?php if ($errors !== []): ?><div class="staff-tool-alert error" role="alert"><ul><?php foreach ($errors as $error): ?><li><?= $safe($error) ?></li><?php endforeach; ?></ul></div><?php endif; ?>

    <?php if ($isSuperAdmin): ?>
    <form method="get" class="staff-tool-card staff-tool-school-form class-toolbar">
        <label class="staff-tool-field"><span>School</span><select name="school_id" onchange="this.form.submit()"><?php foreach ($schools as $school): ?><option value="<?= (int) $school['id'] ?>" <?= (int) $school['id'] === $selectedSchoolId ? 'selected' : '' ?>><?= $safe($school['name']) ?></option><?php endforeach; ?></select></label>
    </form>
    <?php endif; ?>

    <?php if ($canCreateClass): ?>
    <form method="post" class="staff-tool-card staff-tool-school-form class-toolbar">
        <input type="hidden" name="csrf_token" value="<?= $safe($csrfToken) ?>">
        <input type="hidden" name="school_id" value="<?= $selectedSchoolId ?>">
        <input type="hidden" name="action" value="save">
        <label class="staff-tool-field"><span>Class / Grade</span><input name="class_name" maxlength="100" required placeholder="e.g. Grade 8"></label>
        <label class="staff-tool-field"><span>Section (optional)</span><input name="section" maxlength="50" placeholder="e.g. A"></label>
        <button class="staff-tool-button primary" type="submit"><i class="fa-solid fa-plus" aria-hidden="true"></i> Add Class</button>
    </form>
    <?php endif; ?>

    <section class="staff-tool-card class-registry">
        <h2>Classes <span class="staff-tool-count"><?= count($classes) ?> registered</span></h2>
        <div class="staff-tool-table-wrap">
            <table class="staff-tool-table">
                <thead><tr><th>Class / Grade</th><th>Section</th><th>Students enrolled</th><th>View</th><?php if ($canEditClass || $canDeleteClass): ?><th>Actions</th><?php endif; ?></tr></thead>
                <tbody>
                <?php foreach ($classes as $class): ?>
                    <?php $classFormId = 'class-edit-' . (int) $class['id']; ?>
                    <tr>
                        <td>
                            <?php if ($canEditClass): ?>
                            <form id="<?= $classFormId ?>" method="post"></form>
                            <input type="hidden" form="<?= $classFormId ?>" name="csrf_token" value="<?= $safe($csrfToken) ?>"><input type="hidden" form="<?= $classFormId ?>" name="school_id" value="<?= $selectedSchoolId ?>"><input type="hidden" form="<?= $classFormId ?>" name="class_id" value="<?= (int) $class['id'] ?>"><input type="hidden" form="<?= $classFormId ?>" name="action" value="save">
                            <input class="staff-tool-inline-input" form="<?= $classFormId ?>" name="class_name" maxlength="100" required value="<?= $safe($class['class_name']) ?>">
                            <?php else: ?><?= $safe($class['class_name']) ?><?php endif; ?>
                        </td>
                        <td><?php if ($canEditClass): ?><input class="staff-tool-inline-input" form="<?= $classFormId ?>" name="section" maxlength="50" value="<?= $safe($class['section']) ?>" placeholder="No section"><?php else: ?><?= $safe($class['section'] !== '' ? $class['section'] : '-') ?><?php endif; ?></td>
                        <td><?= (int) $class['student_count'] ?></td>
                        <td><a class="staff-tool-button secondary class-view-link" href="classes.php?school_id=<?= $selectedSchoolId ?>&amp;class_id=<?= (int) $class['id'] ?>"><i class="fa-solid fa-users" aria-hidden="true"></i> View students</a></td>
                        <?php if ($canEditClass || $canDeleteClass): ?>
                        <td>
                            <?php if ($canEditClass): ?>
                            <button class="staff-tool-button secondary" type="submit" form="<?= $classFormId ?>"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i> Save</button>
                            <?php endif; ?>
                            <?php if ($canDeleteClass): ?><form method="post" class="class-actions" onsubmit="return confirm('Delete this class? Classes with assigned students cannot be deleted.');">
                                <input type="hidden" name="csrf_token" value="<?= $safe($csrfToken) ?>"><input type="hidden" name="school_id" value="<?= $selectedSchoolId ?>"><input type="hidden" name="class_id" value="<?= (int) $class['id'] ?>"><input type="hidden" name="action" value="delete">
                                <button class="staff-tool-button secondary" type="submit" <?= (int) $class['student_count'] > 0 ? 'disabled title="Students are assigned to this class"' : '' ?>><i class="fa-solid fa-trash-can" aria-hidden="true"></i> Delete</button>
                            </form><?php endif; ?>
                        </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                <?php if ($classes === []): ?><tr><td colspan="<?= $canEditClass || $canDeleteClass ? 5 : 4 ?>" class="staff-tool-empty">No classes have been registered for this school.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <?php if ($selectedClass !== null): ?>
    <section class="staff-tool-card class-report" aria-labelledby="class-report-title">
        <h2 id="class-report-title">
            Students in <?= $safe($selectedClass['class_name'] . ($selectedClass['section'] !== '' ? ' - ' . $selectedClass['section'] : '')) ?>
            <span class="staff-tool-count"><?= count($classStudents) ?> enrolled</span>
        </h2>
        <div class="class-report-actions">
            <?php if ($canEditClass): ?>
            <a class="staff-tool-button primary" href="promote_students.php?school_id=<?= $selectedSchoolId ?>&amp;class_id=<?= (int) $selectedClass['id'] ?>"><i class="fa-solid fa-arrow-up-right-dots" aria-hidden="true"></i> Promote / Graduate Class</a>
            <?php endif; ?>
            <a class="staff-tool-button secondary" href="classes.php?school_id=<?= $selectedSchoolId ?>&amp;class_id=<?= (int) $selectedClass['id'] ?>&amp;report=csv"><i class="fa-solid fa-download" aria-hidden="true"></i> Download CSV</a>
            <button class="staff-tool-button secondary" type="button" onclick="window.print()"><i class="fa-solid fa-print" aria-hidden="true"></i> Print / Save as PDF</button>
            <a class="staff-tool-button secondary" href="classes.php?school_id=<?= $selectedSchoolId ?>"><i class="fa-solid fa-list" aria-hidden="true"></i> Back to classes</a>
        </div>
        <div class="staff-tool-table-wrap">
            <table class="staff-tool-table">
                <thead><tr><th>SDMS CODE</th><th>Student name</th><th>Email</th><th>Phone</th><th>Status</th><th>Enrollment date</th><?php if ($canEditClass): ?><th class="class-action-column">Transfer to</th><?php endif; ?></tr></thead>
                <tbody>
                <?php foreach ($classStudents as $student): ?>
                    <tr>
                        <td><?= $safe($student['admission_number']) ?></td>
                        <td><?= $safe(trim($student['first_name'] . ' ' . $student['last_name'])) ?></td>
                        <td><?= $safe($student['email'] ?: '-') ?></td>
                        <td><?= $safe($student['phone'] ?: '-') ?></td>
                        <td><?= $safe(ucfirst((string) $student['status'])) ?></td>
                        <td><?= $safe($student['enrollment_date'] ?: '-') ?></td>
                        <?php if ($canEditClass): ?>
                        <td class="class-action-column">
                            <form method="post" class="transfer-form" onsubmit="return confirm('Transfer this student to the selected class?');">
                                <input type="hidden" name="csrf_token" value="<?= $safe($csrfToken) ?>">
                                <input type="hidden" name="school_id" value="<?= $selectedSchoolId ?>">
                                <input type="hidden" name="action" value="transfer">
                                <input type="hidden" name="class_id" value="<?= (int) $selectedClass['id'] ?>">
                                <input type="hidden" name="student_id" value="<?= (int) $student['id'] ?>">
                                <select name="target_class_id" required aria-label="Destination class for <?= $safe(trim($student['first_name'] . ' ' . $student['last_name'])) ?>">
                                    <option value="">Select class</option>
                                    <?php foreach ($classes as $targetClass): ?>
                                        <?php if ((int) $targetClass['id'] !== (int) $selectedClass['id']): ?>
                                        <option value="<?= (int) $targetClass['id'] ?>"><?= $safe($targetClass['class_name'] . ($targetClass['section'] !== '' ? ' - ' . $targetClass['section'] : '')) ?></option>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                </select>
                                <button class="staff-tool-button secondary" type="submit" <?= count($classes) < 2 ? 'disabled title="Add another class before transferring students"' : '' ?>><i class="fa-solid fa-right-left" aria-hidden="true"></i> Transfer</button>
                            </form>
                        </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                <?php if ($classStudents === []): ?><tr><td colspan="<?= $canEditClass ? 7 : 6 ?>" class="staff-tool-empty">No students are enrolled in this class.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
        <p class="staff-tool-hint">The CSV download includes student contact, guardian, enrollment, and status fields. Print can also be saved as PDF from your browser’s print dialog.</p>
    </section>
    <?php endif; ?>
</main>
</body>
</html>
