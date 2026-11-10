<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/includes/template_design.php';
require_once __DIR__ . '/includes/ai_template_service.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function scms_template_json_response(int $status, array $data): void
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    scms_template_json_response(405, ['error' => 'Method not allowed.']);
}

$currentUser = scms_require_auth();
if (!scms_has_permission('templates.generate')) {
    scms_template_json_response(403, ['error' => 'You do not have permission to generate template designs.']);
}

$rawInput = file_get_contents('php://input', false, null, 0, 12001);
if ($rawInput === false || strlen($rawInput) > 12000) {
    scms_template_json_response(413, ['error' => 'The request is too large.']);
}

$input = json_decode($rawInput, true);
if (!is_array($input) || json_last_error() !== JSON_ERROR_NONE) {
    scms_template_json_response(400, ['error' => 'Invalid JSON request.']);
}
if (!scms_csrf_is_valid($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) {
    scms_template_json_response(403, ['error' => 'Your session token is invalid or expired. Refresh the page and try again.']);
}

$promptValue = $input['prompt'] ?? null;
$prompt = is_string($promptValue) ? trim($promptValue) : '';
$promptLength = preg_match_all('/./us', $prompt, $promptCharacters);
$cardType = $input['type'] ?? null;
$primary = $input['primary'] ?? null;
$schoolId = filter_var($input['school_id'] ?? null, FILTER_VALIDATE_INT);

if ($prompt === '' || $promptLength === false || $promptLength > 2000) {
    scms_template_json_response(422, ['error' => 'Enter a prompt of up to 2,000 characters.']);
}
if (!in_array($cardType, ['staff', 'student'], true)) {
    scms_template_json_response(422, ['error' => 'Choose a valid card type.']);
}
if (!is_string($primary) || !preg_match('/^#[0-9a-fA-F]{6}$/', $primary)) {
    scms_template_json_response(422, ['error' => 'Choose a valid primary color.']);
}

$isSuperAdmin = ($currentUser['role'] ?? '') === 'super_admin';
$authorizedSchoolId = scms_current_tenant();
if ($isSuperAdmin) {
    if ($schoolId === false || $schoolId < 1) {
        scms_template_json_response(422, ['error' => 'Choose a valid school.']);
    }
    $schoolCheck = scms_database()->prepare('SELECT id FROM schools WHERE id = :id');
    $schoolCheck->execute(['id' => $schoolId]);
    if (!$schoolCheck->fetchColumn()) {
        scms_template_json_response(404, ['error' => 'The selected school was not found.']);
    }
    $authorizedSchoolId = (int) $schoolId;
} elseif ($authorizedSchoolId === null || ($schoolId !== false && $schoolId !== $authorizedSchoolId)) {
    scms_template_json_response(403, ['error' => 'You are not authorized to generate designs for that school.']);
}

if ($authorizedSchoolId === null) {
    scms_template_json_response(403, ['error' => 'A school must be selected for template generation.']);
}

$now = time();
$requestTimes = $_SESSION['scms_template_ai_requests'] ?? [];
if (!is_array($requestTimes)) {
    $requestTimes = [];
}
$requestTimes = array_values(array_filter(
    $requestTimes,
    static fn ($timestamp): bool => is_int($timestamp) && $timestamp > $now - 60
));
if (count($requestTimes) >= 5) {
    scms_template_json_response(429, ['error' => 'Generation limit reached. Please wait a minute before trying again.']);
}
$requestTimes[] = $now;
$_SESSION['scms_template_ai_requests'] = $requestTimes;

try {
    $design = scms_template_ai_generate_design($prompt, $cardType, strtolower($primary));
    $layout = scms_template_design_layout($design, $cardType);
    $previewHtml = scms_template_design_preview($layout);
    $generationMode = scms_template_generation_mode();
    scms_audit_log('template.generate_preview', 'school', $authorizedSchoolId, [
        'selected_school_id' => $authorizedSchoolId,
        'card_type' => $cardType,
        'variant' => $design['variant'],
        'generation_mode' => $generationMode,
    ]);

    scms_template_json_response(200, [
        'design' => $design,
        'preview_html' => $previewHtml,
        'generation_mode' => $generationMode,
    ]);
} catch (ScmsTemplateGenerationException $exception) {
    error_log('SCMS template generation error: ' . $exception->getMessage());
    scms_template_json_response($exception->httpStatus, ['error' => $exception->getMessage()]);
}
