<?php

declare(strict_types=1);

require __DIR__ . DIRECTORY_SEPARATOR . 'app_bootstrap.php';
require_once APP_ROOT . DIRECTORY_SEPARATOR . 'system_settings.php';
require_role('admin');

$maxSlotsPerLocation = load_parkwise_system_settings($pdo)['max_slots_per_location'];
$errors = [];
$notice = '';
$actorId = (int) current_user()['user_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_is_valid($_POST['csrf_token'] ?? null)) {
        csrf_failure();
    }

    $action = post_string('action');
    $locationId = filter_var(post_string('location_id'), FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1],
    ]);
    $targetStatus = post_string('target_status');

    if (
        $action !== 'toggle_status'
        || $locationId === false
        || !in_array($targetStatus, ['Active', 'Inactive'], true)
    ) {
        $errors[] = 'Choose a valid location status.';
    } else {
        try {
            $pdo->beginTransaction();
            $findLocation = $pdo->prepare(
                'SELECT status FROM parking_locations
                WHERE location_id = :location_id
                FOR UPDATE'
            );
            $findLocation->execute(['location_id' => (int) $locationId]);
            $currentStatus = $findLocation->fetchColumn();

            if ($currentStatus === false) {
                $pdo->rollBack();
                $errors[] = 'That location no longer exists. Refresh and try again.';
            } else {
                if ($currentStatus !== $targetStatus) {
                    $updateStatus = $pdo->prepare(
                        'UPDATE parking_locations
                        SET status = :status
                        WHERE location_id = :location_id'
                    );
                    $updateStatus->execute([
                        'status' => $targetStatus,
                        'location_id' => (int) $locationId,
                    ]);
                    record_activity($pdo, $actorId, 'location_status_changed');
                }
                $pdo->commit();
                redirect('admin_locations.php?status_updated=1');
            }
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }
}

if (isset($_GET['created'])) {
    $notice = 'Parking location added.';
} elseif (isset($_GET['updated'])) {
    $notice = 'Location details updated.';
} elseif (isset($_GET['status_updated'])) {
    $notice = 'Location status updated.';
}

$locationsStatement = $pdo->prepare(
    "SELECT l.location_id, l.location_name, l.location_code, l.address, l.parking_type,
        l.opening_time, l.closing_time, l.status, l.is_sample_data,
        (SELECT COUNT(*) FROM parking_slots AS s
         WHERE s.location_id = l.location_id) AS total_slots,
        (SELECT COUNT(*) FROM parking_slots AS s
         WHERE s.location_id = l.location_id AND s.status <> 'Maintenance') AS usable_slots,
        (SELECT COUNT(*) FROM parking_slots AS s
         WHERE s.location_id = l.location_id AND s.status = 'Occupied') AS occupied_slots
    FROM parking_locations AS l
    ORDER BY l.location_name, l.location_id"
);
$locationsStatement->execute();
$locations = $locationsStatement->fetchAll();

$pageTitle = 'Parking Locations';
$adminLayout = true;
$adminSection = 'locations';
require APP_ROOT . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'header.php';
?>
<main class="admin-page-content">
    <section class="dashboard-heading">
        <p class="eyebrow">Admin · Locations</p>
        <h1>Parking locations</h1>
        <p>Manage location details, operating status, and slot capacity.</p>
        <a class="button button-primary" href="admin_location_form.php">Add location</a>
    </section>

    <?php if ($notice !== ''): ?><div class="form-success" role="status"><?= h($notice) ?></div><?php endif; ?>
    <?php if ($errors !== []): ?>
        <div class="form-error" role="alert">
            <?php foreach ($errors as $error): ?><p><?= h($error) ?></p><?php endforeach; ?>
        </div>
    <?php endif; ?>

    <section class="admin-form-panel admin-location-table-panel" aria-labelledby="location-table-title">
        <div class="section-title-row">
            <div><p class="eyebrow">Portfolio</p><h2 id="location-table-title">Location overview</h2></div>
            <span><?= count($locations) ?> locations</span>
        </div>
        <?php if ($locations === []): ?>
            <div class="empty-state empty-state-compact">
                <h3>No parking locations</h3>
                <p>Add your first location to start organizing slots.</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table align-middle admin-location-table">
                    <thead>
                        <tr>
                            <th scope="col">Name</th>
                            <th scope="col">Code</th>
                            <th scope="col">Type</th>
                            <th scope="col">Address</th>
                            <th scope="col">Total slots</th>
                            <th scope="col">Operating hours</th>
                            <th scope="col">Status</th>
                            <th scope="col">Occupancy</th>
                            <th scope="col">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($locations as $location): ?>
                            <?php
                            $locationId = (int) $location['location_id'];
                            $usableSlots = (int) $location['usable_slots'];
                            $occupiedSlots = (int) $location['occupied_slots'];
                            $occupancyPercent = $usableSlots > 0
                                ? min(100.0, round($occupiedSlots / $usableSlots * 100, 1))
                                : 0.0;
                            $nextStatus = $location['status'] === 'Active' ? 'Inactive' : 'Active';
                            $occupancyValue = number_format($occupancyPercent, 1, '.', '');
                            ?>
                            <tr>
                                <th scope="row" data-label="Name">
                                    <?= h((string) $location['location_name']) ?>
                                    <?php if ((int) $location['is_sample_data'] === 1): ?><span class="sample-data-badge">Sample</span><?php endif; ?>
                                </th>
                                <td data-label="Code"><code><?= h((string) $location['location_code']) ?></code></td>
                                <td data-label="Type"><?= h((string) $location['parking_type']) ?></td>
                                <td data-label="Address"><?= h((string) $location['address']) ?></td>
                                <td data-label="Total slots"><?= number_format((int) $location['total_slots']) ?> / <?= $maxSlotsPerLocation ?></td>
                                <td data-label="Operating hours"><?= h(substr((string) $location['opening_time'], 0, 5)) ?>–<?= h(substr((string) $location['closing_time'], 0, 5)) ?></td>
                                <td data-label="Status">
                                    <span class="location-status-badge location-status-badge--<?= strtolower((string) $location['status']) ?>"><?= h((string) $location['status']) ?></span>
                                </td>
                                <td class="location-occupancy-cell" data-label="Occupancy">
                                    <div class="progress location-occupancy-progress" role="progressbar"
                                        aria-label="Occupancy at <?= h((string) $location['location_name']) ?>"
                                        aria-valuenow="<?= h($occupancyValue) ?>" aria-valuemin="0" aria-valuemax="100">
                                        <div class="progress-bar" style="width: <?= h($occupancyValue) ?>%"></div>
                                    </div>
                                    <small><?= $occupiedSlots ?> / <?= $usableSlots ?> usable</small>
                                </td>
                                <td class="admin-location-actions" data-label="Actions">
                                    <a class="button button-small button-secondary" href="admin_location_form.php?id=<?= $locationId ?>">Location details</a>
                                    <a class="button button-small button-secondary" href="admin_slots.php?location_id=<?= $locationId ?>">View slots</a>
                                    <form method="post" action="admin_locations.php">
                                        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                                        <input type="hidden" name="action" value="toggle_status">
                                        <input type="hidden" name="location_id" value="<?= $locationId ?>">
                                        <input type="hidden" name="target_status" value="<?= h($nextStatus) ?>">
                                        <button class="button button-small button-primary" type="submit">
                                            <?= $nextStatus === 'Active' ? 'Activate' : 'Deactivate' ?>
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
</main>
<?php require APP_ROOT . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
