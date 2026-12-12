<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/includes/beneficiary_id_cards.php';

$user = app_require_beneficiary_id_card_permission();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('Method not allowed.');
}

if (!app_has_valid_csrf_token($_POST['csrf_token'] ?? null)) {
    http_response_code(400);
    exit('The request expired or was invalid. Reload the ID card preview and try again.');
}

$enrolleeId = app_valid_enrollee_id($_POST['ref'] ?? null);
if ($enrolleeId === null) {
    http_response_code(400);
    exit('The enrollee reference is invalid.');
}

$pdo = null;
try {
    $pdo = require __DIR__ . '/../../app/config/database.php';
    $pdo->beginTransaction();
    $beneficiary = app_fetch_beneficiary_id_card($pdo, $enrolleeId);
    if ($beneficiary === false) {
        $pdo->rollBack();
        http_response_code(404);
        exit('The requested enrollee record was not found.');
    }

    $details = json_encode(
        ['beneficiary_ref' => $beneficiary['beneficiary_ref']],
        JSON_THROW_ON_ERROR
    );
    $auditStatement = $pdo->prepare(
        'INSERT INTO audit_logs (actor_user_id, action, entity_type, entity_id, details)
         VALUES (:actor_user_id, :action, :entity_type, :entity_id, :details)'
    );
    $auditStatement->execute([
        'actor_user_id' => $user['id'],
        'action' => 'enrollee.id_card.print_requested',
        'entity_type' => 'enrollee',
        'entity_id' => $beneficiary['enrollee_ref'],
        'details' => $details,
    ]);
    $pdo->commit();
} catch (PDOException | RuntimeException | JsonException) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    exit('The ID card could not be prepared for printing.');
}

header('Cache-Control: no-store, private');
header('Content-Type: text/html; charset=UTF-8');
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Print Beneficiary ID Card | GOHEALTH EHIMS</title>
    <link rel="stylesheet" href="../assets/css/id-card.css">
</head>
<body>
    <?php app_render_beneficiary_id_card($beneficiary); ?>
    <div class="print-controls">
        <button type="button" onclick="window.print()">Print ID card</button>
        <a href="id_card.php?ref=<?= rawurlencode((string) $beneficiary['enrollee_ref']) ?>">Back to preview</a>
    </div>
</body>
</html>
