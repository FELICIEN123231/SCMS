<?php
declare(strict_types=1);
echo '<link rel="stylesheet" href="assets/css/sidebar.css">';

require_once __DIR__ . '/auth.php';

$currentUser = scms_current_user();
if ($currentUser === null) {
    return;
}

$role = $currentUser['role'] ?? 'user';
$firstName = $currentUser['first_name'] ?? '';
$lastName = $currentUser['last_name'] ?? '';
$initials = strtoupper(substr($firstName, 0, 1) . substr($lastName, 0, 1));
$currentPage = basename($_SERVER['PHP_SELF'] ?? '');
?>
<aside class="scms-sidebar" id="scmsSidebar">
    <div class="scms-sidebar-header">
        <div class="scms-sidebar-logo">SCMS</div>
        <button type="button" class="scms-sidebar-toggle" id="sidebarToggle" aria-label="Toggle sidebar">
            <i class="fas fa-bars"></i>
        </button>
    </div>

    <nav class="scms-sidebar-nav">
        <a href="dashboard.php" class="scms-nav-item<?= $currentPage === 'dashboard.php' ? ' is-active' : '' ?>">
            <i class="fas fa-home"></i><span>Dashboard</span>
        </a>

        <?php if (scms_has_permission('staff.view')): ?>
        <a href="staff_management.php" class="scms-nav-item<?= $currentPage === 'staff_management.php' ? ' is-active' : '' ?>">
            <i class="fas fa-users"></i><span>Staff</span>
        </a>
        <?php endif; ?>

        <?php if (scms_has_permission('students.view')): ?>
        <a href="students.php" class="scms-nav-item<?= $currentPage === 'students.php' ? ' is-active' : '' ?>">
            <i class="fas fa-graduation-cap"></i><span>Students</span>
        </a>
        <?php endif; ?>

        <?php if (scms_has_permission('cards.view')): ?>
        <a href="cards.php" class="scms-nav-item<?= $currentPage === 'cards.php' ? ' is-active' : '' ?>">
            <i class="fas fa-id-card"></i><span>ID Cards</span>
        </a>
        <?php endif; ?>

        <?php if ($role === 'super_admin'): ?>
        <a href="school%20management.php" class="scms-nav-item<?= $currentPage === 'school management.php' ? ' is-active' : '' ?>">
            <i class="fas fa-school"></i><span>Schools</span>
        </a>
        <a href="users.php" class="scms-nav-item<?= $currentPage === 'users.php' ? ' is-active' : '' ?>">
            <i class="fas fa-user-shield"></i><span>Users &amp; Roles</span>
        </a>
        <?php endif; ?>

        <?php if (scms_has_permission('admin.settings')): ?>
        <a href="settings.php" class="scms-nav-item<?= $currentPage === 'settings.php' ? ' is-active' : '' ?>">
            <i class="fas fa-cog"></i><span>Settings</span>
        </a>
        <?php endif; ?>
    </nav>

    <div class="scms-sidebar-footer">
        <a href="profile.php" class="scms-nav-item scms-profile-link<?= $currentPage === 'profile.php' ? ' is-active' : '' ?>">
            <span class="scms-avatar"><?= scms_escape($initials) ?></span>
            <span class="scms-profile-name"><?= scms_escape(trim($firstName . ' ' . $lastName)) ?></span>
        </a>
        <form action="logout.php" method="post" style="margin:0;">
            <input type="hidden" name="csrf_token" value="<?= scms_escape(scms_csrf_token()) ?>">
            <button type="submit" class="scms-nav-item scms-logout-link" style="width:100%;border:0;background:transparent;text-align:left;cursor:pointer;">
                <i class="fas fa-sign-out-alt"></i><span>Logout</span>
            </button>
        </form>
    </div>
</aside>
<script>
(function() {
    var toggle = document.getElementById('sidebarToggle');
    var sidebar = document.getElementById('scmsSidebar');
    if (toggle && sidebar) {
        toggle.addEventListener('click', function() {
            sidebar.classList.toggle('is-open');
        });
    }
})();
</script>
