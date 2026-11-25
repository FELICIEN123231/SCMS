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

// -------------------------------------------------------------
// Resolve Schools (Multi-tenancy)
// -------------------------------------------------------------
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

$selectedSchoolName = 'All Schools (Platform-wide)';
if ($selectedSchoolId !== null) {
    foreach ($schools as $sch) {
        if ((int)$sch['id'] === $selectedSchoolId) {
            $selectedSchoolName = (string)$sch['name'];
            break;
        }
    }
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

                            // Prepare permanent profile photo path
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
                            $empCode = !empty($reg['sdms_code'])
                                ? strtoupper(trim((string)$reg['sdms_code']))
                                : 'EMP-' . $reg['school_id'] . '-' . str_pad((string)$reg['id'], 4, '0', STR_PAD_LEFT);

                            // Insert into staff_members directory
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

                            // Institutional policy enforcement: Automatically remove login credentials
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

                            // Log action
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
                    $error = 'Please select at least one registration to reject.';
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

                            // Remove dashboard user credentials per institutional staff policy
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
$sortFilter = strtolower(trim((string) ($_GET['sort'] ?? 'newest')));

$allowedSorts = [
    'newest'    => 'r.created_at DESC',
    'oldest'    => 'r.created_at ASC',
    'name_asc'  => 'r.first_name ASC, r.last_name ASC',
    'name_desc' => 'r.first_name DESC, r.last_name DESC',
];
$orderBySql = $allowedSorts[$sortFilter] ?? 'r.created_at DESC';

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
        COUNT(*) AS total_count,
        COALESCE(TIMESTAMPDIFF(HOUR, MIN(CASE WHEN status = 'pending' THEN created_at END), NOW()), 0) AS oldest_pending_hours
     FROM staff_registrations" . $kpiWhere
);
$kpiStmt->execute($kpiParams);
$kpis = $kpiStmt->fetch() ?: [
    'pending_count' => 0,
    'action_count' => 0,
    'approved_count' => 0,
    'rejected_count' => 0,
    'total_count' => 0,
    'oldest_pending_hours' => 0,
];

$totalSubmissions = (int) $kpis['total_count'];
$pendingPct = $totalSubmissions > 0 ? (int) round(((int)$kpis['pending_count'] / $totalSubmissions) * 100) : 0;
$actionPct  = $totalSubmissions > 0 ? (int) round(((int)$kpis['action_count'] / $totalSubmissions) * 100) : 0;
$approvedPct = $totalSubmissions > 0 ? (int) round(((int)$kpis['approved_count'] / $totalSubmissions) * 100) : 0;
$rejectedPct = $totalSubmissions > 0 ? (int) round(((int)$kpis['rejected_count'] / $totalSubmissions) * 100) : 0;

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
        OR r.registration_token LIKE :term_tok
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
    $queryParams['term_tok']  = $likeTerm;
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
                  ORDER BY {$orderBySql}";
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
            'ID', 'Tracking Token', 'School', 'Full Name', 'Email', 'Phone',
            'Date of Birth', 'Gender', 'Role', 'Department', 'Employment Type',
            'SDMS / Employee Code', 'Hire Date', 'Status', 'Attached Documents',
            'Submitted At', 'Reviewed At', 'Admin Notes'
        ]);

        foreach ($exportRows as $row) {
            $fullName = trim($row['first_name'] . ' ' . ($row['middle_name'] ? $row['middle_name'] . ' ' : '') . $row['last_name']);
            fputcsv($out, [
                $row['id'],
                $row['registration_token'],
                $row['school_name'],
                $fullName,
                $row['email'],
                $row['phone'],
                $row['date_of_birth'] ?? '-',
                ucfirst((string)($row['gender'] ?? '-')),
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
            ORDER BY {$orderBySql}";
$listStmt = $database->prepare($listSql);
$listStmt->execute($queryParams);
$registrations = $listStmt->fetchAll();

// Preload documents for current page records for instantaneous Quick Preview
$documentsByRegistration = [];
if (!empty($registrations)) {
    $regIds = array_column($registrations, 'id');
    $placeholders = implode(',', array_fill(0, count($regIds), '?'));
    $docFetchStmt = $database->prepare(
        "SELECT id, registration_id, document_type, original_filename, stored_file_path, file_size_bytes, mime_type, uploaded_at
         FROM staff_registration_documents
         WHERE registration_id IN ({$placeholders})
         ORDER BY uploaded_at ASC"
    );
    $docFetchStmt->execute($regIds);
    while ($doc = $docFetchStmt->fetch()) {
        $documentsByRegistration[(int)$doc['registration_id']][] = $doc;
    }
}

// Helper: relative time formatter
function scms_time_ago(string $datetime): string {
    $time = strtotime($datetime);
    if (!$time) {
        return $datetime;
    }
    $diff = time() - $time;
    if ($diff < 60) {
        return 'Just now';
    }
    if ($diff < 3600) {
        $m = (int) floor($diff / 60);
        return $m . ' min' . ($m > 1 ? 's' : '') . ' ago';
    }
    if ($diff < 86400) {
        $h = (int) floor($diff / 3600);
        return $h . ' hr' . ($h > 1 ? 's' : '') . ' ago';
    }
    if ($diff < 604800) {
        $d = (int) floor($diff / 86400);
        return $d . ' day' . ($d > 1 ? 's' : '') . ' ago';
    }
    return date('M j, Y', $time);
}

// Helper: role icons
function scms_get_role_icon(string $role): string {
    return match ($role) {
        'teacher' => 'fa-chalkboard-user',
        'head_teacher' => 'fa-user-tie',
        'administrator' => 'fa-user-gear',
        'accountant' => 'fa-calculator',
        'school_nurse' => 'fa-user-nurse',
        'librarian' => 'fa-book-bookmark',
        'support_staff' => 'fa-handshake-angle',
        default => 'fa-user',
    };
}

// Helper: avatar palette generator
function scms_avatar_palette(string $name): array {
    $palettes = [
        ['bg' => '#eff6ff', 'text' => '#1d4ed8', 'border' => '#bfdbfe'],
        ['bg' => '#ecfdf5', 'text' => '#047857', 'border' => '#a7f3d0'],
        ['bg' => '#f5f3ff', 'text' => '#6d28d9', 'border' => '#ddd6fe'],
        ['bg' => '#fffbeb', 'text' => '#b45309', 'border' => '#fde68a'],
        ['bg' => '#fdf2f8', 'text' => '#be185d', 'border' => '#fbcfe8'],
        ['bg' => '#f0fdfa', 'text' => '#0f766e', 'border' => '#99f6e4'],
    ];
    $idx = abs(crc32($name)) % count($palettes);
    return $palettes[$idx];
}

// Helper: human readable file size
function scms_format_file_size(int $bytes): string {
    if ($bytes <= 0) return '0 B';
    $units = ['B', 'KB', 'MB', 'GB'];
    $i = (int) floor(log($bytes, 1024));
    return round($bytes / (1024 ** $i), 1) . ' ' . ($units[$i] ?? 'MB');
}

// Public Portal Link for Copying
$publicPortalUrl = 'register_staff.php';
if ($selectedSchoolId !== null && $selectedSchoolId > 0) {
    $publicPortalUrl .= '?school_id=' . $selectedSchoolId;
}
$isFiltered = ($searchTerm !== '' || $roleFilter !== '' || $employmentTypeFilter !== '' || $sortFilter !== 'newest' || $statusFilter !== 'pending');

// Export CSV URL preserving current active filter query string
$exportQuery = $_GET;
$exportQuery['export'] = 'csv';
$exportUrl = 'staff_registrations.php?' . http_build_query($exportQuery);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Staff Registration &amp; Onboarding Approvals | SCMS</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@500;600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/dataTables.bootstrap5.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="stylesheet" href="assets/css/theme.css">
    <link rel="stylesheet" href="assets/css/sidebar.css">
    <link rel="stylesheet" href="assets/css/staff_registrations.css?v=<?= filemtime(__DIR__ . '/assets/css/staff_registrations.css') ?>">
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
                        <div class="reg-breadcrumb">
                            <a href="dashboard.php"><i class="fa-solid fa-house"></i> Dashboard</a>
                            <span class="reg-breadcrumb-sep">/</span>
                            <a href="staff_management.php"><i class="fa-solid fa-id-badge"></i> Staff Directory</a>
                            <span class="reg-breadcrumb-sep">/</span>
                            <span style="color:var(--reg-text-main); font-weight:700;">Registration Approvals</span>
                        </div>
                        <h1>
                            <span class="reg-title-icon">
                                <i class="fa-solid fa-user-clock"></i>
                            </span>
                            Staff Registrations
                        </h1>
                        <p>Verify submitted credentials, request amendments, and onboard prospective school personnel into the directory.</p>
                    </div>

                    <div class="reg-header-actions">
                        <!-- Utility Actions -->
                        <button type="button" class="reg-btn reg-btn-secondary" id="btnCopyPortalLink"
                                data-url="<?= scms_escape($publicPortalUrl) ?>"
                                title="Copy the public staff registration page link to clipboard">
                            <i class="fa-regular fa-copy"></i>
                            <span>Copy Link</span>
                        </button>

                        <a href="<?= scms_escape($exportUrl) ?>" class="reg-btn reg-btn-secondary" title="Download filtered registrations as CSV">
                            <i class="fa-solid fa-file-csv"></i>
                            <span>Export CSV</span>
                        </a>

                        <button type="button" class="reg-btn reg-btn-secondary" onclick="window.print()" title="Print applicant registrations list">
                            <i class="fa-solid fa-print"></i>
                            <span>Print List</span>
                        </button>

                        <!-- Primary Standout Call to Action -->
                        <a href="<?= scms_escape($publicPortalUrl) ?>" target="_blank" class="reg-btn reg-btn-primary" title="Open Public Staff Registration Page">
                            <i class="fa-solid fa-arrow-up-right-from-square"></i>
                            <span>Public Portal</span>
                        </a>
                    </div>
                </div>

                <!-- Institutional Scope Control Bar (Unified across roles) -->
                <?php if ($isSuperAdmin): ?>
                    <div class="reg-scope-card">
                        <div class="reg-scope-left">
                            <div class="reg-scope-icon">
                                <i class="fa-solid fa-building-columns"></i>
                            </div>
                            <div class="reg-scope-text">
                                <span class="reg-scope-label">Super Admin Institutional Scope</span>
                                <span class="reg-scope-active">
                                    Active Filter: <strong><?= scms_escape($selectedSchoolName) ?></strong>
                                </span>
                            </div>
                        </div>
                        <div class="reg-scope-right">
                            <form method="get" action="staff_registrations.php" class="reg-scope-form">
                                <input type="hidden" name="status" value="<?= scms_escape($statusFilter) ?>">
                                <?php if ($roleFilter !== ''): ?>
                                    <input type="hidden" name="role" value="<?= scms_escape($roleFilter) ?>">
                                <?php endif; ?>
                                <?php if ($employmentTypeFilter !== ''): ?>
                                    <input type="hidden" name="employment_type" value="<?= scms_escape($employmentTypeFilter) ?>">
                                <?php endif; ?>
                                <?php if ($searchTerm !== ''): ?>
                                    <input type="hidden" name="search" value="<?= scms_escape($searchTerm) ?>">
                                <?php endif; ?>
                                <?php if ($sortFilter !== 'newest'): ?>
                                    <input type="hidden" name="sort" value="<?= scms_escape($sortFilter) ?>">
                                <?php endif; ?>

                                <div class="reg-scope-select-wrap">
                                    <i class="fa-solid fa-school"></i>
                                    <select name="school_id" class="reg-scope-select" onchange="this.form.submit()" title="Select school scope">
                                        <option value="">All Schools (Platform-wide)</option>
                                        <?php foreach ($schools as $sch): ?>
                                            <option value="<?= (int) $sch['id'] ?>" <?= $selectedSchoolId === (int) $sch['id'] ? 'selected' : '' ?>>
                                                <?= scms_escape($sch['name']) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <?php if ($selectedSchoolId !== null): ?>
                                    <?php
                                    $clearSchoolQuery = $_GET;
                                    unset($clearSchoolQuery['school_id']);
                                    ?>
                                    <a href="staff_registrations.php?<?= http_build_query($clearSchoolQuery) ?>" class="reg-btn reg-btn-secondary reg-btn-sm" title="Show registrations across all schools">
                                        <i class="fa-solid fa-globe me-1"></i> All Schools
                                    </a>
                                <?php endif; ?>
                            </form>
                        </div>
                    </div>
                <?php else: ?>
                    <div class="reg-scope-card">
                        <div class="reg-scope-left">
                            <div class="reg-scope-icon">
                                <i class="fa-solid fa-school"></i>
                            </div>
                            <div class="reg-scope-text">
                                <span class="reg-scope-label">Institutional Scope</span>
                                <span class="reg-scope-active">
                                    Assigned school: <strong><?= scms_escape($selectedSchoolName) ?></strong>
                                </span>
                            </div>
                        </div>
                        <div class="reg-scope-right">
                            <span class="reg-scope-badge">
                                <i class="fa-solid fa-shield-halved"></i>
                                <span>school Authorization Scope</span>
                            </span>
                        </div>
                    </div>
                <?php endif; ?>

                <!-- Alert Messages -->
                <?php if ($notice !== ''): ?>
                    <div class="alert alert-success alert-dismissible fade show d-flex align-items-center" role="alert" style="border-radius:12px;">
                        <i class="fa-solid fa-circle-check fs-5 me-2"></i>
                        <div class="flex-grow-1"><?= scms_escape($notice) ?></div>
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                <?php endif; ?>
                <?php if ($error !== ''): ?>
                    <div class="alert alert-danger alert-dismissible fade show d-flex align-items-center" role="alert" style="border-radius:12px;">
                        <i class="fa-solid fa-triangle-exclamation fs-5 me-2"></i>
                        <div class="flex-grow-1"><?= scms_escape($error) ?></div>
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                <?php endif; ?>

                <!-- Interactive KPI Metrics Grid -->
                <div class="reg-kpi-grid">
                    <?php
                    $pendingUrlQuery = $_GET;
                    $pendingUrlQuery['status'] = 'pending';
                    $pendingUrl = 'staff_registrations.php?' . http_build_query($pendingUrlQuery);
                    ?>
                    <a href="<?= scms_escape($pendingUrl) ?>" class="reg-kpi-card kpi-pending <?= $statusFilter === 'pending' ? 'is-active' : '' ?>" title="Filter by Pending Review">
                        <div class="reg-kpi-icon">
                            <i class="fa-solid fa-hourglass-half"></i>
                        </div>
                        <div class="reg-kpi-info">
                            <div class="reg-kpi-top">
                                <span class="reg-kpi-label">Pending Review</span>
                                <span class="reg-kpi-tag"><?= $pendingPct ?>%</span>
                            </div>
                            <span class="reg-kpi-val"><?= (int) $kpis['pending_count'] ?></span>
                            <span class="reg-kpi-subtext">
                                <i class="fa-regular fa-clock"></i>
                                <?php if ((int)$kpis['oldest_pending_hours'] > 0): ?>
                                    Oldest: <?= (int)$kpis['oldest_pending_hours'] ?>h in queue
                                <?php else: ?>
                                    Awaiting action
                                <?php endif; ?>
                            </span>
                        </div>
                    </a>

                    <?php
                    $actionUrlQuery = $_GET;
                    $actionUrlQuery['status'] = 'action_required';
                    $actionUrl = 'staff_registrations.php?' . http_build_query($actionUrlQuery);
                    ?>
                    <a href="<?= scms_escape($actionUrl) ?>" class="reg-kpi-card kpi-action <?= $statusFilter === 'action_required' ? 'is-active' : '' ?>" title="Filter by Action Required">
                        <div class="reg-kpi-icon">
                            <i class="fa-solid fa-pen-to-square"></i>
                        </div>
                        <div class="reg-kpi-info">
                            <div class="reg-kpi-top">
                                <span class="reg-kpi-label">Action Required</span>
                                <span class="reg-kpi-tag"><?= $actionPct ?>%</span>
                            </div>
                            <span class="reg-kpi-val"><?= (int) $kpis['action_count'] ?></span>
                            <span class="reg-kpi-subtext">
                                <i class="fa-solid fa-arrow-rotate-left"></i> Revisions requested
                            </span>
                        </div>
                    </a>

                    <?php
                    $approvedUrlQuery = $_GET;
                    $approvedUrlQuery['status'] = 'approved';
                    $approvedUrl = 'staff_registrations.php?' . http_build_query($approvedUrlQuery);
                    ?>
                    <a href="<?= scms_escape($approvedUrl) ?>" class="reg-kpi-card kpi-approved <?= $statusFilter === 'approved' ? 'is-active' : '' ?>" title="Filter by Approved">
                        <div class="reg-kpi-icon">
                            <i class="fa-solid fa-user-check"></i>
                        </div>
                        <div class="reg-kpi-info">
                            <div class="reg-kpi-top">
                                <span class="reg-kpi-label">Approved Staff</span>
                                <span class="reg-kpi-tag"><?= $approvedPct ?>%</span>
                            </div>
                            <span class="reg-kpi-val"><?= (int) $kpis['approved_count'] ?></span>
                            <span class="reg-kpi-subtext">
                                <i class="fa-solid fa-check-double"></i> Onboarded personnel
                            </span>
                        </div>
                    </a>

                    <?php
                    $rejectedUrlQuery = $_GET;
                    $rejectedUrlQuery['status'] = 'rejected';
                    $rejectedUrl = 'staff_registrations.php?' . http_build_query($rejectedUrlQuery);
                    ?>
                    <a href="<?= scms_escape($rejectedUrl) ?>" class="reg-kpi-card kpi-rejected <?= $statusFilter === 'rejected' ? 'is-active' : '' ?>" title="Filter by Rejected">
                        <div class="reg-kpi-icon">
                            <i class="fa-solid fa-user-xmark"></i>
                        </div>
                        <div class="reg-kpi-info">
                            <div class="reg-kpi-top">
                                <span class="reg-kpi-label">Rejected</span>
                                <span class="reg-kpi-tag"><?= $rejectedPct ?>%</span>
                            </div>
                            <span class="reg-kpi-val"><?= (int) $kpis['rejected_count'] ?></span>
                            <span class="reg-kpi-subtext">
                                <i class="fa-solid fa-ban"></i> Disqualified submissions
                            </span>
                        </div>
                    </a>
                </div>

                <!-- Unified Filter & Search Card -->
                <div class="reg-filter-card">
                    <form method="get" action="staff_registrations.php" id="filterForm">
                        <?php if ($selectedSchoolId && $isSuperAdmin): ?>
                            <input type="hidden" name="school_id" value="<?= (int) $selectedSchoolId ?>">
                        <?php endif; ?>
                        <input type="hidden" name="status" id="formStatusInput" value="<?= scms_escape($statusFilter) ?>">

                        <div class="reg-filter-row">
                            <div class="reg-filter-item">
                                <label for="searchInput">Search Applicants</label>
                                <div class="reg-input-with-icon">
                                    <i class="fa-solid fa-magnifying-glass search-icon"></i>
                                    <input type="search" id="searchInput" name="search" class="form-control form-control-sm"
                                           value="<?= scms_escape($searchTerm) ?>" placeholder="Search by name, email, phone, token, department...">
                                    <button type="button" id="clearSearchBtn" class="clear-search-btn" title="Clear search">
                                        <i class="fa-solid fa-xmark"></i>
                                    </button>
                                </div>
                            </div>

                            <div class="reg-filter-item">
                                <label for="roleFilter">Designated Role</label>
                                <select id="roleFilter" name="role" class="form-select form-select-sm reg-filter-select" onchange="this.form.submit()">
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
                                <select id="empFilter" name="employment_type" class="form-select form-select-sm reg-filter-select" onchange="this.form.submit()">
                                    <option value="">All Types</option>
                                    <?php foreach (['full_time', 'part_time', 'contract', 'temporary'] as $et): ?>
                                        <option value="<?= $et ?>" <?= $employmentTypeFilter === $et ? 'selected' : '' ?>>
                                            <?= ucwords(str_replace('_', ' ', $et)) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="reg-filter-item">
                                <label for="sortFilter">Sort Order</label>
                                <select id="sortFilter" name="sort" class="form-select form-select-sm reg-filter-select" onchange="this.form.submit()">
                                    <option value="newest" <?= $sortFilter === 'newest' ? 'selected' : '' ?>>Newest First</option>
                                    <option value="oldest" <?= $sortFilter === 'oldest' ? 'selected' : '' ?>>Oldest First</option>
                                    <option value="name_asc" <?= $sortFilter === 'name_asc' ? 'selected' : '' ?>>Name (A-Z)</option>
                                    <option value="name_desc" <?= $sortFilter === 'name_desc' ? 'selected' : '' ?>>Name (Z-A)</option>
                                </select>
                            </div>

                            <div class="reg-filter-item">
                                <label>&nbsp;</label>
                                <div class="reg-filter-btn-cluster">
                                    <button type="submit" class="reg-btn reg-btn-primary" title="Apply active filters">
                                        <i class="fa-solid fa-filter"></i>
                                        <span>Filter</span>
                                    </button>
                                    <?php if ($isFiltered): ?>
                                        <a href="staff_registrations.php<?= ($selectedSchoolId && $isSuperAdmin) ? '?school_id=' . $selectedSchoolId : '' ?>" class="reg-btn reg-btn-secondary" title="Clear all active filters">
                                            <i class="fa-solid fa-rotate-left"></i>
                                            <span>Reset</span>
                                        </a>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>

                        <!-- Active filter indicator pills -->
                        <?php if ($isFiltered): ?>
                            <div class="reg-active-filters">
                                <span class="reg-active-filter-label"><i class="fa-solid fa-sliders me-1"></i> Active Filters:</span>
                                <?php if ($statusFilter !== 'pending'): ?>
                                    <span class="reg-filter-chip">
                                        Status: <?= ucwords(str_replace('_', ' ', $statusFilter)) ?>
                                        <?php
                                        $rmQuery = $_GET;
                                        $rmQuery['status'] = 'pending';
                                        ?>
                                        <a href="staff_registrations.php?<?= http_build_query($rmQuery) ?>" title="Remove status filter">&times;</a>
                                    </span>
                                <?php endif; ?>
                                <?php if ($roleFilter !== ''): ?>
                                    <span class="reg-filter-chip">
                                        Role: <?= ucwords(str_replace('_', ' ', $roleFilter)) ?>
                                        <?php
                                        $rmQuery = $_GET;
                                        unset($rmQuery['role']);
                                        ?>
                                        <a href="staff_registrations.php?<?= http_build_query($rmQuery) ?>" title="Remove role filter">&times;</a>
                                    </span>
                                <?php endif; ?>
                                <?php if ($employmentTypeFilter !== ''): ?>
                                    <span class="reg-filter-chip">
                                        Type: <?= ucwords(str_replace('_', ' ', $employmentTypeFilter)) ?>
                                        <?php
                                        $rmQuery = $_GET;
                                        unset($rmQuery['employment_type']);
                                        ?>
                                        <a href="staff_registrations.php?<?= http_build_query($rmQuery) ?>" title="Remove employment type filter">&times;</a>
                                    </span>
                                <?php endif; ?>
                                <?php if ($searchTerm !== ''): ?>
                                    <span class="reg-filter-chip">
                                        Search: "<?= scms_escape($searchTerm) ?>"
                                        <?php
                                        $rmQuery = $_GET;
                                        unset($rmQuery['search']);
                                        ?>
                                        <a href="staff_registrations.php?<?= http_build_query($rmQuery) ?>" title="Remove search keyword">&times;</a>
                                    </span>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </form>
                </div>

                <!-- Status Tabs -->
                <div class="reg-status-tabs">
                    <?php
                    $tabStatuses = [
                        'pending' => ['label' => 'Pending Review', 'count' => $kpis['pending_count'], 'dot' => 'tab-dot-pending'],
                        'action_required' => ['label' => 'Action Required', 'count' => $kpis['action_count'], 'dot' => 'tab-dot-action'],
                        'approved' => ['label' => 'Approved', 'count' => $kpis['approved_count'], 'dot' => 'tab-dot-approved'],
                        'rejected' => ['label' => 'Rejected', 'count' => $kpis['rejected_count'], 'dot' => 'tab-dot-rejected'],
                        'all' => ['label' => 'All Submissions', 'count' => $kpis['total_count'], 'dot' => 'tab-dot-all'],
                    ];
                    foreach ($tabStatuses as $sKey => $sData):
                        $tabUrlQuery = $_GET;
                        $tabUrlQuery['status'] = $sKey;
                        $tabUrl = 'staff_registrations.php?' . http_build_query($tabUrlQuery);
                    ?>
                        <a href="<?= scms_escape($tabUrl) ?>" class="reg-tab-btn <?= $statusFilter === $sKey ? 'active' : '' ?>">
                            <span class="reg-tab-dot <?= $sData['dot'] ?>"></span>
                            <?= scms_escape($sData['label']) ?>
                            <span class="reg-tab-badge"><?= (int) $sData['count'] ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>

                <!-- Floating Batch Action Toolbar -->
                <div id="bulkToolbar" class="reg-bulk-toolbar">
                    <div class="reg-bulk-info">
                        <span class="reg-bulk-badge" id="selectedCount">0</span>
                        <span>Applicant(s) selected for bulk review</span>
                    </div>
                    <div class="reg-bulk-actions">
                        <?php if ($canCreateStaff): ?>
                            <button type="button" class="reg-btn reg-btn-success reg-btn-sm px-3" data-bs-toggle="modal" data-bs-target="#batchApproveModal">
                                <i class="fa-solid fa-check-double me-1"></i> Approve Selected
                            </button>
                        <?php endif; ?>
                        <?php if ($canCreateStaff || $canEditStaff): ?>
                            <button type="button" class="reg-btn reg-btn-soft-danger reg-btn-sm px-3" data-bs-toggle="modal" data-bs-target="#batchRejectModal">
                                <i class="fa-solid fa-ban me-1"></i> Reject Selected
                            </button>
                        <?php endif; ?>
                        <button type="button" class="reg-btn reg-btn-ghost reg-btn-sm" id="clearSelectionBtn">
                            Deselect All
                        </button>
                    </div>
                </div>

                <!-- Registrations Table Card -->
                <div class="reg-table-card">
                    <div class="reg-table-meta-bar">
                        <div>
                            <span>Displaying <strong><?= count($registrations) ?></strong> registration record(s)</span>
                        </div>
                        <div class="d-flex align-items-center gap-2">
                            <span class="badge bg-light text-secondary border">Status: <?= strtoupper($statusFilter) ?></span>
                            <button type="button" class="reg-btn reg-btn-secondary reg-btn-sm d-print-none" onclick="window.print()">
                                <i class="fa-solid fa-print me-1"></i> Print List
                            </button>
                        </div>
                    </div>

                    <!-- Print-Only Document Heading -->
                    <div class="reg-print-heading" aria-hidden="true">
                        <div class="reg-print-header-top">
                            <div>
                                <h1 class="reg-print-school-name"><?= scms_escape($selectedSchoolName) ?></h1>
                                <p class="reg-print-title">Staff Registration Applications &bull; Queue: <?= scms_escape(strtoupper($statusFilter)) ?></p>
                            </div>
                            <div class="reg-print-meta">
                                <div><strong>Report Date:</strong> <?= scms_escape(date('F j, Y, g:i a')) ?></div>
                                <div><strong>Total Applications:</strong> <?= count($registrations) ?></div>
                                <div><strong>Generated By:</strong> <?= scms_escape(trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')) ?: $user['username']) ?></div>
                            </div>
                        </div>
                        <div class="reg-print-divider"></div>
                    </div>

                    <div class="table-responsive">
                        <table class="table reg-table align-middle" id="regDataTable" data-school-id="<?= (int)($selectedSchoolId ?? 1) ?>">
                            <thead>
                                <tr>
                                    <th class="d-print-none" style="width: 44px; text-align: center;">
                                        <input type="checkbox" id="selectAllCheckbox" class="form-check-input" aria-label="Select all rows" <?= (!$canCreateStaff && !$canEditStaff) ? 'disabled title="Selection requires approval permissions"' : '' ?>>
                                    </th>
                                    <th>Applicant Name &amp; Token</th>
                                    <?php if ($isSuperAdmin && $selectedSchoolId === null): ?>
                                        <th>School</th>
                                    <?php endif; ?>
                                    <th>Role &amp; Department</th>
                                    <th>Contact</th>
                                    <th>Verification Docs</th>
                                    <th>Status</th>
                                    <th>Submitted</th>
                                    <th class="d-print-none" style="text-align: right; min-width: 140px;">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if ($registrations === []): ?>
                                    <tr>
                                        <td colspan="<?= ($isSuperAdmin && $selectedSchoolId === null) ? 9 : 8 ?>">
                                            <div class="reg-empty-state">
                                                <div class="reg-empty-icon">
                                                    <i class="fa-solid fa-folder-open"></i>
                                                </div>
                                                <h3 class="reg-empty-title">No Registration Records Found</h3>
                                                <p class="reg-empty-text">
                                                    <?php if ($isFiltered): ?>
                                                        There are no staff registrations matching your active filter criteria. Try clearing search keywords or choosing a different status.
                                                    <?php else: ?>
                                                        The registration queue for this view is currently empty. Prospective staff members who submit applications via the public portal will appear here.
                                                    <?php endif; ?>
                                                </p>
                                                <?php if ($isFiltered): ?>
                                                    <a href="staff_registrations.php<?= ($selectedSchoolId && $isSuperAdmin) ? '?school_id=' . $selectedSchoolId : '' ?>" class="btn btn-outline-primary btn-sm">
                                                        <i class="fa-solid fa-rotate-left me-1"></i> Reset Filters
                                                    </a>
                                                <?php else: ?>
                                                    <a href="<?= scms_escape($publicPortalUrl) ?>" target="_blank" class="btn btn-primary btn-sm">
                                                        <i class="fa-solid fa-user-plus me-1"></i> Open Public Registration Form
                                                    </a>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endif; ?>

                                <?php foreach ($registrations as $row):
                                    $fullName = trim($row['first_name'] . ' ' . ($row['middle_name'] ? $row['middle_name'] . ' ' : '') . $row['last_name']);
                                    $hasCustomPhoto = !empty($row['profile_image_path']) && $row['profile_image_path'] !== 'assets/images/staff-placeholder.svg';
                                    $photoSrc = $hasCustomPhoto ? $row['profile_image_path'] : '';
                                    $initials = strtoupper(substr($row['first_name'], 0, 1) . substr($row['last_name'], 0, 1));
                                    $palette = scms_avatar_palette($fullName);
                                    $roleIcon = scms_get_role_icon($row['role']);

                                    $statusClass = match ($row['status']) {
                                        'approved' => 'reg-badge-approved',
                                        'rejected' => 'reg-badge-rejected',
                                        'action_required' => 'reg-badge-action',
                                        default => 'reg-badge-pending',
                                    };
                                    $statusIcon = match ($row['status']) {
                                        'approved' => 'fa-circle-check',
                                        'rejected' => 'fa-circle-xmark',
                                        'action_required' => 'fa-triangle-exclamation',
                                        default => 'fa-clock',
                                    };

                                    $docsList = $documentsByRegistration[(int)$row['id']] ?? [];
                                    $docsJson = json_encode($docsList, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
                                    $applicantJson = json_encode([
                                        'id' => (int)$row['id'],
                                        'token' => (string)$row['registration_token'],
                                        'name' => $fullName,
                                        'email' => (string)$row['email'],
                                        'phone' => (string)$row['phone'],
                                        'role' => ucwords(str_replace('_', ' ', (string)$row['role'])),
                                        'department' => (string)$row['department'],
                                        'emp_type' => ucwords(str_replace('_', ' ', (string)$row['employment_type'])),
                                        'sdms_code' => (string)($row['sdms_code'] ?? ''),
                                        'dob' => (string)($row['date_of_birth'] ?? ''),
                                        'gender' => ucfirst((string)($row['gender'] ?? '')),
                                        'status' => (string)$row['status'],
                                        'school_name' => (string)$row['school_name'],
                                        'created_at' => (string)$row['created_at'],
                                        'photo' => $hasCustomPhoto ? $row['profile_image_path'] : '',
                                        'initials' => $initials,
                                        'palette_bg' => $palette['bg'],
                                        'palette_color' => $palette['text'],
                                        'palette_border' => $palette['border'],
                                        'admin_notes' => (string)($row['admin_notes'] ?? '')
                                    ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
                                ?>
                                    <tr data-id="<?= (int) $row['id'] ?>" data-applicant='<?= $applicantJson ?>' data-docs='<?= $docsJson ?>'>
                                        <td class="d-print-none" style="text-align: center;">
                                            <input type="checkbox" class="form-check-input row-select-cb" value="<?= (int) $row['id'] ?>" aria-label="Select row for <?= scms_escape($fullName) ?>" <?= (!$canCreateStaff && !$canEditStaff) ? 'disabled title="Requires staff management permission"' : '' ?>>
                                        </td>
                                        <td>
                                            <div class="reg-applicant-cell">
                                                <div class="reg-avatar-wrap">
                                                    <?php if ($hasCustomPhoto): ?>
                                                        <img src="<?= scms_escape($photoSrc) ?>" alt="" class="reg-applicant-avatar" onerror="this.style.display='none'; this.nextElementSibling.style.display='flex';">
                                                        <div class="reg-avatar-initials" style="display:none; background:<?= $palette['bg'] ?>; color:<?= $palette['text'] ?>; border-color:<?= $palette['border'] ?>;">
                                                            <?= scms_escape($initials) ?>
                                                        </div>
                                                    <?php else: ?>
                                                        <div class="reg-avatar-initials" style="background:<?= $palette['bg'] ?>; color:<?= $palette['text'] ?>; border-color:<?= $palette['border'] ?>;">
                                                            <?= scms_escape($initials) ?>
                                                        </div>
                                                    <?php endif; ?>
                                                </div>
                                                <div>
                                                    <a href="review_staff_registration.php?id=<?= (int) $row['id'] ?>" class="reg-applicant-name" title="Open Applicant Dossier">
                                                        <?= scms_escape($fullName) ?>
                                                    </a>
                                                    <div class="reg-meta-token-wrap">
                                                        <span class="reg-token-badge copy-token-btn" data-token="<?= scms_escape($row['registration_token']) ?>" title="Click to copy tracking token">
                                                            <i class="fa-solid fa-hashtag" style="font-size:0.65rem;"></i>
                                                            <?= scms_escape($row['registration_token']) ?>
                                                        </span>
                                                        <?php if (!empty($row['sdms_code'])): ?>
                                                            <span class="reg-applicant-sub text-nowrap">
                                                                &bull; SDMS: <?= scms_escape($row['sdms_code']) ?>
                                                            </span>
                                                        <?php endif; ?>
                                                    </div>
                                                </div>
                                            </div>
                                        </td>
                                        <?php if ($isSuperAdmin && $selectedSchoolId === null): ?>
                                            <td>
                                                <span class="reg-school-badge">
                                                    <i class="fa-solid fa-school text-muted"></i>
                                                    <?= scms_escape($row['school_name']) ?>
                                                </span>
                                            </td>
                                        <?php endif; ?>
                                        <td>
                                            <div class="reg-role-badge">
                                                <i class="fa-solid <?= $roleIcon ?>"></i>
                                                <?= scms_escape(str_replace('_', ' ', (string)$row['role'])) ?>
                                            </div>
                                            <div class="reg-dept-text">
                                                <?= scms_escape($row['department']) ?>
                                            </div>
                                            <div>
                                                <span class="reg-emp-type-pill">
                                                    <?= scms_escape(str_replace('_', ' ', (string)$row['employment_type'])) ?>
                                                </span>
                                            </div>
                                        </td>
                                        <td>
                                            <div>
                                                <a href="mailto:<?= scms_escape($row['email']) ?>" class="reg-contact-link" title="Send email to <?= scms_escape($row['email']) ?>">
                                                    <i class="fa-regular fa-envelope"></i>
                                                    <span><?= scms_escape($row['email']) ?></span>
                                                </a>
                                            </div>
                                            <div class="mt-1">
                                                <a href="tel:<?= scms_escape($row['phone']) ?>" class="reg-contact-link text-muted" title="Call <?= scms_escape($row['phone']) ?>">
                                                    <i class="fa-solid fa-phone"></i>
                                                    <span><?= scms_escape($row['phone']) ?></span>
                                                </a>
                                            </div>
                                        </td>
                                        <td>
                                            <?php if ((int)$row['doc_count'] > 0): ?>
                                                <button type="button" class="reg-docs-pill has-docs border-0" onclick="openQuickPreview(<?= (int)$row['id'] ?>)" title="View <?= (int)$row['doc_count'] ?> verification document(s)">
                                                    <i class="fa-solid fa-paperclip text-primary"></i>
                                                    <span><?= (int) $row['doc_count'] ?> file<?= (int)$row['doc_count'] > 1 ? 's' : '' ?></span>
                                                </button>
                                            <?php else: ?>
                                                <span class="reg-docs-pill text-muted opacity-75">
                                                    <i class="fa-solid fa-file text-muted"></i> 0 files
                                                </span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <span class="reg-badge <?= $statusClass ?>">
                                                <?php if ($row['status'] === 'pending'): ?>
                                                    <span class="badge-dot"></span>
                                                <?php else: ?>
                                                    <i class="fa-solid <?= $statusIcon ?>"></i>
                                                <?php endif; ?>
                                                <?= ucwords(str_replace('_', ' ', (string)$row['status'])) ?>
                                            </span>
                                        </td>
                                        <td>
                                            <div class="small fw-semibold text-nowrap" title="<?= scms_escape((string)$row['created_at']) ?>">
                                                <?= scms_time_ago((string)$row['created_at']) ?>
                                            </div>
                                            <div class="text-muted" style="font-size: 0.75rem;">
                                                <?= scms_escape(date('M j, Y', strtotime((string)$row['created_at']))) ?>
                                            </div>
                                        </td>
                                        <td class="d-print-none" style="text-align: right;">
                                            <div class="reg-row-btns">
                                                <!-- Primary Inspection Button -->
                                                <a href="review_staff_registration.php?id=<?= (int) $row['id'] ?>" class="reg-row-btn reg-row-btn-review" title="Open Full Dossier Review">
                                                    <i class="fa-solid fa-folder-open"></i>
                                                    <span>Review</span>
                                                </a>

                                                <!-- Quick Preview -->
                                                <button type="button" class="reg-row-btn reg-row-btn-icon btn-view" onclick="openQuickPreview(<?= (int)$row['id'] ?>)" title="Quick Dossier Preview">
                                                    <i class="fa-solid fa-eye"></i>
                                                </button>

                                                <?php if ($row['status'] === 'pending' && $canCreateStaff): ?>
                                                    <!-- Quick Approve -->
                                                    <button type="button" class="reg-row-btn reg-row-btn-icon btn-approve"
                                                            onclick="openQuickApprove(<?= (int) $row['id'] ?>)"
                                                            title="Quick Approve">
                                                        <i class="fa-solid fa-check"></i>
                                                    </button>
                                                    <!-- Quick Reject -->
                                                    <button type="button" class="reg-row-btn reg-row-btn-icon btn-reject"
                                                            onclick="openQuickReject(<?= (int) $row['id'] ?>)"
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

                    <!-- Print-Only Document Footer -->
                    <div class="reg-print-footer" aria-hidden="true">
                        <div class="reg-print-signatures">
                            <div class="reg-print-sig-col">
                                <div class="reg-print-sig-line"></div>
                                <p class="reg-print-sig-label">Reviewed By (Admissions / HR)</p>
                            </div>
                            <div class="reg-print-sig-col">
                                <div class="reg-print-sig-line"></div>
                                <p class="reg-print-sig-label">Approved By (Principal / Head Teacher)</p>
                            </div>
                            <div class="reg-print-sig-col">
                                <div class="reg-print-sig-line"></div>
                                <p class="reg-print-sig-label">Official School Stamp &amp; Date</p>
                            </div>
                        </div>
                        <div class="reg-print-disclaimer">
                            <span>CONFIDENTIAL &bull; FOR INTERNAL REGISTRATION REVIEW ONLY &bull; SCMS SYSTEM REPORT</span>
                        </div>
                    </div>
                </div>
            </div>
        </main>
    </div>

    <!-- Quick Preview Modal -->
    <div class="modal fade reg-modal" id="quickPreviewModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered preview-modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">
                        <i class="fa-solid fa-address-card text-primary me-2"></i> Applicant Dossier Preview
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <!-- Applicant Header Preview -->
                    <div class="modal-applicant-summary">
                        <div id="previewAvatarWrap"></div>
                        <div class="modal-applicant-details flex-grow-1">
                            <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                                <h6 id="previewName" class="mb-0">Applicant Name</h6>
                                <span id="previewStatusBadge" class="reg-badge reg-badge-pending">Pending</span>
                            </div>
                            <p class="mb-0 mt-1">
                                <span id="previewRoleDept" class="fw-semibold text-primary">Role &bull; Department</span>
                                <span class="mx-1 text-muted">&bull;</span>
                                <span id="previewSchool" class="text-muted">School Name</span>
                            </p>
                            <div class="mt-1">
                                <span class="reg-token-badge" id="previewToken">TOKEN</span>
                            </div>
                        </div>
                    </div>

                    <!-- Details Grid -->
                    <div class="preview-grid">
                        <div class="preview-item">
                            <span class="preview-label">Email Address</span>
                            <span class="preview-value" id="previewEmail">-</span>
                        </div>
                        <div class="preview-item">
                            <span class="preview-label">Phone Number</span>
                            <span class="preview-value" id="previewPhone">-</span>
                        </div>
                        <div class="preview-item">
                            <span class="preview-label">Employment Type</span>
                            <span class="preview-value" id="previewEmpType">-</span>
                        </div>
                        <div class="preview-item">
                            <span class="preview-label">Institutional Code (SDMS)</span>
                            <span class="preview-value" id="previewSdmsCode">Auto-generated</span>
                        </div>
                        <div class="preview-item">
                            <span class="preview-label">Date of Birth &amp; Gender</span>
                            <span class="preview-value" id="previewDobGender">-</span>
                        </div>
                        <div class="preview-item">
                            <span class="preview-label">Submission Date</span>
                            <span class="preview-value" id="previewSubmittedAt">-</span>
                        </div>
                    </div>

                    <!-- Attached Documents Section -->
                    <div class="preview-docs-list">
                        <h6 class="fw-bold mb-3 d-flex align-items-center justify-content-between">
                            <span><i class="fa-solid fa-paperclip text-primary me-2"></i> Attached Documents</span>
                            <span class="badge bg-secondary" id="previewDocCount">0</span>
                        </h6>
                        <div id="previewDocsContainer">
                            <!-- Populated via JavaScript -->
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <a href="#" id="previewFullDossierLink" class="reg-btn reg-btn-secondary reg-btn-sm me-auto">
                        <i class="fa-solid fa-arrow-up-right-from-square me-1"></i> Open Full Dossier
                    </a>
                    <button type="button" class="reg-btn reg-btn-secondary reg-btn-sm" data-bs-dismiss="modal">Close</button>
                    <div id="previewQuickActions" class="d-inline-flex gap-2">
                        <!-- Populated if pending -->
                    </div>
                </div>
            </div>
        </div>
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
                        <div class="modal-applicant-summary">
                            <div class="modal-avatar-initials" id="quickApproveAvatarInitials">AP</div>
                            <div class="modal-applicant-details">
                                <h6 id="quickApproveName">Applicant Name</h6>
                                <p class="text-muted">Prospective Staff Member</p>
                            </div>
                        </div>

                        <p class="mb-3 text-muted small">
                            Approving this application will activate an official staff profile within the school staff directory and mark verification as complete.
                        </p>

                        <div class="mb-3">
                            <label for="quickEmployeeCode" class="form-label fw-bold small text-uppercase">Employee / SDMS Code</label>
                            <input type="text" class="form-control" id="quickEmployeeCode" name="employee_code" placeholder="Leave blank to auto-generate">
                            <small class="text-muted">Enter a custom institutional code or leave blank to assign automatic sequential code.</small>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="reg-btn reg-btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="reg-btn reg-btn-success px-4">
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
                        <div class="modal-applicant-summary">
                            <div class="modal-avatar-initials" style="background:rgba(239,68,68,0.1); color:#dc2626;" id="quickRejectAvatarInitials">AP</div>
                            <div class="modal-applicant-details">
                                <h6 id="quickRejectName">Applicant Name</h6>
                                <p class="text-danger small mb-0">Disqualify Application</p>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label for="rejectPresetSelect" class="form-label fw-bold small text-uppercase">Common Rejection Category</label>
                            <select id="rejectPresetSelect" class="form-select form-select-sm mb-2" onchange="applyRejectPreset(this.value)">
                                <option value="">Select a reason template...</option>
                                <option value="Incomplete Documentation: Required identification or academic qualification documents were missing or invalid.">Incomplete Documentation</option>
                                <option value="Qualification Mismatch: Applicant's credentials or experience do not satisfy the minimum criteria for this position.">Qualification Mismatch</option>
                                <option value="Position Filled: The designated role has already been filled or recruitment is closed.">Position Filled</option>
                                <option value="Duplicate Application: A duplicate registration record already exists in the system.">Duplicate Application</option>
                                <option value="Invalid Contact Details: Applicant could not be reached via provided telephone or email address.">Invalid Contact Details</option>
                                <option value="custom">Other / Custom Reason</option>
                            </select>
                        </div>

                        <div class="mb-3">
                            <label for="quickRejectReason" class="form-label fw-bold small text-uppercase">Explanation Notes</label>
                            <textarea class="form-control" id="quickRejectReason" name="rejection_reason" rows="3" required placeholder="Specify the rationale for disqualifying this application..."></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="reg-btn reg-btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="reg-btn reg-btn-danger px-4">
                            <i class="fa-solid fa-ban me-1"></i> Confirm Rejection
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
                        <p class="mb-2">
                            You have selected <strong id="batchApproveCount" class="text-success">0</strong> applicant(s) for bulk approval.
                        </p>
                        <p class="text-muted small mb-0">
                            Approving will automatically generate active staff records in the school directory for each applicant using their submitted credentials and assigning official SDMS sequential codes.
                        </p>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="reg-btn reg-btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="reg-btn reg-btn-success px-4">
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
                        <p class="mb-2">
                            You have selected <strong id="batchRejectCount" class="text-danger">0</strong> applicant(s) for bulk rejection.
                        </p>
                        <div class="mb-3">
                            <label for="batchRejectReason" class="form-label fw-bold small text-uppercase">Shared Rejection Rationale</label>
                            <textarea class="form-control" id="batchRejectReason" name="batch_rejection_reason" rows="3" required placeholder="Provide reason for rejecting the selected applicants..."></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="reg-btn reg-btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="reg-btn reg-btn-danger px-4">
                            <i class="fa-solid fa-xmark me-1"></i> Reject All Selected
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Copy Feedback Toast Notification -->
    <div id="copyToast" class="copy-feedback-toast">
        <i class="fa-solid fa-circle-check text-success fs-5"></i>
        <span id="copyToastMsg">Copied to clipboard</span>
    </div>

    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.8/js/dataTables.bootstrap5.min.js"></script>
    <script>
    // Copy helper with animated toast
    function showCopyToast(msg) {
        const toast = document.getElementById('copyToast');
        const toastMsg = document.getElementById('copyToastMsg');
        if (!toast) return;
        toastMsg.textContent = msg || 'Copied to clipboard';
        toast.classList.add('show');
        setTimeout(() => toast.classList.remove('show'), 2200);
    }

    function copyToClipboard(text, successMsg) {
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(text).then(() => {
                showCopyToast(successMsg);
            }).catch(() => fallbackCopy(text, successMsg));
        } else {
            fallbackCopy(text, successMsg);
        }
    }

    function fallbackCopy(text, successMsg) {
        const temp = document.createElement('textarea');
        temp.value = text;
        temp.style.position = 'fixed';
        temp.style.opacity = '0';
        document.body.appendChild(temp);
        temp.focus();
        temp.select();
        try {
            document.execCommand('copy');
            showCopyToast(successMsg);
        } catch (e) {
            console.error('Copy failed', e);
        }
        document.body.removeChild(temp);
    }

    // Permissions flag from PHP for client-side enforcement
    const userCanCreateStaff = <?= $canCreateStaff ? 'true' : 'false' ?>;
    const userCanEditStaff = <?= $canEditStaff ? 'true' : 'false' ?>;

    // Modal Opener: Quick Approve (Clean data-applicant lookup)
    function openQuickApprove(id) {
        const row = document.querySelector('tr[data-id="' + id + '"]');
        if (!row) return;

        let applicantData = {};
        try {
            applicantData = JSON.parse(row.getAttribute('data-applicant') || '{}');
        } catch (e) {
            console.error('Failed to parse applicant data', e);
            return;
        }

        const name = applicantData.name || 'Applicant';
        const initials = applicantData.initials || name.split(' ').map(n => n[0]).slice(0, 2).join('').toUpperCase();
        const code = applicantData.sdms_code || '';
        const schoolTable = document.getElementById('regDataTable');
        const schoolId = schoolTable ? (schoolTable.getAttribute('data-school-id') || '1') : '1';

        document.getElementById('quickApproveId').value = id;
        document.getElementById('quickApproveName').textContent = name;
        document.getElementById('quickApproveAvatarInitials').textContent = initials;

        const defaultSuggested = code || ('EMP-' + schoolId + '-' + String(id).padStart(4, '0'));
        document.getElementById('quickEmployeeCode').value = code || defaultSuggested;

        // Hide preview modal if open
        const prevModalEl = document.getElementById('quickPreviewModal');
        if (prevModalEl) {
            const prevModal = bootstrap.Modal.getInstance(prevModalEl);
            if (prevModal) prevModal.hide();
        }

        bootstrap.Modal.getOrCreateInstance(document.getElementById('quickApproveModal')).show();
    }

    // Modal Opener: Quick Reject (Clean data-applicant lookup)
    function openQuickReject(id) {
        const row = document.querySelector('tr[data-id="' + id + '"]');
        if (!row) return;

        let applicantData = {};
        try {
            applicantData = JSON.parse(row.getAttribute('data-applicant') || '{}');
        } catch (e) {
            console.error('Failed to parse applicant data', e);
            return;
        }

        const name = applicantData.name || 'Applicant';
        const initials = applicantData.initials || name.split(' ').map(n => n[0]).slice(0, 2).join('').toUpperCase();

        document.getElementById('quickRejectId').value = id;
        document.getElementById('quickRejectName').textContent = name;
        document.getElementById('quickRejectAvatarInitials').textContent = initials;
        document.getElementById('quickRejectReason').value = '';
        document.getElementById('rejectPresetSelect').value = '';

        // Hide preview modal if open
        const prevModalEl = document.getElementById('quickPreviewModal');
        if (prevModalEl) {
            const prevModal = bootstrap.Modal.getInstance(prevModalEl);
            if (prevModal) prevModal.hide();
        }

        bootstrap.Modal.getOrCreateInstance(document.getElementById('quickRejectModal')).show();
    }

    // Rejection reason preset auto-filler
    function applyRejectPreset(val) {
        if (val && val !== 'custom') {
            document.getElementById('quickRejectReason').value = val;
        } else if (val === 'custom') {
            document.getElementById('quickRejectReason').value = '';
            document.getElementById('quickRejectReason').focus();
        }
    }

    // Modal Opener: Quick Preview Dossier
    function openQuickPreview(regId) {
        const row = document.querySelector('tr[data-id="' + regId + '"]');
        if (!row) return;

        let applicantData = {};
        let docsData = [];
        try {
            applicantData = JSON.parse(row.getAttribute('data-applicant') || '{}');
            docsData = JSON.parse(row.getAttribute('data-docs') || '[]');
        } catch (e) {
            console.error('Failed to parse applicant data', e);
            return;
        }

        // Populate avatar
        const avatarWrap = document.getElementById('previewAvatarWrap');
        if (applicantData.photo) {
            avatarWrap.innerHTML = '<img src="' + applicantData.photo + '" alt="" onerror="this.onerror=null;this.src=\'assets/images/staff-placeholder.svg\';">';
        } else {
            avatarWrap.innerHTML = '<div class="modal-avatar-initials" style="background:' + applicantData.palette_bg + '; color:' + applicantData.palette_color + '; border:2px solid ' + applicantData.palette_border + ';">' + (applicantData.initials || 'AP') + '</div>';
        }

        document.getElementById('previewName').textContent = applicantData.name;
        document.getElementById('previewRoleDept').textContent = applicantData.role + ' • ' + applicantData.department;
        document.getElementById('previewSchool').textContent = applicantData.school_name || '';
        document.getElementById('previewToken').textContent = applicantData.token || 'N/A';

        // Status badge
        const statusBadge = document.getElementById('previewStatusBadge');
        statusBadge.className = 'reg-badge ' + (
            applicantData.status === 'approved' ? 'reg-badge-approved' :
            applicantData.status === 'rejected' ? 'reg-badge-rejected' :
            applicantData.status === 'action_required' ? 'reg-badge-action' : 'reg-badge-pending'
        );
        statusBadge.textContent = applicantData.status.replace('_', ' ').toUpperCase();

        // Details
        document.getElementById('previewEmail').innerHTML = '<a href="mailto:' + applicantData.email + '" class="text-decoration-none text-primary">' + applicantData.email + '</a>';
        document.getElementById('previewPhone').innerHTML = '<a href="tel:' + applicantData.phone + '" class="text-decoration-none text-dark">' + applicantData.phone + '</a>';
        document.getElementById('previewEmpType').textContent = applicantData.emp_type;
        document.getElementById('previewSdmsCode').textContent = applicantData.sdms_code || 'Auto-generated on approval';
        document.getElementById('previewDobGender').textContent = (applicantData.dob || 'Not specified') + ' (' + applicantData.gender + ')';
        document.getElementById('previewSubmittedAt').textContent = applicantData.created_at;

        // Dossier link
        document.getElementById('previewFullDossierLink').href = 'review_staff_registration.php?id=' + applicantData.id;

        // Role-consistent Quick action buttons in modal (checked against PHP permission)
        const actionsContainer = document.getElementById('previewQuickActions');
        actionsContainer.innerHTML = '';
        if (applicantData.status === 'pending' && userCanCreateStaff) {
            const approveBtn = document.createElement('button');
            approveBtn.type = 'button';
            approveBtn.className = 'reg-btn reg-btn-success reg-btn-sm';
            approveBtn.innerHTML = '<i class="fa-solid fa-check me-1"></i> Approve';
            approveBtn.onclick = function() {
                openQuickApprove(applicantData.id);
            };
            actionsContainer.appendChild(approveBtn);

            const rejectBtn = document.createElement('button');
            rejectBtn.type = 'button';
            rejectBtn.className = 'reg-btn reg-btn-danger reg-btn-sm';
            rejectBtn.innerHTML = '<i class="fa-solid fa-ban me-1"></i> Reject';
            rejectBtn.onclick = function() {
                openQuickReject(applicantData.id);
            };
            actionsContainer.appendChild(rejectBtn);
        }

        // Documents list
        const docsContainer = document.getElementById('previewDocsContainer');
        const docCountBadge = document.getElementById('previewDocCount');
        docCountBadge.textContent = docsData.length;

        if (docsData.length === 0) {
            docsContainer.innerHTML = '<div class="text-center py-3 text-muted small"><i class="fa-regular fa-folder-open me-1"></i> No verification files were uploaded with this registration.</div>';
        } else {
            let docsHtml = '';
            docsData.forEach(function(doc) {
                const isPdf = doc.mime_type && doc.mime_type.includes('pdf');
                const isImg = doc.mime_type && doc.mime_type.includes('image');
                const iconClass = isPdf ? 'fa-file-pdf text-danger' : (isImg ? 'fa-file-image text-info' : 'fa-file text-muted');
                const typeLabel = (doc.document_type || 'other').replace('_', ' ').toUpperCase();
                const fileSize = doc.file_size_bytes ? Math.round(doc.file_size_bytes / 1024) + ' KB' : '';

                docsHtml += `
                    <div class="preview-doc-card">
                        <div class="preview-doc-left">
                            <div class="preview-doc-icon">
                                <i class="fa-solid ${iconClass}"></i>
                            </div>
                            <div style="min-width:0;">
                                <span class="preview-doc-name" title="${doc.original_filename}">${doc.original_filename}</span>
                                <span class="preview-doc-type">${typeLabel} • ${fileSize}</span>
                            </div>
                        </div>
                        <a href="${doc.stored_file_path}" target="_blank" class="reg-btn reg-btn-secondary reg-btn-sm" title="View / Download file">
                            <i class="fa-solid fa-arrow-up-right-from-square"></i>
                            <span>View</span>
                        </a>
                    </div>
                `;
            });
            docsContainer.innerHTML = docsHtml;
        }

        bootstrap.Modal.getOrCreateInstance(document.getElementById('quickPreviewModal')).show();
    }

    // Checkbox and bulk actions handler
    (function() {
        const selectAllCb = document.getElementById('selectAllCheckbox');
        const rowCbs = document.querySelectorAll('.row-select-cb');
        const bulkToolbar = document.getElementById('bulkToolbar');
        const selectedCount = document.getElementById('selectedCount');
        const clearSelectionBtn = document.getElementById('clearSelectionBtn');

        function updateSelection() {
            const checked = Array.from(rowCbs).filter(cb => cb.checked);
            const count = checked.length;
            selectedCount.textContent = count;

            // Highlight rows
            rowCbs.forEach(cb => {
                const tr = cb.closest('tr');
                if (tr) {
                    if (cb.checked) tr.classList.add('is-selected');
                    else tr.classList.remove('is-selected');
                }
            });

            if (count > 0 && (userCanCreateStaff || userCanEditStaff)) {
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

        if (clearSelectionBtn) {
            clearSelectionBtn.addEventListener('click', function() {
                rowCbs.forEach(cb => cb.checked = false);
                if (selectAllCb) {
                    selectAllCb.checked = false;
                    selectAllCb.indeterminate = false;
                }
                updateSelection();
            });
        }

        // Copy Public Portal Link Button
        const copyPortalBtn = document.getElementById('btnCopyPortalLink');
        if (copyPortalBtn) {
            copyPortalBtn.addEventListener('click', function() {
                const relUrl = this.getAttribute('data-url');
                const fullUrl = window.location.origin + '/' + relUrl.replace(/^\//, '');
                copyToClipboard(fullUrl, 'Public registration portal link copied!');
            });
        }

        // Copy Tracking Token click handler
        document.querySelectorAll('.copy-token-btn').forEach(btn => {
            btn.addEventListener('click', function(e) {
                e.stopPropagation();
                const tok = this.getAttribute('data-token');
                if (tok) {
                    copyToClipboard(tok, 'Tracking token copied: ' + tok);
                }
            });
        });

        // Clear search input button
        const searchInput = document.getElementById('searchInput');
        const clearSearchBtn = document.getElementById('clearSearchBtn');
        if (searchInput && clearSearchBtn) {
            function toggleClearBtn() {
                clearSearchBtn.style.display = searchInput.value.trim() ? 'block' : 'none';
            }
            searchInput.addEventListener('input', toggleClearBtn);
            toggleClearBtn();

            clearSearchBtn.addEventListener('click', function() {
                searchInput.value = '';
                toggleClearBtn();
                document.getElementById('filterForm').submit();
            });
        }
    })();
    </script>
</body>
</html>
