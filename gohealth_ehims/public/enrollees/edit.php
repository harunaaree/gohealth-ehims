<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/includes/hcp.php';
require_once __DIR__ . '/../../app/includes/beneficiary_photos.php';
require_once __DIR__ . '/../../app/includes/sidebar.php';
require_authentication();

try {
    $user = app_current_user();
    $hasPermission = app_user_can('enrollees.edit');
} catch (RuntimeException) {
    http_response_code(503);
    exit('Authentication is temporarily unavailable. Please try again later.');
}

if ($user === null || !$hasPermission) {
    http_response_code(403);
    exit('Access denied.');
}

$referenceInput = $_GET['ref'] ?? null;
$reference = null;
if (
    is_string($referenceInput)
    && preg_match('/^[0-9]{1,20}$/D', $referenceInput)
) {
    $normalizedReference = ltrim($referenceInput, '0');
    if (
        $normalizedReference !== ''
        && (
            strlen($normalizedReference) < 20
            || strcmp($normalizedReference, '18446744073709551615') <= 0
        )
    ) {
        $reference = $normalizedReference;
    }
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    http_response_code(405);
    exit('Method not allowed.');
}

$error = '';
$success = false;
$enrollee = null;
$activeFacilities = [];
$firstName = '';
$lastName = '';
$sex = '';
$dateOfBirth = '';
$residentialLga = '';
$healthcareProviderId = '';
$status = '';
$preserveSubmittedValues = false;
$storedPhotoFileName = null;
$cleanupNewPhoto = static function (?string $fileName): void {
    try {
        if (!app_delete_beneficiary_photo($fileName)) {
            error_log('Unable to remove an uncommitted beneficiary photograph.');
        }
    } catch (RuntimeException) {
        error_log('Unable to remove an uncommitted beneficiary photograph.');
    }
};

if ($reference === null) {
    http_response_code(400);
    $error = 'The enrollee reference number is invalid.';
} elseif ($method === 'POST') {
    foreach ([
        'first_name' => &$firstName,
        'last_name' => &$lastName,
        'sex' => &$sex,
        'date_of_birth' => &$dateOfBirth,
        'residential_lga' => &$residentialLga,
        'healthcare_provider_id' => &$healthcareProviderId,
        'status' => &$status,
    ] as $field => &$value) {
        if (isset($_POST[$field]) && is_string($_POST[$field])) {
            $value = $field === 'first_name' || $field === 'last_name'
                ? trim($_POST[$field])
                : $_POST[$field];
        }
    }
    unset($value);

    $preserveSubmittedValues = true;
    if (!app_has_valid_csrf_token($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        $error = 'The form expired or was invalid. Reload this page and try again.';
    } elseif (
        !is_string($_POST['first_name'] ?? null)
        || !is_string($_POST['last_name'] ?? null)
        || !is_string($_POST['sex'] ?? null)
        || !is_string($_POST['date_of_birth'] ?? null)
        || !is_string($_POST['residential_lga'] ?? null)
        || !is_string($_POST['healthcare_provider_id'] ?? null)
        || !is_string($_POST['status'] ?? null)
    ) {
        http_response_code(400);
        $error = 'Complete all required fields with valid values.';
    } else {
        $firstNameLength = preg_match_all('/./us', $firstName);
        $lastNameLength = preg_match_all('/./us', $lastName);
        $providerId = filter_var(
            $healthcareProviderId,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 4294967295]]
        );
        $birthDate = DateTimeImmutable::createFromFormat('!Y-m-d', $dateOfBirth);
        $birthDateErrors = DateTimeImmutable::getLastErrors();
        $validDateOfBirth = $birthDate !== false
            && ($birthDateErrors === false
                || ($birthDateErrors['warning_count'] === 0 && $birthDateErrors['error_count'] === 0))
            && $birthDate->format('Y-m-d') === $dateOfBirth
            && $birthDate <= new DateTimeImmutable('today');

        if (
            $firstName === ''
            || $lastName === ''
            || $firstNameLength === false
            || $lastNameLength === false
            || $firstNameLength > 100
            || $lastNameLength > 100
        ) {
            http_response_code(400);
            $error = 'First and last names are required and must be 100 characters or fewer.';
        } elseif (!in_array($sex, ['male', 'female'], true)) {
            http_response_code(400);
            $error = 'Choose a valid sex.';
        } elseif (!$validDateOfBirth) {
            http_response_code(400);
            $error = 'Enter a valid date of birth that is not in the future.';
        } elseif (!app_hcp_valid_lga($residentialLga)) {
            http_response_code(400);
            $error = 'Choose a valid residential LGA in Gombe State.';
        } elseif ($providerId === false) {
            http_response_code(400);
            $error = 'Choose a valid healthcare facility.';
        } elseif (!in_array($status, ['active', 'inactive'], true)) {
            http_response_code(400);
            $error = 'Choose a valid enrollee status.';
        } else {
            $pdo = null;
            try {
                $pdo = require __DIR__ . '/../../app/config/database.php';
                $pdo->beginTransaction();
                $lockStatement = $pdo->prepare(
                    'SELECT enrollee_ref, beneficiary_ref, first_name, last_name, sex,
                            date_of_birth, residential_lga, healthcare_provider_id,
                            status, photo_path
                     FROM enrollees
                     WHERE enrollee_ref = :enrollee_ref
                     FOR UPDATE'
                );
                $lockStatement->bindValue(':enrollee_ref', $reference, PDO::PARAM_STR);
                $lockStatement->execute();
                $existing = $lockStatement->fetch();

                if ($existing === false) {
                    $pdo->rollBack();
                    http_response_code(404);
                    $error = 'The requested enrollee record was not found.';
                } else {
                    $facilityStatement = $pdo->prepare(
                        'SELECT id, status
                         FROM healthcare_providers
                         WHERE id = :provider_id
                           AND state = :state
                           AND (status = :active_status OR id = :existing_provider_id)
                         LIMIT 1
                         FOR UPDATE'
                    );
                    $facilityStatement->execute([
                        'provider_id' => $providerId,
                        'state' => app_hcp_state(),
                        'active_status' => 'active',
                        'existing_provider_id' => $existing['healthcare_provider_id'],
                    ]);
                    $facility = $facilityStatement->fetch();

                    if ($facility === false) {
                        $pdo->rollBack();
                        http_response_code(400);
                        $error = 'Choose an active healthcare facility in Gombe State.';
                    } else {
                        $storedPhotoFileName = app_store_beneficiary_photo($_FILES['photo'] ?? null);
                        $photoFileName = $storedPhotoFileName ?? $existing['photo_path'];
                        $updateStatement = $pdo->prepare(
                            'UPDATE enrollees
                             SET first_name = :first_name,
                                 last_name = :last_name,
                                 sex = :sex,
                                 date_of_birth = :date_of_birth,
                                 residential_lga = :residential_lga,
                                 healthcare_provider_id = :healthcare_provider_id,
                                 status = :status,
                                 photo_path = :photo_path
                             WHERE enrollee_ref = :enrollee_ref'
                        );
                        $updateStatement->execute([
                            'first_name' => $firstName,
                            'last_name' => $lastName,
                            'sex' => $sex,
                            'date_of_birth' => $dateOfBirth,
                            'residential_lga' => $residentialLga,
                            'healthcare_provider_id' => $providerId,
                            'status' => $status,
                            'photo_path' => $photoFileName,
                            'enrollee_ref' => $reference,
                        ]);

                        $changedFields = [];
                        foreach ([
                            'first_name' => $firstName,
                            'last_name' => $lastName,
                            'sex' => $sex,
                            'date_of_birth' => $dateOfBirth,
                            'residential_lga' => $residentialLga,
                            'healthcare_provider_id' => (string) $providerId,
                            'status' => $status,
                        ] as $field => $newValue) {
                            if ((string) ($existing[$field] ?? '') !== $newValue) {
                                $changedFields[] = $field;
                            }
                        }
                        if ($storedPhotoFileName !== null) {
                            $changedFields[] = 'photo';
                        }

                        $auditDetails = json_encode([
                            'enrollee_ref' => $reference,
                            'beneficiary_ref' => $existing['beneficiary_ref'],
                            'changed_fields' => $changedFields,
                            'previous_status' => $existing['status'],
                            'new_status' => $status,
                            'previous_residential_lga' => $existing['residential_lga'],
                            'new_residential_lga' => $residentialLga,
                            'previous_healthcare_provider_id' => $existing['healthcare_provider_id'],
                            'new_healthcare_provider_id' => $providerId,
                            'photo_replaced' => $storedPhotoFileName !== null,
                        ], JSON_THROW_ON_ERROR);
                        $auditStatement = $pdo->prepare(
                            'INSERT INTO audit_logs (actor_user_id, action, entity_type, entity_id, details)
                             VALUES (:actor_user_id, :action, :entity_type, :entity_id, :details)'
                        );
                        $auditStatement->execute([
                            'actor_user_id' => $user['id'],
                            'action' => 'enrollee.updated',
                            'entity_type' => 'enrollee',
                            'entity_id' => $reference,
                            'details' => $auditDetails,
                        ]);

                        $pdo->commit();
                        if (
                            $storedPhotoFileName !== null
                            && is_string($existing['photo_path'])
                            && $existing['photo_path'] !== ''
                        ) {
                            try {
                                if (!app_delete_beneficiary_photo($existing['photo_path'])) {
                                    error_log('Unable to remove a replaced beneficiary photograph after the record update.');
                                }
                            } catch (RuntimeException) {
                                error_log('Unable to remove a replaced beneficiary photograph after the record update.');
                            }
                        }
                        $_SESSION['enrollee_update_success'] = true;
                        header('Location: edit.php?ref=' . rawurlencode($reference), true, 303);
                        exit;
                    }
                }
            } catch (InvalidBeneficiaryPhotoException $exception) {
                if ($pdo instanceof PDO && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $cleanupNewPhoto($storedPhotoFileName);
                http_response_code(400);
                $error = $exception->getMessage();
            } catch (PDOException | RuntimeException | JsonException) {
                if ($pdo instanceof PDO && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $cleanupNewPhoto($storedPhotoFileName);
                http_response_code(500);
                $error = 'The enrollee could not be updated. Please try again later.';
            }
        }
    }
}

if ($method !== 'POST' && $reference !== null) {
    $success = ($_SESSION['enrollee_update_success'] ?? false) === true;
    unset($_SESSION['enrollee_update_success']);
}

if ($reference !== null) {
    try {
        $pdo = $pdo ?? require __DIR__ . '/../../app/config/database.php';
        $recordStatement = $pdo->prepare(
            'SELECT e.enrollee_ref, e.beneficiary_ref, e.first_name, e.last_name,
                    e.sex, e.date_of_birth, e.residential_lga, e.healthcare_provider_id,
                    e.status, e.photo_path, hp.facility_name
             FROM enrollees e
             LEFT JOIN healthcare_providers hp ON hp.id = e.healthcare_provider_id
             WHERE e.enrollee_ref = :enrollee_ref
             LIMIT 1'
        );
        $recordStatement->bindValue(':enrollee_ref', $reference, PDO::PARAM_STR);
        $recordStatement->execute();
        $enrollee = $recordStatement->fetch();

        if ($enrollee === false) {
            $enrollee = null;
            if ($error === '') {
                http_response_code(404);
                $error = 'The requested enrollee record was not found.';
            }
        } else {
            if (!$preserveSubmittedValues) {
                $firstName = $enrollee['first_name'];
                $lastName = $enrollee['last_name'];
                $sex = $enrollee['sex'] ?? '';
                $dateOfBirth = $enrollee['date_of_birth'] ?? '';
                $residentialLga = $enrollee['residential_lga'] ?? '';
                $healthcareProviderId = $enrollee['healthcare_provider_id'] === null
                    ? ''
                    : (string) $enrollee['healthcare_provider_id'];
                $status = $enrollee['status'];
            }

            $facilityListStatement = $pdo->prepare(
                'SELECT id, facility_name, lga, status
                 FROM healthcare_providers
                 WHERE state = :state
                   AND (status = :active_status OR id = :current_provider_id)
                 ORDER BY facility_name, lga, id'
            );
            $facilityListStatement->execute([
                'state' => app_hcp_state(),
                'active_status' => 'active',
                'current_provider_id' => $enrollee['healthcare_provider_id'],
            ]);
            $activeFacilities = $facilityListStatement->fetchAll();
        }
    } catch (PDOException | RuntimeException) {
        http_response_code(500);
        $enrollee = null;
        $error = 'Enrollee details are temporarily unavailable. Please try again later.';
    }
}

$csrfToken = app_csrf_token();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Edit Beneficiary | GOHEALTH EHIMS</title>
    <link rel="stylesheet" href="../assets/css/admin-dashboard.css">
</head>
<body>
    <div class="dashboard-shell">
        <?php app_render_sidebar($user, 'enrollees', '../', $csrfToken); ?>

        <main class="main-content">
            <header class="page-header">
                <div>
                    <p class="eyebrow">ENROLLEE MANAGEMENT</p>
                    <h1>Edit Beneficiary Details</h1>
                    <p class="welcome-message">Update beneficiary details. The official reference and record ID cannot be changed.</p>
                </div>
                <div class="role-badge"><span class="status-dot" aria-hidden="true"></span><?= htmlspecialchars($user['role'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></div>
            </header>

            <?php if ($success): ?>
                <p class="form-alert success" role="status">Beneficiary record updated successfully.</p>
            <?php endif; ?>
            <?php if ($error !== ''): ?>
                <p class="form-alert error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p>
            <?php endif; ?>

            <?php if ($enrollee !== null): ?>
                <section class="record-panel edit-panel" aria-labelledby="edit-heading">
                    <div class="record-panel-heading">
                        <div>
                            <h2 id="edit-heading">Beneficiary details</h2>
                            <p>Official reference: <strong><?= htmlspecialchars((string) ($enrollee['beneficiary_ref'] ?? '—'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></strong></p>
                        </div>
                    </div>
                    <form class="record-edit-form" method="post" action="edit.php?ref=<?= rawurlencode($reference) ?>" enctype="multipart/form-data">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

                        <div class="form-field">
                            <label for="first_name">First name</label>
                            <input id="first_name" name="first_name" type="text" maxlength="100"
                                   autocomplete="given-name" value="<?= htmlspecialchars($firstName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" required>
                        </div>
                        <div class="form-field">
                            <label for="last_name">Last name</label>
                            <input id="last_name" name="last_name" type="text" maxlength="100"
                                   autocomplete="family-name" value="<?= htmlspecialchars($lastName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" required>
                        </div>
                        <div class="form-field">
                            <label for="sex">Sex</label>
                            <select id="sex" name="sex" required>
                                <option value="" <?= $sex === '' ? 'selected' : '' ?>>Select sex</option>
                                <option value="male" <?= $sex === 'male' ? 'selected' : '' ?>>Male</option>
                                <option value="female" <?= $sex === 'female' ? 'selected' : '' ?>>Female</option>
                            </select>
                        </div>
                        <div class="form-field">
                            <label for="date_of_birth">Date of birth</label>
                            <input id="date_of_birth" name="date_of_birth" type="date"
                                   max="<?= htmlspecialchars((new DateTimeImmutable('today'))->format('Y-m-d'), ENT_QUOTES, 'UTF-8') ?>"
                                   value="<?= htmlspecialchars($dateOfBirth, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" required>
                        </div>
                        <div class="form-field">
                            <label for="residential_lga">Residential LGA</label>
                            <select id="residential_lga" name="residential_lga" required>
                                <option value="" <?= $residentialLga === '' ? 'selected' : '' ?>>Select residential LGA</option>
                                <?php foreach (app_hcp_lgas() as $lgaOption): ?>
                                    <option value="<?= htmlspecialchars($lgaOption, ENT_QUOTES, 'UTF-8') ?>" <?= $residentialLga === $lgaOption ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($lgaOption, ENT_QUOTES, 'UTF-8') ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-field">
                            <label for="healthcare_provider_id">Healthcare facility</label>
                            <select id="healthcare_provider_id" name="healthcare_provider_id" required>
                                <option value="" <?= $healthcareProviderId === '' ? 'selected' : '' ?>>Select an active facility</option>
                                <?php foreach ($activeFacilities as $facility): ?>
                                    <option value="<?= (int) $facility['id'] ?>" <?= $healthcareProviderId === (string) $facility['id'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($facility['facility_name'] . ' — ' . $facility['lga'] . ($facility['status'] === 'inactive' ? ' (inactive; current assignment)' : ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-field">
                            <label for="status">Enrolment status</label>
                            <select id="status" name="status" required>
                                <option value="active" <?= $status === 'active' ? 'selected' : '' ?>>Active</option>
                                <option value="inactive" <?= $status === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                            </select>
                        </div>
                        <div class="form-field">
                            <label for="photo">Replace beneficiary photograph (optional)</label>
                            <input id="photo" name="photo" type="file"
                                   accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp">
                            <small>
                                <?= !empty($enrollee['photo_path']) ? 'A photograph is currently on file. Leave this empty to keep it.' : 'No photograph is currently on file.' ?>
                                JPEG, PNG, or WebP; maximum 5 MB.
                            </small>
                        </div>
                        <div class="form-actions">
                            <button class="primary-button" type="submit">Save changes</button>
                            <a class="secondary-link" href="view.php?ref=<?= rawurlencode($reference) ?>">Cancel</a>
                            <a class="secondary-link" href="index.php">Back to enrollees</a>
                        </div>
                    </form>
                </section>
            <?php endif; ?>

            <footer class="page-footer"><span>GOHEALTH EHIMS</span><span>Administrator workspace</span></footer>
        </main>
    </div>
</body>
</html>