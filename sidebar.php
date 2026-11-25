<?php
declare(strict_types=1);
echo '<link rel="stylesheet" href="assets/css/theme.css">';
echo '<link rel="stylesheet" href="assets/css/sidebar.css">';

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/includes/school_branding.php';
require_once __DIR__ . '/includes/user_profile.php';

$sidebarUser = isset($currentUser) && is_array($currentUser)
    ? $currentUser
    : (isset($user) && is_array($user) ? $user : scms_current_user());
if ($sidebarUser === null) {
    return;
}

$schoolId = scms_current_tenant();
if (($currentUser['role'] ?? '') === 'super_admin') {
    $schoolPageId = basename($_SERVER['PHP_SELF'] ?? '') === 'edit_school.php' ? ($_GET['id'] ?? null) : null;
    $requestedSchoolId = filter_var($_GET['school_id'] ?? $_GET['school'] ?? $schoolPageId, FILTER_VALIDATE_INT);
    $schoolId = $requestedSchoolId !== false && $requestedSchoolId !== null && $requestedSchoolId > 0
        ? (int) $requestedSchoolId
        : null;
}
$schoolBranding = $schoolId !== null ? scms_get_school_branding(scms_database(), $schoolId) : null;

$role = $sidebarUser['role'] ?? 'user';
$firstName = $sidebarUser['first_name'] ?? '';
$lastName = $sidebarUser['last_name'] ?? '';
$profileImageUrl = scms_user_profile_image_url($sidebarUser['image_path'] ?? null);
$initials = strtoupper(substr($firstName, 0, 1) . substr($lastName, 0, 1));
$currentPage = basename($_SERVER['PHP_SELF'] ?? '');
$isStaffSection = in_array($currentPage, ['staff_management.php', 'add_staff.php', 'edit_staff.php', 'import_staff.php', 'bulk_update_staff.php', 'staff_registrations.php', 'review_staff_registration.php'], true);
$isStaffRegistrationsPage = in_array($currentPage, ['staff_registrations.php', 'review_staff_registration.php'], true);

$pendingStaffBadgeCount = 0;
if (scms_has_permission('staff.view')) {
    try {
        $badgeSql = "SELECT COUNT(*) FROM staff_registrations WHERE status IN ('pending', 'action_required')";
        if ($schoolId !== null) {
            $badgeSql .= " AND school_id = " . (int)$schoolId;
        }
        $pendingStaffBadgeCount = (int) scms_database()->query($badgeSql)->fetchColumn();
    } catch (Throwable) {
        $pendingStaffBadgeCount = 0;
    }
}
$isStudentsSection = in_array($currentPage, ['students.php', 'add_students.php', 'edit_students.php', 'import_students.php', 'bulk_update_students.php', 'promote_students.php'], true);
$isClassesSection = $currentPage === 'classes.php';
$isCardsSection = in_array($currentPage, ['cards.php', 'card_generator.php', 'templates.php'], true);
$isSchoolsSection = in_array($currentPage, ['school management.php', 'add_school.php', 'edit_school.php'], true);
$isUsersSection = in_array($currentPage, ['users.php', 'add_user.php', 'edit_user.php'], true);
?>
<aside class="scms-sidebar" id="scmsSidebar" aria-label="Main navigation">
    <div class="scms-sidebar-header">
        <div class="scms-sidebar-logo">
            <?php if ($schoolBranding !== null && scms_school_logo_url($schoolBranding) !== ''): ?>
                <img class="scms-sidebar-logo-image" src="<?= scms_escape(scms_school_logo_url($schoolBranding)) ?>" alt="<?= scms_escape((string) $schoolBranding['name']) ?> logo">
                <span class="scms-sidebar-logo-text"><?= scms_escape((string) $schoolBranding['name']) ?></span>
            <?php else: ?>
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true" style="color:#3b82f6;flex-shrink:0"><path d="M12 2 2 7v2h20V7L12 2ZM4 11v8H2v2h20v-2h-2v-8h-4v8h-2v-8h-4v8H8v-8H4Z"/></svg>
                <span class="scms-sidebar-logo-text">SCMS</span>
            <?php endif; ?>
        </div>
        <button type="button" class="scms-sidebar-toggle" data-scms-sidebar-toggle aria-controls="scmsSidebar" aria-expanded="true" aria-label="Collapse sidebar" title="Collapse sidebar">
            <i class="fas fa-chevron-left" aria-hidden="true"></i>
        </button>
    </div>

    <nav class="scms-sidebar-nav" aria-label="Primary">

        <!-- Main -->
        <div class="scms-nav-group">
            <span class="scms-nav-group-label">Main</span>
            <a href="dashboard.php" title="Dashboard" class="scms-nav-item<?= $currentPage === 'dashboard.php' ? ' is-active' : '' ?>"<?= $currentPage === 'dashboard.php' ? ' aria-current="page"' : '' ?>>
                <i class="fas fa-home" aria-hidden="true"></i><span>Dashboard</span><span class="scms-nav-badge"></span>
            </a>
            <?php if (scms_has_permission('staff.view')): ?>
            <a href="staff_management.php" title="Staff Directory" class="scms-nav-item<?= ($isStaffSection && !$isStaffRegistrationsPage) ? ' is-active' : '' ?>"<?= ($currentPage === 'staff_management.php') ? ' aria-current="page"' : '' ?>>
                <i class="fas fa-users" aria-hidden="true"></i><span>Staff Directory</span><span class="scms-nav-badge"></span>
            </a>
            <a href="staff_registrations.php" title="Staff Registrations" class="scms-nav-item<?= $isStaffRegistrationsPage ? ' is-active' : '' ?>"<?= $isStaffRegistrationsPage ? ' aria-current="page"' : '' ?>>
                <i class="fas fa-user-clock" aria-hidden="true"></i><span>Pending registrations</span>
                <?php if ($pendingStaffBadgeCount > 0): ?>
                    <span class="scms-nav-badge" style="background:#f59e0b;color:#fff;border-radius:10px;padding:1px 7px;font-size:0.75rem;font-weight:700;display:inline-block;"><?= (int) $pendingStaffBadgeCount ?></span>
                <?php else: ?>
                    <span class="scms-nav-badge"></span>
                <?php endif; ?>
            </a>
            <?php endif; ?>
            <?php if (scms_has_permission('students.view')): ?>
            <a href="students.php" title="Students" class="scms-nav-item<?= $isStudentsSection ? ' is-active' : '' ?>"<?= $currentPage === 'students.php' ? ' aria-current="page"' : ($isStudentsSection ? ' aria-current="location"' : '') ?>>
                <i class="fas fa-graduation-cap" aria-hidden="true"></i><span>Students</span><span class="scms-nav-badge"></span>
            </a>
            <a href="classes.php" title="Classes" class="scms-nav-item<?= $isClassesSection ? ' is-active' : '' ?>"<?= $isClassesSection ? ' aria-current="page"' : '' ?>>
                <i class="fas fa-chalkboard" aria-hidden="true"></i><span>Classes</span><span class="scms-nav-badge"></span>
            </a>
            <?php endif; ?>
        </div>

        <!-- ID Cards -->
        <?php if (scms_has_permission('cards.view')): ?>
        <div class="scms-nav-group">
            <span class="scms-nav-group-label">ID Cards</span>
            <a href="cards.php" title="ID Cards" class="scms-nav-item<?= $isCardsSection && $currentPage === 'cards.php' ? ' is-active' : '' ?>"<?= $isCardsSection && $currentPage === 'cards.php' ? ' aria-current="page"' : '' ?>>
                <i class="fas fa-id-card" aria-hidden="true"></i><span>ID Cards</span><span class="scms-nav-badge"></span>
            </a>
            <a href="card_generator.php" title="Generate Cards" class="scms-nav-item<?= $currentPage === 'card_generator.php' ? ' is-active' : '' ?>"<?= $currentPage === 'card_generator.php' ? ' aria-current="page"' : '' ?>>
                <i class="fas fa-wand-magic-sparkles" aria-hidden="true"></i><span>Generate Cards</span><span class="scms-nav-badge"></span>
            </a>
            <a href="templates.php" title="Card Templates" class="scms-nav-item<?= $currentPage === 'templates.php' ? ' is-active' : '' ?>"<?= $currentPage === 'templates.php' ? ' aria-current="page"' : '' ?>>
                <i class="fas fa-layer-group" aria-hidden="true"></i><span>Card Templates</span><span class="scms-nav-badge"></span>
            </a>
            <a href="verify.php" title="Verify Cards" class="scms-nav-item<?= $currentPage === 'verify.php' ? ' is-active' : '' ?>"<?= $currentPage === 'verify.php' ? ' aria-current="page"' : '' ?>>
                <i class="fas fa-qrcode" aria-hidden="true"></i><span>Verify Cards</span><span class="scms-nav-badge"></span>
            </a>
        </div>
        <?php endif; ?>

        <!-- Administration (super_admin only) -->
        <?php if ($role === 'super_admin'): ?>
        <div class="scms-nav-group">
            <span class="scms-nav-group-label">Administration</span>
            <a href="school%20management.php" title="Schools" class="scms-nav-item<?= $isSchoolsSection ? ' is-active' : '' ?>"<?= $isSchoolsSection ? ($currentPage === 'school management.php' ? ' aria-current="page"' : ' aria-current="location"') : '' ?>>
                <i class="fas fa-school" aria-hidden="true"></i><span>Schools</span><span class="scms-nav-badge"></span>
            </a>
            <a href="users.php" title="Users &amp; Roles" class="scms-nav-item<?= $isUsersSection ? ' is-active' : '' ?>"<?= $isUsersSection ? ($currentPage === 'users.php' ? ' aria-current="page"' : ' aria-current="location"') : '' ?>>
                <i class="fas fa-user-shield" aria-hidden="true"></i><span>Users &amp; Roles</span><span class="scms-nav-badge"></span>
            </a>
        </div>
        <?php endif; ?>

        <!-- System -->
        <?php if (scms_has_permission('admin.settings')): ?>
        <div class="scms-nav-group">
            <span class="scms-nav-group-label">System</span>
            <a href="settings.php" title="Settings" class="scms-nav-item<?= $currentPage === 'settings.php' ? ' is-active' : '' ?>"<?= $currentPage === 'settings.php' ? ' aria-current="page"' : '' ?>>
                <i class="fas fa-cog" aria-hidden="true"></i><span>Settings</span><span class="scms-nav-badge"></span>
            </a>
        </div>
        <?php endif; ?>

    </nav>

    <div class="scms-sidebar-footer">
        <a href="profile.php" title="My Profile" class="scms-nav-item scms-profile-link<?= $currentPage === 'profile.php' ? ' is-active' : '' ?>"<?= $currentPage === 'profile.php' ? ' aria-current="page"' : '' ?>>
            <img class="scms-avatar scms-profile-image" src="<?= scms_escape($profileImageUrl) ?>" alt="<?= scms_escape(trim($firstName . ' ' . $lastName)) ?>" onerror="this.onerror=null;this.src='assets/images/user-placeholder.svg';">
            <span class="scms-profile-info">
                <span class="scms-profile-name"><?= scms_escape(trim($firstName . ' ' . $lastName)) ?></span>
                <span class="scms-role-badge"><?= scms_escape(str_replace('_', ' ', $role)) ?></span>
            </span>
        </a>
        <form action="logout.php" method="post" style="margin:0;">
            <input type="hidden" name="csrf_token" value="<?= scms_escape(scms_csrf_token()) ?>">
            <button type="submit" title="Log out" class="scms-nav-item scms-logout-link" style="width:100%;border:0;background:transparent;text-align:left;cursor:pointer;">
                <i class="fas fa-sign-out-alt" aria-hidden="true"></i><span>Log out</span>
            </button>
        </form>
    </div>
</aside>
<button type="button" class="scms-sidebar-overlay" data-scms-sidebar-close tabindex="-1" aria-label="Close sidebar"></button>
<script>
(function () {
    var storageKey = 'scms-sidebar-collapsed';
    var cookieKey = 'scms_sidebar_collapsed';
    var sidebar = document.getElementById('scmsSidebar');
    var toggles = document.querySelectorAll('[data-scms-sidebar-toggle]');
    var closeControls = document.querySelectorAll('[data-scms-sidebar-close]');
    var mobileQuery = window.matchMedia('(max-width: 768px)');

    if (!sidebar || toggles.length === 0) {
        return;
    }

    function readCookie(name) {
        var prefix = name + '=';
        var cookies = document.cookie ? document.cookie.split(';') : [];
        for (var i = 0; i < cookies.length; i++) {
            var cookie = cookies[i].replace(/^\s+/, '');
            if (cookie.indexOf(prefix) === 0) {
                return decodeURIComponent(cookie.substring(prefix.length));
            }
        }
        return null;
    }

    function readCollapsedPreference() {
        try {
            var stored = window.localStorage.getItem(storageKey);
            if (stored === 'true' || stored === 'false') {
                return stored === 'true';
            }
        } catch (error) {
            // Cookies provide a compatibility fallback.
        }

        var cookieValue = readCookie(cookieKey);
        return cookieValue === 'true';
    }

    function saveCollapsedPreference(collapsed) {
        var value = String(collapsed);
        try {
            window.localStorage.setItem(storageKey, value);
        } catch (error) {
            // Cookies remain usable in browsers that block storage.
        }

        document.cookie = cookieKey + '=' + encodeURIComponent(value)
            + '; path=/; max-age=31536000; samesite=lax';
    }

    function setExpanded(expanded) {
        toggles.forEach(function (toggle) {
            toggle.setAttribute('aria-expanded', String(expanded));
            toggle.setAttribute('aria-label', expanded ? 'Collapse sidebar' : 'Expand sidebar');
            toggle.setAttribute('title', expanded ? 'Collapse sidebar' : 'Expand sidebar');

            var icon = toggle.querySelector('i');
            if (icon) {
                icon.className = expanded ? 'fas fa-chevron-left' : 'fas fa-chevron-right';
            }
        });
    }

    function syncSidebar() {
        var expanded;
        if (mobileQuery.matches) {
            expanded = sidebar.classList.contains('is-open');
            sidebar.classList.remove('is-collapsed');
            document.body.classList.remove('scms-sidebar-collapsed');
        } else {
            sidebar.classList.toggle('is-collapsed', collapsedPreference);
            document.body.classList.toggle('scms-sidebar-collapsed', collapsedPreference);
            expanded = !collapsedPreference;
        }
        setExpanded(expanded);
    }

    function closeMobileSidebar() {
        sidebar.classList.remove('is-open');
        syncSidebar();
    }

    var collapsedPreference = readCollapsedPreference();
    sidebar.classList.toggle('is-collapsed', collapsedPreference);
    document.body.classList.toggle('scms-sidebar-collapsed', collapsedPreference);
    sidebar.classList.remove('is-open');
    syncSidebar();

    toggles.forEach(function (toggle) {
        toggle.addEventListener('click', function () {
            if (mobileQuery.matches) {
                var mobileOpen = sidebar.classList.toggle('is-open');
                document.body.classList.toggle('scms-sidebar-mobile-open', mobileOpen);
                setExpanded(mobileOpen);
                return;
            }

            collapsedPreference = !collapsedPreference;
            sidebar.classList.toggle('is-collapsed', collapsedPreference);
            document.body.classList.toggle('scms-sidebar-collapsed', collapsedPreference);
            saveCollapsedPreference(collapsedPreference);
            setExpanded(!collapsedPreference);
        });
    });

    closeControls.forEach(function (control) {
        control.addEventListener('click', function () {
            document.body.classList.remove('scms-sidebar-mobile-open');
            closeMobileSidebar();
        });
    });

    sidebar.querySelectorAll('.scms-nav-item').forEach(function (item) {
        item.addEventListener('click', function () {
            if (mobileQuery.matches) {
                document.body.classList.remove('scms-sidebar-mobile-open');
                closeMobileSidebar();
            }
        });
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && mobileQuery.matches && sidebar.classList.contains('is-open')) {
            document.body.classList.remove('scms-sidebar-mobile-open');
            closeMobileSidebar();
            toggles[0].focus();
        }
    });

    function handleBreakpointChange() {
        sidebar.classList.remove('is-open');
        document.body.classList.remove('scms-sidebar-mobile-open');
        syncSidebar();
    }

    if (typeof mobileQuery.addEventListener === 'function') {
        mobileQuery.addEventListener('change', handleBreakpointChange);
    } else if (typeof mobileQuery.addListener === 'function') {
        mobileQuery.addListener(handleBreakpointChange);
    }

    if (typeof window.addEventListener === 'function') {
        window.addEventListener('storage', function (event) {
            if (event.key !== storageKey || mobileQuery.matches) {
                return;
            }

            if (event.newValue === 'true' || event.newValue === 'false') {
                collapsedPreference = event.newValue === 'true';
                saveCollapsedPreference(collapsedPreference);
                syncSidebar();
            }
        });
    }
})();
</script>