<?php
declare(strict_types=1);

require_once __DIR__ . '/permissions.php';

function app_hcp_require_manager(): array
{
    try {
        require_authentication();
        $user = app_current_user();
        $hasPermission = app_user_can('hcp.manage');
    } catch (RuntimeException) {
        http_response_code(503);
        exit('Authentication is temporarily unavailable. Please try again later.');
    }

    if ($user === null || !$hasPermission) {
        http_response_code(403);
        exit('Access denied.');
    }

    return $user;
}

function app_hcp_state(): string
{
    return 'Gombe';
}

function app_hcp_lgas(): array
{
    return [
        'Akko',
        'Balanga',
        'Billiri',
        'Dukku',
        'Funakaye',
        'Gombe',
        'Kaltungo',
        'Kwami',
        'Nafada',
        'Shongom',
        'Yamaltu/Deba',
    ];
}

function app_hcp_valid_facility_name(string $facilityName): bool
{
    $facilityName = trim($facilityName);
    if (preg_match('/[\x00-\x1F\x7F]/u', $facilityName) === 1
        || preg_match_all('/./us', $facilityName) === false) {
        return false;
    }

    $length = preg_match_all('/./us', $facilityName);
    return $length !== false && $length >= 2 && $length <= 150;
}

function app_hcp_valid_lga(string $lga): bool
{
    return in_array($lga, app_hcp_lgas(), true);
}

function app_hcp_duplicate_exists(
    PDO $pdo,
    string $facilityName,
    string $lga,
    ?int $excludeId = null
): bool {
    $sql = 'SELECT id
            FROM healthcare_providers
            WHERE facility_name = :facility_name
              AND state = :state
              AND lga = :lga';
    $parameters = [
        'facility_name' => trim($facilityName),
        'state' => app_hcp_state(),
        'lga' => $lga,
    ];

    if ($excludeId !== null) {
        $sql .= ' AND id <> :exclude_id';
        $parameters['exclude_id'] = $excludeId;
    }

    $sql .= ' LIMIT 1';
    $statement = $pdo->prepare($sql);
    $statement->execute($parameters);
    return $statement->fetchColumn() !== false;
}

function app_hcp_record_audit(PDO $pdo, int $actorId, string $action, int $providerId): void
{
    $statement = $pdo->prepare(
        'INSERT INTO audit_logs (actor_user_id, action, entity_type, entity_id)
         VALUES (:actor_user_id, :action, :entity_type, :entity_id)'
    );
    $statement->execute([
        'actor_user_id' => $actorId,
        'action' => $action,
        'entity_type' => 'healthcare_provider',
        'entity_id' => $providerId,
    ]);
}
