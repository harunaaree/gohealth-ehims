<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/includes/permissions.php';
require_once __DIR__ . '/../../app/includes/hcp.php';
require_once __DIR__ . '/../../app/includes/sidebar.php';
require_authentication();

try {
    $user = app_current_user();
    $hasPermission = app_user_can('reports.view');
} catch (RuntimeException) {
    http_response_code(503);
    exit('Authentication is temporarily unavailable. Please try again later.');
}

if ($user === null || !$hasPermission) {
    http_response_code(403);
    exit('Access denied.');
}

$pageSize = 25;
$searchBy = $_GET['search_by'] ?? 'reference';
$search = $_GET['search'] ?? '';
$status = $_GET['status'] ?? '';
$dateFrom = $_GET['date_from'] ?? '';
$dateTo = $_GET['date_to'] ?? '';
$pageInput = $_GET['page'] ?? '1';
$error = '';
$statistics = null;
$lgaStatistics = [];
$facilityStatistics = [];
$enrollees = [];
$totalResults = 0;
$totalPages = 1;
$currentPage = 1;

if (!is_string($searchBy) || !in_array($searchBy, ['reference', 'first_name', 'last_name'], true)) {
    http_response_code(400);
    $error = 'Choose a valid search field.';
    $searchBy = 'reference';
}

if (!is_string($search)) {
    http_response_code(400);
    $error = 'Enter a valid search term.';
    $search = '';
} else {
    $search = trim($search);
    $searchLength = preg_match_all('/./us', $search);
    if ($searchLength === false || $searchLength > 100) {
        http_response_code(400);
        $error = 'Search terms must be 100 characters or fewer.';
    }
}

if (!is_string($status) || !in_array($status, ['', 'active', 'inactive'], true)) {
    http_response_code(400);
    $error = 'Choose a valid enrollee status.';
    $status = '';
}

$validateDate = static function (mixed $value): ?string {
    if (!is_string($value) || $value === '') {
        return null;
    }

    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    $dateErrors = DateTimeImmutable::getLastErrors();
    if (
        $date === false
        || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))
        || $date->format('Y-m-d') !== $value
    ) {
        return null;
    }

    return $value;
};

if (!is_string($dateFrom)) {
    http_response_code(400);
    $error = 'Enter a valid start date.';
    $dateFrom = '';
} elseif ($dateFrom !== '' && ($dateFrom = $validateDate($dateFrom)) === null) {
    http_response_code(400);
    $error = 'Enter a valid start date in YYYY-MM-DD format.';
    $dateFrom = '';
}

if (!is_string($dateTo)) {
    http_response_code(400);
    $error = 'Enter a valid end date.';
    $dateTo = '';
} elseif ($dateTo !== '' && ($dateTo = $validateDate($dateTo)) === null) {
    http_response_code(400);
    $error = 'Enter a valid end date in YYYY-MM-DD format.';
    $dateTo = '';
}

if ($error === '' && $dateFrom !== '' && $dateTo !== '' && $dateFrom > $dateTo) {
    http_response_code(400);
    $error = 'The start date must be on or before the end date.';
}

if (!is_string($pageInput) || !preg_match('/^[1-9][0-9]{0,8}$/D', $pageInput)) {
    http_response_code(400);
    $error = 'The requested page number is invalid.';
} else {
    $currentPage = (int) $pageInput;
}

$whereParts = [];
$queryParameters = [];
if ($error === '' && $search !== '') {
    if ($searchBy === 'reference') {
        $normalizedReference = ltrim($search, '0');
        if (
            !preg_match('/^[0-9]{1,20}$/D', $search)
            || $normalizedReference === ''
            || strlen($normalizedReference) > 20
            || (
                strlen($normalizedReference) === 20
                && strcmp($normalizedReference, '18446744073709551615') > 0
            )
        ) {
            http_response_code(400);
            $error = 'Enter a valid enrollee reference number.';
        } else {
            $whereParts[] = 'e.enrollee_ref = :search_reference';
            $queryParameters['search_reference'] = $normalizedReference;
        }
    } else {
        $column = $searchBy === 'first_name' ? 'e.first_name' : 'e.last_name';
        $escapedSearch = strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']);
        $whereParts[] = $column . " LIKE :search_text ESCAPE '!'";
        $queryParameters['search_text'] = '%' . $escapedSearch . '%';
    }
}

if ($error === '' && $status !== '') {
    $whereParts[] = 'e.status = :status';
    $queryParameters['status'] = $status;
}

if ($error === '' && $dateFrom !== '') {
    $whereParts[] = 'e.created_at >= :date_from';
    $queryParameters['date_from'] = $dateFrom . ' 00:00:00';
}

if ($error === '' && $dateTo !== '') {
    $whereParts[] = 'e.created_at < DATE_ADD(:date_to, INTERVAL 1 DAY)';
    $queryParameters['date_to'] = $dateTo;
}

$whereSql = $whereParts === [] ? '' : ' WHERE ' . implode(' AND ', $whereParts);

try {
    $pdo = require __DIR__ . '/../../app/config/database.php';
    $summaryStatement = $pdo->prepare(
        "SELECT
            COUNT(*) AS total_enrollees,
            COALESCE(SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END), 0) AS active_enrollees,
            COALESCE(SUM(CASE WHEN status = 'inactive' THEN 1 ELSE 0 END), 0) AS inactive_enrollees,
            COALESCE(SUM(CASE WHEN residential_lga IS NULL OR residential_lga = '' THEN 1 ELSE 0 END), 0) AS missing_lga_enrollees,
            COALESCE(SUM(CASE WHEN healthcare_provider_id IS NULL THEN 1 ELSE 0 END), 0) AS unassigned_enrollees
         FROM enrollees"
    );
    $summaryStatement->execute();
    $statistics = $summaryStatement->fetch();

    if ($error === '') {
        $aggregateParameters = $queryParameters;
        $filterSql = $whereParts === [] ? '' : ' AND ' . implode(' AND ', $whereParts);

        $lgaStatement = $pdo->prepare(
            "SELECT e.residential_lga,
                    COUNT(*) AS total_enrollees,
                    COALESCE(SUM(CASE WHEN e.status = 'active' THEN 1 ELSE 0 END), 0) AS active_enrollees,
                    COALESCE(SUM(CASE WHEN e.status = 'inactive' THEN 1 ELSE 0 END), 0) AS inactive_enrollees
             FROM enrollees e" . $whereSql . "
             GROUP BY e.residential_lga"
        );
        $lgaStatement->execute($aggregateParameters);
        $lgaCounts = [];
        foreach ($lgaStatement->fetchAll() as $lgaRow) {
            if (is_string($lgaRow['residential_lga'])) {
                $lgaCounts[$lgaRow['residential_lga']] = $lgaRow;
            }
        }
        foreach (app_hcp_lgas() as $lgaName) {
            $lgaRow = $lgaCounts[$lgaName] ?? null;
            $lgaStatistics[] = [
                'residential_lga' => $lgaName,
                'total_enrollees' => (int) ($lgaRow['total_enrollees'] ?? 0),
                'active_enrollees' => (int) ($lgaRow['active_enrollees'] ?? 0),
                'inactive_enrollees' => (int) ($lgaRow['inactive_enrollees'] ?? 0),
            ];
        }

        $facilityStatement = $pdo->prepare(
            "SELECT hp.id, hp.facility_name, hp.lga,
                    COUNT(e.enrollee_ref) AS total_enrollees,
                    COALESCE(SUM(CASE WHEN e.status = 'active' THEN 1 ELSE 0 END), 0) AS active_enrollees,
                    COALESCE(SUM(CASE WHEN e.status = 'inactive' THEN 1 ELSE 0 END), 0) AS inactive_enrollees
             FROM healthcare_providers hp
             LEFT JOIN enrollees e
               ON e.healthcare_provider_id = hp.id" . $filterSql . "
             GROUP BY hp.id, hp.facility_name, hp.lga
               ORDER BY hp.facility_name, hp.lga, hp.id"
        );
        $facilityStatement->execute($aggregateParameters);
        $facilityStatistics = $facilityStatement->fetchAll();

        $countStatement = $pdo->prepare('SELECT COUNT(*) FROM enrollees e' . $whereSql);
        $countStatement->execute($queryParameters);
        $totalResults = (int) $countStatement->fetchColumn();
        $totalPages = max(1, (int) ceil($totalResults / $pageSize));
        $currentPage = min($currentPage, $totalPages);
        $offset = ($currentPage - 1) * $pageSize;

        $listStatement = $pdo->prepare(
            'SELECT e.enrollee_ref, e.first_name, e.last_name, e.status, e.created_at
             FROM enrollees e' . $whereSql . '
             ORDER BY e.created_at DESC, e.enrollee_ref DESC
             LIMIT :page_size OFFSET :page_offset'
        );
        foreach ($queryParameters as $name => $value) {
            $listStatement->bindValue(':' . $name, $value, PDO::PARAM_STR);
        }
        $listStatement->bindValue(':page_size', $pageSize, PDO::PARAM_INT);
        $listStatement->bindValue(':page_offset', $offset, PDO::PARAM_INT);
        $listStatement->execute();
        $enrollees = $listStatement->fetchAll();
    }
} catch (PDOException | RuntimeException) {
    http_response_code(500);
    $error = 'The enrollee report is temporarily unavailable. Please try again later.';
    $statistics = null;
    $lgaStatistics = [];
    $facilityStatistics = [];
    $enrollees = [];
}

$csrfToken = app_csrf_token();
$escape = static fn (mixed $value): string => htmlspecialchars(
    (string) $value,
    ENT_QUOTES | ENT_SUBSTITUTE,
    'UTF-8'
);
$queryBase = [
    'search_by' => $searchBy,
    'search' => $search,
    'status' => $status,
    'date_from' => $dateFrom,
    'date_to' => $dateTo,
];
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Enrollee Reports | GOHEALTH EHIMS</title>
    <link rel="stylesheet" href="../assets/css/admin-dashboard.css">
    <style>
        .report-breakdown-panel {
            margin-bottom: 20px;
        }
        .report-breakdown-table {
            min-width: 620px;
        }
        @media (max-width: 620px) {
            .report-breakdown-panel {
                padding: 16px 13px;
            }
        }
        @media print {
            .report-breakdown-panel,
            .report-summary,
            .report-panel {
                break-inside: avoid;
            }
            .report-breakdown-table {
                width: 100%;
                min-width: 0;
                border-collapse: collapse;
            }
            .report-breakdown-table th,
            .report-breakdown-table td {
                padding: 6px;
                border: 1px solid #777;
                color: #000 !important;
                background: #fff !important;
            }
        }
    </style>
</head>
<body>
    <div class="dashboard-shell">
        <?php app_render_sidebar($user, 'reports', '../', $csrfToken); ?>

        <main class="main-content report-content">
            <header class="page-header report-page-header">
                <div>
                    <p class="eyebrow">REPORTS</p>
                    <h1>Enrollee Report</h1>
                    <p class="welcome-message">Review enrollee registrations and current status.</p>
                </div>
                <div class="role-badge report-role-badge"><span class="status-dot" aria-hidden="true"></span><?= $escape($user['role']) ?></div>
            </header>

            <?php if ($statistics !== null): ?>
                <section class="statistics-section report-summary" aria-labelledby="summary-heading">
                    <div class="section-heading">
                        <div>
                            <h2 id="summary-heading">Overall beneficiary summary</h2>
                            <p>These totals include all records, regardless of report filters.</p>
                        </div>
                    </div>
                    <div class="statistics-grid">
                        <article class="stat-card total-card">
                            <div class="stat-card-top"><span class="stat-icon total-icon" aria-hidden="true">T</span><span class="stat-caption">ALL RECORDS</span></div>
                            <p class="stat-value"><?= number_format((int) $statistics['total_enrollees']) ?></p>
                            <h3>Total beneficiaries</h3>
                        </article>
                        <article class="stat-card active-card">
                            <div class="stat-card-top"><span class="stat-icon active-icon" aria-hidden="true">A</span><span class="stat-caption">CURRENT STATUS</span></div>
                            <p class="stat-value"><?= number_format((int) $statistics['active_enrollees']) ?></p>
                            <h3>Active beneficiaries</h3>
                        </article>
                        <article class="stat-card inactive-card">
                            <div class="stat-card-top"><span class="stat-icon inactive-icon" aria-hidden="true">I</span><span class="stat-caption">CURRENT STATUS</span></div>
                            <p class="stat-value"><?= number_format((int) $statistics['inactive_enrollees']) ?></p>
                            <h3>Inactive beneficiaries</h3>
                        </article>
                        <article class="stat-card">
                            <div class="stat-card-top"><span class="stat-icon total-icon" aria-hidden="true">L</span><span class="stat-caption">MISSING DETAIL</span></div>
                            <p class="stat-value"><?= number_format((int) $statistics['missing_lga_enrollees']) ?></p>
                            <h3>No recorded residential LGA</h3>
                        </article>
                        <article class="stat-card">
                            <div class="stat-card-top"><span class="stat-icon total-icon" aria-hidden="true">F</span><span class="stat-caption">MISSING DETAIL</span></div>
                            <p class="stat-value"><?= number_format((int) $statistics['unassigned_enrollees']) ?></p>
                            <h3>No assigned healthcare facility</h3>
                        </article>
                    </div>
                </section>
            <?php endif; ?>

            <?php if ($statistics !== null && $error === ''): ?>
                <section class="record-panel report-breakdown-panel" aria-labelledby="lga-statistics-heading">
                    <div class="record-panel-heading">
                        <div>
                            <h2 id="lga-statistics-heading">Beneficiary statistics by residential LGA</h2>
                            <p>Counts reflect the current report search, status, and date filters. All approved Gombe LGAs are listed.</p>
                        </div>
                    </div>
                    <div class="table-scroll report-table-scroll">
                        <table class="data-table report-table report-breakdown-table">
                            <thead>
                                <tr>
                                    <th scope="col">Residential LGA</th>
                                    <th scope="col">Total beneficiaries</th>
                                    <th scope="col">Active</th>
                                    <th scope="col">Inactive</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($lgaStatistics as $lgaRow): ?>
                                    <tr>
                                        <th scope="row"><?= $escape($lgaRow['residential_lga']) ?></th>
                                        <td><?= number_format($lgaRow['total_enrollees']) ?></td>
                                        <td><?= number_format($lgaRow['active_enrollees']) ?></td>
                                        <td><?= number_format($lgaRow['inactive_enrollees']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </section>

                <section class="record-panel report-breakdown-panel" aria-labelledby="facility-statistics-heading">
                    <div class="record-panel-heading">
                        <div>
                            <h2 id="facility-statistics-heading">Beneficiary statistics by healthcare facility</h2>
                            <p>Facilities with no matching beneficiaries remain listed with zero counts.</p>
                        </div>
                    </div>
                    <?php if ($facilityStatistics === []): ?>
                        <p class="empty-state">No healthcare facilities are registered.</p>
                    <?php else: ?>
                        <div class="table-scroll report-table-scroll">
                            <table class="data-table report-table report-breakdown-table">
                                <thead>
                                    <tr>
                                        <th scope="col">Healthcare facility</th>
                                        <th scope="col">Facility LGA</th>
                                        <th scope="col">Total beneficiaries</th>
                                        <th scope="col">Active</th>
                                        <th scope="col">Inactive</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($facilityStatistics as $facilityRow): ?>
                                        <tr>
                                            <th scope="row"><?= $escape($facilityRow['facility_name']) ?></th>
                                            <td><?= $escape($facilityRow['lga']) ?></td>
                                            <td><?= number_format((int) $facilityRow['total_enrollees']) ?></td>
                                            <td><?= number_format((int) $facilityRow['active_enrollees']) ?></td>
                                            <td><?= number_format((int) $facilityRow['inactive_enrollees']) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </section>
            <?php endif; ?>

            <section class="record-panel report-panel" aria-labelledby="register-heading">
                <div class="record-panel-heading">
                    <div>
                        <h2 id="register-heading">Enrollee register</h2>
                        <p><?= number_format($totalResults) ?> matching records</p>
                    </div>
                    <button class="primary-button report-print-button" type="button" onclick="window.print()">Print Report</button>
                </div>

                <form class="record-search report-filters" method="get" action="index.php">
                    <div class="form-field report-search-field">
                        <label for="search">Search</label>
                        <input id="search" name="search" type="search" maxlength="100" value="<?= $escape($search) ?>">
                    </div>
                    <div class="form-field">
                        <label for="search_by">Search field</label>
                        <select id="search_by" name="search_by">
                            <option value="reference" <?= $searchBy === 'reference' ? 'selected' : '' ?>>Reference number</option>
                            <option value="first_name" <?= $searchBy === 'first_name' ? 'selected' : '' ?>>First name</option>
                            <option value="last_name" <?= $searchBy === 'last_name' ? 'selected' : '' ?>>Last name</option>
                        </select>
                    </div>
                    <div class="form-field">
                        <label for="status">Status</label>
                        <select id="status" name="status">
                            <option value="" <?= $status === '' ? 'selected' : '' ?>>All statuses</option>
                            <option value="active" <?= $status === 'active' ? 'selected' : '' ?>>Active</option>
                            <option value="inactive" <?= $status === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                        </select>
                    </div>
                    <div class="form-field">
                        <label for="date_from">Registered from</label>
                        <input id="date_from" name="date_from" type="date" value="<?= $escape($dateFrom) ?>">
                    </div>
                    <div class="form-field">
                        <label for="date_to">Registered to</label>
                        <input id="date_to" name="date_to" type="date" value="<?= $escape($dateTo) ?>">
                    </div>
                    <button class="primary-button" type="submit">Apply filters</button>
                    <a class="secondary-link report-clear-link" href="index.php">Clear filters</a>
                </form>

                <?php if ($error !== ''): ?>
                    <p class="error-message" role="alert"><?= $escape($error) ?></p>
                <?php elseif ($enrollees === []): ?>
                    <p class="empty-state">No enrollees match the selected criteria.</p>
                <?php else: ?>
                    <div class="table-scroll report-table-scroll">
                        <table class="data-table report-table">
                            <thead>
                                <tr>
                                    <th scope="col">Reference number</th>
                                    <th scope="col">First name</th>
                                    <th scope="col">Last name</th>
                                    <th scope="col">Status</th>
                                    <th scope="col">Registration date</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($enrollees as $enrollee): ?>
                                    <tr>
                                        <td class="reference-cell">#<?= $escape($enrollee['enrollee_ref']) ?></td>
                                        <td><?= $escape($enrollee['first_name']) ?></td>
                                        <td><?= $escape($enrollee['last_name']) ?></td>
                                        <td><span class="status-label status-<?= $escape($enrollee['status']) ?>"><?= $escape(ucfirst($enrollee['status'])) ?></span></td>
                                        <td><?= $escape($enrollee['created_at']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>

                <?php if ($error === '' && $totalPages > 1): ?>
                    <nav class="pagination report-pagination" aria-label="Report pages">
                        <span>Page <?= number_format($currentPage) ?> of <?= number_format($totalPages) ?></span>
                        <div>
                            <?php if ($currentPage > 1): ?>
                                <a href="?<?= $escape(http_build_query($queryBase + ['page' => $currentPage - 1])) ?>">Previous</a>
                            <?php endif; ?>
                            <?php if ($currentPage < $totalPages): ?>
                                <a href="?<?= $escape(http_build_query($queryBase + ['page' => $currentPage + 1])) ?>">Next</a>
                            <?php endif; ?>
                        </div>
                    </nav>
                <?php endif; ?>
            </section>

            <footer class="page-footer report-footer">
                <span>GOHEALTH EHIMS</span><span>Administrator workspace</span>
            </footer>
        </main>
    </div>
</body>
</html>
