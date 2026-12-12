<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/includes/hcp.php';
require_once __DIR__ . '/../../app/includes/sidebar.php';
$user = app_hcp_require_manager();

$facilitySearch = trim(is_string($_GET['facility_name'] ?? null) ? $_GET['facility_name'] : '');
$lga = is_string($_GET['lga'] ?? null) ? $_GET['lga'] : '';
$status = is_string($_GET['status'] ?? null) ? $_GET['status'] : '';
$pageInput = is_string($_GET['page'] ?? null) ? $_GET['page'] : '1';
$page = filter_var($pageInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$page = $page === false ? 1 : $page;

if (($lga !== '' && !app_hcp_valid_lga($lga))
    || ($status !== '' && !in_array($status, ['active', 'inactive'], true))) {
    http_response_code(400);
    exit('The selected search filters are invalid.');
}

$where = ['state = :state'];
$parameters = ['state' => app_hcp_state()];
if ($facilitySearch !== '') {
    $where[] = 'facility_name LIKE :facility_name';
    $parameters['facility_name'] = '%' . $facilitySearch . '%';
}
if ($lga !== '') {
    $where[] = 'lga = :lga';
    $parameters['lga'] = $lga;
}
if ($status !== '') {
    $where[] = 'status = :status';
    $parameters['status'] = $status;
}
$whereSql = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
$perPage = 25;

try {
    $pdo = require __DIR__ . '/../../app/config/database.php';
    $countStatement = $pdo->prepare('SELECT COUNT(*) FROM healthcare_providers' . $whereSql);
    $countStatement->execute($parameters);
    $totalRecords = (int) $countStatement->fetchColumn();
    $totalPages = max(1, (int) ceil($totalRecords / $perPage));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    $listStatement = $pdo->prepare(
        'SELECT id, facility_name, state, lga, status, created_at, updated_at
         FROM healthcare_providers' . $whereSql . '
         ORDER BY facility_name, state, lga
         LIMIT :limit OFFSET :offset'
    );
    foreach ($parameters as $key => $value) {
        $listStatement->bindValue(':' . $key, $value, PDO::PARAM_STR);
    }
    $listStatement->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $listStatement->bindValue(':offset', $offset, PDO::PARAM_INT);
    $listStatement->execute();
    $providers = $listStatement->fetchAll();
} catch (PDOException | RuntimeException) {
    http_response_code(500);
    exit('The healthcare provider directory is temporarily unavailable.');
}

$csrfToken = app_csrf_token();
$success = is_string($_SESSION['hcp_success'] ?? null) ? $_SESSION['hcp_success'] : '';
$error = is_string($_SESSION['hcp_error'] ?? null) ? $_SESSION['hcp_error'] : '';
unset($_SESSION['hcp_success'], $_SESSION['hcp_error']);
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>HCP Management | GOHEALTH EHIMS</title>
    <link rel="stylesheet" href="../assets/css/admin-dashboard.css">
</head>
<body>
    <div class="dashboard-shell">
        <?php app_render_sidebar($user, 'hcp', '../', $csrfToken); ?>
        <main class="main-content">
            <header class="page-header">
                <div><p class="eyebrow">ADMINISTRATION</p><h1>Healthcare Providers</h1><p class="welcome-message">Manage registered healthcare facilities and their availability.</p></div>
                <a class="hcp-button" href="create.php">Register facility</a>
            </header>

            <?php if ($success !== ''): ?><p class="hcp-alert hcp-success" role="status"><?= htmlspecialchars($success, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p><?php endif; ?>
            <?php if ($error !== ''): ?><p class="hcp-alert hcp-error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p><?php endif; ?>

            <section class="hcp-panel" aria-labelledby="filters-heading">
                <h2 id="filters-heading">Search and filter facilities</h2>
                <form class="hcp-filter-form" method="get">
                    <label>Facility name
                        <input type="search" name="facility_name" maxlength="150" value="<?= htmlspecialchars($facilitySearch, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
                    </label>
                    <label>LGA
                        <select name="lga">
                            <option value="">All Gombe LGAs</option>
                            <?php foreach (app_hcp_lgas() as $lgaOption): ?>
                                <option value="<?= htmlspecialchars($lgaOption, ENT_QUOTES, 'UTF-8') ?>" <?= $lga === $lgaOption ? 'selected' : '' ?>><?= htmlspecialchars($lgaOption, ENT_QUOTES, 'UTF-8') ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>Status
                        <select name="status">
                            <option value="">All statuses</option>
                            <option value="active" <?= $status === 'active' ? 'selected' : '' ?>>Active</option>
                            <option value="inactive" <?= $status === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                        </select>
                    </label>
                    <div class="hcp-filter-actions">
                        <button class="hcp-button" type="submit">Apply filters</button>
                        <a class="hcp-button hcp-button-secondary" href="index.php">Clear</a>
                    </div>
                </form>
            </section>

            <section class="hcp-panel" aria-labelledby="directory-heading">
                <div class="hcp-section-heading"><div><h2 id="directory-heading">Facility directory</h2><p><?= number_format($totalRecords) ?> matching facilities</p></div></div>
                <div class="hcp-table-wrap">
                    <table class="hcp-table">
                        <thead><tr><th>Facility</th><th>State</th><th>LGA</th><th>Status</th><th>Created</th><th>Actions</th></tr></thead>
                        <tbody>
                        <?php if ($providers === []): ?>
                            <tr><td colspan="6">No healthcare providers match these filters.</td></tr>
                        <?php else: foreach ($providers as $provider): ?>
                            <tr>
                                <td><?= htmlspecialchars($provider['facility_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></td>
                                <td>Gombe State</td>
                                <td><?= htmlspecialchars($provider['lga'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></td>
                                <td><span class="hcp-status hcp-status-<?= htmlspecialchars($provider['status'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(ucfirst($provider['status']), ENT_QUOTES, 'UTF-8') ?></span></td>
                                <td><?= htmlspecialchars($provider['created_at'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></td>
                                <td class="hcp-row-actions">
                                    <a class="hcp-text-link" href="edit.php?id=<?= (int) $provider['id'] ?>">Edit</a>
                                    <form method="post" action="status.php">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="provider_id" value="<?= (int) $provider['id'] ?>">
                                        <input type="hidden" name="action" value="<?= $provider['status'] === 'active' ? 'deactivate' : 'activate' ?>">
                                        <button class="hcp-text-button" type="submit"><?= $provider['status'] === 'active' ? 'Deactivate' : 'Activate' ?></button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($totalPages > 1): ?>
                    <nav class="hcp-pagination" aria-label="Facility pages">
                        <?php for ($pageNumber = 1; $pageNumber <= $totalPages; $pageNumber++): ?>
                            <?php $query = $_GET; $query['page'] = $pageNumber; ?>
                            <a href="?<?= htmlspecialchars(http_build_query($query), ENT_QUOTES, 'UTF-8') ?>" <?= $page === $pageNumber ? 'aria-current="page"' : '' ?>><?= $pageNumber ?></a>
                        <?php endfor; ?>
                    </nav>
                <?php endif; ?>
            </section>
            <footer class="page-footer"><span>GOHEALTH EHIMS</span><span>Healthcare Provider Management</span></footer>
        </main>
    </div>
</body>
</html>
