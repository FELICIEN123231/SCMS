<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/includes/student_profile_image.php';

$user = scms_require_auth();
$isSuperAdmin = ($user['role'] ?? '') === 'super_admin';
if (!$isSuperAdmin && (!scms_has_permission('students.view') || !scms_has_permission('students.edit'))) {
    http_response_code(403);
    exit('You do not have permission to edit student records.');
}

$studentId = filter_var($_GET['id'] ?? $_POST['student_id'] ?? null, FILTER_VALIDATE_INT);
if ($studentId === false || $studentId === null || $studentId < 1) {
    http_response_code(400);
    exit('A valid student record is required.');
}

$database = scms_database();
$tenantSchoolId = scms_current_tenant();
if (!$isSuperAdmin && $tenantSchoolId === null) {
    http_response_code(403);
    exit('Your account is not assigned to a school.');
}

if ($isSuperAdmin) {
    $schoolStatement = $database->prepare('SELECT id, name FROM schools ORDER BY name');
    $schoolStatement->execute();
    $schools = $schoolStatement->fetchAll();
} else {
    $schoolStatement = $database->prepare('SELECT id, name FROM schools WHERE id = :id LIMIT 1');
    $schoolStatement->execute(['id' => $tenantSchoolId]);
    $schools = $schoolStatement->fetchAll();
}
$schoolIds = array_map(static fn (array $school): int => (int) $school['id'], $schools);

$recordStatement = $database->prepare(
    'SELECT * FROM students WHERE id = :id' . ($isSuperAdmin ? ' LIMIT 1' : ' AND school_id = :school_id LIMIT 1')
);
$recordParams = ['id' => $studentId];
if (!$isSuperAdmin) {
    $recordParams['school_id'] = $tenantSchoolId;
}
$recordStatement->execute($recordParams);
$record = $recordStatement->fetch();
if ($record === false) {
    http_response_code(404);
    exit('The student record could not be found in your school.');
}

$selectedSchoolId = (int) $record['school_id'];
$schoolName = 'School';
foreach ($schools as $school) {
    if ((int) $school['id'] === $selectedSchoolId) {
        $schoolName = (string) $school['name'];
        break;
    }
}
$form = [
    'first_name' => (string) $record['first_name'],
    'last_name' => (string) $record['last_name'],
    'sdms_code' => (string) $record['admission_number'],
    'email' => (string) ($record['email'] ?? ''),
    'phone' => (string) ($record['phone'] ?? ''),
    'gender' => (string) ($record['gender'] ?? ''),
    'date_of_birth' => (string) ($record['date_of_birth'] ?? ''),
    'class_id' => (string) $record['class_id'],
    'guardian_name' => (string) ($record['guardian_name'] ?? ''),
    'guardian_phone' => (string) ($record['guardian_phone'] ?? ''),
    'address' => (string) ($record['address'] ?? ''),
    'enrollment_date' => (string) ($record['enrollment_date'] ?? ''),
    'status' => (string) $record['status'],
];
$profileImagePath = (string) ($record['profile_image_path'] ?? 'assets/images/user-placeholder.svg');
$error = '';

$isValidDate = static function (string $date): bool {
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    $dateErrors = DateTimeImmutable::getLastErrors();
    return $parsed !== false
        && $parsed->format('Y-m-d') === $date
        && ($dateErrors === false || ($dateErrors['warning_count'] === 0 && $dateErrors['error_count'] === 0));
};
$latestBirthdate = (new DateTimeImmutable('today'))->modify('-1 day')->format('Y-m-d');
$isPastDate = static fn (string $date): bool => $isValidDate($date) && $date < date('Y-m-d');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach (array_keys($form) as $key) {
        $form[$key] = is_string($_POST[$key] ?? null) ? trim($_POST[$key]) : '';
    }
    $postedStudentId = filter_var($_POST['student_id'] ?? null, FILTER_VALIDATE_INT);
    $postedSchoolId = filter_var($_POST['school_id'] ?? null, FILTER_VALIDATE_INT);

    if (!scms_csrf_is_valid($_POST['csrf_token'] ?? null)) {
        $error = 'Your session is invalid or expired. Please refresh the page and try again.';
    } elseif ($postedStudentId !== (int) $studentId) {
        $error = 'The selected student record is invalid.';
    } elseif ($postedSchoolId === false || $postedSchoolId === null || (int) $postedSchoolId !== $selectedSchoolId) {
        $error = 'The selected school is invalid.';
    } elseif ($form['first_name'] === '' || mb_strlen($form['first_name']) > 80) {
        $error = 'Please enter a valid first name.';
    } elseif ($form['last_name'] === '' || mb_strlen($form['last_name']) > 80) {
        $error = 'Please enter a valid last name.';
    } elseif (!preg_match('/^\d{10,12}$/', $form['sdms_code'])) {
        $error = 'SDMS CODE must contain 10 to 12 digits.';
    } elseif (($selectedClassId = filter_var($form['class_id'], FILTER_VALIDATE_INT)) === false
        || $selectedClassId === null
        || $selectedClassId < 1) {
        $error = 'Select a class registered at this school.';
    } elseif (!in_array($form['gender'], ['', 'male', 'female', 'other', 'prefer_not_to_say'], true)) {
        $error = 'Please select a valid gender option.';
    } elseif (!in_array($form['status'], ['active', 'inactive', 'transferred', 'graduated'], true)) {
        $error = 'Please select a valid student status.';
    } elseif ($form['email'] !== '' && (!filter_var($form['email'], FILTER_VALIDATE_EMAIL) || mb_strlen($form['email']) > 255)) {
        $error = 'Please enter a valid email address.';
    } elseif ($form['phone'] !== '' && !preg_match('/^\+?[0-9\s()\-]{7,30}$/', $form['phone'])) {
        $error = 'Please enter a valid phone number.';
    } elseif ($form['guardian_phone'] !== '' && !preg_match('/^\+?[0-9\s()\-]{7,30}$/', $form['guardian_phone'])) {
        $error = 'Please enter a valid guardian phone number.';
    } elseif ($form['date_of_birth'] !== '' && !$isPastDate($form['date_of_birth'])) {
        $error = 'Birthdate must be a valid date in the past.';
    } elseif ($form['enrollment_date'] !== '' && !$isValidDate($form['enrollment_date'])) {
        $error = 'Please use a valid enrollment date.';
    } elseif (mb_strlen($form['guardian_name']) > 160) {
        $error = 'Guardian name must be 160 characters or fewer.';
    } elseif (mb_strlen($form['address']) > 65535) {
        $error = 'The address is too long.';
    } else {
        $newProfileImageAbsolutePath = null;
        try {
            $profileImage = scms_store_student_profile_image(
                $_FILES['profile_image'] ?? null,
                $profileImagePath
            );
            $newProfileImageAbsolutePath = $profileImage['absolute_path'];
            $classStatement = $database->prepare(
                'SELECT id, class_name, section FROM school_classes WHERE id = :id AND school_id = :school_id LIMIT 1'
            );
            $classStatement->execute(['id' => $selectedClassId, 'school_id' => $selectedSchoolId]);
            $selectedClass = $classStatement->fetch();
            if ($selectedClass === false) {
                throw new RuntimeException('Select a class registered at this school.');
            }
            $values = [
                'id' => (int) $studentId,
                'school_id' => $selectedSchoolId,
                'profile_image_path' => $profileImage['path'],
                'class_id' => (int) $selectedClass['id'],
                'first_name' => $form['first_name'],
                'last_name' => $form['last_name'],
                'admission_number' => $form['sdms_code'],
                'email' => $form['email'] !== '' ? strtolower($form['email']) : null,
                'phone' => $form['phone'] !== '' ? $form['phone'] : null,
                'gender' => $form['gender'] !== '' ? $form['gender'] : null,
                'date_of_birth' => $form['date_of_birth'] !== '' ? $form['date_of_birth'] : null,
                'class_name' => $selectedClass['class_name'],
                'section' => $selectedClass['section'] !== '' ? $selectedClass['section'] : null,
                'guardian_name' => $form['guardian_name'] !== '' ? $form['guardian_name'] : null,
                'guardian_phone' => $form['guardian_phone'] !== '' ? $form['guardian_phone'] : null,
                'address' => $form['address'] !== '' ? $form['address'] : null,
                'enrollment_date' => $form['enrollment_date'] !== '' ? $form['enrollment_date'] : null,
                'status' => $form['status'],
            ];
            $updateStatement = $database->prepare(
                'UPDATE students SET
                    first_name = :first_name, last_name = :last_name,
                    profile_image_path = :profile_image_path, admission_number = :admission_number, email = :email, phone = :phone,
                    gender = :gender, date_of_birth = :date_of_birth, class_id = :class_id, class_name = :class_name,
                    section = :section, guardian_name = :guardian_name, guardian_phone = :guardian_phone,
                    address = :address, enrollment_date = :enrollment_date, status = :status,
                    updated_at = CURRENT_TIMESTAMP
                 WHERE id = :id AND school_id = :school_id'
            );
            $updateStatement->execute($values);
            scms_audit_log('student_updated', 'student', (int) $studentId, [
                'school_id' => $selectedSchoolId,
                'updated_by' => $user['id'],
            ], $selectedSchoolId);
            if ($newProfileImageAbsolutePath !== null
                && str_starts_with($profileImagePath, 'uploads/student-profiles/')) {
                $oldProfileImageAbsolutePath = __DIR__ . '/' . $profileImagePath;
                $uploadRoot = realpath(__DIR__ . '/uploads/student-profiles');
                $oldProfileImageDirectory = realpath(dirname($oldProfileImageAbsolutePath));
                if ($uploadRoot !== false
                    && $oldProfileImageDirectory === $uploadRoot
                    && is_file($oldProfileImageAbsolutePath)) {
                    unlink($oldProfileImageAbsolutePath);
                }
            }
            $_SESSION['scms_flash_success'] = 'The student record was updated successfully.';
            header('Location: students.php?school_id=' . $selectedSchoolId);
            exit;
        } catch (PDOException $exception) {
            if ($newProfileImageAbsolutePath !== null && is_file($newProfileImageAbsolutePath)) {
                unlink($newProfileImageAbsolutePath);
            }
            error_log('SCMS student update error: ' . $exception->getMessage());
            $error = (string) $exception->getCode() === '23000'
                ? 'That student ID is already assigned in the selected school.'
                : 'The student record could not be saved. Please try again later.';
        } catch (RuntimeException $exception) {
            if ($newProfileImageAbsolutePath !== null && is_file($newProfileImageAbsolutePath)) {
                unlink($newProfileImageAbsolutePath);
            }
            $error = $exception->getMessage();
        }
    }
}

$classStatement = $database->prepare(
    'SELECT id, class_name, section FROM school_classes WHERE school_id = :school_id ORDER BY class_name, section'
);
$classStatement->execute(['school_id' => $selectedSchoolId]);
$classes = $classStatement->fetchAll();

$safe = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$csrfToken = scms_csrf_token();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit Student | SCMS</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="stylesheet" href="assets/css/student_form.css">
</head>
<body class="staff-page">
<?php include __DIR__ . '/sidebar.php'; ?>
<main class="staff-content">
    <?php include __DIR__ . '/includes/topbar.php'; ?>
    <div class="staff-page-header">
        <div class="staff-breadcrumb" aria-label="Breadcrumb">
            <span aria-hidden="true">⌂</span><span>/</span>
            <a href="students.php?school_id=<?= $selectedSchoolId ?>">Students</a><span>/</span>
            <span class="current">Edit Student</span>
        </div>
        <div class="staff-title-row">
            <span class="staff-title-icon" aria-hidden="true"><i class="fa-solid fa-user-pen"></i></span>
            <h1>Edit Student</h1>
        </div>
        <p>Update enrollment and contact details for <?= $safe($form['first_name'] . ' ' . $form['last_name']) ?> at <?= $safe($schoolName) ?>.</p>
    </div>
    <?php if ($error !== ''): ?>
        <div class="staff-notices"><div class="notice error" role="alert"><?= $safe($error) ?></div></div>
    <?php endif; ?>
    <form method="post" action="edit_students.php?id=<?= (int) $studentId ?>&amp;school_id=<?= $selectedSchoolId ?>" class="staff-form-layout" enctype="multipart/form-data">
        <input type="hidden" name="csrf_token" value="<?= $safe($csrfToken) ?>">
        <input type="hidden" name="student_id" value="<?= (int) $studentId ?>">
        <input type="hidden" name="school_id" value="<?= $selectedSchoolId ?>">
        <div class="staff-main-column">
            <section class="staff-card" aria-labelledby="personal-information-title">
                <h2 class="staff-card-heading" id="personal-information-title"><span class="heading-icon" aria-hidden="true">●</span>Personal Information</h2>
                <div class="staff-card-body staff-fields">
                    <div class="staff-field">
                        <label for="first_name">Full Name <span class="required">*</span></label>
                        <div class="name-pair">
                            <input id="first_name" name="first_name" type="text" maxlength="80" placeholder="First name" aria-label="First name" autocomplete="given-name" required value="<?= $safe($form['first_name']) ?>" data-summary="student-name">
                            <input id="last_name" name="last_name" type="text" maxlength="80" placeholder="Last name" aria-label="Last name" autocomplete="family-name" required value="<?= $safe($form['last_name']) ?>" data-summary="student-name">
                        </div>
                        <small>Enter the student's full name.</small>
                    </div>
                    <div class="staff-field">
                        <label for="sdms_code">SDMS CODE <span class="required">*</span></label>
                        <input id="sdms_code" name="sdms_code" type="text" inputmode="numeric" pattern="[0-9]{10,12}" minlength="10" maxlength="12" title="Enter 10 to 12 digits" autocomplete="off" required value="<?= $safe($form['sdms_code']) ?>" data-summary="student-id">
                        <small>Enter the student's 10 to 12 digit identifier.</small>
                    </div>
                    <div class="staff-field full">
                        <span class="staff-field-label">Gender</span>
                        <div class="gender-options" role="group" aria-label="Gender">
                            <?php foreach (['male' => 'Male', 'female' => 'Female', 'other' => 'Other', 'prefer_not_to_say' => 'Prefer not to say'] as $value => $label): ?>
                                <label><input name="gender" type="radio" value="<?= $value ?>" <?= $form['gender'] === $value ? 'checked' : '' ?>> <?= $label ?></label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="staff-field">
                        <label for="date_of_birth">Birthdate</label>
                        <input id="date_of_birth" name="date_of_birth" type="date" max="<?= $safe($latestBirthdate) ?>" value="<?= $safe($form['date_of_birth']) ?>">
                        <small>Birthdate must be in the past.</small>
                    </div>
                </div>
            </section>
            <section class="staff-card" aria-labelledby="enrollment-details-title">
                <h2 class="staff-card-heading" id="enrollment-details-title"><span class="heading-icon" aria-hidden="true">▣</span>Enrollment Details</h2>
                <div class="staff-card-body staff-fields">
                    <div class="staff-field">
                        <label for="class_id">Class / Section <span class="required">*</span></label>
                        <select id="class_id" name="class_id" required data-summary="student-class">
                            <option value="">Select a registered class</option>
                            <?php foreach ($classes as $class): ?><option value="<?= (int) $class['id'] ?>" <?= (string) $class['id'] === $form['class_id'] ? 'selected' : '' ?>><?= $safe($class['class_name'] . ($class['section'] !== '' ? ' - ' . $class['section'] : '')) ?></option><?php endforeach; ?>
                        </select>
                        <?php if ($classes === []): ?><small>No classes registered. <a href="classes.php?school_id=<?= $selectedSchoolId ?>">Manage classes</a> before assigning a student.</small><?php endif; ?>
                    </div>
                    <div class="staff-field">
                        <label for="status">Status <span class="required">*</span></label>
                        <select id="status" name="status" required data-summary="student-status">
                            <?php foreach (['active' => 'Active', 'inactive' => 'Inactive', 'transferred' => 'Transferred', 'graduated' => 'Graduated'] as $value => $label): ?><option value="<?= $value ?>" <?= $form['status'] === $value ? 'selected' : '' ?>><?= $label ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div class="staff-field"><label for="enrollment_date">Enrollment Date</label><input id="enrollment_date" name="enrollment_date" type="date" value="<?= $safe($form['enrollment_date']) ?>"></div>
                    <div class="staff-field"><span class="staff-field-label">School</span><input type="text" value="<?= $safe($schoolName) ?>" readonly aria-label="School"></div>
                </div>
            </section>
            <section class="staff-card" aria-labelledby="contact-information-title">
                <h2 class="staff-card-heading" id="contact-information-title"><span class="heading-icon" aria-hidden="true">☎</span>Contact &amp; Guardian Information</h2>
                <div class="staff-card-body staff-fields">
                    <div class="staff-field"><label for="phone">Phone</label><input id="phone" name="phone" type="tel" maxlength="30" autocomplete="tel" value="<?= $safe($form['phone']) ?>"><small>Include a country code where applicable.</small></div>
                    <div class="staff-field"><label for="email">Email</label><input id="email" name="email" type="email" maxlength="255" autocomplete="email" value="<?= $safe($form['email']) ?>"></div>
                    <div class="staff-field"><label for="guardian_name">Guardian Name</label><input id="guardian_name" name="guardian_name" type="text" maxlength="160" value="<?= $safe($form['guardian_name']) ?>"></div>
                    <div class="staff-field"><label for="guardian_phone">Guardian Phone</label><input id="guardian_phone" name="guardian_phone" type="tel" maxlength="30" value="<?= $safe($form['guardian_phone']) ?>"></div>
                    <div class="staff-field full"><label for="address">Address</label><textarea id="address" name="address" maxlength="65535"><?= $safe($form['address']) ?></textarea></div>
                </div>
            </section>
        </div>
        <aside class="staff-side-column">
            <section class="staff-card" aria-labelledby="profile-photo-title">
                <h2 class="staff-card-heading" id="profile-photo-title"><span class="heading-icon" aria-hidden="true">♟</span>Profile Photo</h2>
                <div class="staff-card-body">
                    <label class="photo-upload" for="profile_image">
                        <span class="photo-placeholder" id="photoPlaceholder" aria-hidden="true" style="<?= $profileImagePath !== 'assets/images/user-placeholder.svg' ? 'display:none' : '' ?>"><svg viewBox="0 0 24 24"><path d="M12 12a4.2 4.2 0 1 0 0-8.4 4.2 4.2 0 0 0 0 8.4Zm0 2c-4.1 0-7.4 2.1-7.4 4.7V21h14.8v-2.3c0-2.6-3.3-4.7-7.4-4.7Z"/></svg></span>
                        <img class="photo-preview" id="photoPreview" src="<?= $safe($profileImagePath) ?>" alt="Current student profile photo" style="<?= $profileImagePath !== 'assets/images/user-placeholder.svg' ? 'display:block' : '' ?>" onerror="this.style.display='none';document.getElementById('photoPlaceholder').style.display='grid';">
                        <strong>Click to upload photo</strong><small>PNG, JPG or WebP (Max 5MB)</small><small>Recommended size: 400 × 400 px</small>
                        <input class="upload-input" id="profile_image" name="profile_image" type="file" accept="image/jpeg,image/png,image/webp">
                    </label>
                    <div class="photo-file-name" id="photoFileName" aria-live="polite"></div>
                </div>
            </section>
            <section class="staff-card" aria-labelledby="student-summary-title">
                <h2 class="staff-card-heading" id="student-summary-title"><span class="heading-icon" aria-hidden="true">●</span>Student Summary</h2>
                <div class="summary-list">
                    <div class="summary-row"><span class="summary-icon" aria-hidden="true">●</span><span>Name</span><strong id="summaryName"><?= $safe(trim($form['first_name'] . ' ' . $form['last_name'])) ?></strong></div>
                    <div class="summary-row"><span class="summary-icon" aria-hidden="true">▣</span><span>SDMS CODE</span><strong id="summaryId"><?= $safe($form['sdms_code']) ?></strong></div>
                    <div class="summary-row"><span class="summary-icon" aria-hidden="true">▣</span><span>Class</span><strong id="summaryClass"></strong></div>
                    <div class="summary-row"><span class="summary-icon" aria-hidden="true">▣</span><span>School</span><strong id="summarySchool"><?= $safe($schoolName) ?></strong></div>
                    <div class="summary-row"><span class="summary-icon" aria-hidden="true">●</span><span>Status</span><strong class="summary-status" id="summaryStatus"><?= $safe(ucfirst(str_replace('_', ' ', $form['status']))) ?></strong></div>
                </div>
                <div class="staff-important"><strong>✓ &nbsp;Important</strong><p>Confirm the SDMS CODE and class assignment are correct. A clear, recent profile photo can be used on student ID cards.</p></div>
            </section>
        </aside>
        <div class="staff-form-actions">
            <a class="ghost-button" href="students.php?school_id=<?= $selectedSchoolId ?>">× &nbsp; Cancel</a>
            <button class="button" type="submit" <?= $classes === [] ? 'disabled' : '' ?>>▣ &nbsp; Save Changes</button>
        </div>
    </form>
</main>
<script>
(function () {
    function updateSummary() {
        var firstName = document.getElementById('first_name').value.trim();
        var lastName = document.getElementById('last_name').value.trim();
        document.getElementById('summaryName').textContent = [firstName, lastName].filter(Boolean).join(' ') || '—';
        document.getElementById('summaryId').textContent = document.getElementById('sdms_code').value.trim() || '—';
        var classSelect = document.getElementById('class_id');
        document.getElementById('summaryClass').textContent = classSelect.selectedOptions.length ? classSelect.selectedOptions[0].textContent : '—';
        var status = document.getElementById('status');
        document.getElementById('summaryStatus').textContent = status.options[status.selectedIndex].text;
    }
    ['first_name', 'last_name', 'sdms_code', 'class_id', 'status'].forEach(function (name) {
        var control = document.getElementById(name);
        control.addEventListener('input', updateSummary);
        control.addEventListener('change', updateSummary);
    });
    updateSummary();
    var input = document.getElementById('profile_image');
    var preview = document.getElementById('photoPreview');
    var placeholder = document.getElementById('photoPlaceholder');
    var fileName = document.getElementById('photoFileName');
    var currentImage = preview.getAttribute('src');
    var previewUrl = null;
    input.addEventListener('change', function () {
        var file = input.files && input.files[0];
        if (previewUrl) URL.revokeObjectURL(previewUrl);
        if (!file) {
            previewUrl = null;
            preview.src = currentImage;
            preview.style.display = currentImage === 'assets/images/user-placeholder.svg' ? 'none' : 'block';
            placeholder.style.display = currentImage === 'assets/images/user-placeholder.svg' ? 'grid' : 'none';
            fileName.style.display = 'none';
            fileName.textContent = '';
            return;
        }
        if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) return;
        previewUrl = URL.createObjectURL(file);
        preview.src = previewUrl;
        preview.style.display = 'block';
        placeholder.style.display = 'none';
        fileName.textContent = file.name;
        fileName.style.display = 'block';
    });
})();
</script>
</body>
</html>
