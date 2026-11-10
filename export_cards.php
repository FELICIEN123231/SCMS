<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/includes/card_service.php';

$currentUser = scms_require_auth();
if (!scms_has_permission('cards.view')) { http_response_code(403); exit('Forbidden'); }

$database = scms_database();
$ids = array_filter(array_map('intval', explode(',', (string)($_GET['ids'] ?? ''))));
if (!$ids) { http_response_code(400); exit('No cards'); }

$placeholders = implode(',', array_fill(0, count($ids), '?'));
$stmt = $database->prepare("SELECT c.*, t.layout AS template_layout FROM id_cards c LEFT JOIN card_templates t ON t.id=c.template_id WHERE c.id IN ($placeholders)");
$stmt->execute($ids);
$cards = $stmt->fetchAll();

$academicYear = scms_card_academic_year();
?>
<!DOCTYPE html><html><head><meta charset="UTF-8"><title>Export Cards</title>
<link rel="stylesheet" href="assets/css/cards.css"></head><body>
<?php foreach ($cards as $card): ?>
<div class="scms-card-print-wrapper">
<?= scms_card_service_render_html($card, 'School', '', $academicYear) ?>
</div>
<?php endforeach; ?>
<script>window.onload=function(){window.print();};</script>
</body></html>
