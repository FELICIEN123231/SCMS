<?php
declare(strict_types=1);

function scms_user_profile_image_url(mixed $storedPath): string
{
    $placeholder = 'assets/images/user-placeholder.svg';
    if (!is_string($storedPath) || trim($storedPath) === '') {
        return $placeholder;
    }

    $path = ltrim(trim($storedPath), '/\\');
    if ($path === $placeholder) {
        return $placeholder;
    }

    // Support both 32-char hex filenames (scms_store_user_profile_image) and user_ID_hex filenames (profile.php)
    if (!preg_match('~^uploads/user-profiles/([a-zA-Z0-9_\-]+\.(?:jpg|jpeg|png|webp))$~i', $path, $matches)) {
        return $placeholder;
    }

    $uploadDirectory = realpath(dirname(__DIR__) . '/uploads/user-profiles');
    $imageFile = $uploadDirectory === false ? false : realpath($uploadDirectory . DIRECTORY_SEPARATOR . $matches[1]);
    if ($uploadDirectory === false || $imageFile === false || !str_starts_with($imageFile, $uploadDirectory . DIRECTORY_SEPARATOR)) {
        return $placeholder;
    }

    return 'uploads/user-profiles/' . $matches[1] . '?v=' . (int) filemtime($imageFile);
}

function scms_store_user_profile_image(array $upload): string
{
    $uploadError = $upload['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($uploadError !== UPLOAD_ERR_OK) {
        throw new RuntimeException(
            $uploadError === UPLOAD_ERR_INI_SIZE || $uploadError === UPLOAD_ERR_FORM_SIZE
                ? 'The profile image must be no larger than 5 MB.'
                : 'The profile image could not be uploaded.'
        );
    }

    $temporaryPath = $upload['tmp_name'] ?? '';
    $size = $upload['size'] ?? 0;
    if (!is_string($temporaryPath) || !is_uploaded_file($temporaryPath)) {
        throw new RuntimeException('The uploaded profile image is invalid.');
    }
    if (!is_int($size) || $size < 1 || $size > 5 * 1024 * 1024) {
        throw new RuntimeException('The profile image must be no larger than 5 MB.');
    }

    $fileInfo = new finfo(FILEINFO_MIME_TYPE);
    $mimeType = $fileInfo->file($temporaryPath);
    $extensions = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];
    $imageInfo = getimagesize($temporaryPath);
    if (!is_string($mimeType) || !isset($extensions[$mimeType])
        || $imageInfo === false || ($imageInfo['mime'] ?? null) !== $mimeType) {
        throw new RuntimeException('Profile images must be valid JPG, PNG, or WebP files.');
    }

    $uploadDirectory = dirname(__DIR__) . '/uploads/user-profiles';
    if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0755, true) && !is_dir($uploadDirectory)) {
        throw new RuntimeException('The profile image upload folder could not be created.');
    }

    $fileName = bin2hex(random_bytes(16)) . '.' . $extensions[$mimeType];
    if (!move_uploaded_file($temporaryPath, $uploadDirectory . '/' . $fileName)) {
        throw new RuntimeException('The profile image could not be saved.');
    }

    return 'uploads/user-profiles/' . $fileName;
}

function scms_remove_unreferenced_user_profile_image(?string $path): void
{
    if (!is_string($path) || !preg_match('~^uploads/user-profiles/([a-zA-Z0-9_\-]+\.(?:jpg|jpeg|png|webp))$~i', $path, $matches)) {
        return;
    }

    $imagePath = dirname(__DIR__) . '/uploads/user-profiles/' . $matches[1];
    if (is_file($imagePath) && !unlink($imagePath)) {
        error_log('SCMS user profile image cleanup failed: ' . $matches[1]);
    }
}
