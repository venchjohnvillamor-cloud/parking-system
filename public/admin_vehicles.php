<?php

declare(strict_types=1);

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'bootstrap.php';
require_role('admin');

$vehiclesQuery = $pdo->prepare(
    'SELECT v.vehicle_id, v.plate_number, v.vehicle_type, v.model, v.color, v.created_at,
        u.name AS owner_name, u.email AS owner_email
    FROM vehicles AS v
    INNER JOIN users AS u ON u.user_id = v.user_id
    ORDER BY v.created_at DESC, v.vehicle_id DESC'
);
$vehiclesQuery->execute();
$vehicles = $vehiclesQuery->fetchAll();

$pageTitle = 'Vehicle Management';
$adminLayout = true;
$adminSection = 'vehicles';
require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'header.php';
?>
<main class="admin-page-content">
    <section class="dashboard-heading">
        <p class="eyebrow">Admin · Customers</p>
        <h1>Vehicle management</h1>
        <p>Review registered vehicles and their customer owners.</p>
    </section>

    <?php if ($vehicles === []): ?>
        <div class="empty-state admin-empty-state">
            <span class="empty-state-icon" aria-hidden="true">V</span>
            <h2>No vehicles registered</h2>
            <p>Customer vehicles will appear here after they add them to their accounts.</p>
        </div>
    <?php else: ?>
        <section class="panel admin-vehicle-panel" aria-label="Registered vehicles">
            <div class="section-title-row">
                <h2>Registered vehicles</h2>
                <span><?= number_format(count($vehicles)) ?> total</span>
            </div>
            <div class="table-scroll">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Plate number</th>
                            <th>Vehicle type</th>
                            <th>Model</th>
                            <th>Color</th>
                            <th>Owner</th>
                            <th>Registered</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($vehicles as $vehicle): ?>
                        <tr>
                            <td><strong><?= h((string) $vehicle['plate_number']) ?></strong></td>
                            <td><?= h((string) $vehicle['vehicle_type']) ?></td>
                            <td><?= $vehicle['model'] !== null && $vehicle['model'] !== '' ? h((string) $vehicle['model']) : '—' ?></td>
                            <td><?= $vehicle['color'] !== null && $vehicle['color'] !== '' ? h((string) $vehicle['color']) : '—' ?></td>
                            <td>
                                <strong><?= h((string) $vehicle['owner_name']) ?></strong>
                                <span class="table-subtext"><?= h((string) $vehicle['owner_email']) ?></span>
                            </td>
                            <td><?= h((string) $vehicle['created_at']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?php endif; ?>
</main>
<?php require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
