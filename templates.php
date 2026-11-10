<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
$currentUser = scms_require_auth();
if (!scms_has_permission('cards.view')) { http_response_code(403); exit('Forbidden'); }
$database = scms_database();
$csrfToken = scms_csrf_token();
$isSuperAdmin = ($currentUser['role'] ?? '') === 'super_admin';
$sessionSchoolId = scms_current_tenant();
$schools = $isSuperAdmin ? $database->query('SELECT id,name,slug FROM schools ORDER BY name')->fetchAll() : (function() use($database,$sessionSchoolId){$s=$database->prepare('SELECT id,name,slug FROM schools WHERE id=:id');$s->execute(['id'=>$sessionSchoolId]);return $s->fetchAll();})();
$schoolIds = array_map(fn($r)=>(int)$r['id'],$schools);
$selectedSchoolId = $isSuperAdmin ? ($schoolIds[0] ?? 0) : (int)($sessionSchoolId ?? 0);
$req = filter_var($_GET['school_id'] ?? null, FILTER_VALIDATE_INT);
if ($req !== false && $req !== null && in_array((int)$req,$schoolIds,true)) $selectedSchoolId=(int)$req;

if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (!scms_csrf_is_valid($_POST['csrf_token'] ?? null)) { $_SESSION['scms_flash_error']='Session expired.'; header('Location: templates.php?school_id='.$selectedSchoolId); exit; }
    $action = $_POST['action'] ?? '';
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
    } elseif ($action === 'create' && $isSuperAdmin) {
        $name = trim((string)($_POST['name'] ?? ''));
        $cardType = ($_POST['card_type'] ?? '') === 'student' ? 'student' : 'staff';
        $layout = trim((string)($_POST['layout'] ?? ''));
        $applyAll = isset($_POST['apply_all']);
        $targets = $applyAll ? $schoolIds : [$selectedSchoolId];
        if ($name === '') {
            $_SESSION['scms_flash_error']='Template name is required.';
        } else {
            $ins = $database->prepare('INSERT INTO card_templates (school_id,name,card_type,layout,is_default,is_active) VALUES (:sid,:name,:type,:layout,0,1)');
            foreach ($targets as $sid) {
                $ins->execute(['sid'=>$sid,'name'=>$name,'type'=>$cardType,'layout'=>$layout !== '' ? $layout : null]);
            }
            if (function_exists('scms_audit_log')) scms_audit_log('template.create','template',0,['name'=>$name,'card_type'=>$cardType,'schools'=>$targets]);
            $_SESSION['scms_flash_success']='Template created.';
        }
    } elseif ($action === 'toggle' && $isSuperAdmin) {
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

<?php if ($isSuperAdmin): ?>
<div class="card mb-4">
<div class="card-body">
<h5 class="card-title">Create Template</h5>
<form method="post">
<input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
<input type="hidden" name="action" value="create">
<div class="row g-2">
<div class="col-md-4"><input class="form-control" name="name" placeholder="Template name" required></div>
<div class="col-md-2"><select class="form-select" name="card_type"><option value="staff">Staff</option><option value="student">Student</option></select></div>
<div class="col-md-6"><textarea class="form-control" name="layout" rows="2" placeholder="HTML layout (optional)"></textarea></div>
</div>
<div class="mt-2">
<label><input type="checkbox" name="apply_all" value="1"> Apply to all schools</label>
<button class="btn btn-outline-primary btn-sm" type="button" id="ai-gen-btn">Generate with AI</button>
<script>
document.getElementById('ai-gen-btn')?.addEventListener('click', async () => {
  const res = await fetch('ai_generate_template.php', {method:'POST', headers:{'Content-Type':'application/json'}, body: JSON.stringify({school:'School', type:'staff', primary:'#2563eb'})});
  const data = await res.json();
  if (data.layout) {
    const ta = document.querySelector('textarea[name="layout"]');
    if (ta) ta.value = data.layout;
  }
});
</script>
</div>
</form>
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
<?php if ($isSuperAdmin): ?>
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
</body></html>
