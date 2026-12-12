<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/includes/permissions.php';

try {
    require_authentication();
    $user = app_current_user();
    $hasPermission = $user !== null && app_user_can('enrollees.export');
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
        'action' => 'enrollee.exported',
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

$spreadsheetSafe = static function (string $value): string {
    return preg_match('/^[\x00-\x20]*[=+\-@]/', $value) === 1
        ? "'" . $value
        : $value;
};

header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="enrollee-records.csv"');
header('Cache-Control: no-store, private');
$output = fopen('php://output', 'wb');
if ($output === false) {
    http_response_code(500);
    exit('The export could not be generated. Please try again later.');
}

fputcsv($output, [
    'Enrollee reference',
    'First name',
    'Last name',
    'Status',
    'Created at',
    'Updated at',
], ',', '"', '');
foreach ($enrollees as $enrollee) {
    fputcsv($output, [
        (string) $enrollee['enrollee_ref'],
        $spreadsheetSafe((string) $enrollee['first_name']),
        $spreadsheetSafe((string) $enrollee['last_name']),
        $spreadsheetSafe((string) $enrollee['status']),
        $spreadsheetSafe((string) $enrollee['created_at']),
        $spreadsheetSafe((string) $enrollee['updated_at']),
    ], ',', '"', '');
}
fclose($output);
