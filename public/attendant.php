<?php

declare(strict_types=1);

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'bootstrap.php';
require_role('attendant');

$user = current_user();
$pageTitle = 'Attendant dashboard';
require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'header.php';
?>
<main class="page-shell dashboard-shell">
    <section>
        <div class="dashboard-heading">
            <p class="eyebrow">Attendant dashboard</p>
            <h1>Welcome, <?= h((string) $user['name']) ?>.</h1>
            <p>Parking operations for attendants will be added in later steps.</p>
        </div>
        <div class="placeholder-card">
            <h2>On-site parking operations</h2>
            <p>QR scanning, entry and exit records, slot assignment, payments, and receipts will appear here.</p>
        </div>
    </section>
</main>
<?php require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
