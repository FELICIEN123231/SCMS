<?php
declare(strict_types=1);

/**
 * SCMS - User management list view.
 *
 * Presentation-only page: authorization, role loading, delete action handler,
 * and user list fetch. Create/edit are delegated to add_user.php and
 * edit_user.php respectively.
 */

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/includes/user_profile.php';

try {
    $currentUser = scms_require_auth();
} catch (PDOException $exception) {
    error_log('SCMS users database error: ' . $exception->getMessage());
    http_response_code(503);
    exit('User management is temporarily unavailable.');
}

if (!scms_has_permission('admin.users') || $currentUser['role'] !== 'super_admin') {
    http_response_code(403);
    exit('You do not have permission to manage user accounts.');
}

$database = scms_database();
$schoolId = scms_current_tenant();
$statuses = ['active', 'disabled'];

$roles = [];
$rolesStmt = $database->query('SELECT DISTINCT name FROM roles ORDER BY name');
foreach ($rolesStmt->fetchAll() as $r) {
    $roles[] = $r['name'];
}

// Handle delete (POST)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'delete' && scms_csrf_is_valid($_POST['csrf_token'] ?? null)) {
        $deleteId = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($deleteId === false || $deleteId === null) {
            $_SESSION['scms_flash_error'] = 'The selected account is invalid.';
        } elseif ($deleteId === $currentUser['id']) {
            $_SESSION['scms_flash_error'] = 'You cannot delete your own account.';
        } else {
            try {
                $database->beginTransaction();
                $targetStmt = $database->prepare(
                    'SELECT u.id, u.school_id, u.status, r.name AS role_name
                     FROM users u
                     LEFT JOIN roles r ON r.id = u.role_id
                     WHERE u.id = :id
                     FOR UPDATE'
                );
                $targetStmt->execute(['id' => $deleteId]);
                $target = $targetStmt->fetch();

                if ($target === false) {
                    $database->rollBack();
                    $_SESSION['scms_flash_error'] = 'The account no longer exists.';
                } elseif ($target['status'] === 'active' && $target['role_name'] === 'admin') {
                    $adminStmt = $database->prepare(
                        'SELECT COUNT(*)
                         FROM users u
                         JOIN roles r ON r.id = u.role_id
                         WHERE u.school_id = :school_id
                           AND u.status = \'active\'
                           AND r.name = \'admin\''
                    );
                    $adminStmt->execute(['school_id' => (int) $target['school_id']]);
                    if ((int) $adminStmt->fetchColumn() <= 1) {
                        $database->rollBack();
                        $_SESSION['scms_flash_error'] = 'The last active administrator cannot be deleted.';
                    }
                }

                if (!isset($_SESSION['scms_flash_error'])) {
                    $deleteStmt = $database->prepare('DELETE FROM users WHERE id = :id');
                    $deleteStmt->execute(['id' => $deleteId]);
                    if ($deleteStmt->rowCount() > 0) {
                        scms_audit_log('user.delete', 'user', $deleteId, ['deleted_by' => $currentUser['id']]);
                        $database->commit();
                        $_SESSION['scms_flash_success'] = 'The account was deleted.';
                    } else {
                        $database->rollBack();
                        $_SESSION['scms_flash_error'] = 'The account could not be deleted.';
                    }
                }
                if ($database->inTransaction()) {
                    $database->rollBack();
                }
            } catch (PDOException $exception) {
                if ($database->inTransaction()) {
                    $database->rollBack();
                }
                error_log('SCMS user delete database error: ' . $exception->getMessage());
                $_SESSION['scms_flash_error'] = $exception->getCode() === '23000'
                    ? 'That account is referenced by other records and cannot be deleted.'
                    : 'The account could not be deleted. Please try again.';
            }
        }
        header('Location: users.php');
        exit;
    } else {
        $_SESSION['scms_flash_error'] = 'Your session expired. Refresh the page and try again.';
        header('Location: users.php');
        exit;
    }
}

// Load users list
try {
    $schoolFilter = '';
    $usersParams = [];
    if ($currentUser['role'] !== 'super_admin') {
        $schoolFilter = 'WHERE u.school_id = :school_id';
        $usersParams['school_id'] = $schoolId;
    }

    $usersStmt = $database->prepare(
        "SELECT u.id, u.username, u.email, u.telephone_number, u.first_name, u.last_name, u.image_path,
                u.role_id, u.status, u.created_at, u.last_login_at, r.name AS role_name,
                s.name AS school_name
         FROM users u
         LEFT JOIN roles r ON r.id = u.role_id
         LEFT JOIN schools s ON s.id = u.school_id
         {$schoolFilter}
         ORDER BY u.last_name, u.first_name, u.id"
    );
    $usersStmt->execute($usersParams);
    $users = $usersStmt->fetchAll();
} catch (PDOException $exception) {
    error_log('SCMS user list database error: ' . $exception->getMessage());
    http_response_code(503);
    exit('User accounts could not be loaded from MySQL.');
}

$totalUsers = count($users);
$activeUsers = 0;
$disabledUsers = 0;
foreach ($users as $u) {
    if ($u['status'] === 'active') {
        $activeUsers++;
    } else {
        $disabledUsers++;
    }
}

$flashSuccess = $_SESSION['scms_flash_success'] ?? null;
$flashError = $_SESSION['scms_flash_error'] ?? null;
unset($_SESSION['scms_flash_success'], $_SESSION['scms_flash_error']);

$csrfToken = scms_csrf_token();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>User Management | SCMS</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/dataTables.bootstrap5.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="stylesheet" href="assets/css/staff.css">
    <link rel="stylesheet" href="assets/css/staff_management.css">
    <style>
        .users-page .content { padding: 10px 16px 18px; }
        .users-page .page-header { margin-bottom: 8px; gap: 8px; }
        .users-page .page-header h1 { font-size: 1rem; margin: 1px 0; }
        .users-page .page-header p { font-size: 0.68rem; margin: 0; }
        .users-page .breadcrumb { font-size: 0.62rem; margin-bottom: 2px; }
        .users-page-actions { display: flex; flex-wrap: wrap; gap: 5px; align-items: center; }
        .users-page .users-page-actions .cta,
        .users-page .users-page-actions .quick-action { padding: 4px 9px !important; font-size: 0.65rem !important; border-radius: 5px !important; }

        .users-summary-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap: 8px; margin-bottom: 8px; }
        .users-page .summary-card { padding: 6px 10px; gap: 8px; border-radius: 7px; }
        .users-page .summary-icon { width: 26px; height: 26px; font-size: 0.7rem; border-radius: 6px; }
        .users-page .summary-label { font-size: 0.6rem; }
        .users-page .summary-value { font-size: 0.9rem; line-height: 1.1; }
        .users-page .summary-footer { font-size: 0.58rem; }

        .users-page .filter-toolbar { padding: 6px 8px; gap: 6px; margin-bottom: 8px; border-radius: 7px; }
        .users-page .filter-search input,
        .users-page .filter-select { padding: 3px 6px; font-size: 0.65rem; min-height: 24px; }
        .users-page .filter-search { padding: 0 6px; min-height: 24px; }
        .users-page .filter-search i { font-size: 0.65rem; }

        .users-page .table-card { border-radius: 7px; }
        .users-page .table-card .card-header { padding: 6px 10px; }
        .users-page .table-card .card-title { font-size: 0.75rem; }
        .users-page .school-label { font-size: 0.62rem; padding: 2px 6px; }

        .users-table { width: 100% !important; border-collapse: collapse; }
        .users-page .users-table thead th { padding: 4px 6px; font-size: 0.58rem; letter-spacing: 0.03em; }
        .users-page .users-table tbody td { padding: 3px 6px; font-size: 0.63rem; line-height: 1.2; vertical-align: middle; }
        .users-page .users-table .staff-photo.user-profile-photo { width: 20px; height: 20px; }
        .users-page .users-table tbody td.name-cell { display: table-cell !important; }
        .users-page .users-table .name-cell strong { display: block; font-size: 0.72rem; font-weight: 700; color: var(--text-primary, var(--sm-text, #0f172a)) !important; text-decoration: none !important; border-bottom: 0 !important; line-height: 1.2; }
        .users-page .users-table .name-cell small { display: block; color: var(--sm-text-muted, #64748b); font-size: 0.58rem; text-decoration: none !important; }
        .users-contact-cell { max-width: 170px; word-break: break-word; }
        .users-contact-cell a { color: inherit; text-decoration: none; }
        .users-contact-cell a:hover { text-decoration: underline; color: var(--sm-primary, #2563eb); }
        .users-contact-cell small { display: block; color: var(--sm-text-muted, #64748b); font-size: 0.58rem; margin-top: 1px; }
        .users-page .users-table .role-badge,
        .users-page .users-table .pill { padding: 1px 5px; font-size: 0.58rem; }
        .users-last-login { font-size: 0.6rem; color: var(--sm-text-muted, #64748b); white-space: nowrap; }
        .users-school-cell { max-width: 135px; }
        .users-page .users-table .row-actions { gap: 3px; }
        .users-page .users-table .action-button { width: 20px; height: 20px; font-size: 0.6rem; border-radius: 4px; }

        .users-page .dataTables_wrapper .dataTables_length,
        .users-page .dataTables_wrapper .dataTables_info,
        .users-page .dataTables_wrapper .dataTables_paginate { font-size: 0.62rem; padding: 4px 10px; }
        .users-page .dataTables_wrapper .page-link { padding: 2px 6px; font-size: 0.62rem; }
    </style>
</head>
<body class="staff-management-page users-page">
    <?php include __DIR__ . '/sidebar.php'; ?>
    <div class="page-shell">
        <main class="content">
            <?php
            $topbarSearch = [
                'id' => 'users-global-search',
                'form' => 'user-search-form',
                'name' => 'search',
                'value' => $searchTerm ?? '',
                'label' => 'Search user accounts',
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
                        <span class="current">Users</span>
                    </div>
                    <h1>User Management</h1>
                    <p>Create, edit, enable, disable, and remove school user accounts.</p>
                </div>
                <div class="users-page-actions">
                    <a class="quick-action" href="user_report_print.php?autoprint=1" target="_blank" title="Open printable User Accounts Report" style="border:1px solid var(--sm-border);background:var(--sm-card-bg);border-radius:var(--sm-radius-sm);padding:9px 14px;text-decoration:none;color:inherit;">
                        <i class="fa-solid fa-print" aria-hidden="true"></i> Print List
                    </a>
                    <a class="cta" href="export_users.php" style="background:#0284c7;color:#ffffff;" title="Download complete user registry as CSV">
                        <i class="fa-solid fa-file-csv" aria-hidden="true"></i> Export CSV
                    </a>
                    <a class="cta" href="add_user.php">
                        <i class="fa-solid fa-plus" aria-hidden="true"></i> Add User
                    </a>
                </div>
            </div>

            <div class="summary-grid users-summary-grid">
                <div class="summary-card summary-total">
                    <span class="summary-icon"><i class="fa-solid fa-users" aria-hidden="true"></i></span>
                    <div class="summary-copy">
                        <span class="summary-label">Total Users</span>
                        <strong class="summary-value"><?= (int) $totalUsers ?></strong>
                        <span class="summary-footer"><i class="fa-solid fa-arrow-trend-up" aria-hidden="true"></i> All registered accounts</span>
                    </div>
                </div>
                <div class="summary-card summary-active">
                    <span class="summary-icon"><i class="fa-solid fa-check" aria-hidden="true"></i></span>
                    <div class="summary-copy">
                        <span class="summary-label">Active Users</span>
                        <strong class="summary-value"><?= (int) $activeUsers ?></strong>
                        <span class="summary-footer">Can sign in</span>
                    </div>
                </div>
                <div class="summary-card summary-disabled">
                    <span class="summary-icon"><i class="fa-solid fa-ban" aria-hidden="true"></i></span>
                    <div class="summary-copy">
                        <span class="summary-label">Disabled Users</span>
                        <strong class="summary-value"><?= (int) $disabledUsers ?></strong>
                        <span class="summary-footer">Cannot sign in</span>
                    </div>
                </div>
            </div>

            <?php if ($flashSuccess !== null || $flashError !== null): ?>
                <?php if ($flashSuccess !== null): ?>
                    <div class="notice success" role="status"><?= scms_escape($flashSuccess) ?></div>
                <?php endif; ?>
                <?php if ($flashError !== null): ?>
                    <div class="notice error" role="alert"><?= scms_escape($flashError) ?></div>
                <?php endif; ?>
            <?php endif; ?>

            <?php
            $schoolNames = [];
            foreach ($users as $u) {
                $sn = trim((string) ($u['school_name'] ?? ''));
                if ($sn !== '') {
                    $schoolNames[$sn] = true;
                }
            }
            $schoolNames = array_keys($schoolNames);
            sort($schoolNames, SORT_NATURAL | SORT_FLAG_CASE);
            ?>
            <div class="staff-main-column">
                <form id="user-search-form" method="get" action="users.php">
                    <div class="filter-toolbar">
                        <label class="filter-search">
                            <i class="fa-solid fa-magnifying-glass"></i>
                            <input type="search" data-table-search placeholder="Search by name, username, email, phone, or school" aria-label="Search users">
                        </label>
                        <select class="filter-select" data-table-filter="6" aria-label="Filter by role">
                            <option value="">All roles</option>
                            <?php foreach ($roles as $roleName): ?>
                                <option value="<?= scms_escape(ucfirst(str_replace('_', ' ', $roleName))) ?>"><?= scms_escape(ucfirst(str_replace('_', ' ', $roleName))) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <select class="filter-select" data-table-filter="7" aria-label="Filter by status">
                            <option value="">All statuses</option>
                            <?php foreach ($statuses as $status): ?>
                                <option value="<?= scms_escape(ucfirst($status)) ?>"><?= scms_escape(ucfirst($status)) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <select class="filter-select" data-table-filter="8" aria-label="Filter by school">
                            <option value="">All schools</option>
                            <?php foreach ($schoolNames as $schoolLabel): ?>
                                <option value="<?= scms_escape($schoolLabel) ?>"><?= scms_escape($schoolLabel) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </form>

                <section class="table-card">
                    <div class="card-header">
                        <h2 class="card-title">User Accounts <span>(<?= (int) $totalUsers ?>)</span></h2>
                        <span class="school-label"><i class="fa-solid fa-school" aria-hidden="true"></i> <?= scms_escape($currentUser['role'] === 'super_admin' ? 'All Registered Schools' : 'Your School') ?></span>
                    </div>
                    <div class="table-wrap">
                        <table id="usersTable" class="table table-hover staff-table users-table" aria-label="User accounts">
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th>Photo</th>
                                    <th>Name</th>
                                    <th>Username</th>
                                    <th>Email</th>
                                    <th>Phone</th>
                                    <th>Role</th>
                                    <th>Status</th>
                                    <th>School</th>
                                    <th>Last Login</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($users as $rowIndex => $user): ?>
                                <?php
                                $profileImage = scms_user_profile_image_url($user['image_path'] ?? null);

                                $roleName   = $user['role_name'] !== null ? (string) $user['role_name'] : 'Unknown';
                                $roleLabel  = ucfirst(str_replace('_', ' ', $roleName));
                                $statusLabel = ucfirst((string) $user['status']);
                                $userName   = trim($user['first_name'] . ' ' . $user['last_name']);
                                ?>
                                <tr>
                                    <td class="row-number"><?= (int) $rowIndex + 1 ?></td>
                                    <td>
                                        <img class="staff-photo user-profile-photo"
                                             src="<?= scms_escape($profileImage) ?>"
                                             alt="Profile photo of <?= scms_escape($userName) ?>"
                                             loading="lazy"
                                             onerror="this.onerror=null;this.src='assets/images/user-placeholder.svg';">
                                    </td>
                                    <td class="name-cell">
                                        <strong><?= scms_escape($userName) ?></strong>
                                    </td>
                                    <td><?= scms_escape($user['username']) ?></td>
                                    <td class="users-contact-cell"><?= scms_escape($user['email']) ?></td>
                                    <td style="white-space:nowrap;">
                                        <?php if (!empty($user['telephone_number']) && scms_phone_number_is_valid((string) $user['telephone_number'])): ?>
                                            <a href="tel:<?= scms_escape($user['telephone_number']) ?>" style="color:inherit;text-decoration:none;"><?= scms_escape($user['telephone_number']) ?></a>
                                        <?php else: ?>
                                            <?= scms_escape($user['telephone_number'] ?: '-') ?>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="role-badge role-<?= scms_escape(str_replace(' ', '_', strtolower($roleLabel))) ?>">
                                            <?= scms_escape($roleLabel) ?>
                                        </span>
                                    </td>
                                    <td>
                                        <span class="pill <?= scms_escape($user['status']) ?>">
                                            <?= scms_escape($statusLabel) ?>
                                        </span>
                                    </td>
                                    <td class="users-school-cell">
                                        <?= scms_escape(!empty($user['school_name']) ? (string) $user['school_name'] : 'System') ?>
                                    </td>
                                    <td class="users-last-login">
                                        <?= !empty($user['last_login_at']) ? date('M j, Y h:i A', strtotime((string) $user['last_login_at'])) : '<span style="color:#94a3b8;">Never</span>' ?>
                                    </td>
                                    <td>
                                        <div class="row-actions">
                                            <a class="action-button"
                                               href="edit_user.php?edit=<?= (int) $user['id'] ?>"
                                               aria-label="Edit <?= scms_escape($userName) ?>"
                                               title="Edit account">
                                                <i class="fa-solid fa-pen" aria-hidden="true"></i>
                                            </a>
                                            <?php if ((int) $user['id'] !== $currentUser['id']): ?>
                                                <form method="post" action="users.php"
                                                      onsubmit="return confirm('Delete this user account?');">
                                                    <input type="hidden" name="csrf_token" value="<?= scms_escape($csrfToken) ?>">
                                                    <input type="hidden" name="action" value="delete">
                                                    <input type="hidden" name="id" value="<?= (int) $user['id'] ?>">
                                                    <button class="action-button action-delete" type="submit"
                                                            aria-label="Delete <?= scms_escape($userName) ?>"
                                                            title="Delete account">
                                                        <i class="fa-solid fa-trash-can" aria-hidden="true"></i>
                                                    </button>
                                                </form>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            <?php if ($totalUsers === 0): ?>
                                <tr>
                                    <td colspan="11" class="text-center py-4 text-muted">No user accounts found.</td>
                                </tr>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </section>
            </div>
        </main>
    </div>
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.8/js/dataTables.bootstrap5.min.js"></script>
    <script>
    (function() {
        var usersTableInstance = null;
        if (window.jQuery && jQuery.fn.DataTable && document.querySelectorAll('#usersTable tbody tr td').length > 1) {
            usersTableInstance = jQuery('#usersTable').DataTable({
                responsive: false,
                pageLength: 15,
                lengthMenu: [[10, 15, 25, 50, -1], [10, 15, 25, 50, 'All']],
                order: [[2, 'asc']],
                language: {
                    emptyTable: 'No user accounts found.',
                    zeroRecords: 'No matching user accounts found.'
                },
                columnDefs: [{ orderable: false, targets: [0, 1, 10] }]
            });
        }

        function escapeRegex(value) {
            return value.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        }

        var tableSearch = document.querySelector('[data-table-search]');
        var globalSearch = document.getElementById('users-global-search');

        function applyFallbackFilters() {
            var rows = document.querySelectorAll('#usersTable tbody tr');
            var filters = Array.from(document.querySelectorAll('[data-table-filter]'));
            var searchVal = tableSearch ? tableSearch.value.trim().toLowerCase() : '';
            rows.forEach(function(row) {
                if (!row.cells || row.cells.length < 11) return;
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
                if (usersTableInstance) {
                    var colIndex = parseInt(filter.dataset.tableFilter, 10);
                    var val = filter.value.trim();
                    if (val === '') {
                        usersTableInstance.column(colIndex).search('', false, true).draw();
                    } else {
                        usersTableInstance.column(colIndex).search('^' + escapeRegex(val) + '$', true, false).draw();
                    }
                } else {
                    applyFallbackFilters();
                }
            });
        });

        function handleSearchInput(source) {
            var value = source.value;
            [tableSearch, globalSearch].forEach(function(input) {
                if (input && input !== source) input.value = value;
            });
            if (usersTableInstance) {
                usersTableInstance.search(value).draw();
            } else {
                applyFallbackFilters();
            }
        }

        [tableSearch, globalSearch].forEach(function(input) {
            if (!input) return;
            input.addEventListener('keydown', function(event) {
                if (event.key === 'Enter') event.preventDefault();
            });
            input.addEventListener('input', function() {
                handleSearchInput(input);
            });
        });
    })();

    function showToast(message, type) {
        type = type || 'success';
        var toast = document.createElement('div');
        toast.className = 'toast toast-' + type;
        toast.textContent = message;
        document.body.appendChild(toast);
        setTimeout(function() { toast.remove(); }, 4000);
    }

    document.querySelectorAll('form').forEach(function(form) {
        form.addEventListener('submit', function() {
            var btn = form.querySelector('button[type="submit"]');
            if (btn) btn.classList.add('btn-loading');
        });
    });
    </script>
</body>
</html>
