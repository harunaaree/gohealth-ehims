<?php
declare(strict_types=1);

require_once __DIR__ . '/permissions.php';

function app_render_sidebar(
    array $user,
    string $activePage,
    string $basePath,
    string $csrfToken
): void {
    $escape = static fn (mixed $value): string => htmlspecialchars(
        (string) $value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
    $dashboardPath = $user['role'] === 'Administrator'
        ? $basePath . 'index.php'
        : $basePath . 'staff/index.php';
    try {
        $permissions = [];
        foreach ([
            'staff.dashboard',
            'enrollees.view',
            'enrollees.register',
            'reports.view',
            'hcp.manage',
            'users.manage',
            'audit_logs.view',
        ] as $permission) {
            $permissions[$permission] = app_user_can($permission);
        }
    } catch (RuntimeException) {
        http_response_code(503);
        exit('Authentication is temporarily unavailable. Please try again later.');
    }

    $workspaceLinks = [
        [
            'permission' => 'staff.dashboard',
            'page' => 'dashboard',
            'href' => $dashboardPath,
            'icon' => 'D',
            'label' => 'Dashboard',
        ],
        [
            'permission' => 'enrollees.view',
            'page' => 'enrollees',
            'href' => $basePath . 'enrollees/index.php',
            'icon' => 'E',
            'label' => 'Manage Enrollees',
        ],
        [
            'permission' => 'enrollees.register',
            'page' => 'register',
            'href' => $basePath . 'enrollees/register.php',
            'icon' => '+',
            'label' => 'Register Enrollee',
        ],
        [
            'permission' => 'reports.view',
            'page' => 'reports',
            'href' => $basePath . 'reports/index.php',
            'icon' => 'R',
            'label' => 'Reports',
        ],
    ];
    $administrationLinks = [
        [
            'permission' => 'hcp.manage',
            'page' => 'hcp',
            'href' => $basePath . 'hcp/index.php',
            'icon' => 'H',
            'label' => 'Healthcare Providers',
        ],
        [
            'permission' => 'users.manage',
            'page' => 'users',
            'href' => $basePath . 'users/index.php',
            'icon' => 'U',
            'label' => 'User Management',
        ],
        [
            'permission' => 'audit_logs.view',
            'page' => 'audit',
            'href' => $basePath . 'audit_logs/index.php',
            'icon' => 'A',
            'label' => 'Audit Logs',
        ],
    ];
    ?>
    <aside class="sidebar" aria-label="Dashboard sidebar">
        <a class="brand" href="<?= $escape($dashboardPath) ?>" aria-label="GOHEALTH EHIMS dashboard">
            <img class="brand-mark" src="<?= $escape($basePath . 'assets/images/gohealth-logo.png') ?>" alt="">
            <span><strong>GOHEALTH</strong><small>EHIMS</small></span>
        </a>
        <nav class="navigation" aria-label="Main navigation">
            <?php
            $visibleWorkspaceLinks = array_filter(
                $workspaceLinks,
                static fn (array $link): bool => $permissions[$link['permission']]
            );
            ?>
            <?php if ($visibleWorkspaceLinks !== []): ?>
                <p class="navigation-heading">WORKSPACE</p>
                <?php foreach ($visibleWorkspaceLinks as $link): ?>
                    <?php $isCurrent = $activePage === $link['page']; ?>
                    <a class="navigation-link<?= $isCurrent ? ' is-current' : '' ?>"
                       href="<?= $escape($link['href']) ?>"<?= $isCurrent ? ' aria-current="page"' : '' ?>>
                        <span class="nav-icon" aria-hidden="true"><?= $escape($link['icon']) ?></span>
                        <span><?= $escape($link['label']) ?></span>
                    </a>
                <?php endforeach; ?>
            <?php endif; ?>
            <?php
            $visibleAdministrationLinks = array_filter(
                $administrationLinks,
                static fn (array $link): bool => $permissions[$link['permission']]
            );
            ?>
            <?php if ($visibleAdministrationLinks !== []): ?>
                <p class="navigation-heading secondary-heading">ADMINISTRATION</p>
                <?php foreach ($visibleAdministrationLinks as $link): ?>
                    <?php $isCurrent = $activePage === $link['page']; ?>
                    <a class="navigation-link<?= $isCurrent ? ' is-current' : '' ?>"
                       href="<?= $escape($link['href']) ?>"<?= $isCurrent ? ' aria-current="page"' : '' ?>>
                        <span class="nav-icon" aria-hidden="true"><?= $escape($link['icon']) ?></span>
                        <span><?= $escape($link['label']) ?></span>
                    </a>
                <?php endforeach; ?>
            <?php endif; ?>
        </nav>
        <div class="sidebar-footer">
            <div class="user-avatar" aria-hidden="true"><?= $escape(strtoupper(substr($user['username'], 0, 1))) ?></div>
            <div class="user-summary">
                <strong><?= $escape($user['username']) ?></strong>
                <span><?= $escape($user['role']) ?></span>
            </div>
            <form method="post" action="<?= $escape($basePath . 'logout.php') ?>">
                <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                <button class="logout-button" type="submit" aria-label="Log out">L</button>
            </form>
        </div>
    </aside>
    <?php
}
