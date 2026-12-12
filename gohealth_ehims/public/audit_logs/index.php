<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/includes/permissions.php';
require_once __DIR__ . '/../../app/includes/sidebar.php';
require_authentication();

try {
    $user = app_current_user();
    $hasPermission = app_user_can('audit_logs.view');
} catch (RuntimeException) {
    http_response_code(503);
    exit('Authentication is temporarily unavailable. Please try again later.');
}

if ($user === null || !$hasPermission) {
    http_response_code(403);
    exit('Access denied.');
}

$pageSize = 25;
$usernameSearch = $_GET['username'] ?? '';
$actionSearch = $_GET['action'] ?? '';
$referenceSearch = $_GET['reference'] ?? '';
$activityType = $_GET['activity_type'] ?? '';
$dateFrom = $_GET['date_from'] ?? '';
$dateTo = $_GET['date_to'] ?? '';
$pageInput = $_GET['page'] ?? '1';
$error = '';
$auditEntries = [];
$totalResults = 0;
$totalPages = 1;
$currentPage = 1;

$validateText = static function (mixed $value, string $label, string &$error): string {
    if (!is_string($value)) {
        http_response_code(400);
        $error = 'Enter a valid ' . $label . '.';
        return '';
    }

    $value = trim($value);
    $length = preg_match_all('/./us', $value);
    if ($length === false || $length > 100) {
        http_response_code(400);
        $error = ucfirst($label) . ' must be 100 characters or fewer.';
        return '';
    }

    return $value;
};

$usernameSearch = $validateText($usernameSearch, 'username search', $error);
$actionSearch = $validateText($actionSearch, 'action search', $error);
$referenceSearch = $validateText($referenceSearch, 'affected reference', $error);

if (
    !is_string($activityType)
    || !in_array($activityType, ['', 'enrollee', 'user', 'healthcare_provider', 'other'], true)
) {
    http_response_code(400);
    $error = 'Choose a valid activity type.';
    $activityType = '';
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

if ($referenceSearch !== '') {
    $normalizedReference = ltrim($referenceSearch, '0');
    if (
        !preg_match('/^[0-9]{1,20}$/D', $referenceSearch)
        || $normalizedReference === ''
        || (
            strlen($normalizedReference) === 20
            && strcmp($normalizedReference, '18446744073709551615') > 0
        )
    ) {
        http_response_code(400);
        $error = 'Enter a valid affected record reference.';
    } else {
        $referenceSearch = $normalizedReference;
    }
}

if (!is_string($pageInput) || !preg_match('/^[1-9][0-9]{0,8}$/D', $pageInput)) {
    http_response_code(400);
    $error = 'The requested page number is invalid.';
} else {
    $currentPage = (int) $pageInput;
}

$whereParts = [];
$queryParameters = [];
if ($error === '' && $usernameSearch !== '') {
    $escapedUsername = strtr($usernameSearch, ['!' => '!!', '%' => '!%', '_' => '!_']);
    $whereParts[] = "u.username LIKE :username_search ESCAPE '!'";
    $queryParameters['username_search'] = '%' . $escapedUsername . '%';
}
if ($error === '' && $actionSearch !== '') {
    $escapedAction = strtr($actionSearch, ['!' => '!!', '%' => '!%', '_' => '!_']);
    $actionDescriptionSql = "CASE a.action
        WHEN 'enrollee.registered' THEN 'Enrollee registered'
        WHEN 'enrollee.updated' THEN 'Enrollee updated'
        WHEN 'user.created' THEN 'User account created'
        WHEN 'user.activated' THEN 'User account activated'
        WHEN 'user.deactivated' THEN 'User account deactivated'
        WHEN 'user.role_changed' THEN 'Role changed'
        WHEN 'user.password_reset' THEN 'User password reset'
        WHEN 'user.password_changed' THEN 'User password changed'
        WHEN 'enrollee.printed' THEN 'Enrollee records printed'
        WHEN 'enrollee.exported' THEN 'Enrollee records exported'
        WHEN 'hcp.created' THEN 'Healthcare facility registered'
        WHEN 'hcp.updated' THEN 'Healthcare facility updated'
        WHEN 'hcp.activated' THEN 'Healthcare facility activated'
        WHEN 'hcp.deactivated' THEN 'Healthcare facility deactivated'
        ELSE a.action
    END";
    $whereParts[] = "(LOWER(a.action) LIKE LOWER(:action_code_search) ESCAPE '!'
        OR LOWER(REPLACE(a.action, '.', ' ')) LIKE LOWER(:action_words_search) ESCAPE '!'
        OR LOWER($actionDescriptionSql) LIKE LOWER(:action_description_search) ESCAPE '!')";
    $actionPattern = '%' . $escapedAction . '%';
    $queryParameters['action_code_search'] = $actionPattern;
    $queryParameters['action_words_search'] = $actionPattern;
    $queryParameters['action_description_search'] = $actionPattern;
}
if ($error === '' && $referenceSearch !== '') {
    $whereParts[] = 'a.entity_id = :entity_id';
    $queryParameters['entity_id'] = $referenceSearch;
}
if ($error === '' && $activityType === 'other') {
    $whereParts[] = "a.entity_type NOT IN ('enrollee', 'user', 'healthcare_provider')";
} elseif ($error === '' && $activityType !== '') {
    $whereParts[] = 'a.entity_type = :activity_type';
    $queryParameters['activity_type'] = $activityType;
}
if ($error === '' && $dateFrom !== '') {
    $whereParts[] = 'a.created_at >= :date_from';
    $queryParameters['date_from'] = $dateFrom . ' 00:00:00';
}
if ($error === '' && $dateTo !== '') {
    $whereParts[] = 'a.created_at < DATE_ADD(:date_to, INTERVAL 1 DAY)';
    $queryParameters['date_to'] = $dateTo;
}

$whereSql = $whereParts === [] ? '' : ' WHERE ' . implode(' AND ', $whereParts);

try {
    $pdo = require __DIR__ . '/../../app/config/database.php';
    if ($error === '') {
        $countStatement = $pdo->prepare(
            'SELECT COUNT(*)
             FROM audit_logs AS a
             LEFT JOIN users AS u ON u.id = a.actor_user_id' . $whereSql
        );
        $countStatement->execute($queryParameters);
        $totalResults = (int) $countStatement->fetchColumn();
        $totalPages = max(1, (int) ceil($totalResults / $pageSize));
        $currentPage = min($currentPage, $totalPages);
        $offset = ($currentPage - 1) * $pageSize;

        $listStatement = $pdo->prepare(
            'SELECT a.id, a.actor_user_id, u.username, a.action, a.entity_type, a.entity_id, a.details, a.created_at
             FROM audit_logs AS a
             LEFT JOIN users AS u ON u.id = a.actor_user_id' . $whereSql . '
             ORDER BY a.created_at DESC, a.id DESC
             LIMIT :page_size OFFSET :page_offset'
        );
        foreach ($queryParameters as $name => $value) {
            $listStatement->bindValue(':' . $name, $value, PDO::PARAM_STR);
        }
        $listStatement->bindValue(':page_size', $pageSize, PDO::PARAM_INT);
        $listStatement->bindValue(':page_offset', $offset, PDO::PARAM_INT);
        $listStatement->execute();
        $auditEntries = $listStatement->fetchAll();
    }
} catch (PDOException | RuntimeException) {
    http_response_code(500);
    $error = 'Audit records are temporarily unavailable. Please try again later.';
    $auditEntries = [];
}

$csrfToken = app_csrf_token();
$escape = static fn (mixed $value): string => htmlspecialchars(
    (string) $value,
    ENT_QUOTES | ENT_SUBSTITUTE,
    'UTF-8'
);
$actionDescriptions = [
    'enrollee.registered' => 'Enrollee registered',
    'enrollee.updated' => 'Enrollee updated',
    'user.created' => 'User account created',
    'user.activated' => 'User account activated',
    'user.deactivated' => 'User account deactivated',
    'user.role_changed' => 'Role changed',
    'user.password_reset' => 'User password reset',
    'user.password_changed' => 'User password changed',
    'enrollee.printed' => 'Enrollee records printed',
    'enrollee.exported' => 'Enrollee records exported',
    'hcp.created' => 'Healthcare facility registered',
    'hcp.updated' => 'Healthcare facility updated',
    'hcp.activated' => 'Healthcare facility activated',
    'hcp.deactivated' => 'Healthcare facility deactivated',
];
$queryBase = [
    'username' => $usernameSearch,
    'action' => $actionSearch,
    'reference' => $referenceSearch,
    'activity_type' => $activityType,
    'date_from' => $dateFrom,
    'date_to' => $dateTo,
];
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Audit Logs | GOHEALTH EHIMS</title>
    <link rel="stylesheet" href="../assets/css/admin-dashboard.css">
</head>
<body>
    <div class="dashboard-shell">
        <?php app_render_sidebar($user, 'audit', '../', $csrfToken); ?>

        <main class="main-content audit-content">
            <header class="page-header audit-page-header">
                <div>
                    <p class="eyebrow">ADMINISTRATION</p>
                    <h1>Audit Logs</h1>
                    <p class="welcome-message">Review a read-only history of recorded system activity.</p>
                </div>
                <div class="role-badge audit-role-badge"><span class="status-dot" aria-hidden="true"></span><?= $escape($user['role']) ?></div>
            </header>

            <section class="record-panel audit-panel" aria-labelledby="audit-heading">
                <div class="record-panel-heading">
                    <div>
                        <h2 id="audit-heading">Activity records</h2>
                        <p><?= number_format($totalResults) ?> matching records</p>
                    </div>
                    <button class="primary-button audit-print-button" type="button" onclick="window.print()">Print Audit Logs</button>
                </div>

                <form class="record-search audit-filters" method="get" action="index.php">
                    <div class="form-field">
                        <label for="username">Username</label>
                        <input id="username" name="username" type="search" maxlength="100" value="<?= $escape($usernameSearch) ?>">
                    </div>
                    <div class="form-field">
                        <label for="action">Action</label>
                        <input id="action" name="action" type="search" maxlength="100" value="<?= $escape($actionSearch) ?>">
                    </div>
                    <div class="form-field">
                        <label for="reference">Affected record reference</label>
                        <input id="reference" name="reference" type="search" inputmode="numeric" maxlength="20" value="<?= $escape($referenceSearch) ?>">
                    </div>
                    <div class="form-field">
                        <label for="activity_type">Activity type</label>
                        <select id="activity_type" name="activity_type">
                            <option value="" <?= $activityType === '' ? 'selected' : '' ?>>All types</option>
                            <option value="enrollee" <?= $activityType === 'enrollee' ? 'selected' : '' ?>>Enrollee</option>
                            <option value="user" <?= $activityType === 'user' ? 'selected' : '' ?>>User</option>
                            <option value="healthcare_provider" <?= $activityType === 'healthcare_provider' ? 'selected' : '' ?>>Healthcare Provider</option>
                            <option value="other" <?= $activityType === 'other' ? 'selected' : '' ?>>Other</option>
                        </select>
                    </div>
                    <div class="form-field">
                        <label for="date_from">From date</label>
                        <input id="date_from" name="date_from" type="date" value="<?= $escape($dateFrom) ?>">
                    </div>
                    <div class="form-field">
                        <label for="date_to">To date</label>
                        <input id="date_to" name="date_to" type="date" value="<?= $escape($dateTo) ?>">
                    </div>
                    <button class="primary-button" type="submit">Apply filters</button>
                    <a class="secondary-link audit-clear-link" href="index.php">Clear filters</a>
                </form>

                <?php if ($error !== ''): ?>
                    <p class="error-message" role="alert"><?= $escape($error) ?></p>
                <?php elseif ($auditEntries === []): ?>
                    <p class="empty-state">No audit records match the selected filters.</p>
                <?php else: ?>
                    <div class="table-scroll audit-table-scroll">
                        <table class="data-table audit-table">
                            <thead>
                                <tr>
                                    <th scope="col">Audit ID</th>
                                    <th scope="col">Performed by</th>
                                    <th scope="col">Action</th>
                                    <th scope="col">Entity type</th>
                                    <th scope="col">Affected reference</th>
                                    <th scope="col">Date and time</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($auditEntries as $entry): ?>
                                    <?php
                                    $actionCode = (string) $entry['action'];
                                    $actionDescription = $actionDescriptions[$actionCode] ?? 'Other recorded action';
                                    $actorName = $entry['username'] ?? 'Unknown or deleted user';
                                    $affectedReference = $entry['entity_id'] === null
                                        ? 'Not recorded'
                                        : '#' . (string) $entry['entity_id'];
                                    $previousRole = null;
                                    $newRole = null;
                                    if ($actionCode === 'user.role_changed') {
                                        $detailsJson = $entry['details'] ?? null;
                                        $decodedDetails = is_string($detailsJson)
                                            ? json_decode($detailsJson, true)
                                            : null;
                                        $previousRole = is_array($decodedDetails)
                                            && isset($decodedDetails['previous_role'])
                                            && is_string($decodedDetails['previous_role'])
                                            && trim($decodedDetails['previous_role']) !== ''
                                                ? trim($decodedDetails['previous_role'])
                                                : null;
                                        $newRole = is_array($decodedDetails)
                                            && isset($decodedDetails['new_role'])
                                            && is_string($decodedDetails['new_role'])
                                            && trim($decodedDetails['new_role']) !== ''
                                                ? trim($decodedDetails['new_role'])
                                                : null;
                                    }
                                    ?>
                                    <tr>
                                        <td class="reference-cell">#<?= $escape($entry['id']) ?></td>
                                        <td><?= $escape($actorName) ?></td>
                                        <td>
                                            <span><?= $escape($actionDescription) ?></span>
                                            <?php if (!isset($actionDescriptions[$actionCode])): ?>
                                                <small class="audit-action-code"><?= $escape($actionCode) ?></small>
                                            <?php endif; ?>
                                            <?php if ($actionCode === 'user.role_changed'): ?>
                                                <small>
                                                    <?php if ($previousRole !== null && $newRole !== null): ?>
                                                        Role changed from <?= $escape($previousRole) ?> to <?= $escape($newRole) ?>.
                                                    <?php else: ?>
                                                        Role change details unavailable.
                                                    <?php endif; ?>
                                                </small>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= $escape($entry['entity_type']) ?></td>
                                        <td><?= $escape($affectedReference) ?></td>
                                        <td><?= $escape($entry['created_at']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>

                <?php if ($error === '' && $totalPages > 1): ?>
                    <nav class="pagination audit-pagination" aria-label="Audit log pages">
                        <span>Page <?= number_format($currentPage) ?> of <?= number_format($totalPages) ?></span>
                        <div>
                            <?php if ($currentPage > 1): ?>
                                <a href="?<?= $escape(http_build_query(array_merge($queryBase, ['page' => $currentPage - 1]))) ?>">Previous</a>
                            <?php endif; ?>
                            <?php if ($currentPage < $totalPages): ?>
                                <a href="?<?= $escape(http_build_query(array_merge($queryBase, ['page' => $currentPage + 1]))) ?>">Next</a>
                            <?php endif; ?>
                        </div>
                    </nav>
                <?php endif; ?>
            </section>

            <footer class="page-footer audit-footer"><span>GOHEALTH EHIMS</span><span>Administrator workspace</span></footer>
        </main>
    </div>
</body>
</html>
