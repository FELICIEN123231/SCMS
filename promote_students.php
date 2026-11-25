<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

$user = scms_require_auth();
$isSuperAdmin = ($user['role'] ?? '') === 'super_admin';
if (!$isSuperAdmin && (!scms_has_permission('students.view') || !scms_has_permission('students.edit'))) {
    http_response_code(403);
    exit('You do not have permission to promote or graduate students.');
}
$canManageSettings = $isSuperAdmin || scms_has_permission('admin.settings');

/**
 * Suggest the next academic year string based on the school's current academic year.
 */
function scms_suggest_next_academic_year(?string $currentYear): string
{
    $trimmed = trim((string) $currentYear);
    if ($trimmed !== '' && preg_match('/^(\d{4})(\s*[-–\/]\s*)(\d{4})$/', $trimmed, $matches) === 1) {
        $start = (int) $matches[1] + 1;
        $end = (int) $matches[3] + 1;
        return $start . $matches[2] . $end;
    }
    if ($trimmed !== '' && preg_match('/^\d{4}$/', $trimmed) === 1) {
        return (string) ((int) $trimmed + 1);
    }
    $year = (int) date('Y');
    return $year . ' - ' . ($year + 1);
}

$database = scms_database();
$tenantSchoolId = scms_current_tenant();
if (!$isSuperAdmin && $tenantSchoolId === null) {
    http_response_code(403);
    exit('Your account is not assigned to a school.');
}

if ($isSuperAdmin) {
    $schools = $database->query('SELECT id, name, academic_year FROM schools ORDER BY name')->fetchAll();
} else {
    $schoolStatement = $database->prepare('SELECT id, name, academic_year FROM schools WHERE id = :id LIMIT 1');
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

$selectedSchool = null;
foreach ($schools as $school) {
    if ((int) $school['id'] === $selectedSchoolId) {
        $selectedSchool = $school;
        break;
    }
}
$schoolName = $selectedSchool !== null ? (string) $selectedSchool['name'] : 'School';
$currentAcademicYear = $selectedSchool !== null ? trim((string) ($selectedSchool['academic_year'] ?? '')) : '';
$suggestedNextAcademicYear = scms_suggest_next_academic_year($currentAcademicYear);

$csrfToken = scms_csrf_token();
$errors = [];
$successMessage = '';

if (isset($_SESSION['student_promotion_notice']) && is_string($_SESSION['student_promotion_notice'])) {
    $successMessage = $_SESSION['student_promotion_notice'];
    unset($_SESSION['student_promotion_notice']);
}

$classes = [];
if ($selectedSchoolId > 0) {
    $classStatement = $database->prepare(
        "SELECT c.id, c.class_name, c.section,
                SUM(CASE WHEN s.status = 'active' THEN 1 ELSE 0 END) AS active_count,
                COUNT(s.id) AS total_count
         FROM school_classes c
         LEFT JOIN students s ON s.class_id = c.id AND s.school_id = c.school_id
         WHERE c.school_id = :school_id
         GROUP BY c.id, c.class_name, c.section
         ORDER BY c.class_name, c.section"
    );
    $classStatement->execute(['school_id' => $selectedSchoolId]);
    $classes = $classStatement->fetchAll();
}

$classIds = array_map(static fn (array $class): int => (int) $class['id'], $classes);
$requestedFromClassId = filter_var($_POST['from_class_id'] ?? $_GET['class_id'] ?? null, FILTER_VALIDATE_INT);
$selectedFromClassId = $requestedFromClassId !== false
    && $requestedFromClassId !== null
    && in_array((int) $requestedFromClassId, $classIds, true)
        ? (int) $requestedFromClassId
        : ($classIds[0] ?? 0);

$postedActionType = is_string($_POST['action_type'] ?? null) ? $_POST['action_type'] : 'promote';
$postedToClassId = filter_var($_POST['to_class_id'] ?? null, FILTER_VALIDATE_INT);
$postedAcademicYearTo = is_string($_POST['academic_year_to'] ?? null)
    ? trim($_POST['academic_year_to'])
    : $suggestedNextAcademicYear;
$postedNotes = is_string($_POST['notes'] ?? null) ? trim($_POST['notes']) : '';
$postedUpdateSchoolYear = ($_POST['update_school_academic_year'] ?? '') === '1';
$postedStudentIds = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!scms_csrf_is_valid($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session is invalid or expired. Please refresh the page and try again.';
    } elseif ($selectedSchoolId < 1) {
        $errors[] = 'Select a valid school.';
    } elseif ($selectedFromClassId < 1) {
        $errors[] = 'Select a valid source class.';
    } elseif (!in_array($postedActionType, ['promote', 'graduate'], true)) {
        $errors[] = 'Select a valid promotion action.';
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
                $postedStudentIds[] = (int) $studentId;
            }
            $postedStudentIds = array_values(array_unique($postedStudentIds));
            if ($postedStudentIds === []) {
                $errors[] = 'Select at least one active student to process.';
            }
        }

        if ($postedAcademicYearTo === '' || strlen($postedAcademicYearTo) > 20) {
            $errors[] = 'Target academic year is required and must be 20 characters or fewer.';
        }
        if (strlen($postedNotes) > 255) {
            $errors[] = 'Notes must be 255 characters or fewer.';
        }

        $targetClass = null;
        if ($postedActionType === 'promote') {
            if ($postedToClassId === false || $postedToClassId === null || $postedToClassId < 1) {
                $errors[] = 'Select a destination class for promotion.';
            } elseif ((int) $postedToClassId === $selectedFromClassId) {
                $errors[] = 'Destination class must be different from the source class.';
            } else {
                foreach ($classes as $classRow) {
                    if ((int) $classRow['id'] === (int) $postedToClassId) {
                        $targetClass = $classRow;
                        break;
                    }
                }
                if ($targetClass === null) {
                    $errors[] = 'Choose a destination class registered at this school.';
                }
            }
        }

        $sourceClass = null;
        foreach ($classes as $classRow) {
            if ((int) $classRow['id'] === $selectedFromClassId) {
                $sourceClass = $classRow;
                break;
            }
        }
        if ($sourceClass === null) {
            $errors[] = 'The selected source class could not be found.';
        }

        if ($errors === []) {
            $fromClassLabel = $sourceClass['class_name'] . ($sourceClass['section'] !== '' ? ' - ' . $sourceClass['section'] : '');
            $toClassLabel = $targetClass !== null
                ? ($targetClass['class_name'] . ($targetClass['section'] !== '' ? ' - ' . $targetClass['section'] : ''))
                : null;

            try {
                $database->beginTransaction();

                $idPlaceholders = [];
                $lockParams = [
                    'school_id' => $selectedSchoolId,
                    'from_class_id' => $selectedFromClassId,
                ];
                foreach ($postedStudentIds as $index => $studentId) {
                    $paramName = 'student_id_' . $index;
                    $idPlaceholders[] = ':' . $paramName;
                    $lockParams[$paramName] = $studentId;
                }

                $lockSql = 'SELECT id, status, academic_year FROM students
                            WHERE school_id = :school_id
                              AND class_id = :from_class_id
                              AND status = \'active\'
                              AND id IN (' . implode(', ', $idPlaceholders) . ')
                            FOR UPDATE';
                $lockStatement = $database->prepare($lockSql);
                $lockStatement->execute($lockParams);
                $lockedStudents = $lockStatement->fetchAll();

                if (count($lockedStudents) !== count($postedStudentIds)) {
                    throw new RuntimeException('One or more selected students are no longer active in this class. Refresh and try again.');
                }

                if ($postedActionType === 'promote') {
                    $updateSql = 'UPDATE students
                                  SET class_id = :to_class_id,
                                      class_name = :to_class_name,
                                      section = :to_section,
                                      academic_year = :academic_year_to,
                                      updated_at = CURRENT_TIMESTAMP
                                  WHERE school_id = :school_id
                                    AND class_id = :from_class_id
                                    AND status = \'active\'
                                    AND id IN (' . implode(', ', $idPlaceholders) . ')';
                    $updateParams = $lockParams;
                    $updateParams['to_class_id'] = (int) $targetClass['id'];
                    $updateParams['to_class_name'] = $targetClass['class_name'];
                    $updateParams['to_section'] = $targetClass['section'] !== '' ? $targetClass['section'] : null;
                    $updateParams['academic_year_to'] = $postedAcademicYearTo;
                } else {
                    $updateSql = 'UPDATE students
                                  SET status = \'graduated\',
                                      academic_year = :academic_year_to,
                                      updated_at = CURRENT_TIMESTAMP
                                  WHERE school_id = :school_id
                                    AND class_id = :from_class_id
                                    AND status = \'active\'
                                    AND id IN (' . implode(', ', $idPlaceholders) . ')';
                    $updateParams = $lockParams;
                    $updateParams['academic_year_to'] = $postedAcademicYearTo;
                }

                $updateStatement = $database->prepare($updateSql);
                $updateStatement->execute($updateParams);

                if ($postedUpdateSchoolYear && $canManageSettings) {
                    $schoolYearUpdate = $database->prepare(
                        'UPDATE schools SET academic_year = :academic_year, updated_at = CURRENT_TIMESTAMP WHERE id = :id'
                    );
                    $schoolYearUpdate->execute([
                        'academic_year' => $postedAcademicYearTo,
                        'id' => $selectedSchoolId,
                    ]);
                }

                $batchStatement = $database->prepare(
                    'INSERT INTO student_promotion_batches (
                        school_id, from_class_id, to_class_id, from_class_label, to_class_label,
                        academic_year_from, academic_year_to, action_type, student_count, promoted_by, notes
                     ) VALUES (
                        :school_id, :from_class_id, :to_class_id, :from_class_label, :to_class_label,
                        :academic_year_from, :academic_year_to, :action_type, :student_count, :promoted_by, :notes
                     )'
                );
                $batchStatement->execute([
                    'school_id' => $selectedSchoolId,
                    'from_class_id' => $selectedFromClassId,
                    'to_class_id' => $targetClass !== null ? (int) $targetClass['id'] : null,
                    'from_class_label' => $fromClassLabel,
                    'to_class_label' => $toClassLabel,
                    'academic_year_from' => $currentAcademicYear !== '' ? $currentAcademicYear : null,
                    'academic_year_to' => $postedAcademicYearTo,
                    'action_type' => $postedActionType,
                    'student_count' => count($lockedStudents),
                    'promoted_by' => (int) $user['id'],
                    'notes' => $postedNotes !== '' ? $postedNotes : null,
                ]);
                $batchId = (int) $database->lastInsertId();

                $itemStatement = $database->prepare(
                    'INSERT INTO student_promotion_items (batch_id, student_id, previous_status, new_status)
                     VALUES (:batch_id, :student_id, :previous_status, :new_status)'
                );
                $newStatus = $postedActionType === 'graduate' ? 'graduated' : 'active';
                foreach ($lockedStudents as $lockedStudent) {
                    $itemStatement->execute([
                        'batch_id' => $batchId,
                        'student_id' => (int) $lockedStudent['id'],
                        'previous_status' => (string) $lockedStudent['status'],
                        'new_status' => $newStatus,
                    ]);
                }

                $database->commit();

                scms_audit_log(
                    $postedActionType === 'graduate' ? 'students_bulk_graduated' : 'students_bulk_promoted',
                    'student_promotion_batch',
                    $batchId,
                    [
                        'school_id' => $selectedSchoolId,
                        'from_class_id' => $selectedFromClassId,
                        'to_class_id' => $targetClass !== null ? (int) $targetClass['id'] : null,
                        'academic_year_from' => $currentAcademicYear,
                        'academic_year_to' => $postedAcademicYearTo,
                        'student_count' => count($lockedStudents),
                        'promoted_by' => (int) $user['id'],
                    ],
                    $selectedSchoolId
                );

                $countText = count($lockedStudents) . ' student' . (count($lockedStudents) === 1 ? '' : 's');
                if ($postedActionType === 'promote') {
                    $_SESSION['student_promotion_notice'] = sprintf(
                        'Promoted %s from %s to %s (%s).',
                        $countText,
                        $fromClassLabel,
                        (string) $toClassLabel,
                        $postedAcademicYearTo
                    );
                    $redirectClassId = (int) $targetClass['id'];
                } else {
                    $_SESSION['student_promotion_notice'] = sprintf(
                        'Marked %s from %s as graduated (%s).',
                        $countText,
                        $fromClassLabel,
                        $postedAcademicYearTo
                    );
                    $redirectClassId = $selectedFromClassId;
                }

                header('Location: promote_students.php?school_id=' . $selectedSchoolId . '&class_id=' . $redirectClassId);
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
                error_log('SCMS student promotion error: ' . $exception->getMessage());
                $errors[] = 'The promotion could not be completed. Please try again.';
            }
        }
    }
}

$classStudents = [];
if ($selectedSchoolId > 0 && $selectedFromClassId > 0) {
    $studentsStatement = $database->prepare(
        "SELECT id, first_name, last_name, admission_number, academic_year, enrollment_date, status
         FROM students
         WHERE school_id = :school_id AND class_id = :class_id AND status = 'active'
         ORDER BY last_name, first_name"
    );
    $studentsStatement->execute([
        'school_id' => $selectedSchoolId,
        'class_id' => $selectedFromClassId,
    ]);
    $classStudents = $studentsStatement->fetchAll();
}

$promotionHistory = [];
if ($selectedSchoolId > 0) {
    $historyStatement = $database->prepare(
        "SELECT b.id, b.from_class_label, b.to_class_label, b.academic_year_from, b.academic_year_to,
                b.action_type, b.student_count, b.notes, b.created_at,
                TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) AS actor_name
         FROM student_promotion_batches b
         LEFT JOIN users u ON u.id = b.promoted_by
         WHERE b.school_id = :school_id
         ORDER BY b.created_at DESC, b.id DESC
         LIMIT 15"
    );
    $historyStatement->execute(['school_id' => $selectedSchoolId]);
    $promotionHistory = $historyStatement->fetchAll();
}

$safe = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Academic Year &amp; Student Promotion | SCMS</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="stylesheet" href="assets/css/staff_management.css">
    <style>
        .promotion-meta-bar { display: flex; flex-wrap: wrap; gap: 12px; align-items: center; justify-content: space-between; }
        .promotion-year-pill { display: inline-flex; align-items: center; gap: 8px; padding: 6px 12px; border-radius: 999px; background: #eff6ff; color: #1d4ed8; font-weight: 600; font-size: 0.9rem; }
        .promotion-grid { display: grid; grid-template-columns: 1.5fr 1fr; gap: 18px; align-items: start; }
        .promotion-options { display: grid; gap: 12px; }
        .promotion-radio-group { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
        .promotion-radio-card { display: flex; align-items: center; gap: 8px; padding: 10px 12px; border: 1px solid #d5e3f5; border-radius: 8px; cursor: pointer; font-weight: 600; color: #1e3a5f; background: #f8fbff; }
        .promotion-radio-card input { margin: 0; }
        .promotion-checkbox-row { display: flex; align-items: center; gap: 8px; font-size: 0.92rem; color: #334e68; }
        .promotion-badge { display: inline-block; padding: 2px 8px; border-radius: 999px; font-size: 0.78rem; font-weight: 700; }
        .promotion-badge.promote { background: #dcfce7; color: #166534; }
        .promotion-badge.graduate { background: #ede9fe; color: #5b21b6; }
        .promotion-select-bar { display: flex; justify-content: space-between; align-items: center; gap: 10px; margin-bottom: 10px; flex-wrap: wrap; }
        @media (max-width: 980px) {
            .promotion-grid { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body class="staff-tool-page">
<?php include __DIR__ . '/sidebar.php'; ?>
<main class="staff-tool-content">
    <?php include __DIR__ . '/includes/topbar.php'; ?>
    <header class="staff-tool-header">
        <div>
            <a class="staff-tool-back" href="classes.php?school_id=<?= $selectedSchoolId ?>"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Manage Classes</a>
            <h1>Academic Year &amp; Student Promotion</h1>
            <p>Promote an entire class to the next grade or graduate completing students for <?= $safe($schoolName) ?>.</p>
        </div>
        <div class="promotion-year-pill" title="Current active academic year for this school">
            <i class="fa-solid fa-calendar-days" aria-hidden="true"></i>
            <span>School Academic Year: <?= $safe($currentAcademicYear !== '' ? $currentAcademicYear : 'Not set') ?></span>
        </div>
    </header>

    <?php if ($successMessage !== ''): ?><div class="staff-tool-alert success" role="status"><?= $safe($successMessage) ?></div><?php endif; ?>
    <?php if ($errors !== []): ?><div class="staff-tool-alert error" role="alert"><ul><?php foreach ($errors as $error): ?><li><?= $safe($error) ?></li><?php endforeach; ?></ul></div><?php endif; ?>

    <form method="get" class="staff-tool-card staff-tool-school-form">
        <?php if ($isSuperAdmin): ?>
            <label class="staff-tool-field">
                <span>School</span>
                <select name="school_id" onchange="this.form.submit()">
                    <?php foreach ($schools as $school): ?>
                        <option value="<?= (int) $school['id'] ?>" <?= (int) $school['id'] === $selectedSchoolId ? 'selected' : '' ?>><?= $safe($school['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        <?php else: ?>
            <input type="hidden" name="school_id" value="<?= $selectedSchoolId ?>">
        <?php endif; ?>
        <label class="staff-tool-field">
            <span>Source Class</span>
            <select name="class_id" onchange="this.form.submit()">
                <?php if ($classes === []): ?>
                    <option value="">No classes registered</option>
                <?php endif; ?>
                <?php foreach ($classes as $classRow): ?>
                    <?php $label = $classRow['class_name'] . ($classRow['section'] !== '' ? ' - ' . $classRow['section'] : ''); ?>
                    <option value="<?= (int) $classRow['id'] ?>" <?= (int) $classRow['id'] === $selectedFromClassId ? 'selected' : '' ?>>
                        <?= $safe($label) ?> (<?= (int) $classRow['active_count'] ?> active)
                    </option>
                <?php endforeach; ?>
            </select>
        </label>
    </form>

    <?php if ($selectedFromClassId > 0): ?>
    <form method="post" onsubmit="return confirm('Apply this promotion/graduation action to the selected students?');">
        <input type="hidden" name="csrf_token" value="<?= $safe($csrfToken) ?>">
        <input type="hidden" name="school_id" value="<?= $selectedSchoolId ?>">
        <input type="hidden" name="from_class_id" value="<?= $selectedFromClassId ?>">

        <div class="promotion-grid">
            <section class="staff-tool-card">
                <div class="promotion-select-bar">
                    <h2>Active Students <span class="staff-tool-count"><?= count($classStudents) ?> eligible</span></h2>
                    <?php if ($classStudents !== []): ?>
                    <div style="display:flex;gap:8px;">
                        <button type="button" class="staff-tool-button secondary" id="selectAllStudentsBtn">Select All</button>
                        <button type="button" class="staff-tool-button secondary" id="deselectAllStudentsBtn">Clear</button>
                    </div>
                    <?php endif; ?>
                </div>
                <div class="staff-tool-table-wrap">
                    <table class="staff-tool-table">
                        <thead>
                            <tr>
                                <th style="width:40px;"><input type="checkbox" id="masterSelectCheckbox" aria-label="Select all students" <?= $classStudents === [] ? 'disabled' : '' ?>></th>
                                <th>SDMS CODE</th>
                                <th>Student Name</th>
                                <th>Academic Year</th>
                                <th>Enrolled</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($classStudents as $student): ?>
                            <?php
                            $studentId = (int) $student['id'];
                            $checked = $_SERVER['REQUEST_METHOD'] === 'POST'
                                ? in_array($studentId, $postedStudentIds, true)
                                : true;
                            ?>
                            <tr>
                                <td>
                                    <input type="checkbox" class="student-checkbox" name="student_ids[]" value="<?= $studentId ?>" <?= $checked ? 'checked' : '' ?> aria-label="Select <?= $safe(trim($student['first_name'] . ' ' . $student['last_name'])) ?>">
                                </td>
                                <td><?= $safe($student['admission_number']) ?></td>
                                <td><?= $safe(trim($student['first_name'] . ' ' . $student['last_name'])) ?></td>
                                <td><?= $safe($student['academic_year'] ?: ($currentAcademicYear !== '' ? $currentAcademicYear : '-')) ?></td>
                                <td><?= $safe($student['enrollment_date'] ?: '-') ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if ($classStudents === []): ?>
                            <tr><td colspan="5" class="staff-tool-empty">No active students are currently enrolled in this class.</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="staff-tool-card">
                <h2>Promotion Settings</h2>
                <div class="promotion-options">
                    <div class="promotion-radio-group">
                        <label class="promotion-radio-card">
                            <input type="radio" name="action_type" value="promote" <?= $postedActionType === 'promote' ? 'checked' : '' ?>>
                            <span><i class="fa-solid fa-arrow-up-right-dots" aria-hidden="true"></i> Promote Class</span>
                        </label>
                        <label class="promotion-radio-card">
                            <input type="radio" name="action_type" value="graduate" <?= $postedActionType === 'graduate' ? 'checked' : '' ?>>
                            <span><i class="fa-solid fa-user-graduate" aria-hidden="true"></i> Graduate</span>
                        </label>
                    </div>

                    <label class="staff-tool-field" id="destinationClassField">
                        <span>Destination Class</span>
                        <select name="to_class_id" id="destinationClassSelect">
                            <option value="">Select destination class</option>
                            <?php foreach ($classes as $classRow): ?>
                                <?php if ((int) $classRow['id'] !== $selectedFromClassId): ?>
                                    <?php $label = $classRow['class_name'] . ($classRow['section'] !== '' ? ' - ' . $classRow['section'] : ''); ?>
                                    <option value="<?= (int) $classRow['id'] ?>" <?= (int) $classRow['id'] === (int) $postedToClassId ? 'selected' : '' ?>>
                                        <?= $safe($label) ?>
                                    </option>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </select>
                    </label>

                    <label class="staff-tool-field">
                        <span>Target Academic Year</span>
                        <input type="text" name="academic_year_to" maxlength="20" required value="<?= $safe($postedAcademicYearTo) ?>" placeholder="e.g. 2026 - 2027">
                    </label>

                    <?php if ($canManageSettings): ?>
                    <label class="promotion-checkbox-row">
                        <input type="checkbox" name="update_school_academic_year" value="1" <?= $postedUpdateSchoolYear ? 'checked' : '' ?>>
                        <span>Also set this as <?= $safe($schoolName) ?>'s active academic year</span>
                    </label>
                    <?php endif; ?>

                    <label class="staff-tool-field">
                        <span>Notes (optional)</span>
                        <input type="text" name="notes" maxlength="255" value="<?= $safe($postedNotes) ?>" placeholder="e.g. End of 2025-2026 promotion">
                    </label>

                    <button type="submit" class="staff-tool-button primary" <?= $classStudents === [] ? 'disabled' : '' ?>>
                        <i class="fa-solid fa-check-double" aria-hidden="true"></i> Apply to Selected Students
                    </button>
                </div>
            </section>
        </div>
    </form>
    <?php endif; ?>

    <section class="staff-tool-card">
        <h2>Recent Promotion &amp; Graduation History <span class="staff-tool-count"><?= count($promotionHistory) ?> batches</span></h2>
        <div class="staff-tool-table-wrap">
            <table class="staff-tool-table">
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Action</th>
                        <th>From Class</th>
                        <th>To Class</th>
                        <th>Academic Year</th>
                        <th>Students</th>
                        <th>By</th>
                        <th>Notes</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($promotionHistory as $batch): ?>
                    <tr>
                        <td><?= $safe(substr((string) $batch['created_at'], 0, 16)) ?></td>
                        <td>
                            <span class="promotion-badge <?= $batch['action_type'] === 'graduate' ? 'graduate' : 'promote' ?>">
                                <?= $batch['action_type'] === 'graduate' ? 'Graduated' : 'Promoted' ?>
                            </span>
                        </td>
                        <td><?= $safe($batch['from_class_label']) ?></td>
                        <td><?= $safe($batch['to_class_label'] ?: 'Graduated') ?></td>
                        <td>
                            <?= $safe(($batch['academic_year_from'] ?: '-') . ' → ' . ($batch['academic_year_to'] ?: '-')) ?>
                        </td>
                        <td><?= (int) $batch['student_count'] ?></td>
                        <td><?= $safe($batch['actor_name'] !== '' ? $batch['actor_name'] : 'System') ?></td>
                        <td><?= $safe($batch['notes'] ?: '-') ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($promotionHistory === []): ?>
                    <tr><td colspan="8" class="staff-tool-empty">No student promotion or graduation batches recorded yet.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</main>
<script>
(() => {
    const checkboxes = Array.from(document.querySelectorAll('.student-checkbox'));
    const master = document.getElementById('masterSelectCheckbox');
    const selectAllBtn = document.getElementById('selectAllStudentsBtn');
    const deselectAllBtn = document.getElementById('deselectAllStudentsBtn');

    function syncMaster() {
        if (!master || checkboxes.length === 0) return;
        const checkedCount = checkboxes.filter((cb) => cb.checked).length;
        master.checked = checkedCount === checkboxes.length;
        master.indeterminate = checkedCount > 0 && checkedCount < checkboxes.length;
    }

    if (master) {
        master.addEventListener('change', () => {
            checkboxes.forEach((cb) => { cb.checked = master.checked; });
        });
    }
    checkboxes.forEach((cb) => cb.addEventListener('change', syncMaster));
    if (selectAllBtn) {
        selectAllBtn.addEventListener('click', () => {
            checkboxes.forEach((cb) => { cb.checked = true; });
            syncMaster();
        });
    }
    if (deselectAllBtn) {
        deselectAllBtn.addEventListener('click', () => {
            checkboxes.forEach((cb) => { cb.checked = false; });
            syncMaster();
        });
    }
    syncMaster();

    const radios = Array.from(document.querySelectorAll('input[name="action_type"]'));
    const destField = document.getElementById('destinationClassField');
    const destSelect = document.getElementById('destinationClassSelect');

    function syncActionUI() {
        const selected = radios.find((r) => r.checked)?.value || 'promote';
        const isPromote = selected === 'promote';
        if (destField) destField.style.display = isPromote ? '' : 'none';
        if (destSelect) destSelect.required = isPromote;
    }

    radios.forEach((r) => r.addEventListener('change', syncActionUI));
    syncActionUI();
})();
</script>
</body>
</html>
