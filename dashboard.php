<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
$user = scms_require_auth();

$roleLabels = [
    'admin' => 'Administrator',
    'registrar' => 'Registrar',
    'staff' => 'Staff',
];
$roleLabel = $roleLabels[$user['role']] ?? 'Authorized user';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#102a43">
  <title>Dashboard | SCMS</title>
  <link rel="stylesheet" href="styles.css">
  <link rel="stylesheet" href="login.css">
</head>
<body class="auth-page">
  <header class="site-header auth-header">
    <div class="container header-inner">
      <a class="brand" href="home.php" aria-label="SCMS home">
        <span class="brand-mark" aria-hidden="true">
          <svg viewBox="0 0 40 40" fill="none"><path d="M20 4 35 12.5v15L20 36 5 27.5v-15L20 4Z" fill="currentColor" opacity=".15"/><path d="M12 27V14h3.2l4.8 6.2 4.8-6.2H28v13h-3.5v-7.5L20 25l-4.5-5.5V27H12Z" fill="currentColor"/></svg>
        </span>
        <span class="brand-copy"><strong>SCMS</strong><small>School ID management</small></span>
      </a>
      <?php if ($user['role'] === 'admin'): ?>
        <a class="users-nav-link" href="users.php">Manage users</a>
      <?php endif; ?>
      <form action="logout.php" method="post">
        <input type="hidden" name="csrf_token" value="<?= scms_escape(scms_csrf_token()) ?>">
        <button class="logout-button" type="submit">Sign out <span aria-hidden="true">↗</span></button>
      </form>
    </div>
  </header>
  <main class="dashboard-main">
    <section class="dashboard-card">
      <span class="dashboard-mark" aria-hidden="true">✓</span>
      <span class="auth-eyebrow"><span></span> Secure workspace</span>
      <h1>Welcome, <span><?= scms_escape($user['first_name'] . ' ' . $user['last_name']) ?></span></h1>
      <p class="dashboard-role"><?= scms_escape($roleLabel) ?> account</p>
      <div class="dashboard-notice">
        <strong>You are signed in.</strong>
        <p>Your account role has been recognized. Student, staff, and card-management modules can be connected here as they are implemented.</p>
      </div>
      <a class="dashboard-home-link" href="home.php">Return to the public home page <span aria-hidden="true">→</span></a>
    </section>
  </main>
</body>
</html>
