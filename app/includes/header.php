<?php

declare(strict_types=1);

$pageTitle = isset($pageTitle) && is_string($pageTitle) ? $pageTitle : 'Parkwise';
$loggedInUser = current_user();
$dashboardHref = 'index.php';
$useAdminLayout = isset($adminLayout)
    && $adminLayout === true
    && ($loggedInUser['role'] ?? '') === 'admin';
$adminSection = isset($adminSection) && is_string($adminSection) ? $adminSection : '';
if (
    $loggedInUser !== null
    && in_array($loggedInUser['role'] ?? null, ['admin', 'attendant', 'customer'], true)
) {
    $dashboardHref = dashboard_path((string) $loggedInUser['role']);
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#f6f7f4">
    <title><?= h($pageTitle) ?> · Parkwise</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-sRIl4kxILFvY47J16cr9ZwB07vP4J8+LH7qKQnuqkuIAvNWLzeN8tE5YBujZqJLB" crossorigin="anonymous">
    <link rel="stylesheet" href="assets/css/app.css">
    <?php if (!empty($includeLeaflet)): ?><link rel="stylesheet" href="assets/leaflet/leaflet.css"><?php endif; ?>
</head>
<body<?= $useAdminLayout ? ' class="admin-page"' : '' ?>>
<?php if ($useAdminLayout): ?>
<div class="admin-layout">
    <button class="admin-sidebar-backdrop" type="button" aria-label="Close navigation" hidden></button>
    <aside class="admin-sidebar" id="admin-sidebar" aria-label="Admin navigation">
        <a class="brand admin-brand" href="admin.php" aria-label="PARKWISE dashboard">
            <span class="brand-mark" aria-hidden="true">P</span>
            <span>parkwise<span class="brand-period">.</span></span>
        </a>
        <p class="admin-sidebar-label">Workspace</p>
        <nav class="admin-navigation">
            <a class="admin-nav-item<?= $adminSection === 'dashboard' ? ' is-active' : '' ?>" href="admin.php"<?= $adminSection === 'dashboard' ? ' aria-current="page"' : '' ?>>Dashboard</a>
            <a class="admin-nav-item<?= $adminSection === 'locations' ? ' is-active' : '' ?>" href="admin_locations.php"<?= $adminSection === 'locations' ? ' aria-current="page"' : '' ?>>Parking Locations</a>
            <a class="admin-nav-item<?= $adminSection === 'slots' ? ' is-active' : '' ?>" href="admin_slots.php"<?= $adminSection === 'slots' ? ' aria-current="page"' : '' ?>>Parking Slots</a>
            <span class="admin-nav-item is-disabled" aria-disabled="true">Vehicle Management <small>Later</small></span>
            <span class="admin-nav-item is-disabled" aria-disabled="true">QR Scanner <small>Later</small></span>
            <span class="admin-nav-item is-disabled" aria-disabled="true">Reservations <small>Later</small></span>
            <span class="admin-nav-item is-disabled" aria-disabled="true">Parking Sessions <small>Later</small></span>
            <span class="admin-nav-item is-disabled" aria-disabled="true">Payments <small>Later</small></span>
            <span class="admin-nav-item is-disabled" aria-disabled="true">Reports and Analytics <small>Later</small></span>
            <a class="admin-nav-item<?= $adminSection === 'users' ? ' is-active' : '' ?>" href="admin_staff.php"<?= $adminSection === 'users' ? ' aria-current="page"' : '' ?>>User Management</a>
            <span class="admin-nav-item is-disabled" aria-disabled="true">Settings <small>Later</small></span>
        </nav>
        <div class="admin-sidebar-footer">
            <span class="admin-user-name"><?= h((string) $loggedInUser['name']) ?></span>
            <form method="post" action="logout.php">
                <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                <button class="admin-logout" type="submit">Logout</button>
            </form>
        </div>
    </aside>
    <div class="admin-content">
        <header class="admin-topbar">
            <button class="admin-menu-toggle" type="button" aria-controls="admin-sidebar" aria-expanded="false">
                <span class="visually-hidden" id="admin-menu-toggle-label">Open navigation menu</span>
                <span aria-hidden="true">☰</span>
            </button>
            <div class="admin-topbar-title">
                <span>Admin workspace</span>
                <strong><?= h($pageTitle) ?></strong>
            </div>
            <span class="admin-topbar-user"><?= h((string) $loggedInUser['name']) ?></span>
        </header>
        <div class="admin-main">
<?php else: ?>
<header class="site-header">
    <a class="brand" href="<?= h($dashboardHref) ?>" aria-label="PARKWISE home">
        <span class="brand-mark" aria-hidden="true">P</span>
        <span>parkwise<span class="brand-period">.</span></span>
    </a>
    <nav class="site-nav" aria-label="Main navigation">
        <?php if ($loggedInUser !== null): ?>
            <?php if (($loggedInUser['role'] ?? '') === 'customer'): ?>
                <a class="nav-link" href="profile.php">Profile</a>
            <?php elseif (($loggedInUser['role'] ?? '') === 'admin'): ?>
                <a class="nav-link" href="admin_staff.php">Attendants</a>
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
