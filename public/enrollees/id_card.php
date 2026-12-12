<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/includes/beneficiary_id_cards.php';
require_once __DIR__ . '/../../app/includes/sidebar.php';

$user = app_require_beneficiary_id_card_permission();
$enrolleeId = app_valid_enrollee_id($_GET['ref'] ?? null);
$beneficiary = null;
$error = '';

if ($enrolleeId === null) {
    http_response_code(400);
    $error = 'The enrollee reference is invalid.';
} else {
    try {
        $pdo = require __DIR__ . '/../../app/config/database.php';
        $beneficiary = app_fetch_beneficiary_id_card($pdo, $enrolleeId);
        if ($beneficiary === false) {
            http_response_code(404);
            $error = 'The requested enrollee record was not found.';
            $beneficiary = null;
        }
    } catch (PDOException | RuntimeException) {
        http_response_code(500);
        $error = 'Beneficiary ID card details are temporarily unavailable.';
    }
}

$csrfToken = app_csrf_token();
header('Cache-Control: no-store, private');
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Beneficiary ID Card | GOHEALTH EHIMS</title>
    <link rel="stylesheet" href="../assets/css/admin-dashboard.css">
    <link rel="stylesheet" href="../assets/css/id-card.css">
</head>
<body>
    <div class="dashboard-shell">
        <?php app_render_sidebar($user, 'enrollees', '../', $csrfToken); ?>
        <main class="main-content">
        <div class="id-card-preview-page">
            <header class="page-header">
                <div>
                    <p class="eyebrow">ENROLLEE MANAGEMENT</p>
                    <h1>Beneficiary ID card</h1>
                    <p class="welcome-message">Preview the CR80 landscape card before requesting it for print.</p>
                </div>
                <div class="role-badge">
                    <span class="status-dot" aria-hidden="true"></span>
                    <?= htmlspecialchars($user['role'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
                </div>
            </header>

            <?php if ($error !== ''): ?>
                <p class="form-alert error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p>
            <?php elseif ($beneficiary !== null): ?>
                <div class="id-card-preview">
                    <?php app_render_beneficiary_id_card($beneficiary); ?>
                </div>
                <div class="id-card-page-actions">
                    <form method="post" action="id_card_print.php">
                        <input type="hidden" name="csrf_token"
                               value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="ref"
                               value="<?= htmlspecialchars((string) $beneficiary['enrollee_ref'], ENT_QUOTES, 'UTF-8') ?>">
                        <button class="primary-button" type="submit">Request ID card print</button>
                    </form>
                    <a class="secondary-link" href="view.php?ref=<?= rawurlencode((string) $beneficiary['enrollee_ref']) ?>">Back to beneficiary details</a>
                </div>
            <?php endif; ?>
        </div>
        </main>
    </div>
</body>
</html>
