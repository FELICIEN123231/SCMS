<?php
declare(strict_types=1);

require_once __DIR__ . '/../auth.php';

$user = scms_require_auth();
header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method Not Allowed']);
    exit;
}

$rawInput = file_get_contents('php://input');
$input = is_string($rawInput) && $rawInput !== '' ? json_decode($rawInput, true) : null;
if (!is_array($input)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid JSON payload.']);
    exit;
}

$themeMode = isset($input['theme_mode']) && is_string($input['theme_mode']) ? strtolower(trim($input['theme_mode'])) : null;
$themeAccent = isset($input['theme_accent']) && is_string($input['theme_accent']) ? strtolower(trim($input['theme_accent'])) : null;

$allowedModes = ['light', 'dark'];
$allowedAccents = ['blue', 'indigo', 'emerald', 'purple', 'amber', 'rose'];

if ($themeMode !== null && !in_array($themeMode, $allowedModes, true)) {
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => 'Invalid theme mode specified.']);
    exit;
}

if ($themeAccent !== null && !in_array($themeAccent, $allowedAccents, true)) {
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => 'Invalid theme accent specified.']);
    exit;
}

if ($themeMode === null && $themeAccent === null) {
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => 'No theme settings provided.']);
    exit;
}

// Persist in session immediately for active requests
if ($themeMode !== null) {
    $_SESSION['theme_mode'] = $themeMode;
}
if ($themeAccent !== null) {
    $_SESSION['theme_accent'] = $themeAccent;
}

// Persist to database if available
$dbUpdated = false;
try {
    $db = scms_database();
    $updates = [];
    $params = ['id' => $user['id']];

    if ($themeMode !== null) {
        $updates[] = 'theme_mode = :theme_mode';
        $params['theme_mode'] = $themeMode;
    }
    if ($themeAccent !== null) {
        $updates[] = 'theme_accent = :theme_accent';
        $params['theme_accent'] = $themeAccent;
    }

    if ($updates !== []) {
        $sql = 'UPDATE users SET ' . implode(', ', $updates) . ' WHERE id = :id';
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $dbUpdated = true;
    }
} catch (Throwable $e) {
    error_log('SCMS theme update database error: ' . $e->getMessage());
    // Session is still updated so current session keeps the theme
}

echo json_encode([
    'success' => true,
    'theme_mode' => $themeMode ?? ($_SESSION['theme_mode'] ?? 'light'),
    'theme_accent' => $themeAccent ?? ($_SESSION['theme_accent'] ?? 'blue'),
    'persisted_to_db' => $dbUpdated,
]);
