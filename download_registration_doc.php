<?php

declare(strict_types=1);

require_once __DIR__ . '/auth.php';

$user = scms_require_auth();
$isSuperAdmin = $user['role'] === 'super_admin';

if (!$isSuperAdmin && !scms_has_permission('staff.view')) {
    http_response_code(403);
    exit('You do not have permission to access registration documents.');
}

$documentId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
if ($documentId === false || $documentId === null || $documentId < 1) {
    http_response_code(400);
    exit('Invalid document ID.');
}

$database = scms_database();
$tenantSchoolId = scms_current_tenant();

$query = 'SELECT d.*, r.school_id
          FROM staff_registration_documents d
          INNER JOIN staff_registrations r ON r.id = d.registration_id
          WHERE d.id = :id
          LIMIT 1';

$statement = $database->prepare($query);
$statement->execute(['id' => $documentId]);
$document = $statement->fetch();

if ($document === false) {
    http_response_code(404);
    exit('Document not found.');
}

if (!$isSuperAdmin && (int) $document['school_id'] !== $tenantSchoolId) {
    http_response_code(403);
    exit('Access to this document is restricted to the assigned school.');
}

$filePath = __DIR__ . '/' . $document['stored_file_path'];
if (!file_exists($filePath) || !is_readable($filePath)) {
    http_response_code(404);
    exit('The document file could not be located on the server.');
}

// Clean output buffer before streaming binary
if (ob_get_level() > 0) {
    ob_end_clean();
}

$mimeType = $document['mime_type'] ?: 'application/octet-stream';
$filename = basename($document['original_filename']);

header('Content-Type: ' . $mimeType);
header('Content-Length: ' . (string) filesize($filePath));
header('Content-Disposition: inline; filename="' . addslashes($filename) . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-cache, must-revalidate');
header('Pragma: no-cache');

readfile($filePath);
exit;
