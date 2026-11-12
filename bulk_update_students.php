<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

$user = scms_require_auth();
$isSuperAdmin = ($user['role'] ?? '') === 'super_admin';
if (!$isSuperAdmin && (!scms_has_permission('students.view') || !scms_has_permission('students.edit'))) {
    http_response_code(403);
    exit('You do not have permission to bulk update student records.');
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
$searchTerm = trim(is_string($_REQUEST['search'] ?? null) ? $_REQUEST['search'] : '');
$csrfToken = scms_csrf_token();
$errors = [];
$successMessage = '';
$submittedFields = [];
$selectedIds = [];
$postedValues = [];
$updatedRows = 0;
$matchedRows = 0;
$allowedStatuses = ['active', 'inactive', 'transferred', 'graduated'];
$editableColumns = [
    'class_id' => 'class_id',
    'status' => 'status',
    'enrollment_date' => 'enrollment_date',
];
$classStatement = $database->prepare(
    'SELECT id, class_name, section FROM school_classes WHERE school_id = :school_id ORDER BY class_name, section'
);
$classStatement->execute(['school_id' => $selectedSchoolId]);
$classes = $classStatement->fetchAll();

if (isset($_SESSION['student_bulk_update_notice']) && is_string($_SESSION['student_bulk_update_notice'])) {
    $successMessage = $_SESSION['student_bulk_update_notice'];
    unset($_SESSION['student_bulk_update_notice']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!scms_csrf_is_valid($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session could not be verified. Please refresh the page and try again.';
    } elseif ($requestedSchoolId === false || $requestedSchoolId === null || !in_array((int) $requestedSchoolId, $schoolIds, true)) {
        $errors[] = 'Select a valid school before updating students.';
    } else {
        $rawIds = $_POST['student_ids'] ?? [];
        if (!is_array($rawIds) || count($rawIds) > 500) {
            $errors[] = 'Select no more than 500 students at a time.';
        } else {
            foreach ($rawIds as $rawId) {
                if (!is_string($rawId) && !is_int($rawId)) {
                    $errors[] = 'The selected student list contains an invalid record.';
                    break;
                }
                $studentId = filter_var($rawId, FILTER_VALIDATE_INT);
                if ($studentId === false || $studentId < 1) {
                    $errors[] = 'The selected student list contains an invalid record.';
                    break;
                }
                $selectedIds[] = (int) $studentId;
            }
            $selectedIds = array_values(array_unique($selectedIds));
            if ($selectedIds === []) {
                $errors[] = 'Select at least one student to update.';
            }
        }

        $submittedFields = $_POST['update_fields'] ?? [];
        if (!is_array($submittedFields)) {
            $errors[] = 'Choose valid fields to update.';
            $submittedFields = [];
        }
        $fieldsToUpdate = [];
        foreach ($editableColumns as $field => $column) {
            if (($submittedFields[$field] ?? null) !== '1') {
                continue;
            }
            $value = $_POST[$field] ?? null;
            if (!is_string($value)) {
                $errors[] = 'The selected ' . str_replace('_', ' ', $field) . ' value is invalid.';
                continue;
            }
            $value = trim($value);
            $postedValues[$field] = $value;
            if ($field === 'class_id') {
                $classId = filter_var($value, FILTER_VALIDATE_INT);
                if ($classId === false || $classId === null || $classId < 1) {
                    $errors[] = 'Select a valid registered class.';
                } else {
                    $selectedClassStatement = $database->prepare(
                        'SELECT id, class_name, section FROM school_classes WHERE id = :id AND school_id = :school_id LIMIT 1'
                    );
                    $selectedClassStatement->execute(['id' => $classId, 'school_id' => $selectedSchoolId]);
                    $selectedClass = $selectedClassStatement->fetch();
                    if ($selectedClass === false) {
                        $errors[] = 'Select a class registered at this school.';
                    } else {
                        $fieldsToUpdate['class_id'] = (int) $selectedClass['id'];
                        $fieldsToUpdate['class_name'] = $selectedClass['class_name'];
                        $fieldsToUpdate['section'] = $selectedClass['section'] !== '' ? $selectedClass['section'] : null;
                    }
                }
            } elseif ($field === 'status') {
                if (!in_array($value, $allowedStatuses, true)) {
                    $errors[] = 'Select a valid student status.';
                } else {
                    $fieldsToUpdate[$column] = $value;
                }
            } elseif ($field === 'enrollment_date') {
                $date = $value !== '' ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : null;
                $dateErrors = $value !== '' ? DateTimeImmutable::getLastErrors() : false;
                if ($value !== '' && ($date === false
                    || $date->format('Y-m-d') !== $value
                    || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0)))) {
                    $errors[] = 'Enrollment date must be blank or use YYYY-MM-DD format.';
                } else {
                    $fieldsToUpdate[$column] = $value !== '' ? $value : null;
                }
            }
        }
        if ($fieldsToUpdate === []) {
            $errors[] = 'Choose at least one valid field to update.';
        }

        if ($errors === []) {
            try {
                $database->beginTransaction();
                $idPlaceholders = [];
                $parameters = ['school_id' => $selectedSchoolId];
                foreach ($selectedIds as $index => $studentId) {
                    $placeholder = 'student_id_' . $index;
                    $idPlaceholders[] = ':' . $placeholder;
                    $parameters[$placeholder] = $studentId;
                }
                $where = 'school_id = :school_id AND id IN (' . implode(', ', $idPlaceholders) . ')';
                $countStatement = $database->prepare('SELECT COUNT(*) FROM students WHERE ' . $where);
                $countStatement->execute($parameters);
                $matchedRows = (int) $countStatement->fetchColumn();
                if ($matchedRows !== count($selectedIds)) {
                    throw new RuntimeException('One or more selected student records no longer exist in this school.');
                }

                $assignments = [];
                foreach ($fieldsToUpdate as $column => $value) {
                    $placeholder = 'value_' . $column;
                    $assignments[] = $column . ' = :' . $placeholder;
                    $parameters[$placeholder] = $value;
                }
                $assignments[] = 'updated_at = CURRENT_TIMESTAMP';
                $updateStatement = $database->prepare(
                    'UPDATE students SET ' . implode(', ', $assignments) . ' WHERE ' . $where
                );
                $updateStatement->execute($parameters);
                $updatedRows = $updateStatement->rowCount();
                $database->commit();

                scms_audit_log('student_bulk_updated', 'student', null, [
                    'school_id' => $selectedSchoolId,
                    'selected_count' => $matchedRows,
                    'changed_count' => $updatedRows,
                    'fields' => array_keys($fieldsToUpdate),
                ], $selectedSchoolId);
                $_SESSION['student_bulk_update_notice'] = $updatedRows . ' of ' . $matchedRows
                    . ' selected student record' . ($matchedRows === 1 ? '' : 's') . ' changed.';
                $redirect = 'bulk_update_students.php?school_id=' . $selectedSchoolId;
                if ($searchTerm !== '') {
                    $redirect .= '&search=' . rawurlencode($searchTerm);
                }
                header('Location: ' . $redirect);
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
                error_log('SCMS student bulk update error: ' . $exception->getMessage());
                $errors[] = 'The selected student records could not be updated. Please try again.';
            }
        }
    }
}

$studentRows = [];
if ($selectedSchoolId > 0) {
    $studentQuery = 'SELECT s.id, s.first_name, s.last_name, s.admission_number,
                            c.class_name, c.section, s.status
                     FROM students s
                     INNER JOIN school_classes c ON c.id = s.class_id AND c.school_id = s.school_id
                     WHERE s.school_id = :school_id';
    $studentParameters = ['school_id' => $selectedSchoolId];
    if ($searchTerm !== '') {
        $studentQuery .= ' AND (
            s.first_name LIKE :first_name_search OR s.last_name LIKE :last_name_search OR
            s.admission_number LIKE :admission_search OR c.class_name LIKE :class_search OR
            c.section LIKE :section_search
        )';
        $searchValue = '%' . $searchTerm . '%';
        $studentParameters['first_name_search'] = $searchValue;
        $studentParameters['last_name_search'] = $searchValue;
        $studentParameters['admission_search'] = $searchValue;
        $studentParameters['class_search'] = $searchValue;
        $studentParameters['section_search'] = $searchValue;
    }
    $studentQuery .= ' ORDER BY s.last_name, s.first_name LIMIT 500';
    $studentStatement = $database->prepare($studentQuery);
    $studentStatement->execute($studentParameters);
    $studentRows = $studentStatement->fetchAll();
}

$schoolName = '';
foreach ($schools as $school) {
    if ((int) $school['id'] === $selectedSchoolId) {
        $schoolName = (string) $school['name'];
        break;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Bulk Update Students | SCMS</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="stylesheet" href="assets/css/staff_management.css">
</head>
<body class="staff-tool-page">
<?php include __DIR__ . '/sidebar.php'; ?>
<main class="staff-tool-content">
    <?php include __DIR__ . '/includes/topbar.php'; ?>
    <header class="staff-tool-header">
        <div>
            <a class="staff-tool-back" href="students.php?school_id=<?= (int) $selectedSchoolId ?>"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Student Management</a>
            <h1>Bulk Update Students</h1>
            <p>Select students and choose only the fields to change at <?= scms_escape($schoolName !== '' ? $schoolName : 'your school') ?>.</p>
        </div>
    </header>

    <?php if ($successMessage !== ''): ?><div class="staff-tool-alert success" role="status"><?= scms_escape($successMessage) ?></div><?php endif; ?>
    <?php if ($errors !== []): ?>
        <div class="staff-tool-alert error" role="alert"><ul><?php foreach ($errors as $error): ?><li><?= scms_escape($error) ?></li><?php endforeach; ?></ul></div>
    <?php endif; ?>

    <form method="get" class="staff-tool-card staff-tool-school-form">
        <label class="staff-tool-field">
            <span>School</span>
            <select name="school_id" onchange="this.form.submit()">
                <?php foreach ($schools as $school): ?><option value="<?= (int) $school['id'] ?>" <?= (int) $school['id'] === $selectedSchoolId ? 'selected' : '' ?>><?= scms_escape($school['name']) ?></option><?php endforeach; ?>
            </select>
        </label>
        <label class="staff-tool-field">
                <span>Find students</span>
                <input type="search" name="search" value="<?= scms_escape($searchTerm) ?>" placeholder="Search name, SDMS CODE, or class">
        </label>
        <button class="staff-tool-button secondary" type="submit"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i> Search</button>
    </form>

    <form method="post" class="staff-tool-card" id="student-bulk-update-form">
        <input type="hidden" name="csrf_token" value="<?= scms_escape($csrfToken) ?>">
        <input type="hidden" name="school_id" value="<?= (int) $selectedSchoolId ?>">
        <input type="hidden" name="search" value="<?= scms_escape($searchTerm) ?>">

        <h2>1. Choose students <span class="staff-tool-count"><?= count($studentRows) ?> shown</span></h2>
        <div class="staff-tool-table-wrap">
            <table class="staff-tool-table">
                <thead><tr>
                    <th><input type="checkbox" id="select-all-students" aria-label="Select all displayed students"></th>
                    <th>Name</th><th>SDMS CODE</th><th>Class</th><th>Section</th><th>Status</th>
                </tr></thead>
                <tbody>
                <?php foreach ($studentRows as $student): ?>
                    <tr>
                        <td><input type="checkbox" name="student_ids[]" value="<?= (int) $student['id'] ?>" <?= in_array((int) $student['id'], $selectedIds, true) ? 'checked' : '' ?>></td>
                        <td><?= scms_escape($student['first_name'] . ' ' . $student['last_name']) ?></td>
                        <td><?= scms_escape($student['admission_number']) ?></td>
                        <td><?= scms_escape($student['class_name']) ?></td>
                        <td><?= scms_escape($student['section'] ?: '-') ?></td>
                        <td><?= scms_escape(ucfirst((string) $student['status'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($studentRows === []): ?><tr><td colspan="6" class="staff-tool-empty">No students match this school and search.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php if (count($studentRows) >= 500): ?><p class="staff-tool-hint">The list is limited to 500 matches. Search for a smaller group before selecting students.</p><?php endif; ?>

        <h2>2. Select the fields to update</h2>
        <p class="staff-tool-hint">Unchecked fields remain unchanged. Updates apply only to the selected students.</p>
        <div class="staff-tool-update-grid">
            <label class="staff-tool-update-field">
                <span><input type="checkbox" name="update_fields[class_id]" value="1" <?= isset($submittedFields['class_id']) ? 'checked' : '' ?>> Class / Section</span>
                <select name="class_id"><option value="">Select a registered class</option><?php foreach ($classes as $class): ?><option value="<?= (int) $class['id'] ?>" <?= (string) $class['id'] === ($postedValues['class_id'] ?? '') ? 'selected' : '' ?>><?= scms_escape($class['class_name'] . ($class['section'] !== '' ? ' - ' . $class['section'] : '')) ?></option><?php endforeach; ?></select>
            </label>
            <label class="staff-tool-update-field">
                <span><input type="checkbox" name="update_fields[status]" value="1" <?= isset($submittedFields['status']) ? 'checked' : '' ?>> Status</span>
                <select name="status"><?php foreach ($allowedStatuses as $status): ?><option value="<?= scms_escape($status) ?>" <?= ($postedValues['status'] ?? '') === $status ? 'selected' : '' ?>><?= scms_escape(ucfirst($status)) ?></option><?php endforeach; ?></select>
            </label>
            <label class="staff-tool-update-field">
                <span><input type="checkbox" name="update_fields[enrollment_date]" value="1" <?= isset($submittedFields['enrollment_date']) ? 'checked' : '' ?>> Enrollment date</span>
                <input type="date" name="enrollment_date" value="<?= scms_escape($postedValues['enrollment_date'] ?? '') ?>">
            </label>
        </div>
        <button class="staff-tool-button primary" type="submit" onclick="return confirm('Apply the selected changes to the chosen students?');"><i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i> Update Selected Students</button>
    </form>
</main>
<script>
document.getElementById('select-all-students')?.addEventListener('change', function () {
    document.querySelectorAll('input[name="student_ids[]"]').forEach(function (checkbox) {
        checkbox.checked = document.getElementById('select-all-students').checked;
    });
});
</script>
</body>
</html>
