<?php
declare(strict_types=1);

function scms_get_school_branding(PDO $database, int $schoolId): ?array
{
    $statement = $database->prepare(
        'SELECT id, name, slug, logo_url, logo_version, primary_color, secondary_color
         FROM schools
         WHERE id = :id
         LIMIT 1'
    );
    $statement->execute(['id' => $schoolId]);
    $branding = $statement->fetch();

    return $branding === false ? null : $branding;
}

function scms_school_logo_url(array $branding): string
{
    $path = $branding['logo_url'] ?? '';
    if (!is_string($path) || !preg_match('~^/?uploads/school-logos/[A-Za-z0-9._-]+$~', $path)) {
        return '';
    }

    return ltrim($path, '/') . '?v=' . max(1, (int) ($branding['logo_version'] ?? 1));
}

function scms_store_school_logo(array $upload): string
{
    $uploadError = $upload['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($uploadError !== UPLOAD_ERR_OK) {
        throw new RuntimeException(
            $uploadError === UPLOAD_ERR_INI_SIZE || $uploadError === UPLOAD_ERR_FORM_SIZE
                ? 'The logo file must be no larger than 2 MB.'
                : 'The logo could not be uploaded. Please try again.'
        );
    }

    $temporaryPath = $upload['tmp_name'] ?? '';
    $fileSize = $upload['size'] ?? 0;
    if (!is_string($temporaryPath) || !is_uploaded_file($temporaryPath)) {
        throw new RuntimeException('The uploaded logo could not be verified.');
    }
    if (!is_int($fileSize) || $fileSize < 1 || $fileSize > 2 * 1024 * 1024) {
        throw new RuntimeException('The logo file must be no larger than 2 MB.');
    }

    $fileInfo = new finfo(FILEINFO_MIME_TYPE);
    $mimeType = $fileInfo->file($temporaryPath);
    $extensions = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];
    if (!is_string($mimeType) || !isset($extensions[$mimeType])) {
        throw new RuntimeException('Only JPG, PNG, or WebP logo files are allowed.');
    }

    $imageInfo = getimagesize($temporaryPath);
    if ($imageInfo === false || ($imageInfo['mime'] ?? null) !== $mimeType) {
        throw new RuntimeException('The uploaded logo is not a valid image.');
    }

    $uploadDirectory = dirname(__DIR__) . '/uploads/school-logos';
    if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0755, true) && !is_dir($uploadDirectory)) {
        throw new RuntimeException('The upload folder could not be created.');
    }

    $fileName = bin2hex(random_bytes(16)) . '.' . $extensions[$mimeType];
    if (!move_uploaded_file($temporaryPath, $uploadDirectory . '/' . $fileName)) {
        throw new RuntimeException('The logo file could not be uploaded.');
    }

    return '/uploads/school-logos/' . $fileName;
}
