<?php
declare(strict_types=1);

/**
 * SCMS - ID Card Management module.
 *
 * Dedicated interface for managing and generating staff and student
 * identification cards. Supports template selection, data binding from
 * staff_members and users, full CRUD operations, and card generation/printing.
 */

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/includes/card_generator_service.php';

try {
    $currentUser = scms_require_auth();
} catch (PDOException $exception) {
    error_log('SCMS cards database error: ' . $exception->getMessage());
    http_response_code(503);
    exit('Card management is temporarily unavailable.');
}

if (!scms_has_permission('cards.view')) {
    http_response_code(403);
    exit('You do not have permission to view ID cards.');
}

$canGenerate = scms_has_permission('cards.generate');
$canPrint = scms_has_permission('cards.print');
$canRevoke = scms_has_permission('cards.revoke');
$canEdit = $canGenerate || $canRevoke;

$database = scms_database();
$csrfToken = scms_csrf_token();
$isSuperAdmin = ($currentUser['role'] ?? '') === 'super_admin';
$sessionSchoolId = scms_current_tenant();

// Resolve schools
if ($isSuperAdmin) {
    $schoolsStmt = $database->query('SELECT id, name, slug, logo_url, logo_version, primary_color, secondary_color FROM schools ORDER BY name');
    $schools = $schoolsStmt->fetchAll();
} else {
    if ($sessionSchoolId === null) {
        http_response_code(403);
        exit('Your account is not assigned to a school.');
    }
    $schoolStmt = $database->prepare('SELECT id, name, slug, logo_url, logo_version, primary_color, secondary_color FROM schools WHERE id = :id LIMIT 1');
    $schoolStmt->execute(['id' => $sessionSchoolId]);
    $schools = $schoolStmt->fetchAll();
}

$schoolIds = [];
foreach ($schools as $schoolRow) {
    $schoolIds[] = (int) $schoolRow['id'];
}

$selectedSchoolId = $isSuperAdmin ? ($schoolIds[0] ?? 0) : (int) ($sessionSchoolId ?? 0);
$requestedSchoolId = filter_var($_GET['school_id'] ?? null, FILTER_VALIDATE_INT);
if ($requestedSchoolId !== false && $requestedSchoolId !== null && in_array((int) $requestedSchoolId, $schoolIds, true)) {
    $selectedSchoolId = (int) $requestedSchoolId;
}

$schoolName = 'School';
$selectedSchool = ['logo_url' => null, 'primary_color' => '#123d75', 'secondary_color' => '#eab308'];
foreach ($schools as $schoolRow) {
    if ((int) $schoolRow['id'] === $selectedSchoolId) {
        $schoolName = $schoolRow['name'];
        $selectedSchool = $schoolRow;
        break;
    }
}

$schoolCode = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', substr($schoolName, 0, 3)));
if ($schoolCode === '') {
    $schoolCode = 'SCM';
}

if ($selectedSchoolId > 0) {
    scms_ensure_school_card_templates($database, $selectedSchoolId);
}

$notice = '';
$error = '';
$flashSuccess = $_SESSION['scms_flash_success'] ?? null;
$flashError = $_SESSION['scms_flash_error'] ?? null;
unset($_SESSION['scms_flash_success'], $_SESSION['scms_flash_error']);

if ($flashSuccess !== null) {
    $notice = $flashSuccess;
}
if ($flashError !== null) {
    $error = $flashError;
}

// Helpers
function scms_card_generate_number(PDO $database, int $schoolId, string $cardType, string $schoolCode): string
{
    return scms_card_generator_allocate_number($database, $schoolId, $cardType, $schoolCode);
}

function scms_card_resolve_person(PDO $database, int $schoolId, string $sourceType, int $sourceId): ?array
{
    if ($sourceType === 'staff') {
        $ps = $database->prepare('SELECT * FROM staff_members WHERE id = :id AND school_id = :school_id LIMIT 1');
        $ps->execute(['id' => $sourceId, 'school_id' => $schoolId]);
        $p = $ps->fetch();
        if ($p === false) return null;
        return [
            'person_name' => trim((string) $p['first_name'] . ' ' . (string) $p['last_name']),
            'person_email' => $p['email'] !== null && $p['email'] !== '' ? $p['email'] : null,
            'person_code' => $p['sdms_code'] ?? null,
            'person_photo' => (is_string($p['profile_image_path']) && $p['profile_image_path'] !== '') ? $p['profile_image_path'] : 'assets/images/staff-placeholder.svg',
            'department' => $p['department'] ?? null,
            'role' => $p['role'] ?? null,
        ];
    }
    if ($sourceType === 'student') {
        $studentStatement = $database->prepare(
            'SELECT s.*, c.class_name AS registered_class_name, c.section AS registered_section
             FROM students s
             INNER JOIN school_classes c ON c.id = s.class_id AND c.school_id = s.school_id
             WHERE s.id = :id AND s.school_id = :school_id LIMIT 1'
        );
        $studentStatement->execute(['id' => $sourceId, 'school_id' => $schoolId]);
        $student = $studentStatement->fetch();
        if ($student === false) {
            return null;
        }
        return [
            'person_name' => trim((string) $student['first_name'] . ' ' . (string) $student['last_name']),
            'person_email' => $student['email'] !== null && $student['email'] !== '' ? $student['email'] : null,
            'person_code' => $student['admission_number'],
            'person_photo' => (is_string($student['profile_image_path']) && $student['profile_image_path'] !== '')
                ? $student['profile_image_path']
                : 'assets/images/user-placeholder.svg',
            'department' => $student['registered_section'] ?? null,
            'role' => trim((string) $student['registered_class_name'] . ($student['registered_section'] ? ' ' . $student['registered_section'] : '')),
        ];
    }
    $us = $database->prepare('SELECT u.*, r.name AS role_name FROM users u LEFT JOIN roles r ON r.id = u.role_id WHERE u.id = :id AND u.school_id = :school_id LIMIT 1');
    $us->execute(['id' => $sourceId, 'school_id' => $schoolId]);
    $u = $us->fetch();
    if ($u === false) return null;
    return [
        'person_name' => trim((string) $u['first_name'] . ' ' . (string) $u['last_name']),
        'person_email' => $u['email'] !== null && $u['email'] !== '' ? $u['email'] : null,
        'person_code' => $u['username'] ?? null,
        'person_photo' => (is_string($u['image_path']) && $u['image_path'] !== '') ? $u['image_path'] : 'assets/images/user-placeholder.svg',
        'department' => null,
        'role' => $u['role_name'] ?? ($u['role'] ?? null),
    ];
}

function scms_card_validate_date(?string $date): ?string
{
    if ($date === null) {
        return null;
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && DateTime::createFromFormat('Y-m-d', $date) !== false) {
        return $date;
    }
    return null;
}

// Load templates
$templatesStmt = $database->prepare('SELECT * FROM card_templates WHERE school_id = :school_id AND is_active = 1 ORDER BY card_type, is_default DESC, name');
$templatesStmt->execute(['school_id' => $selectedSchoolId]);
$templates = $templatesStmt->fetchAll();

// Load staff for binding
$staffStmt = $database->prepare("SELECT id, first_name, last_name, sdms_code, email, profile_image_path, department, role FROM staff_members WHERE school_id = :school_id AND status = 'active' ORDER BY last_name, first_name");
$staffStmt->execute(['school_id' => $selectedSchoolId]);
$staffList = $staffStmt->fetchAll();

// Load users (potential students)
$studentsStmt = $database->prepare("SELECT s.id, s.first_name, s.last_name, s.admission_number, s.email, s.profile_image_path, c.class_name, c.section FROM students s INNER JOIN school_classes c ON c.id = s.class_id AND c.school_id = s.school_id WHERE s.school_id = :school_id AND s.status = 'active' ORDER BY s.last_name, s.first_name");
$studentsStmt->execute(['school_id' => $selectedSchoolId]);
$studentList = $studentsStmt->fetchAll();

$usersStmt = $database->prepare("SELECT u.id, u.first_name, u.last_name, u.username, u.email, u.image_path, r.name AS role_name FROM users u LEFT JOIN roles r ON r.id = u.role_id WHERE u.school_id = :school_id AND u.status = 'active' ORDER BY u.last_name, u.first_name");
$usersStmt->execute(['school_id' => $selectedSchoolId]);
$userList = $usersStmt->fetchAll();

// Handle POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if (!scms_csrf_is_valid($_POST['csrf_token'] ?? null)) {
        $_SESSION['scms_flash_error'] = 'Your session expired. Refresh the page and try again.';
        header('Location: cards.php?school_id=' . $selectedSchoolId);
        exit;
    }

    if ($action === 'generate') {
        if (!$canGenerate) {
            $_SESSION['scms_flash_error'] = 'You do not have permission to generate ID cards.';
            header('Location: cards.php?school_id=' . $selectedSchoolId);
            exit;
        }
        $cardType = $_POST['card_type'] ?? '';
        $templateId = filter_var($_POST['template_id'] ?? null, FILTER_VALIDATE_INT);
        $issueDate = $_POST['issue_date'] ?? null;
        $expiryDate = $_POST['expiry_date'] ?? null;
        $sourceType = $_POST['source_type'] ?? '';
        $sourceId = filter_var($_POST['source_id'] ?? null, FILTER_VALIDATE_INT);

        if (!in_array($cardType, ['staff', 'student'], true)) {
            $_SESSION['scms_flash_error'] = 'Please select a valid card type.';
            header('Location: cards.php?school_id=' . $selectedSchoolId);
            exit;
        }
        if ($templateId === false || $templateId === null) {
            $_SESSION['scms_flash_error'] = 'Please select a card template.';
            header('Location: cards.php?school_id=' . $selectedSchoolId);
            exit;
        }
        if ($sourceId === false || $sourceId === null || !in_array($sourceType, ['staff', 'student', 'user'], true)) {
            $_SESSION['scms_flash_error'] = 'Please select a person to bind the card to.';
            header('Location: cards.php?school_id=' . $selectedSchoolId);
            exit;
        }
        if (($sourceType === 'staff' && $cardType !== 'staff') || ($sourceType === 'student' && $cardType !== 'student')) {
            $_SESSION['scms_flash_error'] = 'The selected person type does not match the card type.';
            header('Location: cards.php?school_id=' . $selectedSchoolId);
            exit;
        }

        // Validate template belongs to school and type
        $tmplCheck = $database->prepare('SELECT * FROM card_templates WHERE id = :id AND school_id = :school_id AND card_type = :card_type AND is_active = 1');
        $tmplCheck->execute(['id' => $templateId, 'school_id' => $selectedSchoolId, 'card_type' => $cardType]);
        $template = $tmplCheck->fetch();
        if ($template === false) {
            $_SESSION['scms_flash_error'] = 'The selected template is invalid for this card type.';
            header('Location: cards.php?school_id=' . $selectedSchoolId);
            exit;
        }

        $personName = '';
        $personEmail = null;
        $personCode = null;
        $personPhoto = 'assets/images/staff-placeholder.svg';
        $department = null;
        $role = null;

        if ($sourceType === 'staff') {
            $ps = $database->prepare('SELECT * FROM staff_members WHERE id = :id AND school_id = :school_id LIMIT 1');
            $ps->execute(['id' => $sourceId, 'school_id' => $selectedSchoolId]);
            $p = $ps->fetch();
            if ($p === false) {
                $_SESSION['scms_flash_error'] = 'The selected staff member was not found.';
                header('Location: cards.php?school_id=' . $selectedSchoolId);
                exit;
            }
            $personName = trim((string) $p['first_name'] . ' ' . (string) $p['last_name']);
            $personEmail = $p['email'] !== null && $p['email'] !== '' ? $p['email'] : null;
            $personCode = $p['sdms_code'] ?? null;
            $personPhoto = (is_string($p['profile_image_path']) && $p['profile_image_path'] !== '') ? $p['profile_image_path'] : 'assets/images/staff-placeholder.svg';
            $department = $p['department'] ?? null;
            $role = $p['role'] ?? null;
        } elseif ($sourceType === 'student') {
            $studentStmt = $database->prepare(
                'SELECT s.*, c.class_name AS registered_class_name, c.section AS registered_section
                 FROM students s
                 INNER JOIN school_classes c ON c.id = s.class_id AND c.school_id = s.school_id
                 WHERE s.id = :id AND s.school_id = :school_id AND s.status = \'active\' LIMIT 1'
            );
            $studentStmt->execute(['id' => $sourceId, 'school_id' => $selectedSchoolId]);
            $student = $studentStmt->fetch();
            if ($student === false) {
                $_SESSION['scms_flash_error'] = 'The selected student was not found or is not active.';
                header('Location: cards.php?school_id=' . $selectedSchoolId);
                exit;
            }
            $personName = trim((string) $student['first_name'] . ' ' . (string) $student['last_name']);
            $personEmail = $student['email'] !== null && $student['email'] !== '' ? $student['email'] : null;
            $personCode = $student['admission_number'];
            $personPhoto = $student['profile_image_path'] !== '' ? $student['profile_image_path'] : 'assets/images/user-placeholder.svg';
            $department = $student['registered_section'] ?? null;
            $role = trim((string) $student['registered_class_name'] . ($student['registered_section'] ? ' ' . $student['registered_section'] : ''));
            $section = $student['registered_section'] ?? null;
        } else {
            $us = $database->prepare('SELECT u.*, r.name AS role_name FROM users u LEFT JOIN roles r ON r.id = u.role_id WHERE u.id = :id AND u.school_id = :school_id LIMIT 1');
            $us->execute(['id' => $sourceId, 'school_id' => $selectedSchoolId]);
            $u = $us->fetch();
            if ($u === false) {
                $_SESSION['scms_flash_error'] = 'The selected user was not found.';
                header('Location: cards.php?school_id=' . $selectedSchoolId);
                exit;
            }
            $personName = trim((string) $u['first_name'] . ' ' . (string) $u['last_name']);
            $personEmail = $u['email'] !== null && $u['email'] !== '' ? $u['email'] : null;
            $personCode = $u['username'] ?? null;
            $personPhoto = (is_string($u['image_path']) && $u['image_path'] !== '') ? $u['image_path'] : 'assets/images/user-placeholder.svg';
            $role = $u['role_name'] ?? ($u['role'] ?? null);
        }

        $cardNumber = scms_card_generate_number($database, $selectedSchoolId, $cardType, $schoolCode);
        $codeForVerification = $personCode !== '' ? $personCode : $cardNumber;
        $qrPayload = scms_generate_verification_url($codeForVerification);
        if ($qrPayload === '') {
            $qrPayload = $cardNumber;
        }

        $issueDateValue = ($issueDate !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $issueDate)) ? (string) $issueDate : date('Y-m-d');
        $expiryDateValue = ($expiryDate !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $expiryDate)) ? (string) $expiryDate : date('Y-m-d', strtotime('+3 years'));

        try {
            $ins = $database->prepare('INSERT INTO id_cards (school_id, card_number, card_type, source_type, source_id, person_name, person_email, person_code, person_photo, department, role, section, template_id, status, issue_date, expiry_date, qr_payload, generated_by) VALUES (:school_id, :card_number, :card_type, :source_type, :source_id, :person_name, :person_email, :person_code, :person_photo, :department, :role, :section, :template_id, :status, :issue_date, :expiry_date, :qr_payload, :generated_by)');
            $ins->execute([
                'school_id' => $selectedSchoolId,
                'card_number' => $cardNumber,
                'card_type' => $cardType,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'person_name' => $personName,
                'person_email' => $personEmail,
                'person_code' => $personCode,
                'person_photo' => $personPhoto,
                'department' => $department,
                'role' => $role,
                'section' => $section,
                'template_id' => $templateId,
                'status' => 'active',
                'issue_date' => $issueDateValue,
                'expiry_date' => $expiryDateValue,
                'qr_payload' => $qrPayload,
                'generated_by' => $currentUser['id'],
            ]);
            $newCardId = (int) $database->lastInsertId();
            scms_audit_log('card.generate', 'id_card', $newCardId, ['card_number' => $cardNumber, 'card_type' => $cardType, 'school_id' => $selectedSchoolId]);
            $_SESSION['scms_flash_success'] = 'ID card generated successfully (' . $cardNumber . ').';
        } catch (PDOException $e) {
            error_log('SCMS card generate error: ' . $e->getMessage());
            $_SESSION['scms_flash_error'] = 'Failed to generate ID card. Please try again.';
        }
        header('Location: cards.php?school_id=' . $selectedSchoolId);
        exit;
    }

    if ($action === 'update') {
        if (!$canEdit) {
            $_SESSION['scms_flash_error'] = 'You do not have permission to update ID cards.';
            header('Location: cards.php?school_id=' . $selectedSchoolId);
            exit;
        }
        $cardId = filter_var($_POST['card_id'] ?? null, FILTER_VALIDATE_INT);
        $status = $_POST['status'] ?? 'active';
        $templateId = filter_var($_POST['template_id'] ?? null, FILTER_VALIDATE_INT);
        $issueDate = $_POST['issue_date'] ?? null;
        $expiryDate = $_POST['expiry_date'] ?? null;
        if ($cardId === false || $cardId === null) {
            $_SESSION['scms_flash_error'] = 'Invalid card selected.';
            header('Location: cards.php?school_id=' . $selectedSchoolId);
            exit;
        }
        if (!in_array($status, ['active', 'expired', 'revoked'], true)) {
            $status = 'active';
        }
        try {
            $upd = $database->prepare('UPDATE id_cards SET status = :status, template_id = :template_id, issue_date = :issue_date, expiry_date = :expiry_date, updated_at = CURRENT_TIMESTAMP WHERE id = :id AND school_id = :school_id');
            $upd->execute([
                'status' => $status,
                'template_id' => ($templateId !== false && $templateId !== null) ? $templateId : null,
                'issue_date' => ($issueDate !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $issueDate)) ? (string) $issueDate : null,
                'expiry_date' => ($expiryDate !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $expiryDate)) ? (string) $expiryDate : null,
                'id' => $cardId,
                'school_id' => $selectedSchoolId,
            ]);
            scms_audit_log('card.update', 'id_card', $cardId, ['status' => $status, 'school_id' => $selectedSchoolId]);
            $_SESSION['scms_flash_success'] = 'Card updated successfully.';
        } catch (PDOException $e) {
            error_log('SCMS card update error: ' . $e->getMessage());
            $_SESSION['scms_flash_error'] = 'Failed to update card.';
        }
        header('Location: cards.php?school_id=' . $selectedSchoolId);
        exit;
    }

    if ($action === 'delete') {
        if (!$canRevoke) {
            $_SESSION['scms_flash_error'] = 'You do not have permission to revoke/delete ID cards.';
            header('Location: cards.php?school_id=' . $selectedSchoolId);
            exit;
        }
        $cardId = filter_var($_POST['card_id'] ?? null, FILTER_VALIDATE_INT);
        if ($cardId === false || $cardId === null) {
            $_SESSION['scms_flash_error'] = 'Invalid card selected.';
            header('Location: cards.php?school_id=' . $selectedSchoolId);
            exit;
        }
        try {
            $del = $database->prepare('DELETE FROM id_cards WHERE id = :id AND school_id = :school_id');
            $del->execute(['id' => $cardId, 'school_id' => $selectedSchoolId]);
            scms_audit_log('card.delete', 'id_card', $cardId, ['school_id' => $selectedSchoolId]);
            $_SESSION['scms_flash_success'] = 'Card removed successfully.';
        } catch (PDOException $e) {
            error_log('SCMS card delete error: ' . $e->getMessage());
            $_SESSION['scms_flash_error'] = 'Failed to remove card.';
        }
        header('Location: cards.php?school_id=' . $selectedSchoolId);
        exit;
    }

    $_SESSION['scms_flash_error'] = 'Unknown action.';
    header('Location: cards.php?school_id=' . $selectedSchoolId);
    exit;
}

// Load cards
$searchTerm = trim((string) ($_GET['search'] ?? ''));
$filterType = $_GET['type'] ?? '';
$filterStatus = $_GET['status'] ?? '';

$cardsQuery = 'SELECT c.*, t.name AS template_name, t.layout AS template_layout, t.card_type AS template_type
               FROM id_cards c
               LEFT JOIN card_templates t ON t.id = c.template_id
               WHERE c.school_id = :school_id';
$cardsParams = ['school_id' => $selectedSchoolId];

if ($searchTerm !== '') {
    $searchLike = '%' . $searchTerm . '%';
    $cardsQuery .= ' AND (c.person_name LIKE :search_name OR c.card_number LIKE :search_number OR c.person_code LIKE :search_code OR c.person_email LIKE :search_email)';
    $cardsParams['search_name'] = $searchLike;
    $cardsParams['search_number'] = $searchLike;
    $cardsParams['search_code'] = $searchLike;
    $cardsParams['search_email'] = $searchLike;
}
if ($filterType === 'staff' || $filterType === 'student') {
    $cardsQuery .= ' AND c.card_type = :filter_type';
    $cardsParams['filter_type'] = $filterType;
}
if ($filterStatus === 'active' || $filterStatus === 'expired' || $filterStatus === 'revoked') {
    $cardsQuery .= ' AND c.status = :filter_status';
    $cardsParams['filter_status'] = $filterStatus;
}

// Auto-expire stale cards on load
$database->exec("UPDATE id_cards SET status='expired', updated_at=CURRENT_TIMESTAMP WHERE status='active' AND expiry_date IS NOT NULL AND expiry_date < CURDATE()");

$cardsQuery .= ' ORDER BY c.created_at DESC';
$cardsStmt = $database->prepare($cardsQuery);
$cardsStmt->execute($cardsParams);
$cards = $cardsStmt->fetchAll();

// Stats
$stats = ['total' => 0, 'active' => 0, 'staff' => 0, 'student' => 0];
foreach ($cards as $cardRow) {
    $stats['total']++;
    if ($cardRow['status'] === 'active') {
        $stats['active']++;
    }
    if ($cardRow['card_type'] === 'staff') {
        $stats['staff']++;
    }
    if ($cardRow['card_type'] === 'student') {
        $stats['student']++;
    }
}

$academicYear = scms_card_academic_year();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ID Card Management | SCMS</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/dataTables.bootstrap5.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="stylesheet" href="assets/css/staff.css">
    <link rel="stylesheet" href="assets/css/staff_management.css">
    <link rel="stylesheet" href="assets/css/cards.css">
    <link rel="stylesheet" href="assets/css/student-id-card.css">
    <link rel="stylesheet" href="assets/css/student-id-card-id2.css">
    <link rel="stylesheet" href="assets/css/staff-id-card-id3.css">
    <link rel="stylesheet" href="assets/css/card-workspace.css">
</head>
<body class="staff-management-page cards-page">
    <?php include __DIR__ . '/sidebar.php'; ?>
    <div class="page-shell">
        <main class="content cards-content">
            <?php
            $topbarSearch = [
                'id' => 'cards-global-search',
                'action' => 'cards.php',
                'name' => 'search',
                'value' => $searchTerm,
                'label' => 'Search cards',
                'placeholder' => 'Search by name, card number, code...',
                'hidden' => array_filter([
                    'school_id' => $selectedSchoolId,
                    'type' => $filterType !== '' ? $filterType : null,
                    'status' => $filterStatus !== '' ? $filterStatus : null,
                ], static fn ($value): bool => $value !== null),
            ];
            include __DIR__ . '/includes/topbar.php';
            ?>

            <div class="page-header">
                <div>
                    <div class="breadcrumb" aria-label="Breadcrumb">
                        <i class="fa-solid fa-house" aria-hidden="true"></i>
                        <span>/</span>
                        <span>ID Management</span>
                        <span>/</span>
                        <span class="current">ID Cards</span>
                    </div>
                    <h1>ID Card Management</h1>
                    <p>Manage and generate staff and student identification cards with template selection, data binding, and printing.</p>
                </div>
                <?php if ($canGenerate): ?>
                <a class="cta" href="card_generator.php?school_id=<?= (int) $selectedSchoolId ?>">
                    <i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i> Generate ID card
                </a>
                <?php endif; ?>
            </div>

            <?php if ($isSuperAdmin && count($schools) > 1): ?>
            <div class="filter-toolbar" style="margin-bottom:16px;">
                <form method="get" action="cards.php" style="display:flex;gap:12px;flex-wrap:wrap;align-items:center;">
                    <input type="hidden" name="search" value="<?= scms_escape($searchTerm) ?>">
                    <input type="hidden" name="type" value="<?= scms_escape($filterType) ?>">
                    <input type="hidden" name="status" value="<?= scms_escape($filterStatus) ?>">
                    <select class="filter-select" name="school_id" onchange="this.form.submit()">
                        <?php foreach ($schools as $schoolRow): ?>
                        <option value="<?= (int) $schoolRow['id'] ?>" <?= (int) $schoolRow['id'] === $selectedSchoolId ? 'selected' : '' ?>><?= scms_escape($schoolRow['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </form>
            </div>
            <?php endif; ?>

            <div class="summary-grid">
                <div class="summary-card summary-total">
                    <span class="summary-icon"><i class="fa-solid fa-id-card" aria-hidden="true"></i></span>
                    <div class="summary-copy">
                        <span class="summary-label">Total Cards</span>
                        <strong class="summary-value"><?= (int) $stats['total'] ?></strong>
                        <span class="summary-footer"><i class="fa-solid fa-layer-group" aria-hidden="true"></i> All generated cards</span>
                    </div>
                </div>
                <div class="summary-card summary-active">
                    <span class="summary-icon"><i class="fa-solid fa-check-circle" aria-hidden="true"></i></span>
                    <div class="summary-copy">
                        <span class="summary-label">Active Cards</span>
                        <strong class="summary-value"><?= (int) $stats['active'] ?></strong>
                        <span class="summary-footer">Currently valid</span>
                    </div>
                </div>
                <div class="summary-card summary-leave">
                    <span class="summary-icon"><i class="fa-solid fa-users" aria-hidden="true"></i></span>
                    <div class="summary-copy">
                        <span class="summary-label">Staff Cards</span>
                        <strong class="summary-value"><?= (int) $stats['staff'] ?></strong>
                        <span class="summary-footer">Staff identification</span>
                    </div>
                </div>
                <div class="summary-card summary-suspended">
                    <span class="summary-icon"><i class="fa-solid fa-graduation-cap" aria-hidden="true"></i></span>
                    <div class="summary-copy">
                        <span class="summary-label">Student Cards</span>
                        <strong class="summary-value"><?= (int) $stats['student'] ?></strong>
                        <span class="summary-footer">Student identification</span>
                    </div>
                </div>
            </div>

            <?php if ($notice !== ''): ?>
                <div class="notice success" role="status"><?= scms_escape($notice) ?></div>
            <?php endif; ?>
            <?php if ($error !== ''): ?>
                <div class="notice error" role="alert"><?= scms_escape($error) ?></div>
            <?php endif; ?>

            <div class="dashboard-grid">
                <div class="staff-main-column">
                    <form method="get" action="cards.php">
                        <input type="hidden" name="school_id" value="<?= (int) $selectedSchoolId ?>">
                        <div class="filter-toolbar">
                            <label class="filter-search">
                                <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                                <input type="search" name="search" value="<?= scms_escape($searchTerm) ?>" placeholder="Search cards..." aria-label="Search cards">
                            </label>
                            <select class="filter-select" name="type" onchange="this.form.submit()">
                                <option value="">All Types</option>
                                <option value="staff" <?= $filterType === 'staff' ? 'selected' : '' ?>>Staff</option>
                                <option value="student" <?= $filterType === 'student' ? 'selected' : '' ?>>Student</option>
                            </select>
                            <select class="filter-select" name="status" onchange="this.form.submit()">
                                <option value="">All Statuses</option>
                                <option value="active" <?= $filterStatus === 'active' ? 'selected' : '' ?>>Active</option>
                                <option value="expired" <?= $filterStatus === 'expired' ? 'selected' : '' ?>>Expired</option>
                                <option value="revoked" <?= $filterStatus === 'revoked' ? 'selected' : '' ?>>Revoked</option>
                            </select>
                            <button class="quick-action" type="submit" style="border:1px solid var(--sm-border);background:var(--sm-card-bg);border-radius:var(--sm-radius-sm);padding:8px 12px;"><i class="fa-solid fa-filter"></i> Apply</button>
                            <a class="quick-action" href="cards.php?school_id=<?= (int) $selectedSchoolId ?>" style="border:1px solid var(--sm-border);background:var(--sm-card-bg);border-radius:var(--sm-radius-sm);padding:8px 12px;text-decoration:none;color:inherit;"><i class="fa-solid fa-rotate-left"></i> Clear</a>
                        </div>
                    </form>

                    <section class="table-card">
                        <div class="card-header">
                            <h2 class="card-title">ID Cards <span>(<?= count($cards) ?>)</span></h2>
                            <span class="school-label"><i class="fa-solid fa-school" aria-hidden="true"></i> <?= scms_escape($schoolName) ?></span>
                        </div>
                        <div class="table-wrap">
                            <table id="cardsTable" class="table table-hover staff-table" aria-label="ID cards table">
                                <thead>
                                    <tr>
                                        <th>#</th>
                                        <th>Photo</th>
                                        <th>Name</th>
                                        <th>Type</th>
                                        <th>Code/ID</th>
                                        <th>Department/Role</th>
                                        <th>Card Number</th>
                                        <th>Issue / Expiry</th>
                                        <th>Status</th>
                                        <th>Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($cards as $idx => $card): ?>
                                    <?php
                                    $photo = (is_string($card['person_photo']) && $card['person_photo'] !== '') ? $card['person_photo'] : ($card['card_type'] === 'student' ? 'assets/images/user-placeholder.svg' : 'assets/images/staff-placeholder.svg');
                                    $deptRole = $card['department'] ? $card['department'] : ($card['role'] ? ucfirst(str_replace('_', ' ', $card['role'])) : '-');
                                    $renderedCard = '';
                                    if (is_string($card['template_layout'] ?? null) && $card['template_layout'] !== '') {
                                        $renderedCard = scms_card_service_render_html(
                                            $card,
                                            $schoolName,
                                            $schoolCode,
                                            $academicYear,
                                            $selectedSchool
                                        );
                                    }
                                    ?>
                                    <tr>
                                        <td class="row-number"><?= $idx + 1 ?></td>
                                        <td><img class="staff-photo" src="<?= scms_escape($photo) ?>" alt="" onerror="this.onerror=null;this.src='assets/images/staff-placeholder.svg';"></td>
                                        <td class="name-cell">
                                            <strong><?= scms_escape($card['person_name']) ?></strong>
                                            <small><?= scms_escape($card['person_email'] ?? '-') ?></small>
                                        </td>
                                        <td><span class="role-badge role-<?= scms_escape($card['card_type']) ?>"><?= ucfirst($card['card_type']) ?></span></td>
                                        <td><?= scms_escape($card['person_code'] ?? '-') ?></td>
                                        <td><?= scms_escape($deptRole) ?></td>
                                        <td><strong><?= scms_escape($card['card_number']) ?></strong></td>
                                        <td>
                                            <div style="font-size:0.8rem;">
                                                <div><strong>Issued:</strong> <?= $card['issue_date'] ? scms_escape($card['issue_date']) : '-' ?></div>
                                                <div><strong>Expires:</strong> <?= $card['expiry_date'] ? scms_escape($card['expiry_date']) : '-' ?></div>
                                            </div>
                                        </td>
                                        <td><span class="pill <?= scms_escape($card['status']) ?>"><?= ucfirst($card['status']) ?></span></td>
                                        <td>
                                            <div class="row-actions">
                                                <button class="action-button" type="button" data-print-card='<?= json_encode(['card' => $card, 'rendered_html' => $renderedCard, 'school_name' => $schoolName, 'school_code' => $schoolCode, 'academic_year' => $academicYear], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>' title="Print/View Card"><i class="fa-solid fa-print" aria-hidden="true"></i></button>
                                                <?php if ($canEdit): ?>
                                                <button class="action-button" type="button" data-edit-card='<?= json_encode($card, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>' title="Edit Card"><i class="fa-solid fa-pen" aria-hidden="true"></i></button>
                                                <?php endif; ?>
                                                <?php if ($canRevoke): ?>
                                                <form method="post" action="cards.php?school_id=<?= (int) $selectedSchoolId ?>" onsubmit="return confirm('Remove this ID card? This action cannot be undone.');">
                                                    <input type="hidden" name="csrf_token" value="<?= scms_escape($csrfToken) ?>">
                                                    <input type="hidden" name="action" value="delete">
                                                    <input type="hidden" name="card_id" value="<?= (int) $card['id'] ?>">
                                                    <button class="action-button action-delete" type="submit" title="Delete Card"><i class="fa-solid fa-trash-can" aria-hidden="true"></i></button>
                                                </form>
                                                <?php endif; ?>
                                            </div>
                                        </td>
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
                        <?php if ($canGenerate): ?>
                        <button class="quick-action primary-action" type="button" data-open-modal="generate-card-modal" onclick="var m=document.getElementById('generate-card-modal'); if(m){m.classList.add('is-open');document.body.classList.add('modal-open');}">
                            <i class="fa-solid fa-plus" aria-hidden="true"></i> Generate ID Card
                        </button>
                        <?php endif; ?>
                        <button class="quick-action" type="button" onclick="window.print()"><i class="fa-solid fa-print" aria-hidden="true"></i> Print Page</button>
                        <a class="quick-action" href="cards.php?school_id=<?= (int) $selectedSchoolId ?>"><i class="fa-solid fa-rotate-left" aria-hidden="true"></i> Refresh</a>
                    </section>
                    <section class="side-card department-card">
                        <h2 class="side-card-title">Card Templates</h2>
                        <ul class="department-list">
                            <?php foreach ($templates as $tmpl): ?>
                            <li>
                                <span class="department-icon department-icon-<?= $tmpl['card_type'] === 'staff' ? 0 : 1 ?>"><i class="fa-solid <?= $tmpl['card_type'] === 'staff' ? 'fa-id-badge' : 'fa-id-card' ?>" aria-hidden="true"></i></span>
                                <span class="department-name"><?= scms_escape($tmpl['name']) ?></span>
                                <strong><?= ucfirst($tmpl['card_type']) ?></strong>
                            </li>
                            <?php endforeach; ?>
                            <?php if (count($templates) === 0): ?>
                            <li class="empty-state">No templates configured.</li>
                            <?php endif; ?>
                        </ul>
                    </section>
                </aside>
            </div>
        </main>
    </div>

    <!-- Generate Card Modal -->
    <div class="modal-overlay" id="generate-card-modal">
        <div class="modal" style="max-width:720px;">
            <div class="modal-header">
                <?php if ($canGenerate): ?>
                <a class="cta" href="card_generator.php?school_id=<?= (int) $selectedSchoolId ?>">
                    <i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i> Generate ID card
                </a>
                <?php endif; ?>
                <button class="modal-close" type="button" data-close-modal>&times;</button>
            </div>
            <form method="post" action="cards.php?school_id=<?= (int) $selectedSchoolId ?>">
                <input type="hidden" name="csrf_token" value="<?= scms_escape($csrfToken) ?>">
                <input type="hidden" name="action" value="generate">
                <div class="modal-body">
                    <div class="form-grid">
                        <div class="field">
                            <label for="gen_card_type">Card Type</label>
                            <select id="gen_card_type" name="card_type" required>
                                <option value="">Select type</option>
                                <option value="staff">Staff</option>
                                <option value="student">Student</option>
                            </select>
                        </div>
                        <div class="field">
                            <label for="gen_template">Template</label>
                            <select id="gen_template" name="template_id" required>
                                <option value="">Select template</option>
                                <?php foreach ($templates as $tmpl): ?>
                                <option value="<?= (int) $tmpl['id'] ?>" data-type="<?= scms_escape($tmpl['card_type']) ?>"><?= scms_escape($tmpl['name']) ?> (<?= ucfirst($tmpl['card_type']) ?>)</option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="field">
                            <label for="gen_source_type">Bind From</label>
                            <select id="gen_source_type" name="source_type" required>
                                <option value="">Select source</option>
                                <option value="staff">Staff Member</option>
                                <option value="student">Student Record</option>
                                <option value="user">User</option>
                            </select>
                        </div>
                        <div class="field">
                            <label for="gen_source">Person</label>
                            <select id="gen_source" name="source_id" required>
                                <option value="">Select person</option>
                            </select>
                        </div>
                        <div class="field">
                            <label for="gen_issue_date">Issue Date</label>
                            <input id="gen_issue_date" type="date" name="issue_date" value="<?= date('Y-m-d') ?>">
                        </div>
                        <div class="field">
                            <label for="gen_expiry_date">Expiry Date</label>
                            <input id="gen_expiry_date" type="date" name="expiry_date" value="<?= date('Y-m-d', strtotime('+3 years')) ?>">
                        </div>
                    </div>
                    <div class="notice" style="margin-top:12px;background:var(--sm-primary-light);color:var(--sm-primary);border:1px solid rgba(37,99,235,0.2);">
                        <i class="fa-solid fa-info-circle"></i> Bind staff and student cards to their school records, or bind an existing user account. Template selection applies the chosen layout.
                    </div>
                </div>
                <div class="modal-footer">
                    <button class="btn btn-secondary" type="button" data-close-modal>Cancel</button>
                    <button class="btn btn-primary" type="submit"><i class="fa-solid fa-check"></i> Generate Card</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Edit Card Modal -->
    <div class="modal-overlay" id="edit-card-modal">
        <div class="modal" style="max-width:560px;">
            <div class="modal-header">
                <h2 class="modal-title"><i class="fa-solid fa-pen" style="color:var(--sm-primary);margin-right:8px;"></i> Edit ID Card</h2>
                <button class="modal-close" type="button" data-close-modal>&times;</button>
            </div>
            <form method="post" action="cards.php?school_id=<?= (int) $selectedSchoolId ?>">
                <input type="hidden" name="csrf_token" value="<?= scms_escape($csrfToken) ?>">
                <input type="hidden" name="action" value="update">
                <input type="hidden" name="card_id" id="edit_card_id">
                <div class="modal-body">
                    <div class="form-grid">
                        <div class="field">
                            <label for="edit_status">Status</label>
                            <select id="edit_status" name="status">
                                <option value="active">Active</option>
                                <option value="expired">Expired</option>
                                <option value="revoked">Revoked</option>
                            </select>
                        </div>
                        <div class="field">
                            <label for="edit_template">Template</label>
                            <select id="edit_template" name="template_id">
                                <option value="">None</option>
                                <?php foreach ($templates as $tmpl): ?>
                                <option value="<?= (int) $tmpl['id'] ?>"><?= scms_escape($tmpl['name']) ?> (<?= ucfirst($tmpl['card_type']) ?>)</option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="field">
                            <label for="edit_issue">Issue Date</label>
                            <input id="edit_issue" type="date" name="issue_date">
                        </div>
                        <div class="field">
                            <label for="edit_expiry">Expiry Date</label>
                            <input id="edit_expiry" type="date" name="expiry_date">
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button class="btn btn-secondary" type="button" data-close-modal>Cancel</button>
                    <button class="btn btn-primary" type="submit"><i class="fa-solid fa-save"></i> Save Changes</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Print Card Modal -->
    <div class="modal-overlay" id="print-card-modal">
        <div class="modal" style="max-width:420px;">
            <div class="modal-header">
                <h2 class="modal-title"><i class="fa-solid fa-print" style="color:var(--sm-primary);margin-right:8px;"></i> Card Preview / Print</h2>
                <button class="modal-close" type="button" data-close-modal>&times;</button>
            </div>
            <div class="modal-body">
                <div id="card-print-area" class="scms-card-print-wrapper"></div>
            </div>
            <div class="modal-footer">
                <button class="btn btn-secondary" type="button" data-close-modal>Close</button>
                <button class="btn btn-primary" type="button" onclick="window.print()"><i class="fa-solid fa-print"></i> Print Card</button>
            </div>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/qrcodejs@1.0.0/qrcode.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.8/js/dataTables.bootstrap5.min.js"></script>
    <script src="assets/js/cards.js"></script>
    <script>
    window.SCMS_CARD_DATA = {
        staff: <?php echo json_encode(array_map(static function($s){ return ['id'=>$s['id'],'name'=>trim($s['first_name'].' '.$s['last_name']),'code'=>$s['sdms_code'],'dept'=>$s['department'],'role'=>$s['role'],'email'=>$s['email']]; }, $staffList), JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP); ?>,
        students: <?php echo json_encode(array_map(static function($s){ return ['id'=>$s['id'],'name'=>trim($s['first_name'].' '.$s['last_name']),'code'=>$s['admission_number'],'class'=>$s['class_name'],'section'=>$s['section'],'email'=>$s['email']]; }, $studentList), JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP); ?>,
        users: <?php echo json_encode(array_map(static function($u){ return ['id'=>$u['id'],'name'=>trim($u['first_name'].' '.$u['last_name']),'code'=>$u['username'],'email'=>$u['email'],'role'=>$u['role_name']??$u['role']??'student']; }, $userList), JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP); ?>,
        schoolName: <?= json_encode($schoolName, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP) ?>,
        schoolCode: <?= json_encode($schoolCode, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP) ?>,
        academicYear: <?= json_encode($academicYear, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP) ?>
    };
    </script>
    <script>
    (function () {
      var cardTypeSel = document.getElementById('gen_card_type');
      var templateSel = document.getElementById('gen_template');
      if (!cardTypeSel || !templateSel) return;
      function filterTemplates() {
        var type = cardTypeSel.value;
        Array.prototype.forEach.call(templateSel.options, function (option) {
          if (option.value === '') return;
          option.hidden = option.dataset.type !== type;
        });
        var visible = Array.prototype.filter.call(templateSel.options, function (o) { return o.value !== '' && !o.hidden; });
        if (visible.length) {
          templateSel.value = visible[0].value;
          templateSel.disabled = false;
        } else {
          templateSel.value = '';
          templateSel.disabled = true;
        }
      }
      cardTypeSel.addEventListener('change', filterTemplates);
      filterTemplates();
    })();
    </script>
</body>
</html>
