<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/includes/hcp.php';
$user = app_hcp_require_manager();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('Method not allowed.');
}
if (!app_has_valid_csrf_token($_POST['csrf_token'] ?? null)) {
    http_response_code(400);
    exit('The form expired or was invalid. Reload the page and try again.');
}

$idInput = $_POST['provider_id'] ?? null;
$providerId = is_string($idInput)
    ? filter_var($idInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
    : false;
$action = $_POST['action'] ?? null;
if ($providerId === false || !is_string($action) || !in_array($action, ['activate', 'deactivate'], true)) {
    http_response_code(400);
    exit('The requested healthcare provider action is invalid.');
}

$pdo = null;
try {
    $pdo = require __DIR__ . '/../../app/config/database.php';
    $pdo->beginTransaction();
    $select = $pdo->prepare(
        'SELECT status
         FROM healthcare_providers
         WHERE id = :provider_id AND state = :state
         LIMIT 1
         FOR UPDATE'
    );
    $select->execute([
        'provider_id' => $providerId,
        'state' => app_hcp_state(),
    ]);
    $currentStatus = $select->fetchColumn();
    if ($currentStatus === false) {
        $pdo->rollBack();
        $_SESSION['hcp_error'] = 'The requested healthcare provider was not found.';
    } else {
        $newStatus = $action === 'activate' ? 'active' : 'inactive';
        if ($currentStatus === $newStatus) {
            $pdo->commit();
            $_SESSION['hcp_success'] = $newStatus === 'active'
                ? 'The healthcare facility is already active.'
                : 'The healthcare facility is already inactive.';
        } else {
            $update = $pdo->prepare(
                'UPDATE healthcare_providers
                 SET status = :status
                 WHERE id = :provider_id AND state = :state'
            );
            $update->execute([
                'status' => $newStatus,
                'provider_id' => $providerId,
                'state' => app_hcp_state(),
            ]);
            app_hcp_record_audit(
                $pdo,
                (int) $user['id'],
                $newStatus === 'active' ? 'hcp.activated' : 'hcp.deactivated',
                (int) $providerId
            );
            $pdo->commit();
            $_SESSION['hcp_success'] = $newStatus === 'active'
                ? 'Healthcare facility activated successfully.'
                : 'Healthcare facility deactivated successfully.';
        }
    }
} catch (PDOException | RuntimeException) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    $_SESSION['hcp_error'] = 'The healthcare provider status could not be changed. Please try again later.';
}

header('Location: index.php', true, 303);
exit;
