<?php

declare(strict_types=1);

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'bootstrap.php';
require_role('customer');

$user = current_user();
$pageTitle = 'Customer dashboard';
require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'header.php';
?>
<main class="page-shell dashboard-shell">
    <section>
        <div class="dashboard-heading">
            <p class="eyebrow">Customer dashboard</p>
            <h1>Welcome, <?= h((string) $user['name']) ?>.</h1>
            <p>Your parking account is ready. Vehicle registration and reservations will be added in later steps.</p>
        </div>
        <div class="placeholder-card">
            <h2>Your PARKWISE account</h2>
            <p>Keep your contact details current while parking and vehicle features are being built.</p>
            <div class="dashboard-actions">
                <a class="button button-primary" href="profile.php">Manage profile</a>
            </div>
        </div>
    </section>
</main>
<?php require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
