<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/includes/hcp.php';
require_once __DIR__ . '/../../app/includes/sidebar.php';
$user = app_hcp_require_manager();

$idInput = $_POST['provider_id'] ?? $_GET['id'] ?? null;
$providerId = is_string($idInput)
    ? filter_var($idInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
    : false;
if ($providerId === false) {
    http_response_code(400);
    exit('The healthcare provider ID is invalid.');
}
$providerId = (int) $providerId;
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    http_response_code(405);
    exit('Method not allowed.');
}

try {
    $pdo = require __DIR__ . '/../../app/config/database.php';
    $select = $pdo->prepare(
        'SELECT id, facility_name, state, lga
         FROM healthcare_providers
         WHERE id = :provider_id
           AND state = :state
         LIMIT 1'
    );
    $select->execute([
        'provider_id' => $providerId,
        'state' => app_hcp_state(),
    ]);
    $provider = $select->fetch();
} catch (PDOException | RuntimeException) {
    http_response_code(500);
    exit('The healthcare provider could not be loaded. Please try again later.');
}
if ($provider === false) {
    http_response_code(404);
    exit('Healthcare provider not found.');
}

$facilityName = $provider['facility_name'];
$state = app_hcp_state();
$lga = $provider['lga'];
$formError = '';
$statusCode = 200;
if ($method === 'POST') {
    if (!app_has_valid_csrf_token($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        exit('The form expired or was invalid. Reload the page and try again.');
    }

    $facilityName = is_string($_POST['facility_name'] ?? null) ? trim($_POST['facility_name']) : '';
    $state = app_hcp_state();
    $lga = is_string($_POST['lga'] ?? null) ? $_POST['lga'] : '';
    if (!app_hcp_valid_facility_name($facilityName)) {
        $formError = 'Enter a facility name between 2 and 150 characters.';
    } elseif (!app_hcp_valid_lga($lga)) {
        $formError = 'Select one of the approved Gombe State LGAs.';
    } else {
        try {
            $pdo->beginTransaction();
            $lock = $pdo->prepare(
                'SELECT id
                 FROM healthcare_providers
                 WHERE id = :provider_id AND state = :state
                 LIMIT 1
                 FOR UPDATE'
            );
            $lock->execute([
                'provider_id' => $providerId,
                'state' => app_hcp_state(),
            ]);
            if ($lock->fetchColumn() === false) {
                $pdo->rollBack();
                http_response_code(404);
                exit('Healthcare provider not found.');
            }

            if (app_hcp_duplicate_exists($pdo, $facilityName, $lga, $providerId)) {
                $pdo->rollBack();
                $formError = 'A facility with this name is already registered in this State and LGA.';
                $statusCode = 409;
            } else {
                $update = $pdo->prepare(
                    'UPDATE healthcare_providers
                     SET facility_name = :facility_name, state = :state, lga = :lga
                     WHERE id = :provider_id AND state = :existing_state'
                );
                $update->execute([
                    'facility_name' => $facilityName,
                    'state' => $state,
                    'lga' => $lga,
                    'provider_id' => $providerId,
                    'existing_state' => app_hcp_state(),
                ]);
                app_hcp_record_audit($pdo, (int) $user['id'], 'hcp.updated', $providerId);
                $pdo->commit();
                $_SESSION['hcp_success'] = 'Healthcare facility updated successfully.';
                header('Location: index.php', true, 303);
                exit;
            }
        } catch (PDOException | RuntimeException) {
            if ($pdo instanceof PDO && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            http_response_code(500);
            exit('The healthcare facility could not be updated. Please try again later.');
        }
    }

    if ($formError !== '') {
        http_response_code($statusCode === 200 ? 400 : $statusCode);
    }
}

$csrfToken = app_csrf_token();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Edit HCP | GOHEALTH EHIMS</title>
    <link rel="stylesheet" href="../assets/css/admin-dashboard.css">
</head>
<body>
    <div class="dashboard-shell">
        <?php app_render_sidebar($user, 'hcp', '../', $csrfToken); ?>
        <main class="main-content">
            <header class="page-header"><div><p class="eyebrow">HEALTHCARE PROVIDERS</p><h1>Edit facility</h1><p class="welcome-message">Update the facility name and location.</p></div><a class="hcp-button hcp-button-secondary" href="index.php">Back to directory</a></header>
            <?php if ($formError !== ''): ?><p class="hcp-alert hcp-error" role="alert"><?= htmlspecialchars($formError, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p><?php endif; ?>
            <section class="hcp-panel hcp-form-panel">
                <form class="hcp-form" method="post" action="edit.php">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="provider_id" value="<?= $providerId ?>">
                    <label>Facility name
                        <input type="text" name="facility_name" maxlength="150" minlength="2" required value="<?= htmlspecialchars($facilityName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
                    </label>
                    <p class="hcp-fixed-state"><strong>State:</strong> Gombe State</p>
                    <label>Local Government Area
                        <select name="lga" required>
                            <option value="">Select LGA</option>
                            <?php foreach (app_hcp_lgas() as $lgaOption): ?>
                                <option value="<?= htmlspecialchars($lgaOption, ENT_QUOTES, 'UTF-8') ?>" <?= $lga === $lgaOption ? 'selected' : '' ?>><?= htmlspecialchars($lgaOption, ENT_QUOTES, 'UTF-8') ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <div class="hcp-form-actions"><button class="hcp-button" type="submit">Save changes</button><a class="hcp-button hcp-button-secondary" href="index.php">Cancel</a></div>
                </form>
            </section>
            <footer class="page-footer"><span>GOHEALTH EHIMS</span><span>Healthcare Provider Management</span></footer>
        </main>
    </div>
</body>
</html>
