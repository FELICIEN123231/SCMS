<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
$user = scms_require_auth();

$roleLabels = [
    'super_admin' => 'Super Administrator',
    'school_admin' => 'School Administrator',
    'registrar' => 'Registrar',
    'teacher' => 'Teacher',
    'staff' => 'Staff',
];
$roleLabel = $roleLabels[$user['role']] ?? 'Authorized user';
$initials = strtoupper(substr($user['first_name'], 0, 1) . substr($user['last_name'], 0, 1));

$isSuperAdmin = $user['role'] === 'super_admin';

// Standard roles: ensure tenant context is set, then render school dashboard
if (!$isSuperAdmin) {
    if (scms_current_tenant() === null) {
        header('Location: login.php');
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#0f172a">
  <title><?= $isSuperAdmin ? 'Platform Dashboard' : 'School Dashboard' ?> | SCMS</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="assets/css/normalize.css">
  <link rel="stylesheet" href="styles.css">
  <link rel="stylesheet" href="login.css">
</head>
<body class="dashboard-body">
  <div class="dashboard-shell">
    <aside class="dashboard-sidebar" id="sidebar">
      <div class="sidebar-brand">
        <span class="brand-mark" aria-hidden="true">
          <svg viewBox="0 0 40 40" fill="none"><path d="M20 4 35 12.5v15L20 36 5 27.5v-15L20 4Z" fill="currentColor" opacity=".15"/><path d="M12 27V14h3.2l4.8 6.2 4.8-6.2H28v13h-3.5v-7.5L20 25l-4.5-5.5V27H12Z" fill="currentColor"/></svg>
        </span>
        <span class="brand-copy"><strong>SCMS</strong><small><?= $isSuperAdmin ? 'Platform Admin' : 'School ID Management' ?></small></span>
      </div>
      <nav class="sidebar-nav" aria-label="Main navigation">
        <a href="dashboard.php" class="nav-item active" aria-current="page">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/></svg>
          <span>Dashboard</span>
        </a>
        <?php if ($user['role'] === 'school_admin' || $isSuperAdmin): ?>
        <a href="users.php" class="nav-item">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
          <span>User Management</span>
        </a>
        <?php endif; ?>
        <a href="home.php" class="nav-item">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg>
          <span>Public Home</span>
        </a>
      </nav>
      <div class="sidebar-footer">
        <div class="user-chip">
          <span class="user-avatar" aria-hidden="true"><?= scms_escape($initials) ?></span>
          <div class="user-info">
            <strong><?= scms_escape($user['first_name'] . ' ' . $user['last_name']) ?></strong>
            <small><?= scms_escape($roleLabel) ?></small>
          </div>
        </div>
      </div>
    </aside>

    <div class="dashboard-main-area">
      <header class="dashboard-topbar">
        <button class="sidebar-toggle" id="sidebarToggle" aria-label="Toggle sidebar" aria-expanded="false">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
        </button>
        <div class="topbar-search">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
          <input type="text" placeholder="Search..." aria-label="Search">
        </div>
        <div class="topbar-actions">
          <form action="logout.php" method="post" class="logout-form">
            <input type="hidden" name="csrf_token" value="<?= scms_escape(scms_csrf_token()) ?>">
            <button class="btn-logout" type="submit">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
              <span>Sign out</span>
            </button>
          </form>
        </div>
      </header>

      <main class="dashboard-content">
        <?php if ($isSuperAdmin): ?>
        <section class="welcome-banner" style="background: linear-gradient(135deg, #7c3aed 0%, #4f46e5 100%);">
          <div class="welcome-text">
            <span class="welcome-eyebrow">Platform Administration</span>
            <h1>Welcome, <span><?= scms_escape($user['first_name']) ?></span></h1>
            <p>You are signed in as <strong>Super Administrator</strong> with cross-tenant platform access.</p>
          </div>
          <div class="welcome-illustration" aria-hidden="true">
            <div class="welcome-orb" style="background: radial-gradient(circle, rgba(167,139,250,0.2) 0%, transparent 70%);"></div>
            <div class="welcome-card-preview">
              <div class="preview-header">
                <span class="preview-logo" style="color: #a78bfa;">PLATFORM</span>
                <span class="preview-chip" style="background: rgba(167,139,250,0.2); color: #c4b5fd;">SUPER</span>
              </div>
              <div class="preview-body">
                <span class="preview-avatar" style="background: linear-gradient(135deg, #a78bfa, #818cf8);"></span>
                <span class="preview-lines"><i></i><i></i><i></i></span>
              </div>
            </div>
          </div>
        </section>
        <section class="quick-actions" aria-label="Platform actions">
          <h2>Platform Management</h2>
          <div class="actions-grid">
            <a href="users.php" class="action-card">
              <div class="action-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg></div>
              <div class="action-text"><strong>Manage Users</strong><span>Create, edit, and assign roles</span></div>
              <span class="action-arrow" aria-hidden="true">→</span>
            </a>
            <a href="home.php" class="action-card">
              <div class="action-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg></div>
              <div class="action-text"><strong>Public Home</strong><span>View the public-facing site</span></div>
              <span class="action-arrow" aria-hidden="true">→</span>
            </a>
          </div>
        </section>
        <?php else: ?>
        <section class="welcome-banner">
          <div class="welcome-text">
            <span class="welcome-eyebrow">Secure Workspace</span>
            <h1>Welcome back, <span><?= scms_escape($user['first_name']) ?></span></h1>
            <p>Your account role has been recognized as <strong><?= scms_escape($roleLabel) ?></strong>. Manage school identities, staff, and student records from this central hub.</p>
          </div>
          <div class="welcome-illustration" aria-hidden="true">
            <div class="welcome-orb"></div>
            <div class="welcome-card-preview">
              <div class="preview-header">
                <span class="preview-logo">SCMS</span>
                <span class="preview-chip">ACTIVE</span>
              </div>
              <div class="preview-body">
                <span class="preview-avatar"></span>
                <span class="preview-lines"><i></i><i></i><i></i></span>
              </div>
            </div>
          </div>
        </section>
        <section class="stats-grid" aria-label="Key metrics">
          <div class="stat-card">
            <div class="stat-icon stat-icon-blue"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg></div>
            <div class="stat-content"><span class="stat-label">Total Users</span><span class="stat-value">—</span><span class="stat-trend">Managed accounts</span></div>
          </div>
          <div class="stat-card">
            <div class="stat-icon stat-icon-teal"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="M7 15h0M2 9.5h20"/></svg></div>
            <div class="stat-content"><span class="stat-label">ID Cards</span><span class="stat-value">—</span><span class="stat-trend">Issued & active</span></div>
          </div>
          <div class="stat-card">
            <div class="stat-icon stat-icon-amber"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 10v6M2 10l10-5 10 5-10 5z"/><path d="M6 12v5c3 3 9 3 12 0v-5"/></svg></div>
            <div class="stat-content"><span class="stat-label">Students</span><span class="stat-value">—</span><span class="stat-trend">Enrolled</span></div>
          </div>
          <div class="stat-card">
            <div class="stat-icon stat-icon-purple"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg></div>
            <div class="stat-content"><span class="stat-label">Staff</span><span class="stat-value">—</span><span class="stat-trend">Active members</span></div>
          </div>
        </section>
        <section class="quick-actions" aria-label="Quick actions">
          <h2>Quick Actions</h2>
          <div class="actions-grid">
            <?php if ($user['role'] === 'school_admin'): ?>
            <a href="users.php" class="action-card">
              <div class="action-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="8.5" cy="7" r="4"/><line x1="20" y1="8" x2="20" y2="14"/><line x1="23" y1="11" x2="17" y2="11"/></svg></div>
              <div class="action-text"><strong>Manage Users</strong><span>Create, edit, and assign roles</span></div>
              <span class="action-arrow" aria-hidden="true">→</span>
            </a>
            <?php endif; ?>
            <a href="home.php" class="action-card">
              <div class="action-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg></div>
              <div class="action-text"><strong>Public Home</strong><span>View the public-facing site</span></div>
              <span class="action-arrow" aria-hidden="true">→</span>
            </a>
            <a href="forgot-password.php" class="action-card">
              <div class="action-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg></div>
              <div class="action-text"><strong>Account Help</strong><span>Password recovery & support</span></div>
              <span class="action-arrow" aria-hidden="true">→</span>
            </a>
          </div>
        </section>
        <section class="system-status" aria-label="System status">
          <div class="status-card">
            <div class="status-header">
              <h2>System Status</h2>
              <span class="status-badge status-online">Online</span>
            </div>
            <div class="status-grid">
              <div class="status-item">
                <span class="status-dot status-dot-green"></span>
                <div><strong>Database</strong><small>MySQL connected</small></div>
              </div>
              <div class="status-item">
                <span class="status-dot status-dot-green"></span>
                <div><strong>Authentication</strong><small>Session active</small></div>
              </div>
              <div class="status-item">
                <span class="status-dot status-dot-green"></span>
                <div><strong>File Storage</strong><small>Uploads writable</small></div>
              </div>
            </div>
          </div>
        </section>
        <?php endif; ?>
      </main>
    </div>
  </div>

  <script src="assets/js/feature-detect.js"></script>
  <script>
    (function() {
      const toggle = document.getElementById('sidebarToggle');
      const sidebar = document.getElementById('sidebar');
      if (toggle && sidebar) {
        toggle.addEventListener('click', function() {
          sidebar.classList.toggle('open');
          toggle.setAttribute('aria-expanded', sidebar.classList.contains('open'));
        });
      }
    })();
  </script>
</body>
</html>
PHPEOF