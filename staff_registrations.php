<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/includes/school_branding.php';
require_once __DIR__ . '/includes/user_profile.php';

scms_start_session();
$user = scms_require_auth();
$isSuperAdmin = ($user['role'] === 'super_admin');

if (!$isSuperAdmin && !scms_has_permission('staff.view')) {
    http_response_code(403);
    exit('You do not have permission to access staff registrations.');
}

$canCreateStaff = $isSuperAdmin || scms_has_permission('staff.create');
$canEditStaff   = $isSuperAdmin || scms_has_permission('staff.edit');

$database = scms_database();
$csrfToken = scms_csrf_token();
$notice = (string) ($_SESSION['flash_notice'] ?? '');
$error  = (string) ($_SESSION['flash_error'] ?? '');
unset($_SESSION['flash_notice'], $_SESSION['flash_error']);

// Resolve Schools
$schoolsStmt = $database->query('SELECT id, name FROM schools WHERE status = "active" ORDER BY name ASC');
$schools = $schoolsStmt->fetchAll();

$tenantSchoolId = scms_current_tenant();
$selectedSchoolId = null;

if ($isSuperAdmin) {
    $requestedSchoolId = filter_var($_GET['school_id'] ?? $_POST['school_id'] ?? null, FILTER_VALIDATE_INT);
    if ($requestedSchoolId !== false && $requestedSchoolId !== null && $requestedSchoolId > 0) {
        $selectedSchoolId = (int) $requestedSchoolId;
    }
} else {
    $selectedSchoolId = $tenantSchoolId;
}

// -------------------------------------------------------------
// POST Workflow Actions (Single & Batch)
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = $_POST['csrf_token'] ?? '';
    if (!scms_csrf_is_valid($submittedToken)) {
        $error = 'Invalid security token. Please refresh and try again.';
    } else {
        $postAction = trim((string) ($_POST['action'] ?? ''));

        // 1. Batch Approve
        if ($postAction === 'batch_approve') {
            if (!$canCreateStaff) {
                $error = 'You do not have permission to approve registrations.';
            } else {
                $rawIds = $_POST['registration_ids'] ?? [];
                $validIds = [];
                if (is_array($rawIds)) {
                    foreach ($rawIds as $rid) {
                        $idInt = filter_var($rid, FILTER_VALIDATE_INT);
                        if ($idInt !== false && $idInt > 0) {
                            $validIds[] = (int) $idInt;
                        }
                    }
                }

                if ($validIds === []) {
                    $error = 'Please select at least one pending registration to approve.';
                } else {
                    $approvedCount = 0;
                    $todayStr = (new DateTimeImmutable('today'))->format('Y-m-d');

                    foreach ($validIds as $regId) {
                        try {
                            $fetchSql = 'SELECT * FROM staff_registrations WHERE id = :id AND status = "pending"';
                            if (!$isSuperAdmin) {
                                $fetchSql .= ' AND school_id = :school_id';
                            }
                            $fStmt = $database->prepare($fetchSql);
                            $fParams = ['id' => $regId];
                            if (!$isSuperAdmin) {
                                $fParams['school_id'] = $selectedSchoolId;
                            }
                            $fStmt->execute($fParams);
                            $reg = $fStmt->fetch();

                            if ($reg === false) {
                                continue;
                            }

                            $database->beginTransaction();

                            // Prepare photo path
                            $photoPath = $reg['profile_image_path'];
                            if (str_starts_with($photoPath, 'uploads/staff-registrations/profiles/')) {
                                $targetDir = __DIR__ . '/uploads/staff-profiles';
                                if (!is_dir($targetDir)) {
                                    @mkdir($targetDir, 0755, true);
                                }
                                $destPath = 'uploads/staff-profiles/' . basename($photoPath);
                                if (file_exists(__DIR__ . '/' . $photoPath)) {
                                    @copy(__DIR__ . '/' . $photoPath, __DIR__ . '/' . $destPath);
                                    $photoPath = $destPath;
                                }
                            }

                            // Determine Employee Code
                            $empCode = !empty($reg['sdms_code']) ? strtoupper(trim((string)$reg['sdms_code'])) : 'EMP-' . $reg['school_id'] . '-' . str_pad((string)$reg['id'], 4, '0', STR_PAD_LEFT);

                            // Insert into staff_members
                            $hireDateVal = ($reg['hire_date'] > $todayStr) ? $todayStr : $reg['hire_date'];
                            $staffStmt = $database->prepare(
                                'INSERT INTO staff_members (
                                    school_id, user_id, first_name, last_name, profile_image_path,
                                    sdms_code, email, phone, department, role, employment_type,
                                    gender, status, hire_date
                                ) VALUES (
                                    :school_id, NULL, :first_name, :last_name, :profile_image_path,
                                    :sdms_code, :email, :phone, :department, :role, :employment_type,
                                    :gender, "active", :hire_date
                                )'
                            );
                            $staffStmt->execute([
                                'school_id' => $reg['school_id'],
                                'first_name' => $reg['first_name'],
                                'last_name' => $reg['last_name'],
                                'profile_image_path' => $photoPath,
                                'sdms_code' => $empCode,
                                'email' => $reg['email'],
                                'phone' => $reg['phone'],
                                'department' => $reg['department'],
                                'role' => $reg['role'],
                                'employment_type' => $reg['employment_type'],
                                'gender' => $reg['gender'],
                                'hire_date' => $hireDateVal,
                            ]);

                            // Policy enforcement: Automatically remove any login credentials so staff cannot access system dashboard
                            $delUserStmt = $database->prepare('DELETE FROM users WHERE email = :email AND school_id = :school_id');
                            $delUserStmt->execute(['email' => $reg['email'], 'school_id' => $reg['school_id']]);

                            // Update staff_registrations status
                            $upStmt = $database->prepare(
                                'UPDATE staff_registrations SET status = "approved", reviewed_by = :reviewer, reviewed_at = NOW() WHERE id = :id'
                            );
                            $upStmt->execute([
                                'reviewer' => $user['id'],
                                'id' => $regId,
                            ]);

                            // Log in staff_registration_logs
                            $logStmt = $database->prepare(
                                'INSERT INTO staff_registration_logs (registration_id, action, performed_by, comment)
                                 VALUES (:reg_id, "approved", :user_id, "Batch approved by administrator")'
                            );
                            $logStmt->execute([
                                'reg_id' => $regId,
                                'user_id' => $user['id'],
                            ]);

                            $database->commit();
                            $approvedCount++;
                        } catch (Throwable $t) {
                            if ($database->inTransaction()) {
                                $database->rollBack();
                            }
                            error_log('Batch approve error for ID ' . $regId . ': ' . $t->getMessage());
                        }
                    }

                    if ($approvedCount > 0) {
                        $notice = "Successfully approved and onboarded {$approvedCount} staff member(s).";
                    } else {
                        $error = 'No eligible pending registrations could be approved.';
                    }
                }
            }
        }

        // 2. Batch Reject
        elseif ($postAction === 'batch_reject') {
            if (!$canCreateStaff && !$canEditStaff) {
                $error = 'You do not have permission to reject registrations.';
            } else {
                $rawIds = $_POST['registration_ids'] ?? [];
                $batchReason = trim((string) ($_POST['batch_rejection_reason'] ?? 'Rejected by administrator'));
                $validIds = [];
                if (is_array($rawIds)) {
                    foreach ($rawIds as $rid) {
                        $idInt = filter_var($rid, FILTER_VALIDATE_INT);
                        if ($idInt !== false && $idInt > 0) {
                            $validIds[] = (int) $idInt;
                        }
                    }
                }

                if ($validIds === []) {
                    $error = 'Please select at least one pending registration to reject.';
                } else {
                    $rejectedCount = 0;
                    foreach ($validIds as $regId) {
                        try {
                            $upSql = 'UPDATE staff_registrations SET status = "rejected", admin_notes = :notes, reviewed_by = :reviewer, reviewed_at = NOW() WHERE id = :id AND status IN ("pending", "action_required")';
                            if (!$isSuperAdmin) {
                                $upSql .= ' AND school_id = :school_id';
                            }
                            $upStmt = $database->prepare($upSql);
                            $upParams = [
                                'notes' => $batchReason,
                                'reviewer' => $user['id'],
                                'id' => $regId,
                            ];
                            if (!$isSuperAdmin) {
                                $upParams['school_id'] = $selectedSchoolId;
                            }
                            $upStmt->execute($upParams);

                            if ($upStmt->rowCount() > 0) {
                                $logStmt = $database->prepare(
                                    'INSERT INTO staff_registration_logs (registration_id, action, performed_by, comment)
                                     VALUES (:reg_id, "rejected", :user_id, :comment)'
                                );
                                $logStmt->execute([
                                    'reg_id' => $regId,
                                    'user_id' => $user['id'],
                                    'comment' => $batchReason,
                                ]);
                                $rejectedCount++;
                            }
                        } catch (Throwable $t) {
                            error_log('Batch reject error for ID ' . $regId . ': ' . $t->getMessage());
                        }
                    }
                    if ($rejectedCount > 0) {
                        $notice = "Successfully rejected {$rejectedCount} registration request(s).";
                    } else {
                        $error = 'No eligible registrations were rejected.';
                    }
                }
            }
        }

        // 3. Quick Approve
        elseif ($postAction === 'quick_approve') {
            if (!$canCreateStaff) {
                $error = 'You do not have permission to approve registrations.';
            } else {
                $regId = filter_var($_POST['registration_id'] ?? null, FILTER_VALIDATE_INT);
                $employeeCodeInput = trim((string) ($_POST['employee_code'] ?? ''));

                if ($regId === false || $regId < 1) {
                    $error = 'Invalid registration record specified.';
                } else {
                    try {
                        $database->beginTransaction();
                        $qStmt = $database->prepare('SELECT * FROM staff_registrations WHERE id = :id AND status = "pending"' . (!$isSuperAdmin ? ' AND school_id = :school_id' : '') . ' LIMIT 1');
                        $qParams = ['id' => $regId];
                        if (!$isSuperAdmin) {
                            $qParams['school_id'] = $selectedSchoolId;
                        }
                        $qStmt->execute($qParams);
                        $reg = $qStmt->fetch();

                        if ($reg === false) {
                            $error = 'Registration record not found or already processed.';
                            $database->rollBack();
                        } else {
                            $photoPath = $reg['profile_image_path'];
                            if (str_starts_with($photoPath, 'uploads/staff-registrations/profiles/')) {
                                $targetDir = __DIR__ . '/uploads/staff-profiles';
                                if (!is_dir($targetDir)) {
                                    @mkdir($targetDir, 0755, true);
                                }
                                $destPath = 'uploads/staff-profiles/' . basename($photoPath);
                                if (file_exists(__DIR__ . '/' . $photoPath)) {
                                    @copy(__DIR__ . '/' . $photoPath, __DIR__ . '/' . $destPath);
                                    $photoPath = $destPath;
                                }
                            }

                            $finalCode = ($employeeCodeInput !== '')
                                ? strtoupper($employeeCodeInput)
                                : (!empty($reg['sdms_code']) ? strtoupper(trim((string)$reg['sdms_code'])) : 'EMP-' . $reg['school_id'] . '-' . str_pad((string)$reg['id'], 4, '0', STR_PAD_LEFT));

                            $todayStr = (new DateTimeImmutable('today'))->format('Y-m-d');
                            $hireDateVal = ($reg['hire_date'] > $todayStr) ? $todayStr : $reg['hire_date'];

                            $staffStmt = $database->prepare(
                                'INSERT INTO staff_members (
                                    school_id, user_id, first_name, last_name, profile_image_path,
                                    sdms_code, email, phone, department, role, employment_type,
                                    gender, status, hire_date
                                ) VALUES (
                                    :school_id, NULL, :first_name, :last_name, :profile_image_path,
                                    :sdms_code, :email, :phone, :department, :role, :employment_type,
                                    :gender, "active", :hire_date
                                )'
                            );
                            $staffStmt->execute([
                                'school_id' => $reg['school_id'],
                                'first_name' => $reg['first_name'],
                                'last_name' => $reg['last_name'],
                                'profile_image_path' => $photoPath,
                                'sdms_code' => $finalCode,
                                'email' => $reg['email'],
                                'phone' => $reg['phone'],
                                'department' => $reg['department'],
                                'role' => $reg['role'],
                                'employment_type' => $reg['employment_type'],
                                'gender' => $reg['gender'],
                                'hire_date' => $hireDateVal,
                            ]);

                            // Policy enforcement: Automatically remove any login credentials so staff cannot access system dashboard
                            $delUserStmt = $database->prepare('DELETE FROM users WHERE email = :email AND school_id = :school_id');
                            $delUserStmt->execute(['email' => $reg['email'], 'school_id' => $reg['school_id']]);

                            $upStmt = $database->prepare('UPDATE staff_registrations SET status = "approved", reviewed_by = :reviewer, reviewed_at = NOW() WHERE id = :id');
                            $upStmt->execute(['reviewer' => $user['id'], 'id' => $regId]);

                            $logStmt = $database->prepare('INSERT INTO staff_registration_logs (registration_id, action, performed_by, comment) VALUES (:reg_id, "approved", :user_id, "Approved via quick action")');
                            $logStmt->execute(['reg_id' => $regId, 'user_id' => $user['id']]);

                            $database->commit();
                            $notice = 'Staff registration approved and onboarded successfully.';
                        }
                    } catch (Throwable $t) {
                        if ($database->inTransaction()) {
                            $database->rollBack();
                        }
                        $error = 'Approval failed: ' . $t->getMessage();
                    }
                }
            }
        }

        // 4. Quick Reject
        elseif ($postAction === 'quick_reject') {
            if (!$canCreateStaff && !$canEditStaff) {
                $error = 'You do not have permission to reject registrations.';
            } else {
                $regId = filter_var($_POST['registration_id'] ?? null, FILTER_VALIDATE_INT);
                $reason = trim((string) ($_POST['rejection_reason'] ?? 'Application rejected by administration'));

                if ($regId === false || $regId < 1) {
                    $error = 'Invalid registration record.';
                } else {
                    try {
                        $upSql = 'UPDATE staff_registrations SET status = "rejected", admin_notes = :notes, reviewed_by = :reviewer, reviewed_at = NOW() WHERE id = :id' . (!$isSuperAdmin ? ' AND school_id = :school_id' : '');
                        $upParams = ['notes' => $reason, 'reviewer' => $user['id'], 'id' => $regId];
                        if (!$isSuperAdmin) {
                            $upParams['school_id'] = $selectedSchoolId;
                        }
                        $stmt = $database->prepare($upSql);
                        $stmt->execute($upParams);

                        if ($stmt->rowCount() > 0) {
                            $logStmt = $database->prepare('INSERT INTO staff_registration_logs (registration_id, action, performed_by, comment) VALUES (:reg_id, "rejected", :user_id, :comment)');
                            $logStmt->execute(['reg_id' => $regId, 'user_id' => $user['id'], 'comment' => $reason]);
                            $notice = 'Registration has been rejected.';
                        } else {
                            $error = 'Could not update registration record.';
                        }
                    } catch (Throwable $t) {
                        $error = 'Error rejecting registration: ' . $t->getMessage();
                    }
                }
            }
        }
    }
}

// -------------------------------------------------------------
// Filters & Search Parameters
// -------------------------------------------------------------
$statusFilter = strtolower(trim((string) ($_GET['status'] ?? 'pending')));
if (!in_array($statusFilter, ['all', 'pending', 'action_required', 'approved', 'rejected'], true)) {
    $statusFilter = 'pending';
}

$roleFilter = trim((string) ($_GET['role'] ?? ''));
$employmentTypeFilter = trim((string) ($_GET['employment_type'] ?? ''));
$searchTerm = trim((string) ($_GET['search'] ?? ''));

// -------------------------------------------------------------
// Query Statistics / KPI Counts
// -------------------------------------------------------------
$kpiParams = [];
$kpiWhere = ' WHERE 1=1';
if ($selectedSchoolId !== null) {
    $kpiWhere .= ' AND school_id = :kpi_school_id';
    $kpiParams['kpi_school_id'] = $selectedSchoolId;
}

$kpiStmt = $database->prepare(
    "SELECT
        COUNT(CASE WHEN status = 'pending' THEN 1 END) AS pending_count,
        COUNT(CASE WHEN status = 'action_required' THEN 1 END) AS action_count,
        COUNT(CASE WHEN status = 'approved' THEN 1 END) AS approved_count,
        COUNT(CASE WHEN status = 'rejected' THEN 1 END) AS rejected_count,
        COUNT(*) AS total_count
     FROM staff_registrations" . $kpiWhere
);
$kpiStmt->execute($kpiParams);
$kpis = $kpiStmt->fetch() ?: [
    'pending_count' => 0,
    'action_count' => 0,
    'approved_count' => 0,
    'rejected_count' => 0,
    'total_count' => 0,
];

// -------------------------------------------------------------
// Build Main Query
// -------------------------------------------------------------
$whereClauses = ['1=1'];
$queryParams = [];

if ($selectedSchoolId !== null) {
    $whereClauses[] = 'r.school_id = :school_id';
    $queryParams['school_id'] = $selectedSchoolId;
}

if ($statusFilter !== 'all') {
    $whereClauses[] = 'r.status = :status';
    $queryParams['status'] = $statusFilter;
}

if ($roleFilter !== '') {
    $whereClauses[] = 'r.role = :role';
    $queryParams['role'] = $roleFilter;
}

if ($employmentTypeFilter !== '') {
    $whereClauses[] = 'r.employment_type = :employment_type';
    $queryParams['employment_type'] = $employmentTypeFilter;
}

if ($searchTerm !== '') {
    $whereClauses[] = '(
        r.first_name LIKE :term_fn
        OR r.middle_name LIKE :term_mn
        OR r.last_name LIKE :term_ln
        OR CONCAT(r.first_name, " ", r.last_name) LIKE :term_full
        OR r.email LIKE :term_em
        OR r.phone LIKE :term_ph
        OR r.sdms_code LIKE :term_sdms
        OR r.department LIKE :term_dept
    )';
    $likeTerm = '%' . $searchTerm . '%';
    $queryParams['term_fn']   = $likeTerm;
    $queryParams['term_mn']   = $likeTerm;
    $queryParams['term_ln']   = $likeTerm;
    $queryParams['term_full'] = $likeTerm;
    $queryParams['term_em']   = $likeTerm;
    $queryParams['term_ph']   = $likeTerm;
    $queryParams['term_sdms'] = $likeTerm;
    $queryParams['term_dept'] = $likeTerm;
}

$whereSql = implode(' AND ', $whereClauses);

// -------------------------------------------------------------
// CSV Export Handler
// -------------------------------------------------------------
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $exportSql = "SELECT r.*, s.name AS school_name,
                         (SELECT COUNT(*) FROM staff_registration_documents d WHERE d.registration_id = r.id) AS doc_count
                  FROM staff_registrations r
                  INNER JOIN schools s ON s.id = r.school_id
                  WHERE {$whereSql}
                  ORDER BY r.created_at DESC";
    $expStmt = $database->prepare($exportSql);
    $expStmt->execute($queryParams);
    $exportRows = $expStmt->fetchAll();

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="staff_registrations_' . date('Y-m-d_His') . '.csv"');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');

    $out = fopen('php://output', 'wb');
    if ($out !== false) {
        fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM
        fputcsv($out, [
            'ID', 'School', 'Full Name', 'Email', 'Phone', 'Role',
            'Department', 'Employment Type', 'SDMS Code', 'Hire Date',
            'Status', 'Document Count', 'Submission Date', 'Reviewed At', 'Admin Notes'
        ]);

        foreach ($exportRows as $row) {
            $fullName = trim($row['first_name'] . ' ' . ($row['middle_name'] ? $row['middle_name'] . ' ' : '') . $row['last_name']);
            fputcsv($out, [
                $row['id'],
                $row['school_name'],
                $fullName,
                $row['email'],
                $row['phone'],
                ucwords(str_replace('_', ' ', (string)$row['role'])),
                $row['department'],
                ucwords(str_replace('_', ' ', (string)$row['employment_type'])),
                $row['sdms_code'] ?: '-',
                $row['hire_date'],
                strtoupper((string)$row['status']),
                $row['doc_count'],
                $row['created_at'],
                $row['reviewed_at'] ?: '-',
                $row['admin_notes'] ?: '-'
            ]);
        }
        fclose($out);
    }
    exit;
}

// -------------------------------------------------------------
// Fetch Records for Display
// -------------------------------------------------------------
$listSql = "SELECT r.*, s.name AS school_name,
                   (SELECT COUNT(*) FROM staff_registration_documents d WHERE d.registration_id = r.id) AS doc_count
            FROM staff_registrations r
            INNER JOIN schools s ON s.id = r.school_id
            WHERE {$whereSql}
            ORDER BY r.created_at DESC";
$listStmt = $database->prepare($listSql);
$listStmt->execute($queryParams);
$registrations = $listStmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Staff Registration Approvals &amp; Review | SCMS</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/dataTables.bootstrap5.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="stylesheet" href="assets/css/theme.css">
    <link rel="stylesheet" href="assets/css/sidebar.css">
    <link rel="stylesheet" href="assets/css/staff_registrations.css">
</head>
<body>
    <?php include __DIR__ . '/sidebar.php'; ?>

    <div class="page-shell">
        <main class="content">
            <?php
            $topbarSearch = [
                'id' => 'reg-topbar-search',
                'name' => 'search',
                'value' => $searchTerm,
                'placeholder' => 'Search staff registrations...',
                'label' => 'Search Registrations',
            ];
            include __DIR__ . '/includes/topbar.php';
            ?>

            <div class="reg-module-container">
                <!-- Page Header -->
                <div class="reg-page-header">
                    <div class="reg-page-title-wrap">
                        <div class="breadcrumb" style="font-size:0.85rem;color:var(--text-muted);display:flex;align-items:center;gap:0.4rem;margin-bottom:0.25rem;">
                            <a href="dashboard.php" style="color:inherit;text-decoration:none;"><i class="fa-solid fa-house"></i></a>
                            <span>/</span>
                            <a href="staff_management.php" style="color:inherit;text-decoration:none;">Staff</a>
                            <span>/</span>
                            <span style="color:var(--text-main);font-weight:600;">Pending Approvals</span>
                        </div>
                        <h1>
                            <i class="fa-solid fa-user-clock" style="color:var(--primary,#2563eb);"></i>
                            Staff Pending registrations
                        </h1>
                        <p>Review, verify applicant credentials, request changes, and onboard prospective school staff.</p>
                    </div>

                    <div class="reg-header-actions">
                        <?php if ($isSuperAdmin): ?>
                            <form method="get" action="staff_registrations.php" class="d-inline-flex align-items-center">
                                <input type="hidden" name="status" value="<?= scms_escape($statusFilter) ?>">
                                <select name="school_id" class="form-select form-select-sm" onchange="this.form.submit()" style="min-width:210px;">
                                    <option value="">All Schools (Platform-wide)</option>
                                    <?php foreach ($schools as $sch): ?>
                                        <option value="<?= (int) $sch['id'] ?>" <?= $selectedSchoolId === (int) $sch['id'] ? 'selected' : '' ?>>
                                            <?= scms_escape($sch['name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </form>
                        <?php endif; ?>

                        <?php
                        $exportQuery = $_GET;
                        $exportQuery['export'] = 'csv';
                        $exportUrl = 'staff_registrations.php?' . http_build_query($exportQuery);
                        ?>
                        <a href="<?= scms_escape($exportUrl) ?>" class="btn btn-outline-secondary btn-sm" title="Download filtered registrations as CSV">
                            <i class="fa-solid fa-file-csv me-1"></i> Export CSV
                        </a>
                        <a href="register_staff.php" target="_blank" class="btn btn-primary btn-sm" title="Open Public Staff Registration Page">
                            <i class="fa-solid fa-arrow-up-right-from-square me-1"></i> Public Portal
                        </a>
                    </div>
                </div>

                <!-- Alert Messages -->
                <?php if ($notice !== ''): ?>
                    <div class="alert alert-success alert-dismissible fade show" role="alert">
                        <i class="fa-solid fa-circle-check me-2"></i> <?= scms_escape($notice) ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                <?php endif; ?>
                <?php if ($error !== ''): ?>
                    <div class="alert alert-danger alert-dismissible fade show" role="alert">
                        <i class="fa-solid fa-triangle-exclamation me-2"></i> <?= scms_escape($error) ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                <?php endif; ?>

                <!-- KPI Overview Grid -->
                <div class="reg-kpi-grid">
                    <a href="staff_registrations.php?status=pending<?= $selectedSchoolId ? '&school_id=' . $selectedSchoolId : '' ?>" class="reg-kpi-card kpi-pending">
                        <div class="reg-kpi-icon">
                            <i class="fa-solid fa-hourglass-half"></i>
                        </div>
                        <div class="reg-kpi-info">
                            <span class="reg-kpi-label">Pending Review</span>
                            <span class="reg-kpi-val"><?= (int) $kpis['pending_count'] ?></span>
                            <span class="reg-kpi-subtext">Awaiting admin action</span>
                        </div>
                    </a>

                    <a href="staff_registrations.php?status=action_required<?= $selectedSchoolId ? '&school_id=' . $selectedSchoolId : '' ?>" class="reg-kpi-card kpi-action">
                        <div class="reg-kpi-icon">
                            <i class="fa-solid fa-pen-to-square"></i>
                        </div>
                        <div class="reg-kpi-info">
                            <span class="reg-kpi-label">Action Required</span>
                            <span class="reg-kpi-val"><?= (int) $kpis['action_count'] ?></span>
                            <span class="reg-kpi-subtext">Changes requested</span>
                        </div>
                    </a>

                    <a href="staff_registrations.php?status=approved<?= $selectedSchoolId ? '&school_id=' . $selectedSchoolId : '' ?>" class="reg-kpi-card kpi-approved">
                        <div class="reg-kpi-icon">
                            <i class="fa-solid fa-user-check"></i>
                        </div>
                        <div class="reg-kpi-info">
                            <span class="reg-kpi-label">Approved Staff</span>
                            <span class="reg-kpi-val"><?= (int) $kpis['approved_count'] ?></span>
                            <span class="reg-kpi-subtext">Onboarded to system</span>
                        </div>
                    </a>

                    <a href="staff_registrations.php?status=rejected<?= $selectedSchoolId ? '&school_id=' . $selectedSchoolId : '' ?>" class="reg-kpi-card kpi-rejected">
                        <div class="reg-kpi-icon">
                            <i class="fa-solid fa-user-xmark"></i>
                        </div>
                        <div class="reg-kpi-info">
                            <span class="reg-kpi-label">Rejected</span>
                            <span class="reg-kpi-val"><?= (int) $kpis['rejected_count'] ?></span>
                            <span class="reg-kpi-subtext">Disqualified applications</span>
                        </div>
                    </a>
                </div>

                <!-- Filter Card -->
                <div class="reg-filter-card">
                    <form method="get" action="staff_registrations.php" id="filterForm">
                        <?php if ($selectedSchoolId && $isSuperAdmin): ?>
                            <input type="hidden" name="school_id" value="<?= (int) $selectedSchoolId ?>">
                        <?php endif; ?>
                        <input type="hidden" name="status" value="<?= scms_escape($statusFilter) ?>">

                        <div class="reg-filter-row">
                            <div class="reg-filter-item">
                                <label for="searchInput">Search Applicant</label>
                                <div class="reg-input-with-icon">
                                    <i class="fa-solid fa-magnifying-glass"></i>
                                    <input type="search" id="searchInput" name="search" class="form-control form-control-sm"
                                           value="<?= scms_escape($searchTerm) ?>" placeholder="Search by name, email, phone, SDMS...">
                                </div>
                            </div>

                            <div class="reg-filter-item">
                                <label for="roleFilter">Designated Role</label>
                                <select id="roleFilter" name="role" class="form-select form-select-sm" onchange="this.form.submit()">
                                    <option value="">All Roles</option>
                                    <?php
                                    $rolesList = ['teacher', 'head_teacher', 'administrator', 'accountant', 'school_nurse', 'librarian', 'support_staff', 'other'];
                                    foreach ($rolesList as $rl): ?>
                                        <option value="<?= $rl ?>" <?= $roleFilter === $rl ? 'selected' : '' ?>>
                                            <?= ucwords(str_replace('_', ' ', $rl)) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="reg-filter-item">
                                <label for="empFilter">Employment Type</label>
                                <select id="empFilter" name="employment_type" class="form-select form-select-sm" onchange="this.form.submit()">
                                    <option value="">All Types</option>
                                    <?php foreach (['full_time', 'part_time', 'contract', 'temporary'] as $et): ?>
                                        <option value="<?= $et ?>" <?= $employmentTypeFilter === $et ? 'selected' : '' ?>>
                                            <?= ucwords(str_replace('_', ' ', $et)) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="reg-filter-item">
                                <label>&nbsp;</label>
                                <div class="d-flex gap-2">
                                    <button type="submit" class="btn btn-primary btn-sm w-100">
                                        <i class="fa-solid fa-filter me-1"></i> Filter
                                    </button>
                                    <?php if ($searchTerm !== '' || $roleFilter !== '' || $employmentTypeFilter !== '' || $statusFilter !== 'pending'): ?>
                                        <a href="staff_registrations.php<?= $selectedSchoolId && $isSuperAdmin ? '?school_id=' . $selectedSchoolId : '' ?>" class="btn btn-outline-secondary btn-sm" title="Clear Filters">
                                            <i class="fa-solid fa-rotate-left"></i>
                                        </a>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </form>
                </div>

                <!-- Status Tabs -->
                <div class="reg-status-tabs">
                    <?php
                    $tabStatuses = [
                        'pending' => ['label' => 'Pending Review', 'count' => $kpis['pending_count']],
                        'action_required' => ['label' => 'Action Required', 'count' => $kpis['action_count']],
                        'approved' => ['label' => 'Approved', 'count' => $kpis['approved_count']],
                        'rejected' => ['label' => 'Rejected', 'count' => $kpis['rejected_count']],
                        'all' => ['label' => 'All Submissions', 'count' => $kpis['total_count']],
                    ];
                    foreach ($tabStatuses as $sKey => $sData):
                        $tabUrlQuery = $_GET;
                        $tabUrlQuery['status'] = $sKey;
                        $tabUrl = 'staff_registrations.php?' . http_build_query($tabUrlQuery);
                    ?>
                        <a href="<?= scms_escape($tabUrl) ?>" class="reg-tab-btn <?= $statusFilter === $sKey ? 'active' : '' ?>">
                            <?= scms_escape($sData['label']) ?>
                            <span class="reg-tab-badge"><?= (int) $sData['count'] ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>

                <!-- Registrations Table Card -->
                <div class="reg-table-card">
                    <!-- Bulk Action Toolbar -->
                    <div id="bulkToolbar" class="reg-bulk-toolbar">
                        <div class="reg-bulk-info">
                            <span id="selectedCount">0</span> registration(s) selected
                        </div>
                        <div class="reg-bulk-actions">
                            <?php if ($canCreateStaff): ?>
                                <button type="button" class="btn btn-success btn-sm" data-bs-toggle="modal" data-bs-target="#batchApproveModal">
                                    <i class="fa-solid fa-check me-1"></i> Approve Selected
                                </button>
                            <?php endif; ?>
                            <?php if ($canCreateStaff || $canEditStaff): ?>
                                <button type="button" class="btn btn-outline-danger btn-sm" data-bs-toggle="modal" data-bs-target="#batchRejectModal">
                                    <i class="fa-solid fa-xmark me-1"></i> Reject Selected
                                </button>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="table-responsive">
                        <table class="table reg-table align-middle" id="regDataTable">
                            <thead>
                                <tr>
                                    <th style="width:40px;">
                                        <input type="checkbox" id="selectAllCheckbox" class="form-check-input" aria-label="Select all rows">
                                    </th>
                                    <th>Applicant</th>
                                    <?php if ($isSuperAdmin && $selectedSchoolId === null): ?>
                                        <th>School</th>
                                    <?php endif; ?>
                                    <th>Role &amp; Department</th>
                                    <th>Contact</th>
                                    <th>Documents</th>
                                    <th>Status</th>
                                    <th>Submitted</th>
                                    <th style="text-align:right;">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if ($registrations === []): ?>
                                    <tr>
                                        <td colspan="<?= ($isSuperAdmin && $selectedSchoolId === null) ? 9 : 8 ?>" class="text-center py-5 text-muted">
                                            <i class="fa-solid fa-inbox fa-3x mb-3 text-secondary" style="opacity:0.4;"></i>
                                            <p class="mb-1 fw-semibold">No staff registration records found.</p>
                                            <small>Try selecting a different status filter or clearing your search criteria.</small>
                                        </td>
                                    </tr>
                                <?php endif; ?>

                                <?php foreach ($registrations as $row):
                                    $fullName = trim($row['first_name'] . ' ' . ($row['middle_name'] ? $row['middle_name'] . ' ' : '') . $row['last_name']);
                                    $photoSrc = !empty($row['profile_image_path']) ? $row['profile_image_path'] : 'assets/images/staff-placeholder.svg';
                                    $statusClass = match ($row['status']) {
                                        'approved' => 'reg-badge-approved',
                                        'rejected' => 'reg-badge-rejected',
                                        'action_required' => 'reg-badge-action',
                                        default => 'reg-badge-pending',
                                    };
                                    $statusIcon = match ($row['status']) {
                                        'approved' => 'fa-check-circle',
                                        'rejected' => 'fa-circle-xmark',
                                        'action_required' => 'fa-triangle-exclamation',
                                        default => 'fa-clock',
                                    };
                                ?>
                                    <tr data-id="<?= (int) $row['id'] ?>">
                                        <td>
                                            <input type="checkbox" class="form-check-input row-select-cb" value="<?= (int) $row['id'] ?>">
                                        </td>
                                        <td>
                                            <div class="reg-applicant-cell">
                                                <img src="<?= scms_escape($photoSrc) ?>" alt="" class="reg-applicant-avatar" onerror="this.onerror=null;this.src='assets/images/staff-placeholder.svg';">
                                                <div>
                                                    <a href="review_staff_registration.php?id=<?= (int) $row['id'] ?>" class="reg-applicant-name">
                                                        <?= scms_escape($fullName) ?>
                                                    </a>
                                                    <span class="reg-applicant-sub">
                                                        SDMS: <?= scms_escape($row['sdms_code'] ?: 'Not assigned') ?>
                                                    </span>
                                                </div>
                                            </div>
                                        </td>
                                        <?php if ($isSuperAdmin && $selectedSchoolId === null): ?>
                                            <td>
                                                <span class="badge bg-light text-dark border">
                                                    <?= scms_escape($row['school_name']) ?>
                                                </span>
                                            </td>
                                        <?php endif; ?>
                                        <td>
                                            <div class="fw-semibold text-capitalize">
                                                <?= scms_escape(str_replace('_', ' ', (string)$row['role'])) ?>
                                            </div>
                                            <div class="small text-muted">
                                                <?= scms_escape($row['department']) ?> &bull; <?= scms_escape(ucwords(str_replace('_', ' ', (string)$row['employment_type']))) ?>
                                            </div>
                                        </td>
                                        <td>
                                            <div>
                                                <a href="mailto:<?= scms_escape($row['email']) ?>" class="text-decoration-none small" style="color:var(--text-main);">
                                                    <i class="fa-regular fa-envelope me-1 text-muted"></i> <?= scms_escape($row['email']) ?>
                                                </a>
                                            </div>
                                            <div>
                                                <a href="tel:<?= scms_escape($row['phone']) ?>" class="text-decoration-none small text-muted">
                                                    <i class="fa-solid fa-phone me-1"></i> <?= scms_escape($row['phone']) ?>
                                                </a>
                                            </div>
                                        </td>
                                        <td>
                                            <a href="review_staff_registration.php?id=<?= (int) $row['id'] ?>#documents" class="reg-docs-pill" title="View attached verification documents">
                                                <i class="fa-solid fa-paperclip"></i>
                                                <?= (int) $row['doc_count'] ?> files
                                            </a>
                                        </td>
                                        <td>
                                            <span class="reg-badge <?= $statusClass ?>">
                                                <i class="fa-solid <?= $statusIcon ?>"></i>
                                                <?= ucwords(str_replace('_', ' ', (string)$row['status'])) ?>
                                            </span>
                                        </td>
                                        <td>
                                            <div class="small" title="<?= scms_escape((string)$row['created_at']) ?>">
                                                <?= scms_escape(date('M j, Y', strtotime((string)$row['created_at']))) ?>
                                            </div>
                                            <div class="text-muted" style="font-size:0.75rem;">
                                                <?= scms_escape(date('H:i', strtotime((string)$row['created_at']))) ?>
                                            </div>
                                        </td>
                                        <td style="text-align:right;">
                                            <div class="reg-row-actions justify-content-end">
                                                <a href="review_staff_registration.php?id=<?= (int) $row['id'] ?>" class="reg-action-btn btn-review" title="Review Dossier">
                                                    <i class="fa-solid fa-magnifying-glass"></i>
                                                </a>
                                                <?php if ($row['status'] === 'pending' && $canCreateStaff): ?>
                                                    <button type="button" class="reg-action-btn btn-approve"
                                                            onclick="openQuickApprove(<?= (int) $row['id'] ?>, '<?= scms_escape(addslashes($fullName)) ?>', '<?= scms_escape(addslashes($row['sdms_code'] ?? '')) ?>')"
                                                            title="Quick Approve">
                                                        <i class="fa-solid fa-check"></i>
                                                    </button>
                                                    <button type="button" class="reg-action-btn btn-reject"
                                                            onclick="openQuickReject(<?= (int) $row['id'] ?>, '<?= scms_escape(addslashes($fullName)) ?>')"
                                                            title="Quick Reject">
                                                        <i class="fa-solid fa-xmark"></i>
                                                    </button>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </main>
    </div>

    <!-- Quick Approve Modal -->
    <div class="modal fade reg-modal" id="quickApproveModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form method="post" action="staff_registrations.php<?= $selectedSchoolId ? '?school_id=' . $selectedSchoolId : '' ?>">
                    <input type="hidden" name="csrf_token" value="<?= scms_escape($csrfToken) ?>">
                    <input type="hidden" name="action" value="quick_approve">
                    <input type="hidden" name="registration_id" id="quickApproveId">

                    <div class="modal-header">
                        <h5 class="modal-title">
                            <i class="fa-solid fa-user-check text-success me-2"></i> Approve Staff Member
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <p class="mb-3">
                            You are about to approve <strong id="quickApproveName">Applicant</strong>. This will generate an active staff record in the staff directory.
                        </p>
                        <div class="mb-3">
                            <label for="quickEmployeeCode" class="form-label fw-semibold">Employee / SDMS Code</label>
                            <input type="text" class="form-control" id="quickEmployeeCode" name="employee_code" placeholder="Leave blank to auto-generate">
                            <small class="text-muted">Enter a custom institutional code or keep blank for automatic sequential formatting.</small>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-success">
                            <i class="fa-solid fa-check me-1"></i> Confirm &amp; Approve
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Quick Reject Modal -->
    <div class="modal fade reg-modal" id="quickRejectModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form method="post" action="staff_registrations.php<?= $selectedSchoolId ? '?school_id=' . $selectedSchoolId : '' ?>">
                    <input type="hidden" name="csrf_token" value="<?= scms_escape($csrfToken) ?>">
                    <input type="hidden" name="action" value="quick_reject">
                    <input type="hidden" name="registration_id" id="quickRejectId">

                    <div class="modal-header">
                        <h5 class="modal-title">
                            <i class="fa-solid fa-user-xmark text-danger me-2"></i> Reject Registration
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <p class="mb-3">
                            Please provide the rejection reason for <strong id="quickRejectName">Applicant</strong>:
                        </p>
                        <div class="mb-3">
                            <label for="quickRejectReason" class="form-label fw-semibold">Reason for Rejection</label>
                            <textarea class="form-control" id="quickRejectReason" name="rejection_reason" rows="3" required placeholder="E.g. Ineligible credentials, position filled, duplicate submission..."></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-danger">
                            <i class="fa-solid fa-ban me-1"></i> Reject Registration
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Batch Approve Modal -->
    <div class="modal fade reg-modal" id="batchApproveModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form method="post" action="staff_registrations.php<?= $selectedSchoolId ? '?school_id=' . $selectedSchoolId : '' ?>" id="batchApproveForm">
                    <input type="hidden" name="csrf_token" value="<?= scms_escape($csrfToken) ?>">
                    <input type="hidden" name="action" value="batch_approve">
                    <div id="batchApproveIdsContainer"></div>

                    <div class="modal-header">
                        <h5 class="modal-title">
                            <i class="fa-solid fa-users-viewfinder text-success me-2"></i> Batch Approve Registrations
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <p>
                            You have selected <strong id="batchApproveCount">0</strong> registration(s).
                        </p>
                        <p class="text-muted small">
                            Approving will create active staff records in the school directory for each selected applicant using their submitted details and assigned SDMS codes.
                        </p>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-success">
                            <i class="fa-solid fa-check me-1"></i> Approve All Selected
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Batch Reject Modal -->
    <div class="modal fade reg-modal" id="batchRejectModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form method="post" action="staff_registrations.php<?= $selectedSchoolId ? '?school_id=' . $selectedSchoolId : '' ?>" id="batchRejectForm">
                    <input type="hidden" name="csrf_token" value="<?= scms_escape($csrfToken) ?>">
                    <input type="hidden" name="action" value="batch_reject">
                    <div id="batchRejectIdsContainer"></div>

                    <div class="modal-header">
                        <h5 class="modal-title">
                            <i class="fa-solid fa-ban text-danger me-2"></i> Batch Reject Registrations
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <p>
                            You have selected <strong id="batchRejectCount">0</strong> registration(s).
                        </p>
                        <div class="mb-3">
                            <label for="batchRejectReason" class="form-label fw-semibold">Common Rejection Reason</label>
                            <textarea class="form-control" id="batchRejectReason" name="batch_rejection_reason" rows="3" required placeholder="State reason for rejecting the selected registrations..."></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-danger">
                            <i class="fa-solid fa-xmark me-1"></i> Reject All Selected
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.8/js/dataTables.bootstrap5.min.js"></script>
    <script>
    // Quick action modal openers
    function openQuickApprove(id, name, code) {
        document.getElementById('quickApproveId').value = id;
        document.getElementById('quickApproveName').textContent = name;
        document.getElementById('quickEmployeeCode').value = code || '';
        new bootstrap.Modal(document.getElementById('quickApproveModal')).show();
    }

    function openQuickReject(id, name) {
        document.getElementById('quickRejectId').value = id;
        document.getElementById('quickRejectName').textContent = name;
        document.getElementById('quickRejectReason').value = '';
        new bootstrap.Modal(document.getElementById('quickRejectModal')).show();
    }

    // Checkbox and bulk actions handler
    (function() {
        const selectAllCb = document.getElementById('selectAllCheckbox');
        const rowCbs = document.querySelectorAll('.row-select-cb');
        const bulkToolbar = document.getElementById('bulkToolbar');
        const selectedCount = document.getElementById('selectedCount');

        function updateSelection() {
            const checked = Array.from(rowCbs).filter(cb => cb.checked);
            const count = checked.length;
            selectedCount.textContent = count;

            if (count > 0) {
                bulkToolbar.classList.add('visible');
            } else {
                bulkToolbar.classList.remove('visible');
            }

            if (selectAllCb) {
                selectAllCb.checked = (count === rowCbs.length && rowCbs.length > 0);
                selectAllCb.indeterminate = (count > 0 && count < rowCbs.length);
            }

            // Sync hidden inputs for batch modals
            const approveContainer = document.getElementById('batchApproveIdsContainer');
            const rejectContainer = document.getElementById('batchRejectIdsContainer');
            if (approveContainer && rejectContainer) {
                approveContainer.innerHTML = '';
                rejectContainer.innerHTML = '';
                checked.forEach(cb => {
                    const inputA = document.createElement('input');
                    inputA.type = 'hidden';
                    inputA.name = 'registration_ids[]';
                    inputA.value = cb.value;
                    approveContainer.appendChild(inputA);

                    const inputR = document.createElement('input');
                    inputR.type = 'hidden';
                    inputR.name = 'registration_ids[]';
                    inputR.value = cb.value;
                    rejectContainer.appendChild(inputR);
                });
                document.getElementById('batchApproveCount').textContent = count;
                document.getElementById('batchRejectCount').textContent = count;
            }
        }

        if (selectAllCb) {
            selectAllCb.addEventListener('change', function() {
                rowCbs.forEach(cb => cb.checked = selectAllCb.checked);
                updateSelection();
            });
        }

        rowCbs.forEach(cb => {
            cb.addEventListener('change', updateSelection);
        });
    })();
    </script>
</body>
</html>
