<?php

declare(strict_types=1);

require_once __DIR__ . '/auth.php';

$user = scms_require_auth();

if (!scms_has_permission('staff.view')) {
    http_response_code(403);
    exit('You do not have permission to manage staff records.');
}

$database = scms_database();
$isSuperAdmin = $user['role'] === 'super_admin';
$canImportStaff = $isSuperAdmin || scms_has_permission('staff.create');
$canBulkUpdateStaff = $isSuperAdmin || scms_has_permission('staff.edit');
$canEditStaff = $isSuperAdmin || scms_has_permission('staff.edit');
$canCreateStaff = $isSuperAdmin || scms_has_permission('staff.create');
$canDeleteStaff = $isSuperAdmin || scms_has_permission('staff.delete');
$tenantSchoolId = scms_current_tenant();
if ($isSuperAdmin) {
    $schools = $database->query('SELECT id, name, slug FROM schools ORDER BY name')->fetchAll();
} else {
    if ($tenantSchoolId === null) {
        http_response_code(403);
        exit('Your account is not assigned to a school.');
    }

    $schoolStatement = $database->prepare('SELECT id, name, slug FROM schools WHERE id = :id LIMIT 1');
    $schoolStatement->execute(['id' => $tenantSchoolId]);
    $schools = $schoolStatement->fetchAll();
}

$schoolIds = array_map(static fn (array $school): int => (int) $school['id'], $schools);
// Super admins view all schools (0) by default; regular tenant admins view their assigned school
$selectedSchoolId = $isSuperAdmin ? 0 : (int) ($tenantSchoolId ?? 0);
$requestedSchool = $_GET['school_id'] ?? null;
if ($requestedSchool !== null && $requestedSchool !== '' && $requestedSchool !== 'all') {
    $requestedSchoolId = filter_var($requestedSchool, FILTER_VALIDATE_INT);
    if ($requestedSchoolId !== false && in_array((int) $requestedSchoolId, $schoolIds, true)) {
        $selectedSchoolId = (int) $requestedSchoolId;
    }
}

$searchTerm = trim((string) ($_GET['search'] ?? ''));
$csrfToken = scms_csrf_token();

$notice = '';
$error = '';
$editingStaffId = null;
if (isset($_GET['edit'])) {
    $editingStaffId = filter_var($_GET['edit'], FILTER_VALIDATE_INT);
    if ($editingStaffId === false || $editingStaffId < 1) {
        $editingStaffId = null;
    }
}
if ($editingStaffId !== null && !$canEditStaff) {
    $editingStaffId = null;
}

$formData = [
    'school_id' => $selectedSchoolId,
    'staff_id' => '',
    'first_name' => '',
    'last_name' => '',
    'sdms_code' => '',
    'email' => '',
    'phone' => '',
    'department' => '',
    'role' => 'teacher',
    'employment_type' => 'full_time',
    'gender' => 'prefer_not_to_say',
    'status' => 'active',
    'hire_date' => '',
    'salary' => '',
    'address' => '',
];
$editingRecord = null;
if ($editingStaffId !== null) {
    $editingQuery = 'SELECT * FROM staff_members WHERE id = :id';
    $editingParams = ['id' => $editingStaffId];
    if ($selectedSchoolId > 0) {
        $editingQuery .= ' AND school_id = :school_id';
        $editingParams['school_id'] = $selectedSchoolId;
    }
    $editingQuery .= ' LIMIT 1';
    $editingStatement = $database->prepare($editingQuery);
    $editingStatement->execute($editingParams);
    $editingRecord = $editingStatement->fetch();
    if ($editingRecord !== false) {
        foreach ($formData as $key => $value) {
            if (array_key_exists($key, $editingRecord) && $editingRecord[$key] !== null) {
                $formData[$key] = is_scalar($editingRecord[$key]) ? (string) $editingRecord[$key] : '';
            }
        }
        $formData['staff_id'] = (string) $editingRecord['id'];
        $formData['school_id'] = (int) $editingRecord['school_id'];
    } else {
        $editingStaffId = null;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? 'save';

    if (!scms_csrf_is_valid($_POST['csrf_token'] ?? null)) {
        $error = 'Your session is invalid or expired. Please refresh the page and try again.';
    } elseif ($action === 'save' && isset($_POST['staff_id']) && (int) $_POST['staff_id'] > 0 && !$canEditStaff) {
        $error = 'You do not have permission to edit staff records.';
    } elseif ($action === 'save' && !(isset($_POST['staff_id']) && (int) $_POST['staff_id'] > 0) && !$canCreateStaff) {
        $error = 'You do not have permission to create staff records.';
    } else {
        $submittedSchoolId = filter_var($_POST['school_id'] ?? $selectedSchoolId, FILTER_VALIDATE_INT);
        if ($submittedSchoolId === false || $submittedSchoolId < 1 || !in_array((int) $submittedSchoolId, $schoolIds, true)) {
            $error = 'The selected school is invalid.';
        } else {
            $selectedSchoolId = (int) $submittedSchoolId;
            $formData = [
                'school_id' => $selectedSchoolId,
                'staff_id' => is_string($_POST['staff_id'] ?? null) ? trim($_POST['staff_id']) : '',
                'first_name' => is_string($_POST['first_name'] ?? null) ? trim($_POST['first_name']) : '',
                'last_name' => is_string($_POST['last_name'] ?? null) ? trim($_POST['last_name']) : '',
                'sdms_code' => is_string($_POST['sdms_code'] ?? null) ? trim($_POST['sdms_code']) : '',
                'email' => is_string($_POST['email'] ?? null) ? trim($_POST['email']) : '',
                'phone' => is_string($_POST['phone'] ?? null) ? trim($_POST['phone']) : '',
                'department' => is_string($_POST['department'] ?? null) ? trim($_POST['department']) : '',
                'role' => is_string($_POST['role'] ?? null) ? $_POST['role'] : 'teacher',
                'employment_type' => is_string($_POST['employment_type'] ?? null) ? $_POST['employment_type'] : 'full_time',
                'gender' => is_string($_POST['gender'] ?? null) ? $_POST['gender'] : 'prefer_not_to_say',
                'status' => is_string($_POST['status'] ?? null) ? $_POST['status'] : 'active',
                'hire_date' => is_string($_POST['hire_date'] ?? null) ? trim($_POST['hire_date']) : '',
                'salary' => is_string($_POST['salary'] ?? null) ? trim($_POST['salary']) : '',
                'address' => is_string($_POST['address'] ?? null) ? trim($_POST['address']) : '',
            ];

            $allowedRoles = ['teacher', 'head_teacher', 'administrator', 'accountant', 'school_nurse', 'librarian', 'support_staff', 'other'];
            $allowedEmploymentTypes = ['full_time', 'part_time', 'contract', 'temporary'];
            $allowedGender = ['male', 'female', 'other', 'prefer_not_to_say'];
            $allowedStatus = ['active', 'on_leave', 'suspended', 'inactive'];

            if ($action === 'delete') {
                if (!$canDeleteStaff) {
                    $error = 'You do not have permission to delete staff records.';
                } else {
                    $deleteId = filter_var($_POST['staff_id'] ?? null, FILTER_VALIDATE_INT);
                    if ($deleteId === false || $deleteId < 1) {
                        $error = 'The selected staff record is invalid.';
                    } else {
                        $targetStatement = $database->prepare(
                            'SELECT role FROM staff_members WHERE id = :id AND school_id = :school_id LIMIT 1'
                        );
                        $targetStatement->execute(['id' => $deleteId, 'school_id' => $selectedSchoolId]);
                        $target = $targetStatement->fetch();
                        if ($target === false) {
                            $error = 'The staff record no longer exists.';
                        } elseif ($target['role'] === 'administrator') {
                            $adminCountStmt = $database->prepare(
                                'SELECT COUNT(*) FROM staff_members WHERE school_id = :school_id AND role = \'administrator\' AND status = \'active\''
                            );
                            $adminCountStmt->execute(['school_id' => $selectedSchoolId]);
                            if ((int) $adminCountStmt->fetchColumn() <= 1) {
                                $error = 'The last active administrator cannot be deleted.';
                            }
                        }

                        if (!isset($error)) {
                            $deleteStatement = $database->prepare('DELETE FROM staff_members WHERE id = :id AND school_id = :school_id');
                            $deleteStatement->execute([
                                'id' => $deleteId,
                                'school_id' => $selectedSchoolId,
                            ]);
                            if ($deleteStatement->rowCount() > 0) {
                                scms_audit_log('staff_deleted', 'staff_member', $deleteId, [
                                    'school_id' => $selectedSchoolId,
                                    'deleted_by' => $user['id'],
                                ]);
                                $notice = 'The staff record was deleted successfully.';
                                $formData = [
                                    'school_id' => $selectedSchoolId,
                                    'staff_id' => '',
                                    'first_name' => '',
                                    'last_name' => '',
                                    'sdms_code' => '',
                                    'email' => '',
                                    'phone' => '',
                                    'department' => '',
                                    'role' => 'teacher',
                                    'employment_type' => 'full_time',
                                    'gender' => 'prefer_not_to_say',
                                    'status' => 'active',
                                    'hire_date' => '',
                                    'salary' => '',
                                    'address' => '',
                                ];
                                $editingStaffId = null;
                            } else {
                                $error = 'The staff record could not be deleted.';
                            }
                        }
                    }
                }
            } elseif ($action === 'approve_registration') {
                if (!$canCreateStaff) {
                    $error = 'You do not have permission to approve staff registrations.';
                } else {
                    $regId = filter_var($_POST['registration_id'] ?? null, FILTER_VALIDATE_INT);
                    if ($regId === false || $regId < 1) {
                        $error = 'Invalid registration ID.';
                    } else {
                        $regStmt = $database->prepare('SELECT * FROM staff_registrations WHERE id = :id AND school_id = :school_id AND status = "pending" LIMIT 1');
                        $regStmt->execute(['id' => $regId, 'school_id' => $selectedSchoolId]);
                        $reg = $regStmt->fetch();

                        if ($reg === false) {
                            $error = 'The registration record was not found or has already been processed.';
                        } else {
                            $database->beginTransaction();
                            try {
                                $roleStmt = $database->prepare('SELECT id FROM roles WHERE school_id = :school_id AND name = "staff" LIMIT 1');
                                $roleStmt->execute(['school_id' => $reg['school_id']]);
                                $roleId = $roleStmt->fetchColumn();

                                if (!$roleId) {
                                    $fallbackRoleStmt = $database->prepare('SELECT id FROM roles WHERE school_id = :school_id ORDER BY id ASC LIMIT 1');
                                    $fallbackRoleStmt->execute(['school_id' => $reg['school_id']]);
                                    $roleId = $fallbackRoleStmt->fetchColumn();
                                }

                                $photoPath = $reg['profile_image_path'];
                                if (str_starts_with($photoPath, 'uploads/staff-registrations/profiles/')) {
                                    $newPhotoPath = 'uploads/staff-profiles/' . basename($photoPath);
                                    if (file_exists(__DIR__ . '/' . $photoPath)) {
                                        copy(__DIR__ . '/' . $photoPath, __DIR__ . '/' . $newPhotoPath);
                                        $photoPath = $newPhotoPath;
                                    }
                                }

                                // Policy enforcement: Staff members must NOT have dashboard access (users table credentials)
                                // Automatically remove any existing user login credentials for this staff member's email
                                $delUserStmt = $database->prepare('DELETE FROM users WHERE email = :e AND school_id = :school_id');
                                $delUserStmt->execute(['e' => $reg['email'], 'school_id' => $reg['school_id']]);
                                $newUserId = null;

                                $hireDateVal = $reg['hire_date'];
                                $todayStr = (new DateTimeImmutable('today'))->format('Y-m-d');
                                if ($hireDateVal > $todayStr) {
                                    $hireDateVal = $todayStr;
                                }

                                $empCode = !empty($reg['sdms_code']) ? $reg['sdms_code'] : 'EMP-' . $reg['school_id'] . '-' . str_pad((string)$reg['id'], 4, '0', STR_PAD_LEFT);

                                $staffInsert = $database->prepare(
                                    'INSERT INTO staff_members (
                                        school_id, user_id, first_name, last_name, profile_image_path,
                                        sdms_code, email, phone, department, role, employment_type,
                                        gender, status, hire_date, address
                                    ) VALUES (
                                        :school_id, :user_id, :first_name, :last_name, :profile_image_path,
                                        :sdms_code, :email, :phone, :department, :role, :employment_type,
                                        :gender, "active", :hire_date, :address
                                    )'
                                );
                                $staffInsert->execute([
                                    'school_id' => $reg['school_id'],
                                    'user_id' => $newUserId,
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
                                    'address' => null,
                                ]);
                                $newStaffId = (int) $database->lastInsertId();

                                $updateReg = $database->prepare(
                                    'UPDATE staff_registrations SET status = "approved", reviewed_by = :reviewer, reviewed_at = NOW() WHERE id = :id'
                                );
                                $updateReg->execute(['reviewer' => $user['id'], 'id' => $regId]);

                                $logStmt = $database->prepare(
                                    'INSERT INTO staff_registration_logs (registration_id, action, performed_by, comment) VALUES (:reg_id, "approved", :user_id, "Approved by administrator")'
                                );
                                $logStmt->execute(['reg_id' => $regId, 'user_id' => $user['id']]);

                                $database->commit();

                                scms_audit_log('staff_registration_approved', 'staff_registration', $regId, [
                                    'school_id' => $selectedSchoolId,
                                    'new_user_id' => $newUserId,
                                    'new_staff_id' => $newStaffId,
                                ]);

                                $notice = 'The registration for ' . scms_escape($reg['first_name'] . ' ' . $reg['last_name']) . ' was approved successfully! Their user account and staff profile are now active.';
                            } catch (Throwable $e) {
                                $database->rollBack();
                                error_log('Approve registration error: ' . $e->getMessage());
                                $error = 'Failed to approve registration: ' . $e->getMessage();
                            }
                        }
                    }
                }
            } elseif ($action === 'reject_registration') {
                if (!$canCreateStaff && !$canEditStaff) {
                    $error = 'You do not have permission to reject staff registrations.';
                } else {
                    $regId = filter_var($_POST['registration_id'] ?? null, FILTER_VALIDATE_INT);
                    $reason = trim((string) ($_POST['rejection_reason'] ?? ''));
                    if ($regId === false || $regId < 1) {
                        $error = 'Invalid registration ID.';
                    } else {
                        $stmt = $database->prepare(
                            'UPDATE staff_registrations SET status = "rejected", admin_notes = :notes, reviewed_by = :reviewer, reviewed_at = NOW() WHERE id = :id AND school_id = :school_id'
                        );
                        $stmt->execute([
                            'notes' => $reason !== '' ? $reason : 'Rejected by administrator',
                            'reviewer' => $user['id'],
                            'id' => $regId,
                            'school_id' => $selectedSchoolId,
                        ]);

                        $logStmt = $database->prepare(
                            'INSERT INTO staff_registration_logs (registration_id, action, performed_by, comment) VALUES (:reg_id, "rejected", :user_id, :comment)'
                        );
                        $logStmt->execute([
                            'reg_id' => $regId,
                            'user_id' => $user['id'],
                            'comment' => $reason !== '' ? $reason : 'Application rejected',
                        ]);

                        $notice = 'The registration application was rejected.';
                    }
                }
            } else {
                if ($formData['first_name'] === '' || mb_strlen($formData['first_name']) > 80) {
                    $error = 'Please enter a valid first name.';
                } elseif ($formData['last_name'] === '' || mb_strlen($formData['last_name']) > 80) {
                    $error = 'Please enter a valid last name.';
                } elseif ($formData['sdms_code'] === '' || mb_strlen($formData['sdms_code']) > 50) {
                    $error = 'Please enter a valid employee code.';
                } elseif ($formData['department'] === '' || mb_strlen($formData['department']) > 100) {
                    $error = 'Please enter a valid department name.';
                } elseif (!in_array($formData['role'], $allowedRoles, true)) {
                    $error = 'Please select a valid staff role.';
                } elseif (!in_array($formData['employment_type'], $allowedEmploymentTypes, true)) {
                    $error = 'Please select a valid employment type.';
                } elseif (!in_array($formData['status'], $allowedStatus, true)) {
                    $error = 'Please select a valid status.';
                } elseif ($formData['gender'] !== '' && !in_array($formData['gender'], $allowedGender, true)) {
                    $error = 'Please select a valid gender option.';
                } elseif ($formData['email'] !== '' && (!filter_var($formData['email'], FILTER_VALIDATE_EMAIL) || mb_strlen($formData['email']) > 255)) {
                    $error = 'Please enter a valid email address.';
                } elseif (!scms_phone_number_is_valid($formData['phone'])) {
                    $error = 'Phone number must contain exactly 10 digits.';
                } elseif ($formData['hire_date'] !== ''
                    && !scms_is_valid_non_future_date($formData['hire_date'])
                    && $formData['hire_date'] !== (string) ($editingRecord['hire_date'] ?? '')) {
                    $error = 'Hire date must be a valid date no later than today.';
                } elseif ($formData['salary'] !== '' && (!is_numeric($formData['salary']) || (float) $formData['salary'] < 0)) {
                    $error = 'Salary must be a valid non-negative number.';
                }

                if ($error === '') {
                    $employeeCodeValue = strtoupper($formData['sdms_code']);
                    $emailValue = $formData['email'] !== '' ? strtolower($formData['email']) : null;
                    $phoneValue = $formData['phone'] !== '' ? $formData['phone'] : null;
                    $hireDateValue = $formData['hire_date'] !== '' ? $formData['hire_date'] : null;
                    $salaryValue = $formData['salary'] !== '' ? (float) $formData['salary'] : null;

                    try {
                        $existingId = filter_var($formData['staff_id'] ?? '', FILTER_VALIDATE_INT);

                        if ($existingId !== false && $existingId > 0) {
                            $upsert = $database->prepare(
                                'UPDATE staff_members
                                 SET first_name = :first_name,
                                     last_name = :last_name,
                                     sdms_code = :sdms_code,
                                     email = :email,
                                     phone = :phone,
                                     department = :department,
                                     role = :role,
                                     employment_type = :employment_type,
                                     gender = :gender,
                                     status = :status,
                                     hire_date = :hire_date,
                                     salary = :salary,
                                     address = :address,
                                     updated_at = CURRENT_TIMESTAMP
                                 WHERE id = :id AND school_id = :school_id'
                            );
                            $upsert->execute([
                                'first_name' => $formData['first_name'],
                                'last_name' => $formData['last_name'],
                                'sdms_code' => $employeeCodeValue,
                                'email' => $emailValue,
                                'phone' => $phoneValue,
                                'department' => $formData['department'],
                                'role' => $formData['role'],
                                'employment_type' => $formData['employment_type'],
                                'gender' => $formData['gender'],
                                'status' => $formData['status'],
                                'hire_date' => $hireDateValue,
                                'salary' => $salaryValue,
                                'address' => $formData['address'] !== '' ? $formData['address'] : null,
                                'id' => $existingId,
                                'school_id' => $selectedSchoolId,
                            ]);
                            if ($upsert->rowCount() > 0) {
                                scms_audit_log('staff_updated', 'staff_member', $existingId, [
                                    'school_id' => $selectedSchoolId,
                                    'updated_by' => $user['id'],
                                ]);
                                $notice = 'The staff record was updated successfully.';
                            } else {
                                $notice = 'No changes were made to the selected record.';
                            }
                            $editingStaffId = $existingId;
                        } else {
                            $insert = $database->prepare(
                                'INSERT INTO staff_members (
                                    school_id, first_name, last_name, sdms_code, email, phone,
                                    department, role, employment_type, gender, status, hire_date, salary, address
                                ) VALUES (
                                    :school_id, :first_name, :last_name, :sdms_code, :email, :phone,
                                    :department, :role, :employment_type, :gender, :status, :hire_date, :salary, :address
                                )'
                            );
                            $insert->execute([
                                'school_id' => $selectedSchoolId,
                                'first_name' => $formData['first_name'],
                                'last_name' => $formData['last_name'],
                                'sdms_code' => $employeeCodeValue,
                                'email' => $emailValue,
                                'phone' => $phoneValue,
                                'department' => $formData['department'],
                                'role' => $formData['role'],
                                'employment_type' => $formData['employment_type'],
                                'gender' => $formData['gender'],
                                'status' => $formData['status'],
                                'hire_date' => $hireDateValue,
                                'salary' => $salaryValue,
                                'address' => $formData['address'] !== '' ? $formData['address'] : null,
                            ]);
                            $notice = 'A new staff record was created successfully.';
                            $newStaffId = (int) $database->lastInsertId();
                            scms_audit_log('staff_created', 'staff_member', $newStaffId, [
                                'school_id' => $selectedSchoolId,
                                'created_by' => $user['id'],
                                'sdms_code' => $employeeCodeValue,
                            ]);
                            $formData['staff_id'] = (string) $newStaffId;
                            $editingStaffId = null;
                        }
                    } catch (PDOException $exception) {
                        error_log('SCMS staff management save error: ' . $exception->getMessage());
                        if ((int) $exception->getCode() === 23000) {
                            $error = 'This employee code is already assigned in the selected school.';
                        } else {
                            $error = 'The staff record could not be saved. Please try again later.';
                        }
                    }
                }
            }
        }
    }
}

$staffRows = [];
$staffQuery = 'SELECT s.*, schools.name AS school_name
               FROM staff_members s
               INNER JOIN schools ON schools.id = s.school_id';
$staffParams = [];

if ($selectedSchoolId > 0) {
    $staffQuery .= ' WHERE s.school_id = :school_id';
    $staffParams['school_id'] = $selectedSchoolId;
} else {
    $staffQuery .= ' WHERE 1=1';
}

if ($searchTerm !== '') {
    $staffQuery .= ' AND (
        s.first_name LIKE :search OR
        s.last_name LIKE :search OR
        s.sdms_code LIKE :search OR
        s.department LIKE :search OR
        s.email LIKE :search OR
        s.phone LIKE :search
    )';
    $staffParams['search'] = '%' . $searchTerm . '%';
}

$staffQuery .= ' ORDER BY s.last_name, s.first_name';
$staffStatement = $database->prepare($staffQuery);
$staffStatement->execute($staffParams);
$staffRows = $staffStatement->fetchAll();

$summaryCounts = [
    'total' => 0,
    'active' => 0,
    'on_leave' => 0,
    'suspended' => 0,
];
$departmentCounts = [];
$roleCounts = [];
$recentStaffRows = $staffRows;

foreach ($staffRows as $staffMember) {
    $summaryCounts['total']++;
    $status = (string) $staffMember['status'];
    if (array_key_exists($status, $summaryCounts)) {
        $summaryCounts[$status]++;
    }
    $department = (string) $staffMember['department'];
    $departmentCounts[$department] = ($departmentCounts[$department] ?? 0) + 1;
    $role = (string) $staffMember['role'];
    $roleCounts[$role] = ($roleCounts[$role] ?? 0) + 1;
}
arsort($departmentCounts);
usort($recentStaffRows, static fn (array $first, array $second): int => strcmp((string) $second['created_at'], (string) $first['created_at']));
$recentStaffRows = array_slice($recentStaffRows, 0, 4);

$schoolName = $selectedSchoolId === 0 ? 'All Schools' : 'School';
foreach ($schools as $school) {
    if ((int) $school['id'] === $selectedSchoolId) {
        $schoolName = $school['name'];
        break;
    }
}

$activeTab = (string) ($_GET['tab'] ?? 'staff');
$pendingRegistrations = [];
$pendingDocMap = [];
$pendingCount = 0;

try {
    $pendingQuery = 'SELECT r.*, schools.name AS school_name
                     FROM staff_registrations r
                     INNER JOIN schools ON schools.id = r.school_id
                     WHERE r.status = "pending"';
    $pendingParams = [];
    if ($selectedSchoolId > 0) {
        $pendingQuery .= ' AND r.school_id = :school_id';
        $pendingParams['school_id'] = $selectedSchoolId;
    }
    $pendingQuery .= ' ORDER BY r.created_at DESC';

    $pendingRegStmt = $database->prepare($pendingQuery);
    $pendingRegStmt->execute($pendingParams);
    $pendingRegistrations = $pendingRegStmt->fetchAll();
    $pendingCount = count($pendingRegistrations);

    if ($pendingCount > 0) {
        $regIds = array_column($pendingRegistrations, 'id');
        $placeholders = implode(',', array_fill(0, count($regIds), '?'));
        $docStmt = $database->prepare("SELECT * FROM staff_registration_documents WHERE registration_id IN ({$placeholders})");
        $docStmt->execute($regIds);
        foreach ($docStmt->fetchAll() as $doc) {
            $pendingDocMap[(int) $doc['registration_id']][] = $doc;
        }
    }
} catch (PDOException $e) {
    $pendingCount = 0;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Staff Management</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/dataTables.bootstrap5.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="stylesheet" href="assets/css/staff.css">
    <link rel="stylesheet" href="assets/css/staff_management.css">
</head>
<body class="staff-management-page">
    <?php include __DIR__ . '/sidebar.php'; ?>
    <div class="page-shell">
        <main class="content">
            <?php
            $topbarSearch = [
                'id' => 'staff-global-search',
                'form' => 'staff-search-form',
                'name' => 'search',
                'value' => $searchTerm,
                'label' => 'Search staff records',
                'placeholder' => 'Search schools, users, or anything...',
            ];
            include __DIR__ . '/includes/topbar.php';
            ?>

            <div class="page-header">
                <div>
                    <div class="breadcrumb" aria-label="Breadcrumb">
                        <i class="fa-solid fa-house" aria-hidden="true"></i>
                        <span>/</span>
                        <span>All Students &amp; Staff</span>
                        <span>/</span>
                        <span class="current">Staff</span>
                    </div>
                    <h1>Staff Management</h1>
                    <p>Manage all school staff members, add new staff, edit information, and assign roles.</p>
                </div>
                <div class="d-flex gap-2">
                    <a class="cta" href="staff_registrations.php<?= $selectedSchoolId > 0 ? '?school_id=' . (int)$selectedSchoolId : '' ?>" style="background:var(--sm-warning,#f59e0b);">
                        <i class="fa-solid fa-user-clock" aria-hidden="true"></i> Pending registrations
                        <?php if ($pendingCount > 0): ?>
                            <span class="badge bg-white text-dark ms-1"><?= (int) $pendingCount ?></span>
                        <?php endif; ?>
                    </a>
                    <a class="cta" href="add_staff.php<?= $selectedSchoolId > 0 ? '?school_id=' . (int) $selectedSchoolId : '' ?>">
                        <i class="fa-solid fa-plus" aria-hidden="true"></i> Add New Staff
                    </a>
                </div>
            </div>

            <div class="summary-grid">
                <div class="summary-card summary-total">
                    <span class="summary-icon"><i class="fa-solid fa-users" aria-hidden="true"></i></span>
                    <div class="summary-copy">
                        <span class="summary-label">Total Staff</span>
                        <strong class="summary-value"><?= (int) $summaryCounts['total'] ?></strong>
                        <span class="summary-footer"><i class="fa-solid fa-arrow-trend-up" aria-hidden="true"></i> All registered employees</span>
                    </div>
                </div>
                <div class="summary-card summary-active">
                    <span class="summary-icon"><i class="fa-solid fa-check" aria-hidden="true"></i></span>
                    <div class="summary-copy">
                        <span class="summary-label">Active Staff</span>
                        <strong class="summary-value"><?= (int) $summaryCounts['active'] ?></strong>
                        <span class="summary-footer">Currently active staff</span>
                    </div>
                </div>
                <div class="summary-card summary-leave">
                    <span class="summary-icon"><i class="fa-regular fa-clock" aria-hidden="true"></i></span>
                    <div class="summary-copy">
                        <span class="summary-label">On Leave</span>
                        <strong class="summary-value"><?= (int) $summaryCounts['on_leave'] ?></strong>
                        <span class="summary-footer">Currently on leave</span>
                    </div>
                </div>
                <div class="summary-card summary-suspended">
                    <span class="summary-icon"><i class="fa-solid fa-ban" aria-hidden="true"></i></span>
                    <div class="summary-copy">
                        <span class="summary-label">Suspended</span>
                        <strong class="summary-value"><?= (int) $summaryCounts['suspended'] ?></strong>
                        <span class="summary-footer">Suspended staff records</span>
                    </div>
                </div>
            </div>

            <?php if ($notice !== ''): ?>
                <div class="notice success" role="status"><?= scms_escape($notice) ?></div>
            <?php elseif ($error !== ''): ?>
                <div class="notice error" role="alert"><?= scms_escape($error) ?></div>
            <?php endif; ?>

            <div class="dashboard-grid">
                <div class="staff-main-column">
                    <form id="staff-search-form" method="get" action="staff_management.php">
                        <div class="filter-toolbar">
                            <label class="filter-search">
                                <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                                <input type="search" data-table-search placeholder="Search by name, employee ID, email, phone, or department" aria-label="Search staff list">
                            </label>
                            <select class="filter-select" name="school_id" aria-label="Filter by school" onchange="this.form.submit()">
                                <?php if ($isSuperAdmin): ?>
                                    <option value="0" <?= $selectedSchoolId === 0 ? 'selected' : '' ?>>All Schools</option>
                                <?php endif; ?>
                                <?php foreach ($schools as $school): ?>
                                    <option value="<?= (int) $school['id'] ?>" <?= (int) $school['id'] === $selectedSchoolId ? 'selected' : '' ?>>
                                        <?= scms_escape($school['name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <select class="filter-select" data-table-filter="6" aria-label="Filter by department">
                                <option value="">All Departments</option>
                                <?php foreach (array_keys($departmentCounts) as $department): ?>
                                    <option value="<?= scms_escape($department) ?>"><?= scms_escape($department) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <select class="filter-select" data-table-filter="7" aria-label="Filter by role">
                                <option value="">All Roles</option>
                                <?php foreach (array_keys($roleCounts) as $role): ?>
                                    <option value="<?= scms_escape(ucfirst(str_replace('_', ' ', $role))) ?>"><?= scms_escape(ucfirst(str_replace('_', ' ', $role))) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <select class="filter-select" data-table-filter="9" aria-label="Filter by status">
                                <option value="">All Statuses</option>
                                <?php foreach (['active', 'on_leave', 'suspended', 'inactive'] as $status): ?>
                                    <option value="<?= scms_escape(ucfirst(str_replace('_', ' ', $status))) ?>"><?= scms_escape(ucfirst(str_replace('_', ' ', $status))) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </form>

                    <section class="table-card">

                        <div class="card-header">
                            <h2 class="card-title">Staff List <span>(<?= (int) $summaryCounts['total'] ?>)</span></h2>
<div class="d-flex align-items-center gap-2">
                                <span class="school-label"><i class="fa-solid fa-school" aria-hidden="true"></i> <?= scms_escape($schoolName) ?></span>
                                <?php $printSchoolParam = $selectedSchoolId > 0 ? 'school_id=' . (int) $selectedSchoolId . '&' : ''; ?>
                                <a class="staff-table-print-btn d-print-none" href="staff_report_print.php?<?= $printSchoolParam ?><?= $searchTerm !== '' ? 'search=' . urlencode($searchTerm) . '&' : '' ?>autoprint=1" target="_blank" title="Open printable Staff Personnel Report">
                                    <i class="fa-solid fa-print" aria-hidden="true"></i> Print List
                                </a>
                                <a class="quick-action" href="student_report_print.php?<?= $printSchoolParam ?>autoprint=1" target="_blank" title="Open printable Student Personnel Report">
                                    <i class="fa-solid fa-print" aria-hidden="true"></i> Print Students
                                </a>
                            </div>
                        </div>
                    <div class="table-wrap">
                        <table id="staffTable" class="table table-hover staff-table" aria-label="Staff records table">
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th>Photo</th>
                                    <th>Name</th>
                                    <th>Email</th>
                                    <th>Phone</th>
                                    <th>Employee ID</th>
                                    <th>Department</th>
                                    <th>Role</th>
                                    <th>School</th>
                                    <th>Status</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($staffRows as $rowIndex => $staffMember): ?>
                                        <tr>
                                            <td class="row-number"><?= (int) $rowIndex + 1 ?></td>
                                            <td><img class="staff-photo" src="<?= scms_escape($staffMember['profile_image_path']) ?>" alt="" onerror="this.onerror=null;this.src='assets/images/staff-placeholder.svg';"></td>
                                            <td class="name-cell">
                                                <strong><?= scms_escape($staffMember['first_name'] . ' ' . $staffMember['last_name']) ?></strong>
                                            </td>
                                            <td class="staff-email">
                                                <?php if (!empty($staffMember['email']) && filter_var($staffMember['email'], FILTER_VALIDATE_EMAIL)): ?>
                                                    <a href="mailto:<?= scms_escape($staffMember['email']) ?>"><?= scms_escape($staffMember['email']) ?></a>
                                                <?php else: ?>
                                                    <?= scms_escape($staffMember['email'] ?? '-') ?>
                                                <?php endif; ?>
                                            </td>
                                            <td class="staff-phone">
                                                <?php if (!empty($staffMember['phone']) && scms_phone_number_is_valid((string) $staffMember['phone'])): ?>
                                                    <a href="tel:<?= scms_escape($staffMember['phone']) ?>"><?= scms_escape($staffMember['phone']) ?></a>
                                                <?php else: ?>
                                                    <?= scms_escape($staffMember['phone'] ?? '-') ?>
                                                <?php endif; ?>
                                            </td>
                                            <td class="employee-code"><?= scms_escape($staffMember['sdms_code']) ?></td>
                                            <td><?= scms_escape($staffMember['department']) ?></td>
                                            <td><span class="role-badge role-<?= scms_escape($staffMember['role']) ?>"><?= scms_escape(ucfirst(str_replace('_', ' ', $staffMember['role']))) ?></span></td>
                                            <td><?= scms_escape($staffMember['school_name']) ?></td>
                                            <td>
                                                <span class="pill <?= scms_escape($staffMember['status']) ?>"><?= scms_escape(str_replace('_', ' ', ucfirst($staffMember['status']))) ?></span>
                                            </td>
                                            <td>
                                                <div class="row-actions">
                                                    <a class="action-button" href="edit_staff.php?school_id=<?= (int) $staffMember['school_id'] ?>&amp;id=<?= (int) $staffMember['id'] ?>" aria-label="Edit <?= scms_escape($staffMember['first_name'] . ' ' . $staffMember['last_name']) ?>" title="Edit staff">
                                                        <i class="fa-solid fa-pen" aria-hidden="true"></i>
                                                    </a>
                                                    <form method="post" action="staff_management.php?school_id=<?= (int) $staffMember['school_id'] ?>" onsubmit="return confirm('Delete this staff record?');">
                                                        <input type="hidden" name="csrf_token" value="<?= scms_escape($csrfToken) ?>">
                                                        <input type="hidden" name="action" value="delete">
                                                        <input type="hidden" name="school_id" value="<?= (int) $staffMember['school_id'] ?>">
                                                        <input type="hidden" name="staff_id" value="<?= (int) $staffMember['id'] ?>">
                                                        <button class="action-button action-delete" type="submit" aria-label="Delete <?= scms_escape($staffMember['first_name'] . ' ' . $staffMember['last_name']) ?>" title="Delete staff">
                                                            <i class="fa-solid fa-trash-can" aria-hidden="true"></i>
                                                        </button>
                                                    </form>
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
                        <?php $schoolQs = $selectedSchoolId > 0 ? '?school_id=' . (int) $selectedSchoolId : ''; ?>
                        <?php if ($canImportStaff): ?>
                            <a class="quick-action primary-action" href="add_staff.php<?= $schoolQs ?>">
                                <i class="fa-solid fa-plus" aria-hidden="true"></i> Add New Staff
                            </a>
                        <?php endif; ?>
                        <?php if ($canImportStaff): ?>
                            <a class="quick-action" href="import_staff.php<?= $schoolQs ?>">
                                <i class="fa-solid fa-file-import" aria-hidden="true"></i> Import Staff (CSV)
                            </a>
                        <?php endif; ?>
                        <?php if ($canBulkUpdateStaff): ?>
                            <a class="quick-action" href="bulk_update_staff.php<?= $schoolQs ?>">
                                <i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i> Bulk Update
                            </a>
                        <?php endif; ?>
                        <a class="quick-action" href="#staffTable">
                            <i class="fa-regular fa-address-card" aria-hidden="true"></i> Browse Staff List
                        </a>
                        <?php $printSideParam = $selectedSchoolId > 0 ? 'school_id=' . (int) $selectedSchoolId . '&' : ''; ?>
                        <a class="quick-action" href="staff_report_print.php?<?= $printSideParam ?><?= $searchTerm !== '' ? 'search=' . urlencode($searchTerm) . '&' : '' ?>autoprint=1" target="_blank">
                            <i class="fa-solid fa-print" aria-hidden="true"></i> Print Staff List
                        </a>
                        <a class="quick-action" href="staff_management.php<?= $schoolQs ?>">
                            <i class="fa-solid fa-rotate-left" aria-hidden="true"></i> Clear Search
                        </a>
                    </section>

                    <section class="side-card department-card">
                        <h2 class="side-card-title">Staff by Department</h2>
                        <ul class="department-list">
                            <?php $departmentIndex = 0; ?>
                            <?php foreach ($departmentCounts as $department => $count): ?>
                                <?php if ($departmentIndex++ >= 6) { break; } ?>
                                <li>
                                    <span class="department-icon department-icon-<?= (int) (($departmentIndex - 1) % 5) ?>">
                                        <i class="fa-solid <?= ['fa-building', 'fa-chalkboard-user', 'fa-laptop', 'fa-kit-medical', 'fa-book'][($departmentIndex - 1) % 5] ?>" aria-hidden="true"></i>
                                    </span>
                                    <span class="department-name"><?= scms_escape($department) ?></span>
                                    <strong><?= (int) $count ?></strong>
                                </li>
                            <?php endforeach; ?>
                            <?php if ($departmentCounts === []): ?>
                                <li class="empty-state">No staff departments yet.</li>
                            <?php endif; ?>
                        </ul>
                    </section>

                    <section class="side-card recent-card">
                        <div class="side-card-heading">
                            <h2 class="side-card-title">Recent Staff Additions</h2>
                        </div>
                        <ul class="recent-list">
                            <?php foreach ($recentStaffRows as $staffMember): ?>
                                <li>
                                    <img src="<?= scms_escape($staffMember['profile_image_path']) ?>" alt="" onerror="this.onerror=null;this.src='assets/images/staff-placeholder.svg';">
                                    <span class="recent-copy">
                                        <strong><?= scms_escape($staffMember['first_name'] . ' ' . $staffMember['last_name']) ?></strong>
                                        <small><?= scms_escape($staffMember['department']) ?></small>
                                    </span>
                                    <time datetime="<?= scms_escape($staffMember['created_at']) ?>"><?= scms_escape(date('M j', strtotime((string) $staffMember['created_at']))) ?></time>
                                </li>
                            <?php endforeach; ?>
                            <?php if ($recentStaffRows === []): ?>
                                <li class="empty-state">No staff records to show.</li>
                            <?php endif; ?>
                        </ul>
                    </section>
                </aside>
            </div>
        </main>
    </div>
<script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.8/js/dataTables.bootstrap5.min.js"></script>
<script src="assets/js/staff.js"></script>
<script>
// AJAX search with debounce
(function() {
    var searchInput = document.querySelector('input[name="search"]');
    if (searchInput) {
        var debounceTimer;
        searchInput.addEventListener('input', function() {
            clearTimeout(debounceTimer);
            debounceTimer = setTimeout(function() {
                var form = document.getElementById('staff-search-form');
                if (form) form.submit();
            }, 500);
        });
    }

    function escapeRegex(value) {
        return value.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    }

    function applyFallbackTableFilters() {
        var rows = document.querySelectorAll('#staffTable tbody tr');
        var filters = Array.from(document.querySelectorAll('[data-table-filter]'));
        var searchVal = tableSearch ? tableSearch.value.trim().toLowerCase() : '';
        rows.forEach(function(row) {
            if (!row.cells || row.cells.length < 10) return;
            var matchesFilters = filters.every(function(f) {
                var expected = f.value.trim();
                if (expected === '') return true;
                var colIndex = parseInt(f.dataset.tableFilter, 10);
                var cell = row.cells[colIndex];
                var actual = cell ? cell.textContent.trim() : '';
                return actual.toLowerCase() === expected.toLowerCase();
            });
            var matchesSearch = searchVal === '' || row.textContent.toLowerCase().indexOf(searchVal) !== -1;
            row.style.display = (matchesFilters && matchesSearch) ? '' : 'none';
        });
    }

    document.querySelectorAll('[data-table-filter]').forEach(function(filter) {
        filter.addEventListener('change', function() {
            if (window.jQuery && jQuery.fn.DataTable && jQuery.fn.DataTable.isDataTable('#staffTable')) {
                var colIndex = parseInt(filter.dataset.tableFilter, 10);
                var val = filter.value.trim();
                var dt = jQuery('#staffTable').DataTable();
                if (val === '') {
                    dt.column(colIndex).search('', false, true).draw();
                } else {
                    dt.column(colIndex).search('^' + escapeRegex(val) + '$', true, false).draw();
                }
            } else {
                applyFallbackTableFilters();
            }
        });
    });

    var tableSearch = document.querySelector('[data-table-search]');
    if (tableSearch) {
        tableSearch.addEventListener('keydown', function(event) {
            if (event.key === 'Enter') event.preventDefault();
        });
        tableSearch.addEventListener('input', function() {
            if (window.jQuery && jQuery.fn.DataTable && jQuery.fn.DataTable.isDataTable('#staffTable')) {
                jQuery('#staffTable').DataTable().search(tableSearch.value).draw();
            } else {
                applyFallbackTableFilters();
            }
        });
    }
})();

// Toast notification helper
function showToast(message, type) {
    type = type || 'success';
    var toast = document.createElement('div');
    toast.className = 'toast toast-' + type;
    toast.textContent = message;
    document.body.appendChild(toast);
    setTimeout(function() { toast.remove(); }, 4000);
}

// Loading state for buttons
document.querySelectorAll('form').forEach(function(form) {
    form.addEventListener('submit', function() {
        var btn = form.querySelector('button[type="submit"]');
        if (btn) btn.classList.add('btn-loading');
    });
});
</script>
</body>
</html>
