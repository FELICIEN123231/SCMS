<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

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
$roles = [];
$rolesStmt = $database->prepare('SELECT id, name FROM roles WHERE school_id = :school_id ORDER BY name');
$rolesStmt->execute(['school_id' => $schoolId]);
foreach ($rolesStmt->fetchAll() as $r) {
    $roles[$r['id']] = $r['name'];
}
$statuses = ['active', 'disabled'];
$error = '';
$success = '';
$formUser = [
    'id' => '',
    'username' => '',
    'email' => '',
    'first_name' => '',
    'last_name' => '',
    'role' => 'staff',
    'status' => 'active',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $formUser['id'] = is_string($_POST['id'] ?? null) ? trim($_POST['id']) : '';
    $formUser['username'] = is_string($_POST['username'] ?? null) ? trim($_POST['username']) : '';
    $formUser['email'] = is_string($_POST['email'] ?? null) ? trim($_POST['email']) : '';
    $formUser['first_name'] = is_string($_POST['first_name'] ?? null) ? trim($_POST['first_name']) : '';
    $formUser['last_name'] = is_string($_POST['last_name'] ?? null) ? trim($_POST['last_name']) : '';
    $formUser['role'] = is_string($_POST['role'] ?? null) ? $_POST['role'] : '';
    $formUser['status'] = is_string($_POST['status'] ?? null) ? $_POST['status'] : '';
    $password = $_POST['password'] ?? '';

    if (!scms_csrf_is_valid($_POST['csrf_token'] ?? null)) {
        $error = 'Your session expired. Refresh the page and try again.';
    } elseif (
        $formUser['username'] === ''
        || strlen($formUser['username']) > 100
        || $formUser['first_name'] === ''
        || strlen($formUser['first_name']) > 80
        || $formUser['last_name'] === ''
        || strlen($formUser['last_name']) > 80
        || strlen($formUser['email']) > 254
        || !filter_var($formUser['email'], FILTER_VALIDATE_EMAIL)
        || !isset($roles[(int) $formUser['role']])
        || !in_array($formUser['status'], $statuses, true)
        || !is_string($password)
        || strlen($password) > 4096
        || ($formUser['id'] === '' && strlen($password) < 12)
        || ($password !== '' && strlen($password) < 12)
    ) {
        $error = 'Check the account fields. New passwords must contain at least 12 characters.';
    } elseif ($formUser['id'] !== '' && (!ctype_digit($formUser['id']) || (int) $formUser['id'] < 1)) {
        $error = 'The selected account is invalid.';
    } else {
        try {
            if ($formUser['id'] === '') {
                $statement = $database->prepare(
                    'INSERT INTO users (school_id, username, email, first_name, last_name, image_path, telephone_number, password_hash, role_id, status)
                     VALUES (:school_id, :username, :email, :first_name, :last_name, :image_path, :telephone_number, :password_hash, :role_id, :status)'
                );
                $statement->execute([
                    'school_id' => $schoolId,
                    'username' => $formUser['username'],
                    'email' => $formUser['email'],
                    'first_name' => $formUser['first_name'],
                    'last_name' => $formUser['last_name'],
                    'image_path' => null,
                    'telephone_number' => null,
                    'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                    'role_id' => (int) $formUser['role'],
                    'status' => $formUser['status'],
                ]);
                $success = 'The account was created.';
            } else {
                $id = (int) $formUser['id'];
                if ($id === $currentUser['id'] && ($formUser['status'] !== 'active' || $formUser['role'] !== 'admin')) {
                    $error = 'You cannot disable or demote your own active administrator account.';
                } else {
                    $database->beginTransaction();
                    $existingStatement = $database->prepare(
                        'SELECT role, status FROM users WHERE id = :id FOR UPDATE'
                    );
                    $existingStatement->execute(['id' => $id]);
                    $existingUser = $existingStatement->fetch();

                    if ($existingUser === false) {
                        $database->rollBack();
                        $error = 'The account no longer exists.';
                    } elseif (
                        $existingUser['role'] === 'admin'
                        && $existingUser['status'] === 'active'
                        && ($formUser['role'] !== 'admin' || $formUser['status'] !== 'active')
                    ) {
                        $activeAdminRows = $database->query(
                            "SELECT id FROM users WHERE role = 'admin' AND status = 'active' FOR UPDATE"
                        )->fetchAll(PDO::FETCH_COLUMN);
                        $activeAdmins = count($activeAdminRows);
                        if ($activeAdmins <= 1) {
                            $database->rollBack();
                            $error = 'The last active administrator cannot be demoted or disabled.';
                        }
                    }

                    if ($error === '') {
                        $statement = $database->prepare(
                                'UPDATE users
                                 SET username = :username,
                                     email = :email,
                                     first_name = :first_name,
                                     last_name = :last_name,
                                     image_path = :image_path,
                                     telephone_number = :telephone_number,
                                     role_id = :role_id,
                                     status = :status
                                 WHERE id = :id AND school_id = :school_id'
                        );
                        $statement->execute([
                                'username' => $formUser['username'],
                                'email' => $formUser['email'],
                                'first_name' => $formUser['first_name'],
                                'last_name' => $formUser['last_name'],
                                'image_path' => null,
                                'telephone_number' => null,
                                'role_id' => (int) $formUser['role'],
                                'status' => $formUser['status'],
                                'id' => $id,
                                'school_id' => $schoolId,
                            ]);

                        if ($password !== '') {
                            $passwordUpdate = $database->prepare('UPDATE users SET password_hash = :password_hash WHERE id = :id');
                            $passwordUpdate->execute([
                                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                                'id' => $id,
                            ]);
                        }

                        $database->commit();
                        $success = 'The account was updated.';
                    }
                }
            }
        } catch (PDOException $exception) {
            if ($database->inTransaction()) {
                $database->rollBack();
            }
            error_log('SCMS user management database error: ' . $exception->getMessage());
            $error = $exception->getCode() === '23000'
                ? 'That username or email is already exist.'
                : 'The account could not be saved. Please try again.';
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['edit'])) {
    $editId = filter_input(INPUT_GET, 'edit', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($editId === false || $editId === null) {
        http_response_code(400);
        exit('Invalid account identifier.');
    }

    $editStatement = $database->prepare(
        'SELECT id, username, email, first_name, last_name, role_id, status FROM users WHERE id = :id AND school_id = :school_id'
    );
    $editStatement->execute(['id' => $editId, 'school_id' => $schoolId]);
    $editUser = $editStatement->fetch();
    if ($editUser === false) {
        http_response_code(404);
        exit('Account not found.');
    }
    $formUser = array_merge($formUser, $editUser);
    $formUser['role'] = (string) $editUser['role_id'];
}

try {
    $users = $database->prepare(
        'SELECT u.id, u.username, u.email, u.first_name, u.last_name, u.role_id, u.status, u.created_at, r.name as role_name
         FROM users u
         JOIN roles r ON r.id = u.role_id
         WHERE u.school_id = :school_id
         ORDER BY u.last_name, u.first_name, u.id'
    );
    $users->execute(['school_id' => $schoolId]);
    $users = $users->fetchAll();
} catch (PDOException $exception) {
    error_log('SCMS user list database error: ' . $exception->getMessage());
    http_response_code(503);
    exit('User accounts could not be loaded from MySQL.');
}

$csrfToken = scms_csrf_token();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#102a43">
  <title>User management | SCMS</title>
  <link rel="stylesheet" href="assets/css/normalize.css">
  <link rel="stylesheet" href="styles.css">
  <link rel="stylesheet" href="login.css">
</head>
<body class="auth-page">
  <header class="site-header auth-header">
    <div class="container header-inner">
      <a class="brand" href="dashboard.php" aria-label="SCMS dashboard">
        <span class="brand-mark" aria-hidden="true"><svg viewBox="0 0 40 40" fill="none"><path d="M20 4 35 12.5v15L20 36 5 27.5v-15L20 4Z" fill="currentColor" opacity=".15"/><path d="M12 27V14h3.2l4.8 6.2 4.8-6.2H28v13h-3.5v-7.5L20 25l-4.5-5.5V27H12Z" fill="currentColor"/></svg></span>
        <span class="brand-copy"><strong>SCMS</strong><small>School ID management</small></span>
      </a>
      <a class="auth-home-link" href="dashboard.php"><span aria-hidden="true">←</span> Dashboard</a>
    </div>
  </header>
  <main class="users-main">
    <div class="users-heading">
      <div><span class="auth-eyebrow"><span></span> Administrator tools</span><h1>Manage <span>users</span></h1><p>Accounts and role assignments are read from and saved directly to MySQL.</p></div>
      <a class="users-back-link" href="dashboard.php">Back to dashboard</a>
    </div>
    <?php if ($error !== ''): ?><div class="users-alert" role="alert"><?= scms_escape($error) ?></div><?php endif; ?>
    <?php if ($success !== ''): ?><div class="users-success" role="status"><?= scms_escape((string) $success) ?></div><?php endif; ?>
    <div class="users-layout">
      <section class="users-panel">
        <h2><?= $formUser['id'] === '' ? 'Create an account' : 'Edit account' ?></h2>
        <p class="users-panel-hint">Set a password for new accounts. Leave it blank when editing to keep the current password.</p>
        <form method="post" action="users.php" class="users-form">
          <input type="hidden" name="csrf_token" value="<?= scms_escape($csrfToken) ?>">
          <input type="hidden" name="id" value="<?= scms_escape($formUser['id']) ?>">
          <label>First name<input name="first_name" maxlength="80" value="<?= scms_escape($formUser['first_name']) ?>" required></label>
          <label>Last name<input name="last_name" maxlength="80" value="<?= scms_escape($formUser['last_name']) ?>" required></label>
          <label>Username<input name="username" maxlength="100" value="<?= scms_escape($formUser['username']) ?>" required></label>
          <label>Email<input name="email" type="email" maxlength="254" value="<?= scms_escape($formUser['email']) ?>" required></label>
          <label>Role<select name="role"><?php foreach ($roles as $roleId => $roleName): ?><option value="<?= (int) $roleId ?>"<?= (int) $formUser['role'] === $roleId ? ' selected' : '' ?>><?= scms_escape(ucfirst(str_replace('_', ' ', $roleName))) ?></option><?php endforeach; ?></select></label>
          <label>Status<select name="status"><?php foreach ($statuses as $status): ?><option value="<?= scms_escape($status) ?>"<?= $formUser['status'] === $status ? ' selected' : '' ?>><?= scms_escape(ucfirst($status)) ?></option><?php endforeach; ?></select></label>
          <label>Password<input name="password" type="password" minlength="12" maxlength="4096" autocomplete="new-password"<?= $formUser['id'] === '' ? ' required' : '' ?>></label>
          <button class="sign-in-button" type="submit"><?= $formUser['id'] === '' ? 'Create account' : 'Save account' ?><span aria-hidden="true">→</span></button>
          <?php if ($formUser['id'] !== ''): ?><a class="users-cancel" href="users.php">Cancel edit</a><?php endif; ?>
        </form>
      </section>
      <section class="users-panel users-list-panel">
        <div class="users-list-heading"><div><h2>System accounts</h2><p><?= count($users) ?> account<?= count($users) === 1 ? '' : 's' ?> in MySQL</p></div></div>
        <div class="users-table-wrap">
          <table class="users-table">
            <thead><tr><th>Name / username</th><th>Email</th><th>Role</th><th>Status</th><th>Action</th></tr></thead>
            <tbody>
            <?php foreach ($users as $listedUser): ?>
              <tr>
                <td><strong><?= htmlspecialchars($listedUser['first_name'] . ' ' . $listedUser['last_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></strong><small>@<?= htmlspecialchars($listedUser['username'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></small></td>
                <td><?= scms_escape($listedUser['email']) ?></td>
                <td><?= scms_escape(ucfirst(str_replace('_', ' ', $listedUser['role_name']))) ?></td>
                <td><span class="user-status status-<?= htmlspecialchars($listedUser['status'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"><?= htmlspecialchars(ucfirst($listedUser['status']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span></td>
                <td><a class="users-edit-link" href="users.php?edit=<?= (int) $listedUser['id'] ?>">Edit</a></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </section>
    </div>
  </main>
</body>
</html>
