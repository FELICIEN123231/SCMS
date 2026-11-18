<?php
declare(strict_types=1);

require_once __DIR__ . '/user_profile.php';

$topbarPage = basename($_SERVER['PHP_SELF'] ?? '');
$topbarUser = isset($user) && is_array($user)
    ? $user
    : (isset($currentUser) && is_array($currentUser) ? $currentUser : scms_current_user());
if ($topbarUser === null) {
    return;
}

$topbarImageUrl = scms_user_profile_image_url($topbarUser['image_path'] ?? null);
$topbarFirstName = (string) ($topbarUser['first_name'] ?? '');
$topbarLastName = (string) ($topbarUser['last_name'] ?? '');
$topbarDisplayName = trim($topbarFirstName . ' ' . $topbarLastName);
$topbarInitials = strtoupper(substr($topbarFirstName, 0, 1) . substr($topbarLastName, 0, 1));
$topbarRoleLabels = [
    'super_admin' => 'Super Administrator',
    'school_admin' => 'School Administrator',
    'registrar' => 'Registrar',
    'teacher' => 'Teacher',
    'staff' => 'Staff',
];
$topbarRole = (string) ($topbarUser['role'] ?? '');
$topbarRoleLabel = $topbarRoleLabels[$topbarRole] ?? ucwords(str_replace('_', ' ', $topbarRole ?: 'User'));
$topbarSettingsAvailable = scms_has_permission('admin.settings');
$topbarSearchConfig = isset($topbarSearch) && is_array($topbarSearch) ? $topbarSearch : null;
$topbarSearchId = (string) ($topbarSearchConfig['id'] ?? 'app-global-search');
$topbarSearchLabel = (string) ($topbarSearchConfig['label'] ?? 'Search');
$topbarSearchPlaceholder = (string) ($topbarSearchConfig['placeholder'] ?? 'Search...');
$topbarSearchName = (string) ($topbarSearchConfig['name'] ?? '');
$topbarSearchValue = (string) ($topbarSearchConfig['value'] ?? '');
$topbarSearchFormId = (string) ($topbarSearchConfig['form'] ?? '');
$topbarSearchAction = (string) ($topbarSearchConfig['action'] ?? '');
$topbarSearchMethod = strtolower((string) ($topbarSearchConfig['method'] ?? 'get'));
$topbarSearchHidden = isset($topbarSearchConfig['hidden']) && is_array($topbarSearchConfig['hidden'])
    ? $topbarSearchConfig['hidden']
    : [];
?>
<link rel="stylesheet" href="assets/css/theme.css">
<link rel="stylesheet" href="assets/css/topbar.css">
<script src="assets/js/theme-manager.js" defer></script>
<script src="assets/js/account-menu.js" defer></script>
<header class="app-topbar" data-active-page="<?= scms_escape($topbarPage) ?>">

    <!-- Mobile sidebar toggle -->
    <button
        class="app-topbar__menu-toggle"
        type="button"
        data-scms-sidebar-toggle
        aria-controls="scmsSidebar"
        aria-expanded="true"
        aria-label="Toggle navigation"
    >
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
            <path d="M3 6h18M3 12h18M3 18h18"/>
        </svg>
    </button>

    <!-- Breadcrumb / page-title slot — pages can populate #appBreadcrumb via JS -->
    <div class="app-topbar__breadcrumb" id="appBreadcrumb" aria-label="Breadcrumb"></div>

    <!-- Search bar -->
    <?php if ($topbarSearchConfig !== null): ?>
        <?php if ($topbarSearchAction !== ''): ?>
            <form
                class="app-topbar__search"
                action="<?= scms_escape($topbarSearchAction) ?>"
                method="<?= in_array($topbarSearchMethod, ['get', 'post'], true) ? $topbarSearchMethod : 'get' ?>"
                role="search"
            >
                <label class="sr-only" for="<?= scms_escape($topbarSearchId) ?>"><?= scms_escape($topbarSearchLabel) ?></label>
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                    <circle cx="10.8" cy="10.8" r="7.2"/>
                    <path d="m16 16 4.5 4.5"/>
                </svg>
                <input id="<?= scms_escape($topbarSearchId) ?>" type="search" name="<?= scms_escape($topbarSearchName) ?>" value="<?= scms_escape($topbarSearchValue) ?>" placeholder="<?= scms_escape($topbarSearchPlaceholder) ?>" aria-label="<?= scms_escape($topbarSearchLabel) ?>">
                <span class="app-topbar__search-kbd" aria-hidden="true"><kbd>/</kbd></span>
                <?php foreach ($topbarSearchHidden as $hiddenName => $hiddenValue): ?>
                    <?php if (is_scalar($hiddenValue)): ?>
                        <input type="hidden" name="<?= scms_escape((string) $hiddenName) ?>" value="<?= scms_escape((string) $hiddenValue) ?>">
                    <?php endif; ?>
                <?php endforeach; ?>
            </form>
        <?php else: ?>
            <label class="app-topbar__search" role="search">
                <span class="sr-only"><?= scms_escape($topbarSearchLabel) ?></span>
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                    <circle cx="10.8" cy="10.8" r="7.2"/>
                    <path d="m16 16 4.5 4.5"/>
                </svg>
                <input id="<?= scms_escape($topbarSearchId) ?>" type="search" name="<?= scms_escape($topbarSearchName) ?>" value="<?= scms_escape($topbarSearchValue) ?>" placeholder="<?= scms_escape($topbarSearchPlaceholder) ?>" aria-label="<?= scms_escape($topbarSearchLabel) ?>"<?= $topbarSearchFormId !== '' ? ' form="' . scms_escape($topbarSearchFormId) . '"' : '' ?>>
                <span class="app-topbar__search-kbd" aria-hidden="true"><kbd>/</kbd></span>
            </label>
        <?php endif; ?>
    <?php endif; ?>

    <span class="app-topbar__spacer" aria-hidden="true"></span>

    <!-- Dark / Light Theme Mode Toggle Button -->
    <button
        class="app-topbar__action app-topbar__theme-toggle"
        type="button"
        data-theme-toggle
        aria-label="Toggle dark mode"
        title="Toggle dark mode"
    >
        <!-- Sun icon (shown in dark mode) -->
        <svg class="theme-icon-sun" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <circle cx="12" cy="12" r="5"/>
            <path d="M12 1v2M12 21v2M4.22 4.22l1.42 1.42M18.36 18.36l1.42 1.42M1 12h2M21 12h2M4.22 19.78l1.42-1.42M18.36 5.64l1.42-1.42"/>
        </svg>
        <!-- Moon icon (shown in light mode) -->
        <svg class="theme-icon-moon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/>
        </svg>
    </button>

    <!-- Notification bell -->
    <button
        class="app-topbar__notification"
        type="button"
        aria-label="Notifications — not configured"
        title="Notifications — not configured"
        disabled
    >
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9"/>
            <path d="M10 21h4"/>
        </svg>
    </button>

    <!-- Visual separator -->
    <div class="app-topbar__divider" aria-hidden="true"></div>

    <!-- Account menu -->
    <div class="account-menu" data-account-menu>
        <button
            class="account-menu__trigger"
            type="button"
            id="account-menu-trigger"
            aria-expanded="false"
            aria-controls="account-menu-panel"
            aria-label="Account: <?= scms_escape($topbarDisplayName) ?>, <?= scms_escape($topbarRoleLabel) ?>"
        >
            <img
                class="account-menu__avatar"
                src="<?= scms_escape($topbarImageUrl) ?>"
                data-fallback-src="assets/images/user-placeholder.svg"
                alt=""
                width="36"
                height="36"
                aria-hidden="true"
            >
            <span class="account-menu__identity">
                <strong><?= scms_escape($topbarDisplayName) ?></strong>
                <small><?= scms_escape($topbarRoleLabel) ?></small>
            </span>
            <svg class="account-menu__chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                <path d="m7 10 5 5 5-5"/>
            </svg>
        </button>

        <div
            class="account-menu__panel"
            id="account-menu-panel"
            aria-labelledby="account-menu-trigger"
            hidden
        >
            <!-- User identity header inside dropdown -->
            <div class="account-menu__header">
                <img
                    class="account-menu__header-avatar"
                    src="<?= scms_escape($topbarImageUrl) ?>"
                    onerror="this.onerror=null;this.src='assets/images/user-placeholder.svg';"
                    alt=""
                    aria-hidden="true"
                >
                <div class="account-menu__header-info">
                    <span class="account-menu__header-name"><?= scms_escape($topbarDisplayName) ?></span>
                    <span class="account-menu__header-role"><?= scms_escape($topbarRoleLabel) ?></span>
                </div>
            </div>

            <a class="account-menu__item<?= $topbarPage === 'profile.php' ? ' is-active' : '' ?>" href="profile.php"<?= $topbarPage === 'profile.php' ? ' aria-current="page"' : '' ?>>
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <circle cx="12" cy="8" r="4"/>
                    <path d="M5 21a7 7 0 0 1 14 0"/>
                </svg>
                <span class="account-menu__item-label">My Profile</span>
            </a>

            <?php if ($topbarSettingsAvailable): ?>
                <a class="account-menu__item<?= $topbarPage === 'settings.php' ? ' is-active' : '' ?>" href="settings.php"<?= $topbarPage === 'settings.php' ? ' aria-current="page"' : '' ?>>
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <circle cx="12" cy="12" r="3"/>
                        <path d="m19.4 15 .1.1 1.4 1.1-1.4 2.4-1.7-.7a8 8 0 0 1-1.6.9l-.3 1.8h-2.8l-.3-1.8a8 8 0 0 1-1.6-.9l-1.7.7-1.4-2.4 1.4-1.1a7 7 0 0 1 0-1.9l-1.4-1.1 1.4-2.4 1.7.7a8 8 0 0 1 1.6-.9l.3-1.8h2.8l.3 1.8a8 8 0 0 1 1.6.9l1.7-.7 1.4 2.4-1.4 1.1a7 7 0 0 1 0 1.8Z"/>
                    </svg>
                    <span class="account-menu__item-label">Settings</span>
                </a>
            <?php endif; ?>

            <!-- Brand Accent Swatches Selector -->
            <div class="account-menu__theme-section">
                <span class="account-menu__theme-title">Theme Accent</span>
                <div class="theme-accent-swatches" role="radiogroup" aria-label="Brand accent color">
                    <button type="button" class="accent-swatch accent-blue" data-accent-swatch="blue" title="Ocean Blue" aria-label="Ocean Blue"></button>
                    <button type="button" class="accent-swatch accent-indigo" data-accent-swatch="indigo" title="Indigo" aria-label="Indigo"></button>
                    <button type="button" class="accent-swatch accent-emerald" data-accent-swatch="emerald" title="Emerald Green" aria-label="Emerald Green"></button>
                    <button type="button" class="accent-swatch accent-purple" data-accent-swatch="purple" title="Royal Purple" aria-label="Royal Purple"></button>
                    <button type="button" class="accent-swatch accent-amber" data-accent-swatch="amber" title="Amber Gold" aria-label="Amber Gold"></button>
                    <button type="button" class="accent-swatch accent-rose" data-accent-swatch="rose" title="Rose Red" aria-label="Rose Red"></button>
                </div>
            </div>

            <form class="account-menu__logout" action="logout.php" method="post">
                <input type="hidden" name="csrf_token" value="<?= scms_escape(scms_csrf_token()) ?>">
                <button class="account-menu__item account-menu__item--logout" type="submit">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M10 17l5-5-5-5"/>
                        <path d="M15 12H3"/>
                        <path d="M12 3h6a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-6"/>
                    </svg>
                    <span class="account-menu__item-label">Log out</span>
                </button>
            </form>
        </div>
    </div>
</header>
