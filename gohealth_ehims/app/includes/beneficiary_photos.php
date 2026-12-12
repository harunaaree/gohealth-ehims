<?php
declare(strict_types=1);

final class InvalidBeneficiaryPhotoException extends RuntimeException
{
}

function app_beneficiary_photo_directory(bool $create = false): string
{
    $directory = dirname(__DIR__, 4)
        . DIRECTORY_SEPARATOR . 'gohealth_ehims_private'
        . DIRECTORY_SEPARATOR . 'beneficiary_photos';

    if ($create && !is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Private photograph storage is unavailable.');
    }

    if (!is_dir($directory) || is_link($directory)) {
        if ($create) {
            throw new RuntimeException('Private photograph storage is unavailable.');
        }

        return $directory;
    }

    $resolvedDirectory = realpath($directory);
    $documentRoot = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
    if ($resolvedDirectory === false) {
        throw new RuntimeException('Private photograph storage is unavailable.');
    }

    if ($documentRoot !== false) {
        $documentRootPrefix = rtrim($documentRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $resolvedPrefix = rtrim($resolvedDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (stripos($resolvedPrefix, $documentRootPrefix) === 0) {
            throw new RuntimeException('Photograph storage must be outside the public web directory.');
        }
    }

    return $resolvedDirectory;
}

function app_beneficiary_photo_path(string $fileName): ?string
{
    if (!preg_match('/^[a-f0-9]{48}\.(jpg|png|webp)$/D', $fileName)) {
        return null;
    }

    $directory = app_beneficiary_photo_directory();
    $path = realpath($directory . DIRECTORY_SEPARATOR . $fileName);
    if (
        $path === false
        || dirname($path) !== $directory
        || !is_file($path)
        || is_link($directory . DIRECTORY_SEPARATOR . $fileName)
    ) {
        return null;
    }

    return $path;
}

function app_store_beneficiary_photo(mixed $upload): ?string
{
    if ($upload === null || (is_array($upload) && ($upload['error'] ?? null) === UPLOAD_ERR_NO_FILE)) {
        return null;
    }

    if (
        !is_array($upload)
        || !isset($upload['error'], $upload['tmp_name'], $upload['name'], $upload['size'])
        || !is_int($upload['error'])
        || !is_string($upload['tmp_name'])
        || !is_string($upload['name'])
        || !is_int($upload['size'])
    ) {
        throw new InvalidBeneficiaryPhotoException('The photograph upload is invalid.');
    }

    if ($upload['error'] !== UPLOAD_ERR_OK) {
        throw new InvalidBeneficiaryPhotoException('The photograph could not be uploaded.');
    }

    if (!is_uploaded_file($upload['tmp_name'])) {
        throw new InvalidBeneficiaryPhotoException('The photograph upload is invalid.');
    }

    $actualSize = filesize($upload['tmp_name']);
    if (
        $actualSize === false
        || $actualSize < 1
        || $actualSize > 5 * 1024 * 1024
        || $upload['size'] !== $actualSize
    ) {
        throw new InvalidBeneficiaryPhotoException('Choose an image no larger than 5 MB.');
    }

    $extensions = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
    ];
    $extension = strtolower(pathinfo($upload['name'], PATHINFO_EXTENSION));
    if (!isset($extensions[$extension])) {
        throw new InvalidBeneficiaryPhotoException('Use a JPEG, PNG, or WebP photograph.');
    }

    $fileInfo = new finfo(FILEINFO_MIME_TYPE);
    $mimeType = $fileInfo->file($upload['tmp_name']);
    $imageInfo = @getimagesize($upload['tmp_name']);
    $imageTypes = [
        'image/jpeg' => IMAGETYPE_JPEG,
        'image/png' => IMAGETYPE_PNG,
        'image/webp' => IMAGETYPE_WEBP,
    ];

    if (
        !is_string($mimeType)
        || !isset($imageTypes[$mimeType])
        || $extensions[$extension] !== $mimeType
        || !is_array($imageInfo)
        || ($imageInfo['mime'] ?? null) !== $mimeType
        || ($imageInfo[2] ?? null) !== $imageTypes[$mimeType]
    ) {
        throw new InvalidBeneficiaryPhotoException('The file is not a valid JPEG, PNG, or WebP image.');
    }

    $width = $imageInfo[0] ?? 0;
    $height = $imageInfo[1] ?? 0;
    if (
        !is_int($width)
        || !is_int($height)
        || $width < 120
        || $height < 120
        || $width > 6000
        || $height > 6000
        || $width * $height > 25000000
    ) {
        throw new InvalidBeneficiaryPhotoException('The photograph dimensions are outside the allowed range.');
    }

    $storedExtension = $mimeType === 'image/jpeg' ? 'jpg' : substr($mimeType, strlen('image/'));
    try {
        $fileName = bin2hex(random_bytes(24)) . '.' . $storedExtension;
    } catch (Exception $exception) {
        throw new RuntimeException('A secure photograph filename could not be generated.', 0, $exception);
    }

    $destination = app_beneficiary_photo_directory(true) . DIRECTORY_SEPARATOR . $fileName;
    if (!move_uploaded_file($upload['tmp_name'], $destination)) {
        throw new RuntimeException('The photograph could not be stored securely.');
    }
    if (DIRECTORY_SEPARATOR !== '\\' && !chmod($destination, 0600)) {
        if (!unlink($destination)) {
            error_log('Unable to remove a beneficiary photograph after a storage permission failure.');
        }
        throw new RuntimeException('The photograph could not be stored securely.');
    }

    return $fileName;
}

function app_delete_beneficiary_photo(?string $fileName): bool
{
    if ($fileName === null) {
        return true;
    }

    $path = app_beneficiary_photo_path($fileName);
    return $path === null || unlink($path);
}
