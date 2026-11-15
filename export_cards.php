<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/includes/card_service.php';

$currentUser = scms_require_auth();
if (!scms_has_permission('cards.view')) {
    http_response_code(403);
    exit('Forbidden');
}

$requestedIds = $_GET['ids'] ?? '';
if (!is_string($requestedIds)) {
    http_response_code(400);
    exit('Invalid card selection.');
}

$rawIds = explode(',', $requestedIds);
$ids = [];
foreach ($rawIds as $rawId) {
    $id = filter_var(trim($rawId), FILTER_VALIDATE_INT);
    if ($id === false || $id < 1) {
        http_response_code(400);
        exit('Invalid card selection.');
    }
    $ids[] = $id;
}
$ids = array_values(array_unique($ids));
if ($ids === []) {
    http_response_code(400);
    exit('No cards selected.');
}

$database = scms_database();
$placeholders = implode(',', array_fill(0, count($ids), '?'));
$sql = "SELECT c.*, t.layout AS template_layout, s.name AS school_name, s.slug AS school_slug,
               s.logo_url, s.logo_version, s.primary_color, s.secondary_color
        FROM id_cards c
        LEFT JOIN card_templates t ON t.id = c.template_id
        JOIN schools s ON s.id = c.school_id
        WHERE c.id IN ($placeholders)";
$parameters = $ids;

if (($currentUser['role'] ?? '') !== 'super_admin') {
    $schoolId = scms_current_tenant();
    if ($schoolId === null) {
        http_response_code(403);
        exit('Your account is not assigned to a school.');
    }
    $sql .= ' AND c.school_id = ?';
    $parameters[] = $schoolId;
}

$statement = $database->prepare($sql);
$statement->execute($parameters);
$cards = $statement->fetchAll();
if ($cards === []) {
    http_response_code(404);
    exit('No accessible cards were found.');
}

header('Cache-Control: no-store, private');
header('Pragma: no-cache');
$academicYear = scms_card_academic_year();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Export Cards</title>
    <link rel="stylesheet" href="assets/css/cards.css">
    <link rel="stylesheet" href="assets/css/student-id-card.css">
    <link rel="stylesheet" href="assets/css/student-id-card-id2.css">
    <link rel="stylesheet" href="assets/css/staff-id-card-id3.css">
</head>
<body class="card-export-page">
<?php foreach ($cards as $card): ?>
    <?php
    $branding = [
        'name' => $card['school_name'],
        'slug' => $card['school_slug'],
        'logo_url' => $card['logo_url'],
        'logo_version' => $card['logo_version'],
        'primary_color' => $card['primary_color'],
        'secondary_color' => $card['secondary_color'],
    ];
    $schoolCode = strtoupper(substr((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $card['school_slug']), 0, 7));
    ?>
    <div class="scms-card-print-wrapper">
        <?= scms_card_service_render_html($card, (string) $card['school_name'], $schoolCode, $academicYear, $branding) ?>
    </div>
<?php endforeach; ?>
<script>window.onload = function () { window.print(); };</script>
</body>
</html>
