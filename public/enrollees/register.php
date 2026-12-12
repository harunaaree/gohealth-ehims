<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/includes/hcp.php';
require_once __DIR__ . '/../../app/includes/beneficiary_photos.php';
require_once __DIR__ . '/../../app/includes/sidebar.php';
require_authentication();

try {
    $user = app_current_user();
    $hasPermission = app_user_can('enrollees.register');
} catch (RuntimeException) {
    http_response_code(503);
    exit('Authentication is temporarily unavailable. Please try again later.');
}

if ($user === null || !$hasPermission) {
    http_response_code(403);
    exit('Access denied.');
}

$dashboardPath = $user['role'] === 'Administrator'
    ? '../index.php'
    : '../staff/index.php';

$error = '';
$firstName = '';
$lastName = '';
$sex = '';
$dateOfBirth = '';
$residentialLga = '';
$healthcareProviderId = '';
$status = '';
$registrationSucceeded = false;
$registrationReference = '';
$activeFacilities = [];
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    http_response_code(405);
    exit('Method not allowed.');
}

$lgaCodes = [
    'Akko' => '01',
    'Balanga' => '02',
    'Billiri' => '03',
    'Dukku' => '04',
    'Funakaye' => '05',
    'Gombe' => '06',
    'Kaltungo' => '07',
    'Kwami' => '08',
    'Nafada' => '09',
    'Shongom' => '10',
    'Yamaltu/Deba' => '11',
];
$isValidDateOfBirth = static function (string $value): bool {
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    $dateErrors = DateTimeImmutable::getLastErrors();

    return $date !== false
        && ($dateErrors === false || ($dateErrors['warning_count'] === 0 && $dateErrors['error_count'] === 0))
        && $date->format('Y-m-d') === $value
        && $date <= new DateTimeImmutable('today');
};

if ($method === 'POST') {
    if (!app_has_valid_csrf_token($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        $error = 'The form expired or was invalid. Reload this page and try again.';
    } else {
        $submittedFirstName = $_POST['first_name'] ?? null;
        $submittedLastName = $_POST['last_name'] ?? null;
        $submittedSex = $_POST['sex'] ?? null;
        $submittedDateOfBirth = $_POST['date_of_birth'] ?? null;
        $submittedResidentialLga = $_POST['residential_lga'] ?? null;
        $submittedHealthcareProviderId = $_POST['healthcare_provider_id'] ?? null;
        $submittedStatus = $_POST['status'] ?? null;

        if (
            !is_string($submittedFirstName)
            || !is_string($submittedLastName)
            || !is_string($submittedSex)
            || !is_string($submittedDateOfBirth)
            || !is_string($submittedResidentialLga)
            || !is_string($submittedHealthcareProviderId)
            || !is_string($submittedStatus)
        ) {
            http_response_code(400);
            $error = 'Complete all required fields with valid values.';
        } else {
            $firstName = trim($submittedFirstName);
            $lastName = trim($submittedLastName);
            $sex = $submittedSex;
            $dateOfBirth = $submittedDateOfBirth;
            $residentialLga = $submittedResidentialLga;
            $healthcareProviderId = $submittedHealthcareProviderId;
            $status = $submittedStatus;
            $firstNameLength = preg_match_all('/./us', $firstName);
            $lastNameLength = preg_match_all('/./us', $lastName);
            $providerId = filter_var(
                $healthcareProviderId,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1, 'max_range' => 4294967295]]
            );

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
            } elseif (!$isValidDateOfBirth($dateOfBirth)) {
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
                $storedPhotoFileName = null;
                try {
                    $pdo = require __DIR__ . '/../../app/config/database.php';
                    $pdo->beginTransaction();

                    $facilityStatement = $pdo->prepare(
                        'SELECT id
                         FROM healthcare_providers
                         WHERE id = :provider_id
                           AND state = :state
                           AND status = :facility_status
                         LIMIT 1
                         FOR UPDATE'
                    );
                    $facilityStatement->execute([
                        'provider_id' => $providerId,
                        'state' => app_hcp_state(),
                        'facility_status' => 'active',
                    ]);
                    if ($facilityStatement->fetchColumn() === false) {
                        $pdo->rollBack();
                        http_response_code(400);
                        $error = 'Choose an active healthcare facility in Gombe State.';
                    } else {
                        $storedPhotoFileName = app_store_beneficiary_photo($_FILES['photo'] ?? null);
                        $enrolleeStatement = $pdo->prepare(
                            'INSERT INTO enrollees
                                (first_name, last_name, sex, date_of_birth, residential_lga, healthcare_provider_id, status, photo_path)
                             VALUES
                                (:first_name, :last_name, :sex, :date_of_birth, :residential_lga, :healthcare_provider_id, :status, :photo_path)'
                        );
                        $enrolleeStatement->execute([
                            'first_name' => $firstName,
                            'last_name' => $lastName,
                            'sex' => $sex,
                            'date_of_birth' => $dateOfBirth,
                            'residential_lga' => $residentialLga,
                            'healthcare_provider_id' => $providerId,
                            'status' => $status,
                            'photo_path' => $storedPhotoFileName,
                        ]);
                        $enrolleeId = $pdo->lastInsertId();
                        if (!is_string($enrolleeId)
                            || !preg_match('/^[1-9][0-9]{0,19}$/D', $enrolleeId)) {
                            throw new RuntimeException('The enrollee primary key could not be determined.');
                        }

                        $beneficiaryReference = 'FS/' . $lgaCodes[$residentialLga] . '/' . $enrolleeId;
                        $referenceStatement = $pdo->prepare(
                            'UPDATE enrollees
                             SET beneficiary_ref = :beneficiary_ref
                             WHERE enrollee_ref = :enrollee_ref'
                        );
                        $referenceStatement->execute([
                            'beneficiary_ref' => $beneficiaryReference,
                            'enrollee_ref' => $enrolleeId,
                        ]);
                        if ($referenceStatement->rowCount() !== 1) {
                            throw new RuntimeException('The formatted beneficiary reference could not be saved.');
                        }

                        $auditDetails = json_encode(
                            ['beneficiary_ref' => $beneficiaryReference],
                            JSON_THROW_ON_ERROR
                        );

                        $auditStatement = $pdo->prepare(
                            'INSERT INTO audit_logs (actor_user_id, action, entity_type, entity_id, details)
                             VALUES (:actor_user_id, :action, :entity_type, :entity_id, :details)'
                        );
                        $auditStatement->execute([
                            'actor_user_id' => $user['id'],
                            'action' => 'enrollee.registered',
                            'entity_type' => 'enrollee',
                            'entity_id' => $enrolleeId,
                            'details' => $auditDetails,
                        ]);

                        $pdo->commit();
                        $storedPhotoFileName = null;
                        $_SESSION['enrollee_registration_success'] = true;
                        $_SESSION['enrollee_registration_reference'] = $beneficiaryReference;
                        header('Location: register.php', true, 303);
                        exit;
                    }
                } catch (InvalidBeneficiaryPhotoException $exception) {
                    if ($pdo instanceof PDO && $pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    if (!app_delete_beneficiary_photo($storedPhotoFileName)) {
                        error_log('Unable to remove an uncommitted beneficiary photograph.');
                    }
                    http_response_code(400);
                    $error = $exception->getMessage();
                } catch (PDOException | RuntimeException | JsonException) {
                    if ($pdo instanceof PDO && $pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    if (!app_delete_beneficiary_photo($storedPhotoFileName)) {
                        error_log('Unable to remove an uncommitted beneficiary photograph.');
                    }
                    http_response_code(500);
                    $error = 'Registration could not be completed. Please try again later.';
                }
            }
        }
    }
}

if ($method !== 'POST') {
    $registrationSucceeded = ($_SESSION['enrollee_registration_success'] ?? false) === true;
    $registrationReference = is_string($_SESSION['enrollee_registration_reference'] ?? null)
        ? $_SESSION['enrollee_registration_reference']
        : '';
    unset($_SESSION['enrollee_registration_success']);
    unset($_SESSION['enrollee_registration_reference']);
}

try {
    $pdo = $pdo ?? require __DIR__ . '/../../app/config/database.php';
    $facilityListStatement = $pdo->prepare(
        'SELECT id, facility_name, lga
         FROM healthcare_providers
         WHERE state = :state AND status = :status
         ORDER BY facility_name, lga, id'
    );
    $facilityListStatement->execute([
        'state' => app_hcp_state(),
        'status' => 'active',
    ]);
    $activeFacilities = $facilityListStatement->fetchAll();
} catch (PDOException | RuntimeException) {
    http_response_code(503);
    exit('Active healthcare facilities are temporarily unavailable. Please try again later.');
}

$csrfToken = app_csrf_token();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Register Enrollee | GOHEALTH EHIMS</title>
    <link rel="stylesheet" href="../assets/css/admin-dashboard.css">
    <style>
        .registration-card {
            max-width: 720px;
            padding: 26px;
            border: 1px solid #e7edf4;
            border-radius: 12px;
            background: #fff;
            box-shadow: 0 5px 18px #2b45610a;
        }
        .registration-card h2 {
            margin-bottom: 7px;
            color: var(--gohealth-navy);
            font-size: 17px;
        }
        .form-intro {
            margin-bottom: 23px;
            color: #8491a4;
            font-size: 12px;
            line-height: 1.6;
        }
        .registration-form {
            display: grid;
            gap: 18px;
        }
        .form-field {
            display: grid;
            gap: 7px;
        }
        .form-field label {
            color: #354c68;
            font-size: 12px;
            font-weight: 650;
        }
        .form-field input,
        .form-field select {
            width: 100%;
            min-height: 43px;
            padding: 10px 12px;
            border: 1px solid #ccd6e2;
            border-radius: 7px;
            background: #fff;
            color: #243b57;
            font: inherit;
            font-size: 13px;
        }
        .form-field input:focus,
        .form-field select:focus {
            border-color: var(--gohealth-teal-accent);
            outline: 3px solid rgb(32 163 148 / 14%);
        }
        .required-note {
            margin: -7px 0 0;
            color: #8491a4;
            font-size: 11px;
        }
        .form-actions {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 13px;
            margin-top: 3px;
        }
        .submit-button {
            min-height: 42px;
            padding: 0 17px;
            border: 0;
            border-radius: 7px;
            background: var(--gohealth-teal);
            color: #fff;
            cursor: pointer;
            font: inherit;
            font-size: 12px;
            font-weight: 650;
        }
        .submit-button:hover {
            background: var(--gohealth-teal-hover);
        }
        .back-link {
            color: var(--gohealth-teal);
            font-size: 12px;
            font-weight: 600;
            text-decoration: none;
        }
        .back-link:hover {
            text-decoration: underline;
        }
        .form-alert {
            max-width: 720px;
            margin-bottom: 17px;
            padding: 13px 15px;
            border: 1px solid;
            border-radius: 8px;
            font-size: 12px;
            line-height: 1.5;
        }
        .form-alert.error {
            border-color: #f1cccc;
            background: #fff4f4;
            color: #8b3434;
        }
        .form-alert.success {
            border-color: #cbe8d9;
            background: #effaf4;
            color: #246843;
        }
        @media (max-width: 620px) {
            .registration-card {
                padding: 19px;
            }
        }
    </style>
</head>
<body>
    <div class="dashboard-shell">
        <?php app_render_sidebar($user, 'register', '../', $csrfToken); ?>

        <main class="main-content">
            <header class="page-header">
                <div>
                    <p class="eyebrow">ENROLLEE MANAGEMENT</p>
                    <h1>Register Enrollee</h1>
                    <p class="welcome-message">
                        Enter the beneficiary's details and select an active healthcare facility.
                    </p>
                </div>
                <div class="role-badge">
                    <span class="status-dot" aria-hidden="true"></span>
                    <?= htmlspecialchars($user['role'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
                </div>
            </header>

            <?php if ($registrationSucceeded): ?>
                <p class="form-alert success" role="status">
                    Enrollee registered successfully<?= $registrationReference !== '' ? ': ' . htmlspecialchars($registrationReference, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : '.' ?>
                </p>
            <?php endif; ?>
            <?php if ($error !== ''): ?>
                <p class="form-alert error" role="alert">
                    <?= htmlspecialchars($error, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
                </p>
            <?php endif; ?>

            <section class="registration-card" aria-labelledby="form-heading">
                <h2 id="form-heading">Enrollee information</h2>
                <p class="form-intro">
                    The beneficiary reference number and record timestamps are generated automatically.
                    Photograph upload is not available in this stage.
                </p>

                <form class="registration-form" method="post" action="register.php" enctype="multipart/form-data">
                    <input type="hidden" name="csrf_token"
                           value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

                    <div class="form-field">
                        <label for="first_name">First name</label>
                        <input id="first_name" name="first_name" type="text" maxlength="100"
                               autocomplete="given-name" value="<?= htmlspecialchars($firstName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"
                               required>
                    </div>

                    <div class="form-field">
                        <label for="last_name">Last name</label>
                        <input id="last_name" name="last_name" type="text" maxlength="100"
                               autocomplete="family-name" value="<?= htmlspecialchars($lastName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"
                               required>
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
                        <select id="healthcare_provider_id" name="healthcare_provider_id" required <?= $activeFacilities === [] ? 'disabled' : '' ?>>
                            <option value="" <?= $healthcareProviderId === '' ? 'selected' : '' ?>>Select an active facility</option>
                            <?php foreach ($activeFacilities as $facility): ?>
                                <option value="<?= (int) $facility['id'] ?>" <?= $healthcareProviderId === (string) $facility['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($facility['facility_name'] . ' — ' . $facility['lga'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <?php if ($activeFacilities === []): ?>
                            <small role="status">No active healthcare facilities are available. Registration is currently unavailable.</small>
                        <?php endif; ?>
                    </div>

                    <div class="form-field">
                        <label for="status">Status</label>
                        <select id="status" name="status" required>
                            <option value="" <?= $status === '' ? 'selected' : '' ?>>Select a status</option>
                            <option value="active" <?= $status === 'active' ? 'selected' : '' ?>>Active</option>
                            <option value="inactive" <?= $status === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                        </select>
                    </div>

                    <div class="form-field">
                        <label for="photo">Passport photograph (optional)</label>
                        <input id="photo" name="photo" type="file"
                               accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp">
                        <small>JPEG, PNG, or WebP; maximum 5 MB. Images are stored privately.</small>
                    </div>

                    <p class="required-note">All displayed fields except the passport photograph are required.</p>

                    <div class="form-actions">
                        <button class="submit-button" type="submit" <?= $activeFacilities === [] ? 'disabled' : '' ?>>Register enrollee</button>
                        <a class="back-link" href="<?= htmlspecialchars($dashboardPath, ENT_QUOTES, 'UTF-8') ?>">Back to dashboard</a>
                    </div>
                </form>
            </section>

            <footer class="page-footer">
                <span>GOHEALTH EHIMS</span>
                <span>Administrator workspace</span>
            </footer>
        </main>
    </div>
</body>
</html>
