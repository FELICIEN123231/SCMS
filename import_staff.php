<?php

declare(strict_types=1);

require_once __DIR__ . '/auth.php';

$user = scms_require_auth();
$isSuperAdmin = $user['role'] === 'super_admin';

if (!$isSuperAdmin && !scms_has_permission('staff.create')) {
    http_response_code(403);
    exit('You do not have permission to import staff members.');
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

$templateHeaders = [
    'first_name',
    'last_name',
    'sdms_code',
    'email',
    'phone',
    'department',
    'role',
    'employment_type',
    'gender',
    'status',
    'hire_date',
    'salary',
    'address',
];

if (($_GET['download'] ?? '') === 'template') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="staff_import_template.csv"');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    $output = fopen('php://output', 'wb');
    if ($output === false) {
        http_response_code(500);
        exit('The CSV template could not be generated.');
    }
    fputcsv($output, $templateHeaders);
    fclose($output);
    exit;
}

$csrfToken = scms_csrf_token();
$errors = [];
$successMessage = '';
$importedCount = 0;
$flashMessage = $_SESSION['staff_import_notice'] ?? '';
if (is_string($flashMessage)) {
    $successMessage = $flashMessage;
}
unset($_SESSION['staff_import_notice']);
$maximumFileBytes = 2 * 1024 * 1024;
$maximumRows = 500;
$roles = ['teacher', 'head_teacher', 'administrator', 'accountant', 'school_nurse', 'librarian', 'support_staff', 'other'];
$employmentTypes = ['full_time', 'part_time', 'contract', 'temporary'];
$genders = ['male', 'female', 'other', 'prefer_not_to_say'];
$statuses = ['active', 'on_leave', 'suspended', 'inactive'];
$normaliseEnum = static function (string $value): string {
    return strtolower((string) preg_replace('/[\s-]+/', '_', trim($value)));
};
$validDate = static function (string $value): bool {
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    $dateErrors = DateTimeImmutable::getLastErrors();
    return $date !== false
        && $date->format('Y-m-d') === $value
        && ($dateErrors === false || ($dateErrors['warning_count'] === 0 && $dateErrors['error_count'] === 0));
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!scms_csrf_is_valid($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session could not be verified. Please refresh the page and try again.';
    } elseif ($requestedSchoolId === false
        || $requestedSchoolId === null
        || !in_array((int) $requestedSchoolId, $schoolIds, true)) {
        $errors[] = 'Select a valid school before importing staff.';
    } else {
        $upload = $_FILES['staff_csv'] ?? null;
        if (!is_array($upload)) {
            $errors[] = 'Choose a CSV file to import.';
        } else {
            $uploadError = $upload['error'] ?? UPLOAD_ERR_NO_FILE;
            if ($uploadError !== UPLOAD_ERR_OK) {
                $errors[] = match ($uploadError) {
                    UPLOAD_ERR_NO_FILE => 'Choose a CSV file to import.',
                    UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The CSV file exceeds the 2 MB upload limit.',
                    default => 'The CSV file could not be uploaded. Please try again.',
                };
            } elseif (!isset($upload['tmp_name'], $upload['name'], $upload['size'])
                || !is_string($upload['tmp_name'])
                || !is_string($upload['name'])
                || !is_int($upload['size'])
                || $upload['size'] < 1
                || $upload['size'] > $maximumFileBytes
                || strtolower(pathinfo($upload['name'], PATHINFO_EXTENSION)) !== 'csv'
                || !is_uploaded_file($upload['tmp_name'])) {
                $errors[] = 'Choose a valid CSV file no larger than 2 MB.';
            } else {
                $handle = fopen($upload['tmp_name'], 'rb');
                if ($handle === false) {
                    $errors[] = 'The uploaded CSV file could not be read.';
                } else {
                    $header = fgetcsv($handle, 0, ',', '"', '\\');
                    if ($header === false) {
                        $errors[] = 'The CSV file is empty.';
                    } else {
                        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]) ?? (string) $header[0];
                        $header = array_map(
                            static fn (mixed $column): string => strtolower(trim((string) $column)),
                            $header
                        );
                        if (count($header) !== count(array_unique($header))) {
                            $errors[] = 'The CSV file contains duplicate column names.';
                        }
                        foreach (['first_name', 'last_name', 'sdms_code', 'department'] as $requiredColumn) {
                            if (!in_array($requiredColumn, $header, true)) {
                                $errors[] = 'The CSV file is missing the required "' . $requiredColumn . '" column.';
                            }
                        }

                        $headerMap = array_flip($header);
                        $rows = [];
                        $lineNumber = 1;
                        while (($values = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
                            $lineNumber++;
                            if ($values === [null] || count(array_filter($values, static fn (mixed $value): bool => trim((string) $value) !== '')) === 0) {
                                continue;
                            }
                            if (count($rows) >= $maximumRows) {
                                $errors[] = 'The CSV file cannot contain more than ' . $maximumRows . ' staff rows.';
                                break;
                            }

                            $row = [];
                            foreach ($templateHeaders as $column) {
                                $row[$column] = isset($headerMap[$column])
                                    ? trim((string) ($values[$headerMap[$column]] ?? ''))
                                    : '';
                            }
                            $rows[] = ['line' => $lineNumber, 'values' => $row];
                        }
                    }
                    fclose($handle);
                }

                if ($errors === [] && $rows === []) {
                    $errors[] = 'The CSV file contains no staff rows to import.';
                }

                if ($errors === [] && count($rows) > 0) {
                    $validatedRows = [];
                    $seenEmployeeCodes = [];
                    foreach ($rows as $item) {
                        $row = $item['values'];
                        $line = (int) $item['line'];
                        $prefix = 'Row ' . $line . ': ';
                        $rowErrors = [];
                        foreach (['first_name' => 80, 'last_name' => 80, 'sdms_code' => 50, 'department' => 100] as $requiredField => $maximumLength) {
                            if ($row[$requiredField] === '' || mb_strlen($row[$requiredField]) > $maximumLength) {
                                $rowErrors[] = str_replace('_', ' ', ucfirst($requiredField))
                                    . ' is required and must be no longer than ' . $maximumLength . ' characters.';
                            }
                        }
                        if ($row['email'] !== ''
                            && (!filter_var($row['email'], FILTER_VALIDATE_EMAIL) || mb_strlen($row['email']) > 255)) {
                            $rowErrors[] = 'Email address is invalid.';
                        }
                        if ($row['phone'] !== ''
                            && (!preg_match('/^\+?[0-9\s()\-]{7,30}$/', $row['phone']) || mb_strlen($row['phone']) > 30)) {
                            $rowErrors[] = 'Phone number is invalid.';
                        }
                        if ($row['address'] !== '' && mb_strlen($row['address']) > 65535) {
                            $rowErrors[] = 'Address is too long.';
                        }

                        $row['role'] = $normaliseEnum($row['role'] !== '' ? $row['role'] : 'teacher');
                        $row['employment_type'] = $normaliseEnum($row['employment_type'] !== '' ? $row['employment_type'] : 'full_time');
                        $row['gender'] = $normaliseEnum($row['gender'] !== '' ? $row['gender'] : 'prefer_not_to_say');
                        $row['status'] = $normaliseEnum($row['status'] !== '' ? $row['status'] : 'active');
                        foreach ([
                            'role' => $roles,
                            'employment_type' => $employmentTypes,
                            'gender' => $genders,
                            'status' => $statuses,
                        ] as $enumField => $allowedValues) {
                            if (!in_array($row[$enumField], $allowedValues, true)) {
                                $rowErrors[] = 'The ' . str_replace('_', ' ', $enumField) . ' value is invalid.';
                            }
                        }
                        if ($row['hire_date'] !== '' && !$validDate($row['hire_date'])) {
                            $rowErrors[] = 'Hire date must use YYYY-MM-DD format.';
                        }
                        if ($row['salary'] !== ''
                            && (!is_numeric($row['salary']) || (float) $row['salary'] < 0 || (float) $row['salary'] > 9999999999.99)) {
                            $rowErrors[] = 'Salary must be a non-negative number within the supported range.';
                        }

                        $row['sdms_code'] = strtoupper($row['sdms_code']);
                        $codeKey = mb_strtolower($row['sdms_code']);
                        if ($row['sdms_code'] !== '' && isset($seenEmployeeCodes[$codeKey])) {
                            $rowErrors[] = 'Employee code duplicates row ' . $seenEmployeeCodes[$codeKey] . ' in this file.';
                        } elseif ($row['sdms_code'] !== '') {
                            $seenEmployeeCodes[$codeKey] = $line;
                        }

                        if ($rowErrors !== []) {
                            foreach ($rowErrors as $rowError) {
                                $errors[] = $prefix . $rowError;
                            }
                        }
                        $row['email'] = $row['email'] !== '' ? strtolower($row['email']) : null;
                        $row['phone'] = $row['phone'] !== '' ? $row['phone'] : null;
                        $row['hire_date'] = $row['hire_date'] !== '' ? $row['hire_date'] : null;
                        $row['salary'] = $row['salary'] !== '' ? (float) $row['salary'] : null;
                        $row['address'] = $row['address'] !== '' ? $row['address'] : null;
                        $validatedRows[] = $row;
                    }

                    if ($errors === []) {
                        try {
                            $existingCodeStatement = $database->prepare(
                                'SELECT UPPER(sdms_code) FROM staff_members WHERE school_id = :school_id'
                            );
                            $existingCodeStatement->execute(['school_id' => $selectedSchoolId]);
                            $existingCodes = array_fill_keys(
                                array_map('strtoupper', $existingCodeStatement->fetchAll(PDO::FETCH_COLUMN)),
                                true
                            );
                            foreach ($rows as $index => $item) {
                                $code = $validatedRows[$index]['sdms_code'];
                                if (isset($existingCodes[$code])) {
                                    $errors[] = 'Row ' . (int) $item['line'] . ': Employee code "' . $code
                                        . '" is already used at this school.';
                                }
                            }
                        } catch (PDOException $exception) {
                            error_log('SCMS staff CSV duplicate check error: ' . $exception->getMessage());
                            $errors[] = 'The import could not verify employee codes. No rows were added.';
                        }
                    }

                    if ($errors === []) {
                        try {
                            $database->beginTransaction();
                            $insert = $database->prepare(
                                'INSERT INTO staff_members (
                                    school_id, first_name, last_name, sdms_code, email, phone,
                                    department, role, employment_type, gender, status, hire_date,
                                    salary, address
                                ) VALUES (
                                    :school_id, :first_name, :last_name, :sdms_code, :email, :phone,
                                    :department, :role, :employment_type, :gender, :status, :hire_date,
                                    :salary, :address
                                )'
                            );
                            foreach ($validatedRows as $row) {
                                $insert->execute([
                                    'school_id' => $selectedSchoolId,
                                    'first_name' => $row['first_name'],
                                    'last_name' => $row['last_name'],
                                    'sdms_code' => $row['sdms_code'],
                                    'email' => $row['email'],
                                    'phone' => $row['phone'],
                                    'department' => $row['department'],
                                    'role' => $row['role'],
                                    'employment_type' => $row['employment_type'],
                                    'gender' => $row['gender'],
                                    'status' => $row['status'],
                                    'hire_date' => $row['hire_date'],
                                    'salary' => $row['salary'],
                                    'address' => $row['address'],
                                ]);
                            }
                            $database->commit();
                            $importedCount = count($validatedRows);
                            $successMessage = $importedCount . ' staff member'
                                . ($importedCount === 1 ? ' was' : 's were') . ' imported successfully.';
                            scms_audit_log('staff_imported', 'staff_member', null, [
                                'school_id' => $selectedSchoolId,
                                'count' => $importedCount,
                            ]);
                            $_SESSION['staff_import_notice'] = $successMessage;
                            header('Location: import_staff.php?school_id=' . $selectedSchoolId);
                            exit;
                        } catch (PDOException $exception) {
                            if ($database->inTransaction()) {
                                $database->rollBack();
                            }
                            error_log('SCMS staff CSV import error: ' . $exception->getMessage());
                            $errors[] = (string) $exception->getCode() === '23000'
                                ? 'The import was not completed because an employee code conflicts with an existing record.'
                                : 'The import could not be completed. No staff rows were added.';
                        }
                    }
                }
            }
        }
    }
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
    <title>Import Staff | SCMS</title>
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
                <h1>Import Staff (CSV)</h1>
                <p>Upload a CSV file to add multiple staff records to <?= scms_escape($selectedSchoolName !== '' ? $selectedSchoolName : 'your school') ?>.</p>
            </div>
        </header>

        <?php if ($successMessage !== ''): ?>
            <div class="staff-tool-alert success" role="status"><?= scms_escape($successMessage) ?></div>
        <?php endif; ?>
        <?php if ($errors !== []): ?>
            <div class="staff-tool-alert error" role="alert">
                <strong>The import was not completed. No rows were added.</strong>
                <ul>
                    <?php foreach (array_slice($errors, 0, 30) as $error): ?>
                        <li><?= scms_escape($error) ?></li>
                    <?php endforeach; ?>
                    <?php if (count($errors) > 30): ?>
                        <li>And <?= count($errors) - 30 ?> more validation errors.</li>
                    <?php endif; ?>
                </ul>
            </div>
        <?php endif; ?>

        <section class="staff-tool-card">
            <h2>1. Prepare your CSV file</h2>
            <p>Use the template to ensure column names are correct. Required columns are <code>first_name</code>, <code>last_name</code>, <code>sdms_code</code>, and <code>department</code>. Other columns are optional.</p>
            <a class="staff-tool-button secondary" href="import_staff.php?download=template&amp;school_id=<?= (int) $selectedSchoolId ?>">
                <i class="fa-solid fa-download" aria-hidden="true"></i> Download CSV Template
            </a>
            <details class="staff-tool-details">
                <summary>Supported values and defaults</summary>
                <p>Roles: <?= scms_escape(implode(', ', $roles)) ?>. Employment types: <?= scms_escape(implode(', ', $employmentTypes)) ?>. Gender: <?= scms_escape(implode(', ', $genders)) ?>. Status: <?= scms_escape(implode(', ', $statuses)) ?>. Blank role, employment type, gender, and status default to teacher, full_time, prefer_not_to_say, and active respectively. Hire dates use YYYY-MM-DD. Maximum file size is 2 MB and the file may contain up to <?= (int) $maximumRows ?> staff rows. The entire file must be valid; any errors prevent all rows from being imported.</p>
            </details>
        </section>

        <section class="staff-tool-card">
            <h2>2. Upload and import</h2>
            <?php if ($schools === []): ?>
                <div class="staff-tool-alert error">No school is available for this account. Create a school before importing staff.</div>
            <?php else: ?>
                <form method="post" enctype="multipart/form-data" class="staff-tool-form">
                    <input type="hidden" name="csrf_token" value="<?= scms_escape($csrfToken) ?>">
                    <label class="staff-tool-field">
                        <span>School</span>
                        <select name="school_id" required>
                            <?php foreach ($schools as $school): ?>
                                <option value="<?= (int) $school['id'] ?>" <?= (int) $school['id'] === $selectedSchoolId ? 'selected' : '' ?>>
                                    <?= scms_escape($school['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label class="staff-tool-field">
                        <span>CSV file</span>
                        <input type="file" name="staff_csv" accept=".csv,text/csv" required>
                        <small>Maximum size 2 MB. CSV files only.</small>
                    </label>
                    <button class="staff-tool-button primary" type="submit" <?= $schools === [] ? 'disabled' : '' ?>>
                        <i class="fa-solid fa-file-import" aria-hidden="true"></i> Validate and Import
                    </button>
                </form>
            <?php endif; ?>
        </section>
    </main>
</body>
</html>
