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
        'enrollees.register' => app_user_can('enrollees.register'),
        'enrollees.print' => app_user_can('enrollees.print'),
        'enrollees.export' => app_user_can('enrollees.export'),
    ];
} catch (RuntimeException) {
    http_response_code(503);
    exit('Authentication is temporarily unavailable. Please try again later.');
}

$pageSize = 25;
$searchBy = $_GET['search_by'] ?? 'reference';
$search = $_GET['search'] ?? '';
$status = $_GET['status'] ?? '';
$pageInput = $_GET['page'] ?? '1';
$error = '';
$enrollees = [];
$totalResults = 0;
$totalPages = 1;
$currentPage = 1;

if (
    !is_string($searchBy)
    || !in_array($searchBy, ['reference', 'first_name', 'last_name', 'residential_lga', 'facility_name'], true)
) {
    $searchBy = 'reference';
}

if (!is_string($search)) {
    $search = '';
} else {
    $search = trim($search);
}

if (!is_string($status) || !in_array($status, ['', 'active', 'inactive'], true)) {
    http_response_code(400);
    $error = 'Choose a valid enrollee status.';
    $status = '';
}

if (
    $error === ''
    && $search !== ''
    && (
        ($searchLength = preg_match_all('/./us', $search)) === false
        || $searchLength > 100
    )
) {
    http_response_code(400);
    $error = 'Search terms must be 100 characters or fewer.';
}

if (
    !is_string($pageInput)
    || !preg_match('/^[1-9][0-9]{0,8}$/D', $pageInput)
) {
    http_response_code(400);
    $error = 'The requested page number is invalid.';
} else {
    $currentPage = (int) $pageInput;
}

$whereSql = '';
$queryParameters = [];
if ($error === '' && $search !== '') {
    if ($searchBy === 'reference') {
        $escapedSearch = strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']);
        if (preg_match('/^[0-9]{1,20}$/D', $search)) {
            $normalizedReference = ltrim($search, '0');
            if (
                $normalizedReference === ''
                || (
                    strlen($normalizedReference) === 20
                    && strcmp($normalizedReference, '18446744073709551615') > 0
                )
            ) {
                http_response_code(400);
                $error = 'Enter a valid enrollee reference number.';
            } else {
                $whereSql = ' WHERE e.enrollee_ref = :legacy_reference';
                $queryParameters['legacy_reference'] = $normalizedReference;
            }
        } else {
            $whereSql = " WHERE e.beneficiary_ref LIKE :beneficiary_reference ESCAPE '!'";
            $queryParameters['beneficiary_reference'] = '%' . $escapedSearch . '%';
        }
    } else {
        $column = [
            'first_name' => 'e.first_name',
            'last_name' => 'e.last_name',
            'residential_lga' => 'e.residential_lga',
            'facility_name' => 'hp.facility_name',
        ][$searchBy];
        $escapedSearch = strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']);
        $whereSql = ' WHERE ' . $column . " LIKE :search_value ESCAPE '!'";
        $queryParameters['search_value'] = '%' . $escapedSearch . '%';
    }
}

if ($error === '' && $status !== '') {
    $whereSql .= $whereSql === '' ? ' WHERE e.status = :status' : ' AND e.status = :status';
    $queryParameters['status'] = $status;
}

if ($error === '') {
    try {
        $pdo = require __DIR__ . '/../../app/config/database.php';
        $countStatement = $pdo->prepare(
            'SELECT COUNT(*)
             FROM enrollees e
             LEFT JOIN healthcare_providers hp ON hp.id = e.healthcare_provider_id' . $whereSql
        );
        $countStatement->execute($queryParameters);
        $totalResults = (int) $countStatement->fetchColumn();
        $totalPages = max(1, (int) ceil($totalResults / $pageSize));
        $currentPage = min($currentPage, $totalPages);
        $offset = ($currentPage - 1) * $pageSize;

        $listStatement = $pdo->prepare(
            'SELECT e.enrollee_ref, e.beneficiary_ref, e.first_name, e.last_name,
                    e.sex, e.residential_lga, hp.facility_name, e.status,
                    e.created_at, e.updated_at
             FROM enrollees e
             LEFT JOIN healthcare_providers hp ON hp.id = e.healthcare_provider_id' . $whereSql . '
             ORDER BY e.enrollee_ref DESC
             LIMIT :page_size OFFSET :page_offset'
        );
        foreach ($queryParameters as $name => $value) {
            $listStatement->bindValue(':' . $name, $value, PDO::PARAM_STR);
        }
        $listStatement->bindValue(':page_size', $pageSize, PDO::PARAM_INT);
        $listStatement->bindValue(':page_offset', $offset, PDO::PARAM_INT);
        $listStatement->execute();
        $enrollees = $listStatement->fetchAll();
    } catch (PDOException | RuntimeException) {
        http_response_code(500);
        $error = 'Enrollee records are temporarily unavailable. Please try again later.';
    }
}

$csrfToken = app_csrf_token();
$searchEscaped = htmlspecialchars($search, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$queryBase = ['search_by' => $searchBy, 'search' => $search, 'status' => $status];
$printExportSupportsCurrentFilter = in_array($searchBy, ['first_name', 'last_name'], true)
    || ($searchBy === 'reference' && (
        $search === ''
        || (
            preg_match('/^[0-9]{1,20}$/D', $search)
            && ltrim($search, '0') !== ''
            && (
                strlen(ltrim($search, '0')) < 20
                || strcmp(ltrim($search, '0'), '18446744073709551615') <= 0
            )
        )
    ));
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Manage Enrollees | GOHEALTH EHIMS</title>
    <link rel="stylesheet" href="../assets/css/admin-dashboard.css">
</head>
<body>
    <div class="dashboard-shell">
        <?php app_render_sidebar($user, 'enrollees', '../', $csrfToken); ?>

        <main class="main-content">
            <header class="page-header">
                <div>
                    <p class="eyebrow">ENROLLEE MANAGEMENT</p>
                    <h1>Manage Enrollees</h1>
                    <p class="welcome-message">Search and review enrollee records.</p>
                </div>
                <div class="role-badge"><span class="status-dot" aria-hidden="true"></span><?= htmlspecialchars($user['role'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></div>
            </header>

            <?php if ($error !== ''): ?>
                <p class="form-alert error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p>
            <?php endif; ?>

            <section class="record-panel" aria-labelledby="search-heading">
                <div class="record-panel-heading">
                    <div>
                        <h2 id="search-heading">Find an enrollee</h2>
                        <p>Search by reference number, name, residential LGA, or healthcare facility.</p>
                    </div>
                    <?php if ($navigationPermissions['enrollees.register']): ?>
                        <a class="primary-link" href="register.php">Register enrollee</a>
                    <?php endif; ?>
                </div>
                <form class="record-search" method="get" action="index.php">
                    <div class="form-field">
                        <label for="search_by">Search field</label>
                        <select id="search_by" name="search_by">
                            <option value="reference" <?= $searchBy === 'reference' ? 'selected' : '' ?>>Reference number</option>
                            <option value="first_name" <?= $searchBy === 'first_name' ? 'selected' : '' ?>>First name</option>
                            <option value="last_name" <?= $searchBy === 'last_name' ? 'selected' : '' ?>>Last name</option>
                            <option value="residential_lga" <?= $searchBy === 'residential_lga' ? 'selected' : '' ?>>Residential LGA</option>
                            <option value="facility_name" <?= $searchBy === 'facility_name' ? 'selected' : '' ?>>Healthcare facility</option>
                        </select>
                    </div>
                    <div class="form-field search-text-field">
                        <label for="search">Search term</label>
                        <input id="search" name="search" type="search" maxlength="100" value="<?= $searchEscaped ?>">
                    </div>
                    <div class="form-field">
                        <label for="status">Status</label>
                        <select id="status" name="status">
                            <option value="" <?= $status === '' ? 'selected' : '' ?>>All statuses</option>
                            <option value="active" <?= $status === 'active' ? 'selected' : '' ?>>Active</option>
                            <option value="inactive" <?= $status === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                        </select>
                    </div>
                    <button class="primary-button" type="submit">Search</button>
                    <?php if ($search !== '' || $status !== ''): ?>
                        <a class="secondary-link" href="index.php">Clear search</a>
                    <?php endif; ?>
                </form>
                <div class="enrollee-export-actions">
                    <?php if ($printExportSupportsCurrentFilter && $navigationPermissions['enrollees.print']): ?>
                        <form method="post" action="print.php">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                            <input type="hidden" name="search_by" value="<?= htmlspecialchars($searchBy, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
                            <input type="hidden" name="search" value="<?= htmlspecialchars($search, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
                            <input type="hidden" name="status" value="<?= htmlspecialchars($status, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
                            <button class="primary-button" type="submit">Print records</button>
                        </form>
                    <?php endif; ?>
                    <?php if ($printExportSupportsCurrentFilter && $navigationPermissions['enrollees.export']): ?>
                        <form method="post" action="export.php">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                            <input type="hidden" name="search_by" value="<?= htmlspecialchars($searchBy, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
                            <input type="hidden" name="search" value="<?= htmlspecialchars($search, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
                            <input type="hidden" name="status" value="<?= htmlspecialchars($status, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
                            <button class="primary-button" type="submit">Export CSV</button>
                        </form>
                    <?php endif; ?>
                    <?php if (!$printExportSupportsCurrentFilter && ($navigationPermissions['enrollees.print'] || $navigationPermissions['enrollees.export'])): ?>
                        <p role="status">Print and export support legacy numeric reference and name searches only.</p>
                    <?php endif; ?>
                </div>
            </section>

            <section class="record-panel table-panel" aria-labelledby="results-heading">
                <div class="record-panel-heading">
                    <div>
                        <h2 id="results-heading">Enrollee records</h2>
                        <p><?= number_format($totalResults) ?> record<?= $totalResults === 1 ? '' : 's' ?> found</p>
                    </div>
                </div>
                <?php if ($error === ''): ?>
                    <?php if ($enrollees === []): ?>
                        <p class="empty-state">No enrollee records match this search.</p>
                    <?php else: ?>
                        <div class="table-scroll">
                            <table class="data-table">
                                <thead>
                                    <tr>
                                        <th scope="col">Reference</th>
                                        <th scope="col">First name</th>
                                        <th scope="col">Last name</th>
                                        <th scope="col">Sex</th>
                                        <th scope="col">Residential LGA</th>
                                        <th scope="col">Healthcare facility</th>
                                        <th scope="col">Status</th>
                                        <th scope="col">Created</th>
                                        <th scope="col">Last updated</th>
                                        <th scope="col"><span class="visually-hidden">Actions</span></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($enrollees as $enrollee): ?>
                                        <tr>
                                            <td class="reference-cell"><?= htmlspecialchars(isset($enrollee['beneficiary_ref']) && $enrollee['beneficiary_ref'] !== '' ? $enrollee['beneficiary_ref'] : '—', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></td>
                                            <td><?= htmlspecialchars((string) ($enrollee['first_name'] ?? '—'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></td>
                                            <td><?= htmlspecialchars((string) ($enrollee['last_name'] ?? '—'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></td>
                                            <td><?= htmlspecialchars(isset($enrollee['sex']) && $enrollee['sex'] !== '' ? ucfirst($enrollee['sex']) : '—', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></td>
                                            <td><?= htmlspecialchars(isset($enrollee['residential_lga']) && $enrollee['residential_lga'] !== '' ? $enrollee['residential_lga'] : '—', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></td>
                                            <td><?= htmlspecialchars(isset($enrollee['facility_name']) && $enrollee['facility_name'] !== '' ? $enrollee['facility_name'] : '—', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></td>
                                            <td><span class="status-label status-<?= htmlspecialchars($enrollee['status'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"><?= htmlspecialchars(ucfirst($enrollee['status']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span></td>
                                            <td><?= htmlspecialchars($enrollee['created_at'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></td>
                                            <td><?= htmlspecialchars($enrollee['updated_at'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></td>
                                            <td class="table-action"><a href="view.php?ref=<?= rawurlencode((string) $enrollee['enrollee_ref']) ?>">View</a></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <?php if ($totalPages > 1): ?>
                            <nav class="pagination" aria-label="Enrollee result pages">
                                <span>Page <?= $currentPage ?> of <?= $totalPages ?></span>
                                <div>
                                    <?php if ($currentPage > 1): ?>
                                        <a href="index.php?<?= htmlspecialchars(http_build_query($queryBase + ['page' => $currentPage - 1]), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">Previous</a>
                                    <?php endif; ?>
                                    <?php if ($currentPage < $totalPages): ?>
                                        <a href="index.php?<?= htmlspecialchars(http_build_query($queryBase + ['page' => $currentPage + 1]), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">Next</a>
                                    <?php endif; ?>
                                </div>
                            </nav>
                        <?php endif; ?>
                    <?php endif; ?>
                <?php endif; ?>
            </section>

            <footer class="page-footer"><span>GOHEALTH EHIMS</span><span>Administrator workspace</span></footer>
        </main>
    </div>
</body>
</html>
