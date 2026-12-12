<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/includes/permissions.php';

try {
    require_authentication();
    $user = app_current_user();
    $hasPermission = $user !== null && app_user_can('enrollees.print');
} catch (RuntimeException) {
    http_response_code(503);
    exit('Authentication is temporarily unavailable. Please try again later.');
}

if ($user === null || !$hasPermission) {
    http_response_code(403);
    exit('Access denied.');
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('Method not allowed.');
}

if (!app_has_valid_csrf_token($_POST['csrf_token'] ?? null)) {
    http_response_code(400);
    exit('The request expired or was invalid. Reload the enrollee list and try again.');
}

$searchBy = $_POST['search_by'] ?? null;
$search = $_POST['search'] ?? null;
$status = $_POST['status'] ?? null;
if (
    !is_string($searchBy)
    || !in_array($searchBy, ['reference', 'first_name', 'last_name'], true)
    || !is_string($search)
    || !is_string($status)
    || !in_array($status, ['', 'active', 'inactive'], true)
) {
    http_response_code(400);
    exit('The enrollee filters are invalid.');
}

$search = trim($search);
$searchLength = preg_match_all('/./us', $search);
if ($searchLength === false || $searchLength > 100) {
    http_response_code(400);
    exit('Search terms must be 100 characters or fewer.');
}

$whereParts = [];
$queryParameters = [];
if ($search !== '') {
    if ($searchBy === 'reference') {
        $normalizedReference = ltrim($search, '0');
        if (
            !preg_match('/^[0-9]{1,20}$/D', $search)
            || $normalizedReference === ''
            || (
                strlen($normalizedReference) === 20
                && strcmp($normalizedReference, '18446744073709551615') > 0
            )
        ) {
            http_response_code(400);
            exit('Enter a valid enrollee reference number.');
        }
        $whereParts[] = 'enrollee_ref = :search_reference';
        $queryParameters['search_reference'] = $normalizedReference;
    } else {
        $column = $searchBy === 'first_name' ? 'first_name' : 'last_name';
        $escapedSearch = strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']);
        $whereParts[] = $column . " LIKE :search_text ESCAPE '!'";
        $queryParameters['search_text'] = '%' . $escapedSearch . '%';
    }
}
if ($status !== '') {
    $whereParts[] = 'status = :status';
    $queryParameters['status'] = $status;
}
$whereSql = $whereParts === [] ? '' : ' WHERE ' . implode(' AND ', $whereParts);

$pdo = null;
try {
    $pdo = require __DIR__ . '/../../app/config/database.php';
    $pdo->beginTransaction();
    $statement = $pdo->prepare(
        'SELECT enrollee_ref, first_name, last_name, status, created_at, updated_at
         FROM enrollees' . $whereSql . '
         ORDER BY enrollee_ref DESC'
    );
    $statement->execute($queryParameters);
    $enrollees = $statement->fetchAll();

    $details = json_encode(['record_count' => count($enrollees)], JSON_THROW_ON_ERROR);
    $auditStatement = $pdo->prepare(
        'INSERT INTO audit_logs (actor_user_id, action, entity_type, entity_id, details)
         VALUES (:actor_user_id, :action, :entity_type, NULL, :details)'
    );
    $auditStatement->execute([
        'actor_user_id' => $user['id'],
        'action' => 'enrollee.printed',
        'entity_type' => 'enrollee',
        'details' => $details,
    ]);
    $pdo->commit();
} catch (PDOException | RuntimeException | JsonException) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    exit('Enrollee records are temporarily unavailable. Please try again later.');
}

$escape = static fn (mixed $value): string => htmlspecialchars(
    (string) $value,
    ENT_QUOTES | ENT_SUBSTITUTE,
    'UTF-8'
);
header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store, private');
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Enrollee Records | GOHEALTH EHIMS</title>
    <style>
        body { color: #173655; font: 14px Arial, sans-serif; margin: 2rem auto; max-width: 1100px; padding: 0 1rem; }
        h1 { margin-bottom: .35rem; }
        .print-controls { margin: 1.25rem 0; }
        button { background: #126a78; border: 0; border-radius: 4px; color: #fff; cursor: pointer; font-size: 1rem; padding: .7rem 1rem; }
        table { border-collapse: collapse; width: 100%; }
        th, td { border: 1px solid #aeb8bf; padding: .55rem; text-align: left; }
        th { background: #f3f8fd; color: #123b70; }
        @media print {
            body { margin: 0; max-width: none; padding: 0; }
            .print-controls { display: none; }
            th { background: #eee !important; print-color-adjust: exact; }
        }
    </style>
</head>
<body>
    <h1>Enrollee Records</h1>
    <p><?= number_format(count($enrollees)) ?> record<?= count($enrollees) === 1 ? '' : 's' ?></p>
    <div class="print-controls">
        <button type="button" onclick="window.print()">Print records</button>
    </div>
    <table>
        <thead>
            <tr>
                <th scope="col">Reference number</th>
                <th scope="col">First name</th>
                <th scope="col">Last name</th>
                <th scope="col">Status</th>
                <th scope="col">Created at</th>
                <th scope="col">Updated at</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($enrollees as $enrollee): ?>
                <tr>
                    <td><?= $escape($enrollee['enrollee_ref']) ?></td>
                    <td><?= $escape($enrollee['first_name']) ?></td>
                    <td><?= $escape($enrollee['last_name']) ?></td>
                    <td><?= $escape($enrollee['status']) ?></td>
                    <td><?= $escape($enrollee['created_at']) ?></td>
                    <td><?= $escape($enrollee['updated_at']) ?></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</body>
</html>
