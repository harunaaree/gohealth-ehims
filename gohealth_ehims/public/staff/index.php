<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/includes/permissions.php';
require_once __DIR__ . '/../../app/includes/hcp.php';
require_once __DIR__ . '/../../app/includes/sidebar.php';
try {
    require_authentication();
    $user = app_current_user();
    $hasDashboardPermission = $user !== null && app_user_can('staff.dashboard');

    if (!$hasDashboardPermission) {
        http_response_code(403);
        exit('Access denied.');
    }

} catch (RuntimeException) {
    http_response_code(503);
    exit('Authentication is temporarily unavailable. Please try again later.');
}

$statistics = null;
$lgaChartError = false;
$lgaStatistics = [];
foreach (app_hcp_lgas() as $lgaName) {
    $lgaStatistics[$lgaName] = 0;
}

try {
    $pdo = require __DIR__ . '/../../app/config/database.php';
    $statisticsStatement = $pdo->query(
        "SELECT
            COUNT(*) AS total_enrollees,
            COUNT(CASE WHEN status = 'active' THEN 1 END) AS active_enrollees,
            COUNT(CASE WHEN status = 'inactive' THEN 1 END) AS inactive_enrollees
         FROM enrollees"
    );
    $statistics = $statisticsStatement->fetch();
    if (
        !is_array($statistics)
        || !isset(
            $statistics['total_enrollees'],
            $statistics['active_enrollees'],
            $statistics['inactive_enrollees']
        )
    ) {
        $statistics = null;
    }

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
    } catch (PDOException | RuntimeException) {
        $lgaChartError = true;
    }
} catch (PDOException | RuntimeException) {
    $statistics = null;
    $lgaChartError = true;
}

$maximumLgaCount = max($lgaStatistics);
$csrfToken = app_csrf_token();
$escape = static fn (mixed $value): string => htmlspecialchars(
    (string) $value,
    ENT_QUOTES | ENT_SUBSTITUTE,
    'UTF-8'
);
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Staff Dashboard | GOHEALTH EHIMS</title>
    <link rel="stylesheet" href="../assets/css/admin-dashboard.css">
</head>
<body>
    <div class="dashboard-shell">
        <?php app_render_sidebar($user, 'dashboard', '../', $csrfToken); ?>
        <main class="main-content">
            <header class="page-header">
                <div>
                    <p class="eyebrow">STAFF WORKSPACE</p>
                    <h1 id="staff-heading">Staff Dashboard</h1>
                    <p class="staff-welcome">
                        Welcome, <strong><?= $escape($user['username']) ?></strong>. You are signed in to GOHEALTH EHIMS.
                    </p>
                </div>
                <div class="role-badge">
                    <span class="status-dot" aria-hidden="true"></span>
                    <?= $escape($user['role']) ?>
                </div>
            </header>
            <section class="statistics-section" aria-labelledby="staff-statistics-heading">
                <div class="section-heading">
                    <div>
                        <h2 id="staff-statistics-heading">Enrollee statistics</h2>
                        <p>Current records in the system</p>
                    </div>
                </div>
                <?php if ($statistics === null): ?>
                    <p class="error-message" role="alert">Statistics are temporarily unavailable. Please try again later.</p>
                <?php else: ?>
                    <div class="statistics-grid">
                        <article class="stat-card total-card">
                            <div class="stat-card-top"><span class="stat-icon total-icon" aria-hidden="true">T</span><span class="stat-caption">ALL RECORDS</span></div>
                            <p class="stat-value"><?= number_format((int) $statistics['total_enrollees']) ?></p>
                            <h3>Total Enrollees</h3>
                        </article>
                        <article class="stat-card active-card">
                            <div class="stat-card-top"><span class="stat-icon active-icon" aria-hidden="true">A</span><span class="stat-caption">CURRENT STATUS</span></div>
                            <p class="stat-value"><?= number_format((int) $statistics['active_enrollees']) ?></p>
                            <h3>Active Enrollees</h3>
                        </article>
                        <article class="stat-card inactive-card">
                            <div class="stat-card-top"><span class="stat-icon inactive-icon" aria-hidden="true">I</span><span class="stat-caption">CURRENT STATUS</span></div>
                            <p class="stat-value"><?= number_format((int) $statistics['inactive_enrollees']) ?></p>
                            <h3>Inactive Enrollees</h3>
                        </article>
                    </div>
                <?php endif; ?>
            </section>
            <section class="record-panel lga-chart-panel" aria-labelledby="staff-lga-chart-heading">
                <div class="record-panel-heading">
                    <div>
                        <h2 id="staff-lga-chart-heading">Beneficiaries by LGA</h2>
                        <p>Beneficiary counts by residential local government area</p>
                    </div>
                </div>
                <?php if ($lgaChartError): ?>
                    <p class="error-message" role="alert">LGA statistics are temporarily unavailable. Please try again later.</p>
                <?php else: ?>
                    <div class="lga-chart" role="list" aria-label="Beneficiaries by residential LGA">
                        <?php foreach ($lgaStatistics as $lgaName => $beneficiaryCount): ?>
                            <?php
                            $barWidth = $maximumLgaCount > 0
                                ? round(($beneficiaryCount / $maximumLgaCount) * 100, 2)
                                : 0;
                            ?>
                            <div class="lga-chart-row" role="listitem">
                                <span class="lga-chart-label"><?= $escape($lgaName) ?></span>
                                <span class="lga-chart-track" aria-hidden="true">
                                    <span class="lga-chart-bar" style="width: <?= $barWidth ?>%"></span>
                                </span>
                                <span class="lga-chart-count"><?= number_format($beneficiaryCount) ?></span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>
            <footer class="page-footer"><span>GOHEALTH EHIMS</span><span>Staff workspace</span></footer>
        </main>
    </div>
</body>
</html>
