<?php
declare(strict_types=1);

function scms_store_student_profile_image(mixed $upload, string $existingPath): array
{
    if ($upload === null) {
        return ['path' => $existingPath, 'absolute_path' => null];
    }
    if (!is_array($upload)) {
        throw new RuntimeException('The uploaded profile image is invalid.');
    }

    if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return ['path' => $existingPath, 'absolute_path' => null];
    }

    $uploadError = $upload['error'] ?? null;
    if ($uploadError !== UPLOAD_ERR_OK) {
        throw new RuntimeException(
            $uploadError === UPLOAD_ERR_INI_SIZE || $uploadError === UPLOAD_ERR_FORM_SIZE
                ? 'The profile image must be no larger than 5 MB.'
                : 'The profile image could not be uploaded.'
        );
    }
    if (!isset($upload['tmp_name'], $upload['size'])
        || !is_string($upload['tmp_name'])
        || !is_int($upload['size'])
        || $upload['size'] < 1
        || $upload['size'] > 5 * 1024 * 1024
        || !is_uploaded_file($upload['tmp_name'])) {
        throw new RuntimeException('The uploaded profile image is invalid or exceeds the 5 MB limit.');
    }

    $fileInfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $fileInfo->file($upload['tmp_name']);
    $extensionByMime = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];
    if (!is_string($mime) || !isset($extensionByMime[$mime])) {
        throw new RuntimeException('Profile images must be JPG, PNG, or WebP files.');
    }

    $uploadDirectory = __DIR__ . '/../uploads/student-profiles';
    if (!is_dir($uploadDirectory)
        && !mkdir($uploadDirectory, 0755, true)
        && !is_dir($uploadDirectory)) {
        throw new RuntimeException('The profile image upload folder could not be created.');
    }

    $fileName = bin2hex(random_bytes(16)) . '.' . $extensionByMime[$mime];
    $absolutePath = $uploadDirectory . '/' . $fileName;
    if (!move_uploaded_file($upload['tmp_name'], $absolutePath)) {
        throw new RuntimeException('The profile image could not be saved.');
    }

    return [
        'path' => 'uploads/student-profiles/' . $fileName,
        'absolute_path' => $absolutePath,
    ];
}
