<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/includes/beneficiary_id_cards.php';
require_once __DIR__ . '/../../app/includes/beneficiary_photos.php';

app_require_beneficiary_id_card_permission();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    exit('Method not allowed.');
}

$enrolleeId = app_valid_enrollee_id($_GET['ref'] ?? null);
if ($enrolleeId === null) {
    http_response_code(400);
    exit('The enrollee reference is invalid.');
}

try {
    $pdo = require __DIR__ . '/../../app/config/database.php';
    $statement = $pdo->prepare(
        'SELECT photo_path
         FROM enrollees
         WHERE enrollee_ref = :enrollee_ref
         LIMIT 1'
    );
    $statement->bindValue(':enrollee_ref', $enrolleeId, PDO::PARAM_STR);
    $statement->execute();
    $fileName = $statement->fetchColumn();
} catch (PDOException | RuntimeException) {
    http_response_code(500);
    exit('The beneficiary photograph is temporarily unavailable.');
}

if (!is_string($fileName) || $fileName === '') {
    http_response_code(404);
    exit('The beneficiary photograph was not found.');
}

try {
    $path = app_beneficiary_photo_path($fileName);
} catch (RuntimeException) {
    http_response_code(500);
    exit('The beneficiary photograph is temporarily unavailable.');
}

if ($path === null) {
    http_response_code(404);
    exit('The beneficiary photograph was not found.');
}

$fileInfo = new finfo(FILEINFO_MIME_TYPE);
$mimeType = $fileInfo->file($path);
if (!is_string($mimeType) || !in_array($mimeType, ['image/jpeg', 'image/png', 'image/webp'], true)) {
    http_response_code(415);
    exit('The beneficiary photograph format is not supported.');
}

header('Content-Type: ' . $mimeType);
header('Content-Length: ' . (string) filesize($path));
header('Content-Disposition: inline; filename="beneficiary-photo.' . ($mimeType === 'image/jpeg' ? 'jpg' : substr($mimeType, strlen('image/'))) . '"');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('Cross-Origin-Resource-Policy: same-origin');
readfile($path);
