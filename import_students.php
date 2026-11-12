<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

$user = scms_require_auth();
$isSuperAdmin = ($user['role'] ?? '') === 'super_admin';
if (!$isSuperAdmin && !scms_has_permission('students.create')) {
    http_response_code(403);
    exit('You do not have permission to import student records.');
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

$headers = [
    'first_name',
    'last_name',
    'sdms_code',
    'class_name',
    'section',
    'email',
    'phone',
    'gender',
    'date_of_birth',
    'guardian_name',
    'guardian_phone',
    'address',
    'enrollment_date',
    'status',
];
$maximumFileBytes = 2 * 1024 * 1024;
$maximumRows = 500;
$genders = ['male', 'female', 'other', 'prefer_not_to_say'];
$statuses = ['active', 'inactive', 'transferred', 'graduated'];
$classMap = [];
if ($selectedSchoolId > 0) {
    $classStatement = $database->prepare(
        'SELECT id, class_name, section FROM school_classes WHERE school_id = :school_id'
    );
    $classStatement->execute(['school_id' => $selectedSchoolId]);
    foreach ($classStatement->fetchAll() as $schoolClass) {
        $key = mb_strtolower(trim((string) $schoolClass['class_name']))
            . "\0" . mb_strtolower(trim((string) $schoolClass['section']));
        $classMap[$key] = $schoolClass;
    }
}
$normaliseEnum = static fn (string $value): string => strtolower((string) preg_replace('/[\s-]+/', '_', trim($value)));
$validDate = static function (string $value): bool {
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    $dateErrors = DateTimeImmutable::getLastErrors();
    return $date !== false
        && $date->format('Y-m-d') === $value
        && ($dateErrors === false || ($dateErrors['warning_count'] === 0 && $dateErrors['error_count'] === 0));
};

if (($_GET['download'] ?? '') === 'template') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="students_import_template.csv"');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    $output = fopen('php://output', 'wb');
    if ($output === false) {
        http_response_code(500);
        exit('The CSV template could not be generated.');
    }
    fputcsv($output, $headers);
    fclose($output);
    exit;
}

$csrfToken = scms_csrf_token();
$errors = [];
$successMessage = '';
if (isset($_SESSION['student_import_notice']) && is_string($_SESSION['student_import_notice'])) {
    $successMessage = $_SESSION['student_import_notice'];
}
unset($_SESSION['student_import_notice']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!scms_csrf_is_valid($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session could not be verified. Please refresh the page and try again.';
    } elseif ($requestedSchoolId === false || $requestedSchoolId === null || !in_array((int) $requestedSchoolId, $schoolIds, true)) {
        $errors[] = 'Select a valid school before importing students.';
    } else {
        $upload = $_FILES['students_csv'] ?? null;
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
                    $rows = [];
                    if ($header === false) {
                        $errors[] = 'The CSV file is empty.';
                    } else {
                        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]) ?? (string) $header[0];
                        $header = array_map(static fn (mixed $column): string => strtolower(trim((string) $column)), $header);
                        $header = array_map(
                            static fn (string $column): string => $column === 'admission_number' ? 'sdms_code' : $column,
                            $header
                        );
                        if (count($header) !== count(array_unique($header))) {
                            $errors[] = 'The CSV file contains duplicate column names.';
                        }
                        foreach (['first_name', 'last_name', 'sdms_code', 'class_name'] as $requiredColumn) {
                            if (!in_array($requiredColumn, $header, true)) {
                                $errors[] = 'The CSV file is missing the required "' . $requiredColumn . '" column.';
                            }
                        }

                        if ($errors === []) {
                            $headerMap = array_flip($header);
                            $lineNumber = 1;
                            while (($values = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
                                $lineNumber++;
                                if ($values === [null] || count(array_filter($values, static fn (mixed $value): bool => trim((string) $value) !== '')) === 0) {
                                    continue;
                                }
                                if (count($rows) >= $maximumRows) {
                                    $errors[] = 'The CSV file cannot contain more than ' . $maximumRows . ' student rows.';
                                    break;
                                }
                                if (count($values) > count($header)) {
                                    $errors[] = 'Row ' . $lineNumber . ': There are more values than CSV columns.';
                                    continue;
                                }
                                $row = [];
                                foreach ($headers as $column) {
                                    $internalColumn = $column === 'sdms_code' ? 'admission_number' : $column;
                                    $row[$internalColumn] = isset($headerMap[$column])
                                        ? trim((string) ($values[$headerMap[$column]] ?? ''))
                                        : '';
                                }
                                $rows[] = ['line' => $lineNumber, 'values' => $row];
                            }
                        }
                    }
                    fclose($handle);
                }

                if ($errors === [] && $rows === []) {
                    $errors[] = 'The CSV file contains no student rows to import.';
                }
                if ($errors === [] && $rows !== []) {
                    $validatedRows = [];
                    $seenAdmissionNumbers = [];
                    foreach ($rows as $item) {
                        $row = $item['values'];
                        $line = (int) $item['line'];
                        $rowErrors = [];
                        foreach (['first_name' => 80, 'last_name' => 80, 'class_name' => 100] as $required => $limit) {
                            if ($row[$required] === '' || mb_strlen($row[$required]) > $limit) {
                                $rowErrors[] = ucfirst(str_replace('_', ' ', $required)) . ' is required and must be no longer than ' . $limit . ' characters.';
                            }
                        }
                        if (!preg_match('/^\d{10,12}$/', $row['admission_number'])) {
                            $rowErrors[] = 'SDMS CODE must contain 10 to 12 digits.';
                        }
                        if (mb_strlen($row['section']) > 50) {
                            $rowErrors[] = 'Section must be 50 characters or fewer.';
                        }
                        if ($row['email'] !== '' && (!filter_var($row['email'], FILTER_VALIDATE_EMAIL) || mb_strlen($row['email']) > 255)) {
                            $rowErrors[] = 'Email address is invalid.';
                        }
                        foreach (['phone', 'guardian_phone'] as $phoneField) {
                            if ($row[$phoneField] !== '' && !preg_match('/^\+?[0-9\s()\-]{7,30}$/', $row[$phoneField])) {
                                $rowErrors[] = ucfirst(str_replace('_', ' ', $phoneField)) . ' is invalid.';
                            }
                        }
                        if (mb_strlen($row['guardian_name']) > 160) {
                            $rowErrors[] = 'Guardian name must be 160 characters or fewer.';
                        }
                        if (mb_strlen($row['address']) > 65535) {
                            $rowErrors[] = 'Address is too long.';
                        }

                        $row['gender'] = $normaliseEnum($row['gender']);
                        $row['status'] = $normaliseEnum($row['status'] !== '' ? $row['status'] : 'active');
                        if ($row['gender'] !== '' && !in_array($row['gender'], $genders, true)) {
                            $rowErrors[] = 'Gender value is invalid.';
                        }
                        if (!in_array($row['status'], $statuses, true)) {
                            $rowErrors[] = 'Student status value is invalid.';
                        }
                        foreach (['date_of_birth', 'enrollment_date'] as $dateField) {
                            if ($row[$dateField] !== '' && !$validDate($row[$dateField])) {
                                $rowErrors[] = ucfirst(str_replace('_', ' ', $dateField)) . ' must use YYYY-MM-DD format.';
                            }
                        }
                        if ($row['date_of_birth'] !== '' && $row['date_of_birth'] >= date('Y-m-d')) {
                            $rowErrors[] = 'Birthdate must be a date in the past.';
                        }

                        $classKey = mb_strtolower(trim($row['class_name']))
                            . "\0" . mb_strtolower(trim($row['section']));
                        $schoolClass = $classMap[$classKey] ?? null;
                        if ($schoolClass === null) {
                            $rowErrors[] = 'Class and section must match a class registered at this school.';
                        } else {
                            $row['class_id'] = (int) $schoolClass['id'];
                            $row['class_name'] = (string) $schoolClass['class_name'];
                            $row['section'] = (string) $schoolClass['section'];
                        }

                        $row['admission_number'] = strtoupper($row['admission_number']);
                        $numberKey = mb_strtolower($row['admission_number']);
                        if (isset($seenAdmissionNumbers[$numberKey])) {
                            $rowErrors[] = 'SDMS CODE duplicates row ' . $seenAdmissionNumbers[$numberKey] . ' in this file.';
                        } else {
                            $seenAdmissionNumbers[$numberKey] = $line;
                        }
                        foreach ($rowErrors as $rowError) {
                            $errors[] = 'Row ' . $line . ': ' . $rowError;
                        }
                        $row['email'] = $row['email'] !== '' ? strtolower($row['email']) : null;
                        foreach (['phone', 'gender', 'date_of_birth', 'section', 'guardian_name', 'guardian_phone', 'address', 'enrollment_date'] as $nullableField) {
                            if ($row[$nullableField] === '') {
                                $row[$nullableField] = null;
                            }
                        }
                        $validatedRows[] = $row;
                    }

                    if ($errors === []) {
                        try {
                            $existingStatement = $database->prepare(
                                'SELECT UPPER(admission_number) FROM students WHERE school_id = :school_id'
                            );
                            $existingStatement->execute(['school_id' => $selectedSchoolId]);
                            $existingNumbers = array_fill_keys(
                                array_map('strtoupper', $existingStatement->fetchAll(PDO::FETCH_COLUMN)),
                                true
                            );
                            foreach ($rows as $index => $item) {
                                $number = $validatedRows[$index]['admission_number'];
                                if (isset($existingNumbers[$number])) {
                                    $errors[] = 'Row ' . (int) $item['line'] . ': SDMS CODE "' . $number . '" is already used at this school.';
                                }
                            }
                        } catch (PDOException $exception) {
                            error_log('SCMS student CSV duplicate check error: ' . $exception->getMessage());
                            $errors[] = 'The import could not verify student IDs. No rows were added.';
                        }
                    }

                    if ($errors === []) {
                        try {
                            $database->beginTransaction();
                            $insert = $database->prepare(
                                'INSERT INTO students (
                                    school_id, class_id, first_name, last_name, admission_number, email, phone,
                                    gender, date_of_birth, class_name, section, guardian_name,
                                    guardian_phone, address, enrollment_date, status
                                ) VALUES (
                                    :school_id, :class_id, :first_name, :last_name, :admission_number, :email, :phone,
                                    :gender, :date_of_birth, :class_name, :section, :guardian_name,
                                    :guardian_phone, :address, :enrollment_date, :status
                                )'
                            );
                            foreach ($validatedRows as $row) {
                                $insert->execute([
                                    'school_id' => $selectedSchoolId,
                                    'class_id' => $row['class_id'],
                                    'first_name' => $row['first_name'],
                                    'last_name' => $row['last_name'],
                                    'admission_number' => $row['admission_number'],
                                    'email' => $row['email'],
                                    'phone' => $row['phone'],
                                    'gender' => $row['gender'],
                                    'date_of_birth' => $row['date_of_birth'],
                                    'class_name' => $row['class_name'],
                                    'section' => $row['section'],
                                    'guardian_name' => $row['guardian_name'],
                                    'guardian_phone' => $row['guardian_phone'],
                                    'address' => $row['address'],
                                    'enrollment_date' => $row['enrollment_date'],
                                    'status' => $row['status'],
                                ]);
                            }
                            $database->commit();
                            $count = count($validatedRows);
                            $_SESSION['student_import_notice'] = $count . ' student record'
                                . ($count === 1 ? ' was' : 's were') . ' imported successfully.';
                            scms_audit_log('student_imported', 'student', null, [
                                'school_id' => $selectedSchoolId,
                                'count' => $count,
                            ], $selectedSchoolId);
                            header('Location: import_students.php?school_id=' . $selectedSchoolId);
                            exit;
                        } catch (PDOException $exception) {
                            if ($database->inTransaction()) {
                                $database->rollBack();
                            }
                            error_log('SCMS student CSV import error: ' . $exception->getMessage());
                            $errors[] = (string) $exception->getCode() === '23000'
                                ? 'The import was not completed because an SDMS CODE conflicts with an existing record.'
                                : 'The import could not be completed. No student rows were added.';
                        }
                    }
                }
            }
        }
    }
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
    <title>Import Students CSV | SCMS</title>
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
            <h1>Import Students (CSV)</h1>
            <p>Upload a CSV file to add multiple student records to <?= scms_escape($schoolName !== '' ? $schoolName : 'your school') ?>.</p>
        </div>
    </header>

    <?php if ($successMessage !== ''): ?><div class="staff-tool-alert success" role="status"><?= scms_escape($successMessage) ?></div><?php endif; ?>
    <?php if ($errors !== []): ?>
        <div class="staff-tool-alert error" role="alert">
            <strong>The import was not completed. No rows were added.</strong>
            <ul><?php foreach (array_slice($errors, 0, 30) as $error): ?><li><?= scms_escape($error) ?></li><?php endforeach; ?><?php if (count($errors) > 30): ?><li>And <?= count($errors) - 30 ?> more validation errors.</li><?php endif; ?></ul>
        </div>
    <?php endif; ?>

    <section class="staff-tool-card">
        <h2>1. Prepare your CSV file</h2>
        <p>Required columns are <code>first_name</code>, <code>last_name</code>, <code>sdms_code</code>, and <code>class_name</code>. The class name and optional section must match a class registered for the selected school. Other columns are optional. The legacy <code>admission_number</code> header is also accepted as an alias for <code>sdms_code</code>.</p>
        <a class="staff-tool-button secondary" href="import_students.php?download=template&amp;school_id=<?= (int) $selectedSchoolId ?>"><i class="fa-solid fa-download" aria-hidden="true"></i> Download CSV Template</a>
        <details class="staff-tool-details">
            <summary>Supported values and defaults</summary>
            <p>Gender: <?= scms_escape(implode(', ', $genders)) ?>. Status: <?= scms_escape(implode(', ', $statuses)) ?>. Blank status defaults to active. Dates use YYYY-MM-DD. Maximum file size is 2 MB and the file may contain up to <?= $maximumRows ?> student rows. The entire file must be valid; any errors prevent all rows from being imported.</p>
        </details>
    </section>

    <section class="staff-tool-card">
        <h2>2. Upload and import</h2>
        <?php if ($schools === []): ?>
            <div class="staff-tool-alert error">No school is available for this account. Create a school before importing students.</div>
        <?php else: ?>
            <form method="post" enctype="multipart/form-data" class="staff-tool-form">
                <input type="hidden" name="csrf_token" value="<?= scms_escape($csrfToken) ?>">
                <label class="staff-tool-field">
                    <span>School</span>
                    <select name="school_id" required>
                        <?php foreach ($schools as $school): ?><option value="<?= (int) $school['id'] ?>" <?= (int) $school['id'] === $selectedSchoolId ? 'selected' : '' ?>><?= scms_escape($school['name']) ?></option><?php endforeach; ?>
                    </select>
                </label>
                <label class="staff-tool-field">
                    <span>CSV file</span><input type="file" name="students_csv" accept=".csv,text/csv" required><small>Maximum size 2 MB. CSV files only.</small>
                </label>
                <button class="staff-tool-button primary" type="submit"><i class="fa-solid fa-file-import" aria-hidden="true"></i> Validate and Import</button>
            </form>
        <?php endif; ?>
    </section>
</main>
</body>
</html>
