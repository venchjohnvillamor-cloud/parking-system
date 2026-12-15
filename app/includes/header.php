<?php

declare(strict_types=1);

$pageTitle = isset($pageTitle) && is_string($pageTitle) ? $pageTitle : 'ParkEase';
$loggedInUser = current_user();
$dashboardHref = 'index.php';
$useAdminLayout = isset($adminLayout)
    && $adminLayout === true
    && ($loggedInUser['role'] ?? '') === 'admin';
$adminSection = isset($adminSection) && is_string($adminSection) ? $adminSection : '';
$useAppShell = $loggedInUser !== null
    && in_array($loggedInUser['role'] ?? null, ['admin', 'attendant', 'customer'], true);
$currentPage = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
$isAuthPage = in_array($currentPage, ['login.php', 'register.php'], true);
$sidebarGroups = [];
if (
    $loggedInUser !== null
    && in_array($loggedInUser['role'] ?? null, ['admin', 'attendant', 'customer'], true)
) {
    $dashboardHref = dashboard_path((string) $loggedInUser['role']);
    if ($loggedInUser['role'] === 'admin') {
        $sidebarGroups = [
            [
                'label' => 'Overview',
                'items' => [
                    ['label' => 'Dashboard', 'href' => 'admin.php', 'icon' => 'speedometer2', 'pages' => ['admin.php']],
                ],
            ],
            [
                'label' => 'Parking setup',
                'items' => [
                    ['label' => 'Locations', 'href' => 'admin_locations.php', 'icon' => 'geo-alt', 'pages' => ['admin_locations.php', 'admin_location_form.php']],
                    ['label' => 'Parking slots', 'href' => 'admin_slots.php', 'icon' => 'grid-3x3-gap', 'pages' => ['admin_slots.php']],
                    ['label' => 'Rates', 'href' => 'admin_rates.php', 'icon' => 'currency-dollar', 'pages' => ['admin_rates.php']],
                ],
            ],
            [
                'label' => 'Operations',
                'items' => [
                    ['label' => 'QR scanner', 'href' => 'qr_scanner.php', 'icon' => 'qr-code-scan', 'pages' => ['qr_scanner.php']],
                    ['label' => 'Reservations', 'href' => 'admin_reservations.php', 'icon' => 'calendar-check', 'pages' => ['admin_reservations.php']],
                    ['label' => 'Parking sessions', 'href' => 'parking_sessions.php', 'icon' => 'clock-history', 'pages' => ['parking_sessions.php']],
                    ['label' => 'Payments', 'href' => 'payments.php', 'icon' => 'credit-card', 'pages' => ['payments.php', 'payment_receipt.php']],
                    ['label' => 'Vehicles', 'href' => 'admin_vehicles.php', 'icon' => 'car-front', 'pages' => ['admin_vehicles.php']],
                ],
            ],
            [
                'label' => 'Insights',
                'items' => [
                    ['label' => 'Analytics', 'href' => 'analytics.php', 'icon' => 'bar-chart-line', 'pages' => ['analytics.php']],
                ],
            ],
            [
                'label' => 'Administration',
                'items' => [
                    ['label' => 'User management', 'href' => 'admin_staff.php', 'icon' => 'people', 'pages' => ['admin_staff.php']],
                    ['label' => 'Settings', 'href' => 'admin_settings.php', 'icon' => 'gear', 'pages' => ['admin_settings.php']],
                ],
            ],
        ];
    } elseif ($loggedInUser['role'] === 'attendant') {
        $sidebarGroups = [
            [
                'label' => 'Overview',
                'items' => [
                    ['label' => 'Dashboard', 'href' => 'attendant.php', 'icon' => 'speedometer2', 'pages' => ['attendant.php']],
                ],
            ],
            [
                'label' => 'Operations',
                'items' => [
                    ['label' => 'QR scanner', 'href' => 'qr_scanner.php', 'icon' => 'qr-code-scan', 'pages' => ['qr_scanner.php']],
                    ['label' => 'Parking sessions', 'href' => 'parking_sessions.php', 'icon' => 'clock-history', 'pages' => ['parking_sessions.php']],
                    ['label' => 'Reservations', 'href' => 'admin_reservations.php', 'icon' => 'calendar-check', 'pages' => ['admin_reservations.php']],
                    ['label' => 'Payments', 'href' => 'payments.php', 'icon' => 'credit-card', 'pages' => ['payments.php', 'payment_receipt.php']],
                ],
            ],
        ];
    } elseif ($loggedInUser['role'] === 'customer') {
        $sidebarGroups = [
            [
                'label' => 'Overview',
                'items' => [
                    ['label' => 'Dashboard', 'href' => 'customer.php', 'icon' => 'speedometer2', 'pages' => ['customer.php']],
                ],
            ],
            [
                'label' => 'Operations',
                'items' => [
                    ['label' => 'Reservations', 'href' => 'reservations.php', 'icon' => 'calendar-check', 'pages' => ['reservations.php']],
                    ['label' => 'My bookings', 'href' => 'my_bookings.php', 'icon' => 'ticket-perforated', 'pages' => ['my_bookings.php', 'book.php']],
                    ['label' => 'My vehicles', 'href' => 'vehicles.php', 'icon' => 'car-front', 'pages' => ['vehicles.php', 'vehicle_qr.php']],
                    ['label' => 'Payments', 'href' => 'payments.php', 'icon' => 'credit-card', 'pages' => ['payments.php', 'payment_receipt.php']],
                    ['label' => 'Profile', 'href' => 'profile.php', 'icon' => 'person', 'pages' => ['profile.php']],
                ],
            ],
        ];
    }
}
$avatarInitial = $useAppShell
    ? mb_strtoupper(mb_substr(trim((string) $loggedInUser['name']), 0, 1, 'UTF-8'), 'UTF-8')
    : '';
$customerNavigationBadges = [
    'upcoming_reservations' => 0,
    'has_active_session' => false,
];
if ($useAppShell && $loggedInUser['role'] === 'customer') {
    require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'customer_portal.php';
    $customerNavigationBadges = customer_navigation_badges($pdo, (int) $loggedInUser['user_id']);
}
$customerMainItems = [
    ['key' => 'home', 'label' => 'Home', 'href' => 'customer.php', 'icon' => 'house'],
    ['key' => 'reserve', 'label' => 'Reserve a slot', 'href' => 'reservations.php#reservation-form', 'icon' => 'geo-alt'],
    ['key' => 'reservations', 'label' => 'My reservations', 'href' => 'reservations.php#my-reservations', 'icon' => 'calendar-check'],
    ['key' => 'current-parking', 'label' => 'Current parking', 'href' => 'customer.php#current-session-heading', 'icon' => 'car-front'],
];
$customerAccountItems = [
    ['key' => 'vehicles', 'label' => 'My vehicles', 'href' => 'vehicles.php', 'icon' => 'car-front-fill'],
    ['key' => 'history', 'label' => 'Parking history', 'href' => 'customer.php#parking-history-heading', 'icon' => 'clock-history'],
    ['key' => 'payments', 'label' => 'Payments and receipts', 'href' => 'payments.php', 'icon' => 'receipt'],
    ['key' => 'account', 'label' => 'Profile and password', 'href' => 'profile.php', 'icon' => 'person'],
];
$activeCustomerNavKey = '';
if ($currentPage === 'customer.php') {
    $activeCustomerNavKey = 'home';
} elseif ($currentPage === 'reservations.php') {
    $activeCustomerNavKey = 'reservations';
} elseif (in_array($currentPage, ['vehicles.php', 'vehicle_qr.php'], true)) {
    $activeCustomerNavKey = 'vehicles';
} elseif (in_array($currentPage, ['payments.php', 'payment_receipt.php'], true)) {
    $activeCustomerNavKey = 'payments';
} elseif (in_array($currentPage, ['profile.php', 'change_password.php'], true)) {
    $activeCustomerNavKey = 'account';
}
$customerTabItems = [
    ['key' => 'home', 'label' => 'Home', 'href' => 'customer.php', 'icon' => 'house'],
    ['key' => 'reserve', 'label' => 'Reserve', 'href' => 'reservations.php#reservation-form', 'icon' => 'geo-alt'],
    ['key' => 'reservations', 'label' => 'Reservations', 'href' => 'reservations.php#my-reservations', 'icon' => 'calendar-check'],
    ['key' => 'vehicles', 'label' => 'Vehicles', 'href' => 'vehicles.php', 'icon' => 'car-front-fill'],
    ['key' => 'account', 'label' => 'Account', 'href' => 'profile.php', 'icon' => 'person'],
];
$activeCustomerTabKey = in_array($activeCustomerNavKey, ['home', 'reserve', 'reservations', 'vehicles', 'account'], true)
    ? $activeCustomerNavKey
    : '';
?>
<!doctype html>
<html lang="en">
<head>
    <?php if ($useAppShell && $loggedInUser['role'] === 'customer'): ?>
    <script>
    try {
        if (window.localStorage.getItem('parkwise-customer-sidebar') === 'collapsed') {
            document.documentElement.classList.add('customer-sidebar-collapsed');
        }
    } catch (error) {
    }
    </script>
    <?php endif; ?>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#F5F6FA">
    <title><?= h($pageTitle) ?> · ParkEase</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-sRIl4kxILFvY47J16cr9ZwB07vP4J8+LH7qKQnuqkuIAvNWLzeN8tE5YBujZqJLB" crossorigin="anonymous">
    <link rel="stylesheet" href="<?= h(app_url('assets/css/app.css')) ?>">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="<?= h(app_url('assets/css/parkwise.css')) ?>">
    <?php if ($isAuthPage): ?><link rel="stylesheet" href="<?= h(app_url('assets/css/auth.css')) ?>"><?php endif; ?>
</head>
<body<?= $useAppShell ? ($loggedInUser['role'] === 'customer' ? ' class="customer-app-body"' : ' class="admin-page app-shell-body"') : ($isAuthPage ? ' class="auth-app-body"' : '') ?>>
<?php if ($useAppShell && $loggedInUser['role'] === 'customer'): ?>
<div class="customer-app-shell">
    <button class="customer-drawer-backdrop" type="button" aria-label="Close customer navigation" data-customer-drawer-backdrop hidden></button>
    <aside class="customer-sidebar" id="customer-sidebar" aria-label="Customer navigation">
        <div class="customer-sidebar-header">
            <a class="brand customer-brand" href="<?= h($dashboardHref) ?>" aria-label="ParkEase home">
                <span class="brand-mark" aria-hidden="true">P</span>
                <span>ParkEase<span class="brand-period">.</span></span>
            </a>
            <button class="customer-sidebar-collapse" type="button" aria-controls="customer-sidebar" aria-expanded="true" aria-label="Collapse sidebar" title="Collapse sidebar" data-customer-sidebar-collapse>
                <i class="bi bi-chevron-bar-left" aria-hidden="true"></i>
            </button>
            <button class="customer-sidebar-close" type="button" aria-label="Close navigation" data-customer-sidebar-close>
                <i class="bi bi-x-lg" aria-hidden="true"></i>
            </button>
        </div>
        <nav class="customer-sidebar-nav" aria-label="Customer navigation">
            <div class="customer-nav-group">
                <h2 class="customer-nav-heading">Main</h2>
                <?php foreach ($customerMainItems as $item): ?>
                    <?php
                    $isActive = $activeCustomerNavKey === $item['key'];
                    $itemAriaLabel = $item['label'];
                    if ($item['key'] === 'reservations' && $customerNavigationBadges['upcoming_reservations'] > 0) {
                        $itemAriaLabel .= ', ' . $customerNavigationBadges['upcoming_reservations'] . ' upcoming';
                    }
                    if ($item['key'] === 'current-parking' && $customerNavigationBadges['has_active_session']) {
                        $itemAriaLabel .= ', Active';
                    }
                    ?>
                    <a class="customer-nav-item<?= $isActive ? ' is-active' : '' ?>"
                        href="<?= h($item['href']) ?>" title="<?= h($item['label']) ?>"
                        aria-label="<?= h($itemAriaLabel) ?>"
                        data-customer-nav-key="<?= h($item['key']) ?>"
                        <?= $isActive ? 'aria-current="page"' : '' ?>>
                        <i class="bi bi-<?= h($item['icon']) ?>" aria-hidden="true"></i>
                        <span class="customer-nav-label"><?= h($item['label']) ?></span>
                        <?php if ($item['key'] === 'reservations' && $customerNavigationBadges['upcoming_reservations'] > 0): ?>
                            <span class="customer-nav-badge" aria-hidden="true"><?= (int) $customerNavigationBadges['upcoming_reservations'] ?></span>
                        <?php endif; ?>
                        <?php if ($item['key'] === 'current-parking' && $customerNavigationBadges['has_active_session']): ?>
                            <span class="customer-active-session-indicator" aria-hidden="true"><i></i><span>Active</span></span>
                        <?php endif; ?>
                        <span class="customer-nav-tooltip" aria-hidden="true"><?= h($item['label']) ?></span>
                    </a>
                <?php endforeach; ?>
            </div>
            <div class="customer-nav-group">
                <h2 class="customer-nav-heading">Account</h2>
                <?php foreach ($customerAccountItems as $item): ?>
                    <?php $isActive = $activeCustomerNavKey === $item['key']; ?>
                    <a class="customer-nav-item<?= $isActive ? ' is-active' : '' ?>"
                        href="<?= h($item['href']) ?>" title="<?= h($item['label']) ?>"
                        aria-label="<?= h($item['label']) ?>"
                        data-customer-nav-key="<?= h($item['key']) ?>"
                        <?= $isActive ? 'aria-current="page"' : '' ?>>
                        <i class="bi bi-<?= h($item['icon']) ?>" aria-hidden="true"></i>
                        <span class="customer-nav-label"><?= h($item['label']) ?></span>
                        <span class="customer-nav-tooltip" aria-hidden="true"><?= h($item['label']) ?></span>
                    </a>
                <?php endforeach; ?>
            </div>
        </nav>
        <div class="customer-sidebar-account">
            <span class="admin-user-avatar customer-sidebar-avatar" aria-hidden="true"><?= h($avatarInitial) ?></span>
            <span class="customer-sidebar-user-details">
                <strong><?= h((string) $loggedInUser['name']) ?></strong>
                <small><?= h((string) $loggedInUser['email']) ?></small>
            </span>
            <form method="post" action="logout.php">
                <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                <button class="customer-sidebar-logout" type="submit" aria-label="Log out" title="Log out">
                    <i class="bi bi-box-arrow-right" aria-hidden="true"></i>
                    <span class="customer-nav-label">Log out</span>
                </button>
            </form>
        </div>
    </aside>
    <div class="customer-main-column">
        <header class="customer-topbar">
            <div class="customer-topbar-start">
                <button class="customer-menu-toggle" type="button" aria-controls="customer-sidebar" aria-expanded="false" aria-label="Open customer navigation" data-customer-menu-toggle>
                    <i class="bi bi-list" aria-hidden="true"></i>
                </button>
                <a class="brand customer-brand customer-topbar-brand" href="<?= h($dashboardHref) ?>" aria-label="ParkEase home">
                    <span class="brand-mark" aria-hidden="true">P</span>
                    <span>ParkEase<span class="brand-period">.</span></span>
                </a>
            </div>
            <details class="customer-user-menu">
                <summary>
                    <span class="admin-user-avatar" aria-hidden="true"><?= h($avatarInitial) ?></span>
                    <span class="customer-user-name"><?= h((string) $loggedInUser['name']) ?></span>
                    <i class="bi bi-chevron-down" aria-hidden="true"></i>
                </summary>
                <div class="customer-user-dropdown">
                    <a href="profile.php"><i class="bi bi-person" aria-hidden="true"></i> Account settings</a>
                    <form method="post" action="logout.php">
                        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                        <button type="submit"><i class="bi bi-box-arrow-right" aria-hidden="true"></i> Log out</button>
                    </form>
                </div>
            </details>
        </header>
        <div class="customer-app-content">
<?php elseif ($useAppShell): ?>
<div class="admin-layout">
    <button class="admin-sidebar-backdrop" type="button" aria-label="Close navigation" hidden></button>
    <aside class="admin-sidebar" id="admin-sidebar" aria-label="Main navigation">
        <a class="brand admin-brand" href="<?= h($dashboardHref) ?>" aria-label="ParkEase dashboard">
            <span class="brand-mark" aria-hidden="true">P</span>
            <span>ParkEase<span class="brand-period">.</span></span>
        </a>
        <nav class="admin-navigation">
            <?php foreach ($sidebarGroups as $group): ?>
                <section class="admin-nav-group" aria-label="<?= h((string) $group['label']) ?>">
                    <h2 class="admin-nav-group-title"><?= h((string) $group['label']) ?></h2>
                    <?php foreach ($group['items'] as $item): ?>
                        <?php $isActive = in_array($currentPage, $item['pages'], true); ?>
                        <a class="admin-nav-item<?= $isActive ? ' is-active' : '' ?>" href="<?= h((string) $item['href']) ?>"<?= $isActive ? ' aria-current="page"' : '' ?>>
                            <i class="bi bi-<?= h((string) $item['icon']) ?>" aria-hidden="true"></i>
                            <span><?= h((string) $item['label']) ?></span>
                        </a>
                    <?php endforeach; ?>
                </section>
            <?php endforeach; ?>
        </nav>
        <div class="admin-sidebar-footer"><span>ParkEase <span aria-hidden="true">·</span> Parking workspace</span></div>
    </aside>
    <div class="admin-content">
        <header class="admin-topbar">
            <button class="admin-menu-toggle" type="button" aria-controls="admin-sidebar" aria-expanded="false">
                <span class="visually-hidden" id="admin-menu-toggle-label">Open navigation menu</span>
                <i class="bi bi-list" aria-hidden="true"></i>
            </button>
            <div class="admin-topbar-title">
                <nav class="admin-breadcrumb" aria-label="Breadcrumb">
                    <a href="<?= h($dashboardHref) ?>">Workspace</a>
                    <i class="bi bi-chevron-right" aria-hidden="true"></i>
                    <span aria-current="page"><?= h($pageTitle) ?></span>
                </nav>
            </div>
            <div class="admin-user-menu">
                <span class="admin-user-avatar" aria-hidden="true"><?= h($avatarInitial) ?></span>
                <span class="admin-user-details">
                    <strong><?= h((string) $loggedInUser['name']) ?></strong>
                    <small><?= h(ucfirst((string) $loggedInUser['role'])) ?></small>
                </span>
                <form method="post" action="logout.php">
                    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                    <button class="pw-icon-button admin-user-logout" type="submit" aria-label="Log out" title="Log out">
                        <i class="bi bi-box-arrow-right" aria-hidden="true"></i>
                    </button>
                </form>
            </div>
        </header>
        <div class="admin-main">
<?php elseif (!$isAuthPage): ?>
<header class="site-header">
    <a class="brand" href="<?= h($dashboardHref) ?>" aria-label="ParkEase home">
        <span class="brand-mark" aria-hidden="true">P</span>
        <span>ParkEase<span class="brand-period">.</span></span>
    </a>
    <nav class="site-nav" aria-label="Main navigation">
        <?php if ($loggedInUser !== null): ?>
            <?php if (($loggedInUser['role'] ?? '') === 'customer'): ?>
                <a class="nav-link" href="reservations.php">Reservations</a>
                <a class="nav-link" href="vehicles.php">My vehicles</a>
                <a class="nav-link" href="payments.php">Payments</a>
                <a class="nav-link" href="profile.php">Profile</a>
            <?php elseif (($loggedInUser['role'] ?? '') === 'admin'): ?>
                <a class="nav-link" href="admin_staff.php">Attendants</a>
            <?php elseif (($loggedInUser['role'] ?? '') === 'attendant'): ?>
                <a class="nav-link" href="qr_scanner.php">QR Scanner</a>
                <a class="nav-link" href="parking_sessions.php">Sessions</a>
                <a class="nav-link" href="payments.php">Payments</a>
                <a class="nav-link" href="admin_reservations.php">Reservations</a>
            <?php endif; ?>
            <span class="nav-greeting">Hi, <?= h((string) $loggedInUser['name']) ?></span>
            <form method="post" action="logout.php" class="nav-form">
                <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                <button class="nav-link" type="submit">Log out</button>
            </form>
        <?php else: ?>
            <a class="nav-link" href="login.php">Log in</a>
            <a class="button button-small button-primary" href="register.php">Create account</a>
        <?php endif; ?>
    </nav>
</header>
<?php endif; ?>
