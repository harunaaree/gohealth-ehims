<?php
declare(strict_types=1);

$dbHost = getenv('GOHEALTH_DB_HOST') ?: '127.0.0.1';
$dbPort = getenv('GOHEALTH_DB_PORT') ?: '3306';
$dbUsername = getenv('GOHEALTH_DB_USER');
$dbPassword = getenv('GOHEALTH_DB_PASSWORD');

if ($dbUsername === false || $dbUsername === '' || $dbPassword === false || $dbPassword === '') {
    throw new RuntimeException('Database credentials are not configured.');
}

if (filter_var($dbPort, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]) === false) {
    throw new RuntimeException('The database port configuration is invalid.');
}

$dbDsn = sprintf(
    'mysql:host=%s;port=%d;dbname=gohealth_ehims;charset=utf8mb4',
    $dbHost,
    (int) $dbPort
);

return new PDO($dbDsn, $dbUsername, $dbPassword, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
