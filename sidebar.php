<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

$currentUser = scms_current_user();
if ($currentUser === null) {
    return;
}

$role = $currentUser['role'] ?? 'user';
$firstName = $currentUser['first_name'] ?? '';
$lastName = $currentUser['last_name'] ?? '';
$initials = strtoupper(substr($firstName, 0, 1) . substr($lastName, 0, 1));
?>
<aside class="scms-sidebar" id="scmsSidebar">
    <div class="scms-sidebar-header">
        <div class="scms-sidebar-logo">SCMS</div>
        <button type="button" class="scms-sidebar-toggle" id="sidebarToggle" aria-label="Toggle sidebar">
            <i class="fas fa-bars"></i>
        </button>
    </div>

    <nav class="scms-sidebar-nav">
        <a href="dashboard.php" class="scms-nav-item">
            <i class="fas fa-home"></i><span>Dashboard</span>
        </a>

        <?php if (scms_has_permission('staff.view')): ?>
        <a href="staff_management.php" class="scms-nav-item">
            <i class="fas fa-users"></i><span>Staff</span>
        </a>
        <?php endif; ?>

        <?php if (scms_has_permission('students.view')): ?>
        <a href="students.php" class="scms-nav-item">
            <i class="fas fa-graduation-cap"></i><span>Students</span>
        </a>
        <?php endif; ?>

        <?php if (scms_has_permission('cards.view')): ?>
        <a href="cards.php" class="scms-nav-item">
            <i class="fas fa-id-card"></i><span>ID Cards</span>
        </a>
        <?php endif; ?>

        <?php if ($role === 'super_admin'): ?>
        <a href="school%20management.php" class="scms-nav-item">
            <i class="fas fa-school"></i><span>Schools</span>
        </a>
        <a href="users.php" class="scms-nav-item">
            <i class="fas fa-user-shield"></i><span>Users &amp; Roles</span>
        </a>
        <?php endif; ?>

        <?php if (scms_has_permission('admin.settings')): ?>
        <a href="settings.php" class="scms-nav-item">
            <i class="fas fa-cog"></i><span>Settings</span>
        </a>
        <?php endif; ?>
    </nav>

    <div class="scms-sidebar-footer">
        <a href="profile.php" class="scms-nav-item scms-profile-link">
            <span class="scms-avatar"><?= scms_escape($initials) ?></span>
            <span class="scms-profile-name"><?= scms_escape(trim($firstName . ' ' . $lastName)) ?></span>
        </a>
        <a href="logout.php" class="scms-nav-item scms-logout-link">
            <i class="fas fa-sign-out-alt"></i><span>Logout</span>
        </a>
    </div>
</aside>
<style>
.scms-sidebar {
    width: 240px;
    min-height: 100vh;
    background: #1e293b;
    color: #e2e8f0;
    display: flex;
    flex-direction: column;
    position: fixed;
    top: 0;
    left: 0;
    z-index: 1000;
    transition: width 0.3s ease;
}
.scms-sidebar-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 1rem 1.25rem;
    border-bottom: 1px solid rgba(255,255,255,0.1);
}
.scms-sidebar-logo {
    font-weight: 700;
    font-size: 1.25rem;
    color: #fff;
}
.scms-sidebar-toggle {
    background: none;
    border: none;
    color: #e2e8f0;
    cursor: pointer;
    font-size: 1.1rem;
}
.scms-sidebar-nav {
    flex: 1;
    padding: 0.5rem 0;
    overflow-y: auto;
}
.scms-nav-item {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 10px 1.25rem;
    color: #cbd5e1;
    text-decoration: none;
    transition: background 0.2s, color 0.2s;
    font-size: 0.9rem;
}
.scms-nav-item:hover {
    background: rgba(255,255,255,0.08);
    color: #fff;
}
.scms-nav-item i {
    width: 20px;
    text-align: center;
}
.scms-sidebar-footer {
    border-top: 1px solid rgba(255,255,255,0.1);
    padding: 0.5rem 0;
}
.scms-profile-link {
    gap: 10px;
}
.scms-avatar {
    width: 32px;
    height: 32px;
    border-radius: 50%;
    background: #2563eb;
    color: #fff;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 0.8rem;
    font-weight: 600;
}
.scms-profile-name {
    font-size: 0.85rem;
    color: #fff;
}
.scms-logout-link {
    color: #f87171;
}
.scms-logout-link:hover {
    color: #fca5a5;
}
@media (max-width: 768px) {
    .scms-sidebar {
        width: 60px;
    }
    .scms-sidebar .scms-nav-item span {
        display: none;
    }
    .scms-sidebar .scms-profile-name {
        display: none;
    }
}
</style>
