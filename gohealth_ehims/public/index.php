<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/includes/auth.php';
require_once __DIR__ . '/../app/includes/hcp.php';
require_once __DIR__ . '/../app/includes/sidebar.php';
require_authentication();
$user = app_current_user();

if ($user === null || $user['role'] !== 'Administrator') {
    http_response_code(403);
    exit('Access denied.');
}

$databaseError = false;
$lgaChartError = false;
$lgaStatistics = [];
$pdo = null;
foreach (app_hcp_lgas() as $lgaName) {
    $lgaStatistics[$lgaName] = 0;
}

try {
    $pdo = require __DIR__ . '/../app/config/database.php';
    $statement = $pdo->prepare(
        'SELECT
            COUNT(*) AS total_enrollees,
            COALESCE(SUM(CASE WHEN status = :active_status THEN 1 ELSE 0 END), 0) AS active_enrollees,
            COALESCE(SUM(CASE WHEN status = :inactive_status THEN 1 ELSE 0 END), 0) AS inactive_enrollees
         FROM enrollees'
    );
    $statement->execute([
        'active_status' => 'active',
        'inactive_status' => 'inactive',
    ]);
    $statistics = $statement->fetch();

    try {
        $lgaStatement = $pdo->prepare(
            'SELECT residential_lga, COUNT(*) AS beneficiary_count
             FROM enrollees
             WHERE residential_lga IS NOT NULL
             GROUP BY residential_lga'
        );
        $lgaStatement->execute();
        foreach ($lgaStatement->fetchAll() as $lgaRow) {
            $lgaName = $lgaRow['residential_lga'];
            if (is_string($lgaName) && array_key_exists($lgaName, $lgaStatistics)) {
                $lgaStatistics[$lgaName] = (int) $lgaRow['beneficiary_count'];
            }
        }
    } catch (RuntimeException) {
        $lgaChartError = true;
    }
} catch (RuntimeException) {
    http_response_code(500);
    $databaseError = true;
    $lgaChartError = true;
    $statistics = null;
}

$maximumLgaCount = $lgaStatistics === [] ? 0 : max($lgaStatistics);
$csrfToken = app_csrf_token();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Administrator Dashboard | GOHEALTH EHIMS</title>
    <link rel="stylesheet" href="assets/css/admin-dashboard.css">
</head>
<body>
    <div class="dashboard-shell">
        <?php app_render_sidebar($user, 'dashboard', '', $csrfToken); ?>

        <main class="main-content">
            <header class="page-header">
                <div>
                    <p class="eyebrow">OVERVIEW</p>
                    <h1>Administrator Dashboard</h1>
                    <p class="welcome-message">
                        Welcome back, <?= htmlspecialchars($user['username'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>.
                        Here is your enrollee overview.
                    </p>
                </div>
                <div class="role-badge">
                    <span class="status-dot" aria-hidden="true"></span>
                    <?= htmlspecialchars($user['role'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
                </div>
            </header>

            <section class="dashboard-note statistics-section" aria-labelledby="workspace-heading">
                <div class="note-icon" aria-hidden="true">i</div>
                <div>
                    <h2 id="workspace-heading">Your Workspace</h2>
                    <p>Manage beneficiaries, healthcare facilities, user accounts, reports, and system activities from one central workspace.</p>
                </div>
            </section>

            <section class="statistics-section" aria-labelledby="statistics-heading">
                <div class="section-heading">
                    <div>
                        <h2 id="statistics-heading">Enrollee statistics</h2>
                        <p>Current enrollee records in the system</p>
                    </div>
                </div>

                <?php if ($databaseError): ?>
                    <p class="error-message" role="alert">
                        Enrollee statistics are temporarily unavailable. Please try again later.
                    </p>
                <?php else: ?>
                    <div class="statistics-grid">
                        <article class="stat-card total-card">
                            <div class="stat-card-top">
                                <span class="stat-icon total-icon" aria-hidden="true">T</span>
                                <span class="stat-caption">ALL RECORDS</span>
                            </div>
                            <p class="stat-value"><?= number_format((int) $statistics['total_enrollees']) ?></p>
                            <h3>Total enrollees</h3>
                        </article>
                        <article class="stat-card active-card">
                            <div class="stat-card-top">
                                <span class="stat-icon active-icon" aria-hidden="true">A</span>
                                <span class="stat-caption">CURRENT STATUS</span>
                            </div>
                            <p class="stat-value"><?= number_format((int) $statistics['active_enrollees']) ?></p>
                            <h3>Active enrollees</h3>
                        </article>
                        <article class="stat-card inactive-card">
                            <div class="stat-card-top">
                                <span class="stat-icon inactive-icon" aria-hidden="true">I</span>
                                <span class="stat-caption">CURRENT STATUS</span>
                            </div>
                            <p class="stat-value"><?= number_format((int) $statistics['inactive_enrollees']) ?></p>
                            <h3>Inactive enrollees</h3>
                        </article>
                    </div>
                <?php endif; ?>
            </section>

            <section class="record-panel lga-chart-panel" aria-labelledby="lga-chart-heading">
                <div class="record-panel-heading">
                    <div>
                        <h2 id="lga-chart-heading">Beneficiaries by LGA</h2>
                        <p>Beneficiary counts by residential local government area</p>
                    </div>
                </div>
                <?php if ($lgaChartError): ?>
                    <p class="error-message" role="alert">
                        LGA statistics are temporarily unavailable. Please try again later.
                    </p>
                <?php else: ?>
                    <div class="lga-chart" role="list" aria-label="Beneficiaries by residential LGA">
                        <?php foreach ($lgaStatistics as $lgaName => $beneficiaryCount): ?>
                            <?php
                            $barWidth = $maximumLgaCount > 0
                                ? round(($beneficiaryCount / $maximumLgaCount) * 100, 2)
                                : 0;
                            ?>
                            <div class="lga-chart-row" role="listitem">
                                <span class="lga-chart-label"><?= htmlspecialchars($lgaName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span>
                                <span class="lga-chart-track" aria-hidden="true">
                                    <span class="lga-chart-bar" style="width: <?= $barWidth ?>%"></span>
                                </span>
                                <span class="lga-chart-count"><?= number_format($beneficiaryCount) ?></span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>

            <footer class="page-footer">
                <span>GOHEALTH EHIMS</span>
                <span>Administrator workspace</span>
            </footer>
        </main>
    </div>
</body>
</html>
