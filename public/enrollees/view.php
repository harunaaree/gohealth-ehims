<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/includes/permissions.php';
require_once __DIR__ . '/../../app/includes/sidebar.php';
require_authentication();

try {
    $user = app_current_user();
    $hasPermission = app_user_can('enrollees.view');
} catch (RuntimeException) {
    http_response_code(503);
    exit('Authentication is temporarily unavailable. Please try again later.');
}

if ($user === null || !$hasPermission) {
    http_response_code(403);
    exit('Access denied.');
}

try {
    $navigationPermissions = [
        'enrollees.edit' => app_user_can('enrollees.edit'),
        'enrollees.id_card' => app_user_can('enrollees.id_card'),
    ];
} catch (RuntimeException) {
    http_response_code(503);
    exit('Authentication is temporarily unavailable. Please try again later.');
}

$referenceInput = $_GET['ref'] ?? null;
$enrollee = null;
$error = '';

if (
    !is_string($referenceInput)
    || !preg_match('/^[0-9]{1,20}$/D', $referenceInput)
    || ltrim($referenceInput, '0') === ''
    || (
        strlen(ltrim($referenceInput, '0')) === 20
        && strcmp(ltrim($referenceInput, '0'), '18446744073709551615') > 0
    )
) {
    http_response_code(400);
    $error = 'The enrollee reference number is invalid.';
} else {
    $reference = ltrim($referenceInput, '0');
    try {
        $pdo = require __DIR__ . '/../../app/config/database.php';
        $statement = $pdo->prepare(
            'SELECT e.enrollee_ref, e.beneficiary_ref, e.first_name, e.last_name,
                    e.sex, e.date_of_birth, e.residential_lga, hp.facility_name,
                    e.status, e.created_at, e.updated_at
             FROM enrollees e
             LEFT JOIN healthcare_providers hp ON hp.id = e.healthcare_provider_id
             WHERE e.enrollee_ref = :enrollee_ref
             LIMIT 1'
        );
        $statement->bindValue(':enrollee_ref', $reference, PDO::PARAM_STR);
        $statement->execute();
        $enrollee = $statement->fetch();

        if ($enrollee === false) {
            http_response_code(404);
            $error = 'The requested enrollee record was not found.';
            $enrollee = null;
        }
    } catch (PDOException | RuntimeException) {
        http_response_code(500);
        $error = 'Enrollee details are temporarily unavailable. Please try again later.';
    }
}

$displayValue = static fn (mixed $value): string => is_string($value) && $value !== ''
    ? $value
    : '—';
$csrfToken = app_csrf_token();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Enrollee Details | GOHEALTH EHIMS</title>
    <link rel="stylesheet" href="../assets/css/admin-dashboard.css">
</head>
<body>
    <div class="dashboard-shell">
        <?php app_render_sidebar($user, 'enrollees', '../', $csrfToken); ?>

        <main class="main-content">
            <header class="page-header">
                <div>
                    <p class="eyebrow">ENROLLEE MANAGEMENT</p>
                    <h1>Enrollee details</h1>
                    <p class="welcome-message">Review the enrollee record and its current status.</p>
                </div>
                <div class="role-badge"><span class="status-dot" aria-hidden="true"></span><?= htmlspecialchars($user['role'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></div>
            </header>

            <?php if ($error !== ''): ?>
                <p class="form-alert error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p>
                <a class="secondary-link" href="index.php">Back to enrollees</a>
            <?php elseif ($enrollee !== null): ?>
                <section class="record-panel detail-panel" aria-labelledby="detail-heading">
                    <div class="record-panel-heading">
                        <div>
                            <h2 id="detail-heading">Beneficiary details</h2>
                            <p class="reference-cell">
                                Official reference:
                                <?= htmlspecialchars($displayValue($enrollee['beneficiary_ref'] ?? null), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
                            </p>
                        </div>
                        <span class="status-label status-<?= htmlspecialchars($enrollee['status'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"><?= htmlspecialchars(ucfirst($enrollee['status']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span>
                    </div>
                    <dl class="detail-grid">
                        <div><dt>First name</dt><dd><?= htmlspecialchars($displayValue($enrollee['first_name'] ?? null), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></dd></div>
                        <div><dt>Last name</dt><dd><?= htmlspecialchars($displayValue($enrollee['last_name'] ?? null), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></dd></div>
                        <div><dt>Sex</dt><dd><?= htmlspecialchars(isset($enrollee['sex']) && $enrollee['sex'] !== '' ? ucfirst($enrollee['sex']) : '—', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></dd></div>
                        <div><dt>Date of birth</dt><dd><?= htmlspecialchars($displayValue($enrollee['date_of_birth'] ?? null), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></dd></div>
                        <div><dt>Residential LGA</dt><dd><?= htmlspecialchars($displayValue($enrollee['residential_lga'] ?? null), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></dd></div>
                        <div><dt>Healthcare facility</dt><dd><?= htmlspecialchars($displayValue($enrollee['facility_name'] ?? null), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></dd></div>
                        <div><dt>Enrolment status</dt><dd><?= htmlspecialchars(ucfirst($enrollee['status']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></dd></div>
                        <div><dt>Date created</dt><dd><?= htmlspecialchars($displayValue($enrollee['created_at'] ?? null), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></dd></div>
                        <div><dt>Last updated</dt><dd><?= htmlspecialchars($displayValue($enrollee['updated_at'] ?? null), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></dd></div>
                    </dl>
                    <div class="form-actions">
                        <?php if ($navigationPermissions['enrollees.edit']): ?>
                            <a class="primary-link" href="edit.php?ref=<?= rawurlencode((string) $enrollee['enrollee_ref']) ?>">Edit beneficiary details</a>
                        <?php endif; ?>
                        <?php if ($navigationPermissions['enrollees.id_card']): ?>
                            <a class="primary-link" href="id_card.php?ref=<?= rawurlencode((string) $enrollee['enrollee_ref']) ?>">Preview ID card</a>
                        <?php endif; ?>
                        <a class="secondary-link" href="index.php">Back to enrollees</a>
                    </div>
                </section>
            <?php endif; ?>

            <footer class="page-footer"><span>GOHEALTH EHIMS</span><span>Administrator workspace</span></footer>
        </main>
    </div>
</body>
</html>
