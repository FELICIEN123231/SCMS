<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/includes/template_design.php';

$currentUser = scms_require_auth();
if (!scms_has_permission('cards.view')) {
    http_response_code(403);
    exit('Forbidden');
}

$database = scms_database();
$csrfToken = scms_csrf_token();
$isSuperAdmin = ($currentUser['role'] ?? '') === 'super_admin';
$sessionSchoolId = scms_current_tenant();

if ($isSuperAdmin) {
    $schools = $database->query('SELECT id,name,slug,logo_url,logo_version,primary_color,secondary_color FROM schools ORDER BY name')->fetchAll();
} else {
    if ($sessionSchoolId === null) {
        http_response_code(403);
        exit('Your account is not assigned to a school.');
    }
    $schoolStmt = $database->prepare('SELECT id,name,slug,logo_url,logo_version,primary_color,secondary_color FROM schools WHERE id=:id');
    $schoolStmt->execute(['id' => $sessionSchoolId]);
    $schools = $schoolStmt->fetchAll();
}

$schoolIds = array_map(static fn (array $school): int => (int) $school['id'], $schools);
$schoolValue = $_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['school_id'] ?? null) : ($_GET['school_id'] ?? null);
$requestedSchoolId = filter_var($schoolValue, FILTER_VALIDATE_INT);
$selectedSchoolId = $isSuperAdmin ? ($schoolIds[0] ?? 0) : (int) ($sessionSchoolId ?? 0);
if ($requestedSchoolId !== false && $requestedSchoolId !== null && in_array((int) $requestedSchoolId, $schoolIds, true)) {
    $selectedSchoolId = (int) $requestedSchoolId;
}

$selectedSchool = ['name' => 'School', 'logo_url' => null, 'primary_color' => '#123d75', 'secondary_color' => '#eab308'];
foreach ($schools as $schoolRow) {
    if ((int) $schoolRow['id'] === $selectedSchoolId) {
        $selectedSchool = $schoolRow;
        break;
    }
}

if ($selectedSchoolId > 0) {
    scms_ensure_school_card_templates($database, $selectedSchoolId);
}

$typeValue = $_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['type'] ?? '') : ($_GET['type'] ?? '');
$filterType = is_string($typeValue) && in_array($typeValue, ['staff', 'student'], true) ? $typeValue : '';
$searchValue = $_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['q'] ?? '') : ($_GET['q'] ?? '');
$search = is_string($searchValue) ? trim($searchValue) : '';
$notice = $_SESSION['scms_flash_success'] ?? '';
$error = $_SESSION['scms_flash_error'] ?? '';
unset($_SESSION['scms_flash_success'], $_SESSION['scms_flash_error']);

$redirectToList = static function (int $schoolId, string $type, string $query): never {
    $parameters = ['school_id' => $schoolId];
    if ($type !== '') {
        $parameters['type'] = $type;
    }
    if ($query !== '') {
        $parameters['q'] = $query;
    }
    header('Location: templates.php?' . http_build_query($parameters));
    exit;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!scms_csrf_is_valid($_POST['csrf_token'] ?? null)) {
        $_SESSION['scms_flash_error'] = 'Your session expired. Please try again.';
        $redirectToList($selectedSchoolId, $filterType, $search);
    }

    if (($_POST['action'] ?? '') !== 'select') {
        http_response_code(400);
        exit('Unsupported template action.');
    }
    $postSchoolId = filter_var($_POST['school_id'] ?? null, FILTER_VALIDATE_INT);
    if ($postSchoolId === false || $postSchoolId === null || !in_array((int) $postSchoolId, $schoolIds, true)) {
        http_response_code(403);
        exit('You are not authorized to select templates for this school.');
    }
    $selectedSchoolId = (int) $postSchoolId;

    $templateId = filter_var($_POST['template_id'] ?? null, FILTER_VALIDATE_INT);
    $check = $database->prepare('SELECT id FROM card_templates WHERE id=:id AND school_id=:school_id AND is_active=1');
    $check->execute(['id' => $templateId, 'school_id' => $selectedSchoolId]);
    if ($templateId !== false && $templateId !== null && $check->fetchColumn()) {
        try {
            $database->beginTransaction();
            $clearDefaults = $database->prepare('UPDATE card_templates SET is_default=0 WHERE school_id=:school_id');
            $clearDefaults->execute(['school_id' => $selectedSchoolId]);
            $setDefault = $database->prepare('UPDATE card_templates SET is_default=1 WHERE id=:id AND school_id=:school_id AND is_active=1');
            $setDefault->execute(['id' => $templateId, 'school_id' => $selectedSchoolId]);
            $updateSchool = $database->prepare('UPDATE schools SET default_card_template_id=:template_id WHERE id=:school_id');
            $updateSchool->execute(['template_id' => $templateId, 'school_id' => $selectedSchoolId]);
            $database->commit();
            scms_audit_log('template.select', 'school', $selectedSchoolId, ['template_id' => (int) $templateId]);
            $_SESSION['scms_flash_success'] = 'Default template updated.';
        } catch (Throwable $exception) {
            if ($database->inTransaction()) {
                $database->rollBack();
            }
            throw $exception;
        }
    } else {
        $_SESSION['scms_flash_error'] = 'Select an active template belonging to this school.';
    }

    $redirectToList($selectedSchoolId, $filterType, $search);
}

$where = ['school_id=:school_id'];
$params = ['school_id' => $selectedSchoolId];
if ($filterType !== '') {
    $where[] = 'card_type=:type';
    $params['type'] = $filterType;
}
if ($search !== '') {
    $where[] = 'name LIKE :search';
    $params['search'] = '%' . $search . '%';
}
$templateQuery = $database->prepare(
    'SELECT * FROM card_templates WHERE ' . implode(' AND ', $where) . ' ORDER BY card_type,name'
);
$templateQuery->execute($params);
$templates = $templateQuery->fetchAll();

$statsQuery = $database->prepare(
    "SELECT COUNT(*) AS total,
        SUM(is_active=1) AS active
     FROM card_templates WHERE school_id=:school_id"
);
$statsQuery->execute(['school_id' => $selectedSchoolId]);
$stats = $statsQuery->fetch() ?: ['total' => 0, 'active' => 0, 'custom' => 0];
$defaultQuery = $database->prepare(
    'SELECT t.id,t.name,t.card_type FROM schools s LEFT JOIN card_templates t ON t.id=s.default_card_template_id AND t.school_id=s.id WHERE s.id=:id'
);
$defaultQuery->execute(['id' => $selectedSchoolId]);
$defaultTemplate = $defaultQuery->fetch() ?: [];
$defaultId = (int) ($defaultTemplate['id'] ?? 0);
$safe = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Card Templates | SCMS</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="stylesheet" href="assets/css/cards.css">
    <link rel="stylesheet" href="assets/css/student-id-card.css">
    <link rel="stylesheet" href="assets/css/templates.css">
    <link rel="stylesheet" href="assets/css/card-workspace.css">
</head>
<body class="template-page">
<?php include __DIR__ . '/sidebar.php'; ?>
<main class="template-main">
    <?php
    $topbarSearch = [
        'id' => 'templates-global-search',
        'action' => 'templates.php',
        'name' => 'q',
        'value' => $search,
        'label' => 'Search templates',
        'placeholder' => 'Search templates...',
        'hidden' => array_filter([
            'school_id' => $selectedSchoolId,
            'type' => $filterType !== '' ? $filterType : null,
        ], static fn ($value): bool => $value !== null),
    ];
    include __DIR__ . '/includes/topbar.php';
    ?>

    <div class="template-content">
        <div class="template-heading">
            <div>
                <h1><i class="fa-solid fa-layer-group" aria-hidden="true"></i> Card Templates</h1>
                <p>Browse available card designs and select the default for this school.</p>
            </div>
            <?php if ($isSuperAdmin): ?>
                <form method="get" class="school-picker">
                    <label for="selected-school">Selected School:</label>
                    <select id="selected-school" name="school_id" onchange="this.form.submit()">
                        <?php foreach ($schools as $schoolOption): ?>
                            <option value="<?= (int) $schoolOption['id'] ?>" <?= (int) $schoolOption['id'] === $selectedSchoolId ? 'selected' : '' ?>><?= $safe($schoolOption['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php if ($filterType !== ''): ?><input type="hidden" name="type" value="<?= $safe($filterType) ?>"><?php endif; ?>
                    <?php if ($search !== ''): ?><input type="hidden" name="q" value="<?= $safe($search) ?>"><?php endif; ?>
                </form>
            <?php endif; ?>
        </div>

        <?php if ($notice !== ''): ?><div class="alert alert-success"><?= $safe($notice) ?></div><?php endif; ?>
        <?php if ($error !== ''): ?><div class="alert alert-danger"><?= $safe($error) ?></div><?php endif; ?>

        <section class="template-stats" aria-label="Template summary">
            <article class="stat-card stat-blue"><span class="stat-icon"><i class="fa-solid fa-layer-group"></i></span><div><span>Total Templates</span><strong><?= (int) $stats['total'] ?></strong></div></article>
            <article class="stat-card stat-green"><span class="stat-icon"><i class="fa-solid fa-check"></i></span><div><span>Active Templates</span><strong><?= (int) $stats['active'] ?></strong></div></article>
            <article class="stat-card stat-amber"><span class="stat-icon"><i class="fa-solid fa-school"></i></span><div><span>School</span><strong><?= $safe($selectedSchool['name']) ?></strong></div></article>
            <article class="stat-card stat-purple"><span class="stat-icon"><i class="fa-solid fa-star"></i></span><div><span>Default Template</span><strong><?= $safe($defaultTemplate['name'] ?? 'Not selected') ?></strong></div></article>
        </section>

        <section class="template-gallery-panel" aria-label="Available card templates">
            <div class="gallery-tabs">
                <span class="gallery-tab is-active"><i class="fa-solid fa-grip"></i> Available Templates</span>
                <form method="get" class="gallery-filter">
                    <input type="hidden" name="school_id" value="<?= $selectedSchoolId ?>">
                    <select name="type" aria-label="Filter by card type">
                        <option value="">All types</option>
                        <option value="student" <?= $filterType === 'student' ? 'selected' : '' ?>>Student</option>
                        <option value="staff" <?= $filterType === 'staff' ? 'selected' : '' ?>>Staff</option>
                    </select>
                    <input name="q" value="<?= $safe($search) ?>" placeholder="Search templates..." aria-label="Search templates">
                    <button aria-label="Apply filters"><i class="fa-solid fa-magnifying-glass"></i></button>
                </form>
            </div>
            <div class="template-grid">
                <?php foreach ($templates as $template): ?>
                    <?php
                    $thumb = scms_template_design_preview((string) ($template['layout'] ?? ''), $selectedSchool, (string) $template['card_type']);
                    $isDefault = (int) $template['id'] === $defaultId;
                    $isPortrait = ($template['orientation'] ?? '') === 'portrait'
                        || str_contains((string) ($template['layout'] ?? ''), 'scms-card-portrait');
                    $isActive = (int) $template['is_active'] === 1;
                    ?>
                    <article class="template-tile <?= $isDefault ? 'is-default' : '' ?> <?= !$isActive ? 'is-inactive' : '' ?>"
                        data-template-name="<?= $safe($template['name']) ?>"
                        data-template-type="<?= $safe(ucfirst($template['card_type'])) ?>"
                        data-template-status="<?= $isActive ? 'Active' : 'Inactive' ?>"
                        data-template-default="<?= $isDefault ? 'true' : 'false' ?>">
                        <div class="tile-preview-wrapper">
                            <div class="tile-preview <?= $isPortrait ? 'is-portrait' : '' ?>"><?= $thumb ?></div>
                        </div>
                        <div class="tile-info">
                            <h3 class="tile-title"><?= $safe($template['name']) ?></h3>
                            <span class="tile-type"><?= $safe(ucfirst($template['card_type'])) ?></span>
                        </div>
                        <div class="tile-meta">
                            <span class="tile-status <?= $isActive ? 'active' : 'inactive' ?>">
                                <?= $isActive ? 'Active' : 'Inactive' ?>
                            </span>
                            <?php if ($isDefault): ?><span class="tile-default"><i class="fa-solid fa-star" aria-hidden="true"></i> Current default</span><?php endif; ?>
                        </div>
                        <div class="tile-actions">
                            <button class="preview-template-action" type="button" data-preview-template>
                                <i class="fa-regular fa-eye" aria-hidden="true"></i> Preview
                            </button>
                        <?php if ($isActive && !$isDefault): ?>
                            <form method="post" onsubmit="return confirm('Set this template as the default for this school?');">
                                <input type="hidden" name="csrf_token" value="<?= $safe($csrfToken) ?>">
                                <input type="hidden" name="action" value="select">
                                <input type="hidden" name="school_id" value="<?= $selectedSchoolId ?>">
                                <input type="hidden" name="type" value="<?= $safe($filterType) ?>">
                                <input type="hidden" name="q" value="<?= $safe($search) ?>">
                                <input type="hidden" name="template_id" value="<?= (int) $template['id'] ?>">
                                <button class="primary-action" type="submit"><i class="fa-solid fa-check" aria-hidden="true"></i> Use as default</button>
                            </form>
                        <?php endif; ?>
                        </div>
                    </article>
                <?php endforeach; ?>
                <?php if ($templates === []): ?>
                    <div class="empty-templates">No templates match this school and filter.</div>
                <?php endif; ?>
            </div>
        </section>
    </div>
</main>
<dialog class="template-preview-dialog" id="template-preview-dialog" aria-labelledby="template-preview-title">
    <div class="template-preview-dialog-header">
        <div>
            <p class="template-preview-eyebrow">Template preview</p>
            <h2 id="template-preview-title"></h2>
            <p class="template-preview-description" id="template-preview-description"></p>
        </div>
        <button class="template-preview-close" type="button" data-close-template-preview aria-label="Close preview">
            <i class="fa-solid fa-xmark" aria-hidden="true"></i>
        </button>
    </div>
    <div class="template-preview-stage" id="template-preview-stage"></div>
    <p class="template-preview-note">Preview uses sample information and the selected school's branding.</p>
</dialog>
<script src="assets/js/templates.js"></script>
</body>
</html>
