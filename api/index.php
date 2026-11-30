<?php
declare(strict_types=1);

/**
 * Vercel Serverless Front-Controller for SCMS root PHP pages.
 * Routes `/` and `/*.php` requests to the corresponding root PHP file.
 */

$projectRoot = dirname(__DIR__);
$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$requestPath = is_string($requestPath) ? $requestPath : '/';

$targetName = ltrim($requestPath, '/');
if ($targetName === '' || $targetName === 'index.php') {
    $targetName = 'index.php';
}

// Allow only single-segment root .php filenames (block traversal, subdirs, and test scripts)
if (
    str_contains($targetName, '/')
    || str_contains($targetName, '\\')
    || str_contains($targetName, '..')
    || str_starts_with($targetName, 'verify_')
    || !preg_match('/^[A-Za-z0-9_ .-]+\.php$/', $targetName)
) {
    http_response_code(404);
    echo 'Not Found';
    exit;
}

$targetFile = $projectRoot . DIRECTORY_SEPARATOR . $targetName;
$realRoot = realpath($projectRoot);
$realTarget = realpath($targetFile);

if (
    $realRoot === false
    || $realTarget === false
    || !str_starts_with($realTarget, $realRoot . DIRECTORY_SEPARATOR)
    || !is_file($realTarget)
) {
    http_response_code(404);
    echo 'Not Found';
    exit;
}

$_SERVER['SCRIPT_FILENAME'] = $realTarget;
$_SERVER['SCRIPT_NAME'] = '/' . $targetName;
$_SERVER['PHP_SELF'] = '/' . $targetName;

chdir($realRoot);
require $realTarget;
