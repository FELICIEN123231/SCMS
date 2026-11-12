<?php

declare(strict_types=1);

require_once __DIR__ . '/auth.php';

$user = scms_require_auth();
$isSuperAdmin = $user['role'] === 'super_admin';

if (!$isSuperAdmin && (!scms_has_permission('staff.view') || !scms_has_permission('staff.edit'))) {
    http_response_code(403);
    exit('You do not have permission to bulk update staff members.');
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
$updatedRows = 0;
$matchedRows = 0;

$allowedRoles = ['teacher', 'head_teacher', 'administrator', 'accountant', 'school_nurse', 'librarian', 'support_staff', 'other'];
$allowedEmploymentTypes = ['full_time', 'part_time', 'contract', 'temporary'];
$allowedStatuses = ['active', 'on_leave', 'suspended', 'inactive'];
$editableColumns = [
    'department' => 'department',
    'role' => 'role',
    'employment_type' => 'employment_type',
    'status' => 'status',
];

if (isset($_SESSION['staff_bulk_update_notice']) && is_string($_SESSION['staff_bulk_update_notice'])) {
    $successMessage = $_SESSION['staff_bulk_update_notice'];
    unset($_SESSION['staff_bulk_update_notice']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!scms_csrf_is_valid($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session could not be verified. Please refresh the page and try again.';
    } elseif ($requestedSchoolId === false
        || $requestedSchoolId === null
        || !in_array((int) $requestedSchoolId, $schoolIds, true)) {
        $errors[] = 'Select a valid school before updating staff.';
    } else {
        $rawIds = $_POST['staff_ids'] ?? [];
        if (!is_array($rawIds) || count($rawIds) > 500) {
            $errors[] = 'Select no more than 500 staff members at a time.';
        } else {
            foreach ($rawIds as $rawId) {
                if (!is_string($rawId) && !is_int($rawId)) {
                    $errors[] = 'The selected staff list contains an invalid record.';
                    break;
                }
                $staffId = filter_var($rawId, FILTER_VALIDATE_INT);
                if ($staffId === false || $staffId < 1) {
                    $errors[] = 'The selected staff list contains an invalid record.';
                    break;
                }
                $selectedIds[] = (int) $staffId;
            }
            $selectedIds = array_values(array_unique($selectedIds));
            if ($selectedIds === []) {
                $errors[] = 'Select at least one staff member to update.';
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
            if ($field === 'department') {
                if ($value === '' || mb_strlen($value) > 100) {
                    $errors[] = 'Department must contain 1 to 100 characters.';
                } else {
                    $fieldsToUpdate[$column] = $value;
                }
            } elseif ($field === 'role' && !in_array($value, $allowedRoles, true)) {
                $errors[] = 'Select a valid staff role.';
            } elseif ($field === 'employment_type' && !in_array($value, $allowedEmploymentTypes, true)) {
                $errors[] = 'Select a valid employment type.';
            } elseif ($field === 'status' && !in_array($value, $allowedStatuses, true)) {
                $errors[] = 'Select a valid staff status.';
            } else {
                $fieldsToUpdate[$column] = $value;
            }
        }
        if ($fieldsToUpdate === []) {
            $errors[] = 'Choose at least one field to update.';
        }

        if ($errors === []) {
            try {
                $database->beginTransaction();
                $idPlaceholders = [];
                $parameters = ['school_id' => $selectedSchoolId];
                foreach ($selectedIds as $index => $staffId) {
                    $placeholder = 'staff_id_' . $index;
                    $idPlaceholders[] = ':' . $placeholder;
                    $parameters[$placeholder] = $staffId;
                }
                $where = 'school_id = :school_id AND id IN (' . implode(', ', $idPlaceholders) . ')';
                $countStatement = $database->prepare('SELECT COUNT(*) FROM staff_members WHERE ' . $where);
                $countStatement->execute($parameters);
                $matchedRows = (int) $countStatement->fetchColumn();

                if ($matchedRows !== count($selectedIds)) {
                    throw new RuntimeException('One or more selected staff records no longer exist in this school.');
                }

                $assignments = [];
                foreach ($fieldsToUpdate as $column => $value) {
                    $placeholder = 'value_' . $column;
                    $assignments[] = $column . ' = :' . $placeholder;
                    $parameters[$placeholder] = $value;
                }
                $updateStatement = $database->prepare(
                    'UPDATE staff_members SET ' . implode(', ', $assignments) . ' WHERE ' . $where
                );
                $updateStatement->execute($parameters);
                $updatedRows = $updateStatement->rowCount();
                $database->commit();

                scms_audit_log('staff_bulk_updated', 'staff_member', null, [
                    'school_id' => $selectedSchoolId,
                    'selected_count' => $matchedRows,
                    'changed_count' => $updatedRows,
                    'fields' => array_keys($fieldsToUpdate),
                ]);
                $_SESSION['staff_bulk_update_notice'] = $updatedRows . ' of ' . $matchedRows
                    . ' selected staff record' . ($matchedRows === 1 ? '' : 's') . ' changed.';
                $redirect = 'bulk_update_staff.php?school_id=' . $selectedSchoolId;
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
                error_log('SCMS staff bulk update error: ' . $exception->getMessage());
                $errors[] = 'The selected staff records could not be updated. Please try again.';
            }
        }
    }
}

$staffRows = [];
if ($selectedSchoolId > 0) {
    $staffQuery = 'SELECT id, first_name, last_name, sdms_code, department, role, status
                   FROM staff_members WHERE school_id = :school_id';
    $staffParameters = ['school_id' => $selectedSchoolId];
    if ($searchTerm !== '') {
        $staffQuery .= ' AND (first_name LIKE :search OR last_name LIKE :search OR sdms_code LIKE :search OR department LIKE :search)';
        $staffParameters['search'] = '%' . $searchTerm . '%';
    }
    $staffQuery .= ' ORDER BY last_name, first_name LIMIT 500';
    $staffStatement = $database->prepare($staffQuery);
    $staffStatement->execute($staffParameters);
    $staffRows = $staffStatement->fetchAll();
}

$selectedSchoolName = '';
foreach ($schools as $school) {
    if ((int) $school['id'] === $selectedSchoolId) {
        $selectedSchoolName = (string) $school['name'];
        break;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Bulk Update Staff | SCMS</title>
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
                <a class="staff-tool-back" href="staff_management.php?school_id=<?= (int) $selectedSchoolId ?>">
                    <i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Staff Management
                </a>
                <h1>Bulk Update Staff</h1>
                <p>Select staff members and choose only the fields you want to change at <?= scms_escape($selectedSchoolName !== '' ? $selectedSchoolName : 'your school') ?>.</p>
            </div>
        </header>

        <?php if ($successMessage !== ''): ?>
            <div class="staff-tool-alert success" role="status"><?= scms_escape($successMessage) ?></div>
        <?php endif; ?>
        <?php if ($errors !== []): ?>
            <div class="staff-tool-alert error" role="alert">
                <ul>
                    <?php foreach ($errors as $error): ?>
                        <li><?= scms_escape($error) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <form method="get" class="staff-tool-card staff-tool-school-form">
            <label class="staff-tool-field">
                <span>School</span>
                <select name="school_id" onchange="this.form.submit()">
                    <?php foreach ($schools as $school): ?>
                        <option value="<?= (int) $school['id'] ?>" <?= (int) $school['id'] === $selectedSchoolId ? 'selected' : '' ?>>
                            <?= scms_escape($school['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="staff-tool-field">
                <span>Find staff</span>
                <input type="search" name="search" value="<?= scms_escape($searchTerm) ?>" placeholder="Search name, SDMS, or department">
            </label>
            <button class="staff-tool-button secondary" type="submit">
                <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i> Search
            </button>
        </form>

        <form method="post" class="staff-tool-card" id="bulk-update-form">
            <input type="hidden" name="csrf_token" value="<?= scms_escape($csrfToken) ?>">
            <input type="hidden" name="school_id" value="<?= (int) $selectedSchoolId ?>">
            <input type="hidden" name="search" value="<?= scms_escape($searchTerm) ?>">

            <h2>1. Choose staff members <span class="staff-tool-count"><?= count($staffRows) ?> shown</span></h2>
            <div class="staff-tool-table-wrap">
                <table class="staff-tool-table">
                    <thead>
                        <tr>
                            <th><input type="checkbox" id="select-all-staff" aria-label="Select all displayed staff"></th>
                            <th>Name</th>
                            <th>SDMS</th>
                            <th>Department</th>
                            <th>Role</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($staffRows as $staffMember): ?>
                            <tr>
                                <td><input type="checkbox" name="staff_ids[]" value="<?= (int) $staffMember['id'] ?>" <?= in_array((int) $staffMember['id'], $selectedIds, true) ? 'checked' : '' ?>></td>
                                <td><?= scms_escape($staffMember['first_name'] . ' ' . $staffMember['last_name']) ?></td>
                                <td><?= scms_escape($staffMember['sdms_code']) ?></td>
                                <td><?= scms_escape($staffMember['department']) ?></td>
                                <td><?= scms_escape(ucfirst(str_replace('_', ' ', $staffMember['role']))) ?></td>
                                <td><?= scms_escape(ucfirst(str_replace('_', ' ', $staffMember['status']))) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if ($staffRows === []): ?>
                            <tr><td colspan="6" class="staff-tool-empty">No staff members match this school and search.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?php if (count($staffRows) >= 500): ?>
                <p class="staff-tool-hint">The list is limited to 500 matches. Search for a smaller group before selecting staff.</p>
            <?php endif; ?>

            <h2>2. Select the fields to update</h2>
            <p class="staff-tool-hint">Unchecked fields remain unchanged. Updates apply only to the selected staff members.</p>
            <div class="staff-tool-update-grid">
                <label class="staff-tool-update-field">
                    <span><input type="checkbox" name="update_fields[department]" value="1" <?= isset($submittedFields['department']) ? 'checked' : '' ?>> Department</span>
                    <input type="text" name="department" maxlength="100" value="<?= scms_escape(is_string($_POST['department'] ?? null) ? $_POST['department'] : '') ?>" placeholder="e.g. Administration">
                </label>
                <label class="staff-tool-update-field">
                    <span><input type="checkbox" name="update_fields[role]" value="1" <?= isset($submittedFields['role']) ? 'checked' : '' ?>> Role</span>
                    <select name="role">
                        <?php foreach ($allowedRoles as $role): ?>
                            <option value="<?= scms_escape($role) ?>" <?= ($_POST['role'] ?? '') === $role ? 'selected' : '' ?>><?= scms_escape(ucfirst(str_replace('_', ' ', $role))) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label class="staff-tool-update-field">
                    <span><input type="checkbox" name="update_fields[employment_type]" value="1" <?= isset($submittedFields['employment_type']) ? 'checked' : '' ?>> Employment type</span>
                    <select name="employment_type">
                        <?php foreach ($allowedEmploymentTypes as $employmentType): ?>
                            <option value="<?= scms_escape($employmentType) ?>" <?= ($_POST['employment_type'] ?? '') === $employmentType ? 'selected' : '' ?>><?= scms_escape(ucfirst(str_replace('_', ' ', $employmentType))) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label class="staff-tool-update-field">
                    <span><input type="checkbox" name="update_fields[status]" value="1" <?= isset($submittedFields['status']) ? 'checked' : '' ?>> Status</span>
                    <select name="status">
                        <?php foreach ($allowedStatuses as $status): ?>
                            <option value="<?= scms_escape($status) ?>" <?= ($_POST['status'] ?? '') === $status ? 'selected' : '' ?>><?= scms_escape(ucfirst(str_replace('_', ' ', $status))) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            </div>
            <button class="staff-tool-button primary" type="submit" <?= $staffRows === [] ? 'disabled' : '' ?>>
                <i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i> Apply Bulk Update
            </button>
        </form>
    </main>
    <script>
        (function() {
            var selectAll = document.getElementById('select-all-staff');
            if (!selectAll) return;
            selectAll.addEventListener('change', function() {
                document.querySelectorAll('input[name="staff_ids[]"]').forEach(function(checkbox) {
                    checkbox.checked = selectAll.checked;
                });
            });
        })();
    </script>
</body>
</html>
