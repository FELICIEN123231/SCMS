<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/includes/template_design.php';
$currentUser = scms_require_auth();
if (!scms_has_permission('cards.view')) { http_response_code(403); exit('Forbidden'); }
$database = scms_database();
$csrfToken = scms_csrf_token();
$isSuperAdmin = ($currentUser['role'] ?? '') === 'super_admin';
$canGenerateTemplates = scms_has_permission('templates.generate');
$canManageTemplates = scms_has_permission('templates.manage');
$sessionSchoolId = scms_current_tenant();
$schools = $isSuperAdmin ? $database->query('SELECT id,name,slug FROM schools ORDER BY name')->fetchAll() : (function() use($database,$sessionSchoolId){$s=$database->prepare('SELECT id,name,slug FROM schools WHERE id=:id');$s->execute(['id'=>$sessionSchoolId]);return $s->fetchAll();})();
$schoolIds = array_map(fn($r)=>(int)$r['id'],$schools);
$selectedSchoolId = $isSuperAdmin ? ($schoolIds[0] ?? 0) : (int)($sessionSchoolId ?? 0);
$req = filter_var($_GET['school_id'] ?? null, FILTER_VALIDATE_INT);
if ($req !== false && $req !== null && in_array((int)$req,$schoolIds,true)) $selectedSchoolId=(int)$req;

if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (!scms_csrf_is_valid($_POST['csrf_token'] ?? null)) { $_SESSION['scms_flash_error']='Session expired.'; header('Location: templates.php?school_id='.$selectedSchoolId); exit; }
    $action = $_POST['action'] ?? '';
    if (in_array($action, ['create', 'toggle'], true) && !$canManageTemplates) {
        http_response_code(403);
        exit('You do not have permission to manage card templates.');
    }
    if ($action === 'select') {
        $templateId = filter_var($_POST['template_id'] ?? null, FILTER_VALIDATE_INT);
        $chk = $database->prepare('SELECT id FROM card_templates WHERE id=:id AND school_id=:sid AND is_active=1');
        $chk->execute(['id'=>$templateId,'sid'=>$selectedSchoolId]);
        if ($chk->fetch()) {
            $upd = $database->prepare('UPDATE schools SET default_card_template_id=:tid WHERE id=:sid');
            $upd->execute(['tid'=>$templateId,'sid'=>$selectedSchoolId]);
            if (function_exists('scms_audit_log')) scms_audit_log('template.select','school',$selectedSchoolId,['template_id'=>$templateId]);
            $_SESSION['scms_flash_success']='Default template updated.';
        } else {
            $_SESSION['scms_flash_error']='Invalid template selected.';
        }
    } elseif ($action === 'create' && $canManageTemplates) {
        $nameValue = $_POST['name'] ?? null;
        $name = is_string($nameValue) ? trim($nameValue) : '';
        $cardType = $_POST['card_type'] ?? '';
        $designValue = $_POST['design'] ?? null;
        $designJson = is_string($designValue) ? $designValue : '';
        $nameLength = preg_match_all('/./us', $name, $nameCharacters);
        $applyAll = $isSuperAdmin && isset($_POST['apply_all']);
        $targets = $applyAll ? $schoolIds : [$selectedSchoolId];
        $design = strlen($designJson) <= 4096 ? json_decode($designJson, true) : null;
        if ($name === '' || $nameLength === false || $nameLength > 100) {
            $_SESSION['scms_flash_error']='Template name is required and must be 100 characters or fewer.';
        } elseif (!in_array($cardType, ['staff', 'student'], true)) {
            $_SESSION['scms_flash_error']='Choose a valid card type.';
        } elseif (strlen($designJson) > 4096 || !is_array($design) || json_last_error() !== JSON_ERROR_NONE) {
            $_SESSION['scms_flash_error']='Generate a design before saving the template.';
        } else {
            try {
                $design = scms_template_validate_design($design);
                $layout = scms_template_design_layout($design, $cardType);
                $ins = $database->prepare('INSERT INTO card_templates (school_id,name,card_type,layout,is_default,is_active) VALUES (:sid,:name,:type,:layout,0,1)');
                foreach ($targets as $sid) {
                    $ins->execute(['sid'=>$sid,'name'=>$name,'type'=>$cardType,'layout'=>$layout]);
                }
                if (function_exists('scms_audit_log')) scms_audit_log('template.create','template',0,['name'=>$name,'card_type'=>$cardType,'variant'=>$design['variant'],'schools'=>$targets]);
                $_SESSION['scms_flash_success']='Template created.';
            } catch (InvalidArgumentException $exception) {
                $_SESSION['scms_flash_error']='The generated design is invalid. Generate it again and retry.';
            }
        }
    } elseif ($action === 'toggle' && $canManageTemplates) {
        $templateId = filter_var($_POST['template_id'] ?? null, FILTER_VALIDATE_INT);
        $st = $database->prepare('SELECT is_active FROM card_templates WHERE id=:id');
        $st->execute(['id'=>$templateId]);
        $row = $st->fetch();
        if ($row) {
            $new = (int)$row['is_active'] === 1 ? 0 : 1;
            $upd = $database->prepare('UPDATE card_templates SET is_active=:a WHERE id=:id');
            $upd->execute(['a'=>$new,'id'=>$templateId]);
            $_SESSION['scms_flash_success'] = $new ? 'Template activated.' : 'Template deactivated.';
        }
    }
    header('Location: templates.php?school_id='.$selectedSchoolId); exit;
}

$typeFilter = $_GET['type'] ?? '';
$search = trim((string)($_GET['q'] ?? ''));
$sql = 'SELECT * FROM card_templates WHERE school_id=:sid';
$params = ['sid'=>$selectedSchoolId];
if ($typeFilter === 'staff' || $typeFilter === 'student') { $sql .= ' AND card_type=:type'; $params['type']=$typeFilter; }
if ($search !== '') { $sql .= ' AND name LIKE :q'; $params['q']='%'.$search.'%'; }
$sql .= ' ORDER BY card_type,name';
$stmt = $database->prepare($sql);
$stmt->execute($params);
$tpls = $stmt->fetchAll();
$schoolStmt = $database->prepare('SELECT default_card_template_id FROM schools WHERE id=:id');
$schoolStmt->execute(['id'=>$selectedSchoolId]);
$school = $schoolStmt->fetch();
$defaultId = $school['default_card_template_id'] ?? null;
?>
<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Card Templates | SCMS</title>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css">
<link rel="stylesheet" href="assets/css/cards.css"></head><body>
<div class="container py-4">
<h1>Card Templates</h1>
<?php if (!empty($_SESSION['scms_flash_success'])) { echo '<div class="alert alert-success">'.htmlspecialchars($_SESSION['scms_flash_success']).'</div>'; unset($_SESSION['scms_flash_success']); } ?>
<?php if (!empty($_SESSION['scms_flash_error'])) { echo '<div class="alert alert-danger">'.htmlspecialchars($_SESSION['scms_flash_error']).'</div>'; unset($_SESSION['scms_flash_error']); } ?>
<form method="get" class="mb-3 d-flex gap-2 flex-wrap">
<select name="school_id" onchange="this.form.submit()" class="form-select w-auto">
<?php foreach($schools as $s): ?><option value="<?= (int)$s['id'] ?>" <?= (int)$s['id']===$selectedSchoolId?'selected':'' ?>><?= htmlspecialchars($s['name']) ?></option><?php endforeach; ?>
</select>
<select name="type" class="form-select w-auto" onchange="this.form.submit()">
<option value="">All types</option>
<option value="staff" <?= $typeFilter==='staff'?'selected':'' ?>>Staff</option>
<option value="student" <?= $typeFilter==='student'?'selected':'' ?>>Student</option>
</select>
<input type="text" name="q" value="<?= htmlspecialchars($search) ?>" placeholder="Search templates" class="form-control w-auto">
<button class="btn btn-outline-secondary" type="submit">Filter</button>
</form>

<?php if ($canGenerateTemplates): ?>
<div class="card mb-4">
<div class="card-body">
<h5 class="card-title">Generate a card design</h5>
<form id="template-generator-form" data-csrf-token="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>" data-school-id="<?= $selectedSchoolId ?>">
<div class="row g-2">
<div class="col-md-3"><label class="form-label" for="template-card-type">Card type</label><select class="form-select" id="template-card-type" name="type"><option value="staff">Staff</option><option value="student">Student</option></select></div>
<div class="col-md-3"><label class="form-label" for="template-primary-color">Primary color</label><input class="form-control form-control-color" type="color" id="template-primary-color" name="primary" value="#2563eb"></div>
<div class="col-md-6"><label class="form-label" for="template-prompt">Design prompt</label><textarea class="form-control" id="template-prompt" name="prompt" rows="3" maxlength="2000" required placeholder="For example: modern deep-blue academic style with a gold accent and a clean, high-contrast layout."></textarea></div>
</div>
<div class="mt-2">
<p class="form-text">Use design descriptions only. Do not include student or staff names, IDs, photos, or other personal information. A synthetic sample is used for preview.</p>
<button class="btn btn-outline-primary" type="submit" id="template-generate-button">Generate preview</button>
<span id="template-generator-status" class="ms-2" role="status" aria-live="polite"></span>
</div>
</form>
<div id="template-preview-region" class="mt-3" hidden>
<h6>Sample preview</h6>
<div id="template-preview" class="template-ai-preview"></div>
</div>
<?php if ($canManageTemplates): ?>
<hr>
<h6>Save generated design</h6>
<form method="post" id="template-save-form">
<input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
<input type="hidden" name="action" value="create">
<input type="hidden" name="card_type" id="template-save-card-type" value="staff">
<input type="hidden" name="design" id="template-save-design" value="">
<div class="row g-2 align-items-end">
<div class="col-md-5"><label class="form-label" for="template-name">Template name</label><input class="form-control" id="template-name" name="name" maxlength="100" required></div>
<?php if ($isSuperAdmin): ?><div class="col-md-4"><label class="form-check-label"><input class="form-check-input" type="checkbox" name="apply_all" value="1"> Apply to all schools</label></div><?php endif; ?>
<div class="col-md-3"><button class="btn btn-primary" type="submit" id="template-save-button" disabled>Save template</button></div>
</div>
<div class="form-text">The server rebuilds the saved layout from validated design settings; generated markup is never saved as executable input.</div>
</form>
<?php endif; ?>
</div>
</div>
<?php endif; ?>
<?php if (count($tpls) === 0): ?>
<div class="alert alert-info">No templates found.</div>
<?php endif; ?>
<div class="row g-3">
<?php foreach($tpls as $t): ?>
<div class="col-md-4">
<div class="card <?= $defaultId==(int)$t['id']?'border-primary':'' ?> <?= !(int)$t['is_active']?'opacity-50':'' ?>">
<div class="card-body">
<h5 class="card-title"><?= htmlspecialchars($t['name']) ?></h5>
<p class="card-text"><?= ucfirst($t['card_type']) ?> template<?= !(int)$t['is_active']?' (inactive)':'' ?></p>
<form method="post" class="d-inline">
<input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
<input type="hidden" name="action" value="select">
<input type="hidden" name="template_id" value="<?= (int)$t['id'] ?>">
<button class="btn btn-sm btn-primary" type="submit">Set as Default</button>
</form>
<?php if ($canManageTemplates): ?>
<form method="post" class="d-inline">
<input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
<input type="hidden" name="action" value="toggle">
<input type="hidden" name="template_id" value="<?= (int)$t['id'] ?>">
<button class="btn btn-sm btn-outline-secondary" type="submit">Toggle Active</button>
</form>
<?php endif; ?>
</div></div></div>
<?php endforeach; ?>
</div>
</div>
<?php if ($canGenerateTemplates): ?><script src="assets/js/template-generator.js" defer></script><?php endif; ?>
</body></html>
