<?php
declare(strict_types=1);

require_once __DIR__ . '/permissions.php';

function app_require_beneficiary_id_card_permission(): array
{
    try {
        require_authentication();
        $user = app_current_user();
        $hasPermission = app_user_can('enrollees.id_card');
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

function app_valid_enrollee_id(mixed $value): ?string
{
    if (
        !is_string($value)
        || !preg_match('/^[0-9]{1,20}$/D', $value)
        || ltrim($value, '0') === ''
        || (
            strlen(ltrim($value, '0')) === 20
            && strcmp(ltrim($value, '0'), '18446744073709551615') > 0
        )
    ) {
        return null;
    }

    return ltrim($value, '0');
}

function app_fetch_beneficiary_id_card(PDO $pdo, string $enrolleeId): array|false
{
    $statement = $pdo->prepare(
        'SELECT e.enrollee_ref, e.beneficiary_ref, e.first_name, e.last_name,
                e.sex, e.date_of_birth, e.residential_lga, e.photo_path,
                hp.facility_name, e.status
         FROM enrollees e
         LEFT JOIN healthcare_providers hp ON hp.id = e.healthcare_provider_id
         WHERE e.enrollee_ref = :enrollee_ref
         LIMIT 1'
    );
    $statement->bindValue(':enrollee_ref', $enrolleeId, PDO::PARAM_STR);
    $statement->execute();

    return $statement->fetch();
}

function app_render_beneficiary_id_card(array $beneficiary): void
{
    $escape = static fn (mixed $value): string => htmlspecialchars(
        is_string($value) && $value !== '' ? $value : '—',
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
    $photoFileName = $beneficiary['photo_path'] ?? null;
    $hasPhoto = is_string($photoFileName)
        && preg_match('/^[a-f0-9]{48}\.(jpg|png|webp)$/D', $photoFileName) === 1;
    $enrolleeId = (string) $beneficiary['enrollee_ref'];
    ?>
    <article class="id-card" id="beneficiary-id-card" aria-label="GOHEALTH beneficiary identification card">
        <header class="id-card-header">
            <img class="id-card-mark" src="../assets/images/gohealth-logo.png" alt="GOHEALTH logo">
            <div>
                <strong>GOHEALTH EHIMS</strong>
                <span>Gombe State | Beneficiary Identification</span>
            </div>
        </header>
        <div class="id-card-content">
            <div class="id-card-photo">
                <?php if ($hasPhoto): ?>
                    <img src="beneficiary_photo.php?ref=<?= rawurlencode($enrolleeId) ?>"
                         alt="Beneficiary passport photograph">
                <?php else: ?>
                    <span>NO PHOTO</span>
                <?php endif; ?>
            </div>
            <div class="id-card-details">
                <p class="id-card-name"><?= $escape(trim((string) $beneficiary['first_name'] . ' ' . (string) $beneficiary['last_name'])) ?></p>
                <p class="id-card-reference">
                    <span>OFFICIAL REFERENCE</span>
                    <strong><?= $escape($beneficiary['beneficiary_ref'] ?? null) ?></strong>
                </p>
                <div class="id-card-facts">
                    <p><span>SEX</span><?= isset($beneficiary['sex']) && $beneficiary['sex'] !== '' ? $escape(ucfirst($beneficiary['sex'])) : '—' ?></p>
                    <p><span>DATE OF BIRTH</span><?= $escape($beneficiary['date_of_birth'] ?? null) ?></p>
                    <p><span>RESIDENTIAL LGA</span><?= $escape($beneficiary['residential_lga'] ?? null) ?></p>
                    <p><span>HEALTHCARE FACILITY</span><?= $escape($beneficiary['facility_name'] ?? null) ?></p>
                </div>
                <p class="id-card-status status-<?= $escape($beneficiary['status']) ?>">
                    <?= $escape(ucfirst((string) $beneficiary['status'])) ?>
                </p>
            </div>
        </div>
        <footer class="id-card-footer">GOHEALTH | Gombe State</footer>
    </article>
    <?php
}
