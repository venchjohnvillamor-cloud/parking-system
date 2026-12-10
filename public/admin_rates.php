<?php

declare(strict_types=1);

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'bootstrap.php';
require_role('admin');
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'fees.php';

$vehicleTypes = ['Motorcycle', 'Car', 'SUV/Van'];
$errors = [];
$action = '';
$actorId = (int) current_user()['user_id'];
$formVehicleType = '';
$formHourlyRate = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_is_valid($_POST['csrf_token'] ?? null)) {
        csrf_failure();
    }

    $action = post_string('action');
    $formVehicleType = post_string('vehicle_type');
    $formHourlyRate = trim(post_string('hourly_rate'));

    if ($action === 'create' || $action === 'update') {
        if ($action === 'create' && !in_array($formVehicleType, $vehicleTypes, true)) {
            $errors[] = 'Choose a supported vehicle type.';
        }

        try {
            $hourlyRateCents = parking_rate_to_cents($formHourlyRate);
        } catch (InvalidArgumentException) {
            $errors[] = 'Enter a rate greater than PHP 0 with up to two decimal places (maximum PHP 99,999,999.99).';
            $hourlyRateCents = 0;
        }

        $rateId = null;
        if ($action === 'update') {
            $rateId = filter_var(post_string('rate_id'), FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1],
            ]);
            if ($rateId === false) {
                $errors[] = 'Select a valid rate to update.';
            }
        }

        if ($errors === []) {
            try {
                $pdo->beginTransaction();
                if ($action === 'create') {
                    $existing = $pdo->prepare(
                        'SELECT rate_id
                        FROM parking_rates
                        WHERE vehicle_type = :vehicle_type AND is_active = :is_active
                        FOR UPDATE'
                    );
                    $existing->execute([
                        'vehicle_type' => $formVehicleType,
                        'is_active' => 1,
                    ]);
                    $activeRateId = $existing->fetchColumn();
                    if ($activeRateId !== false) {
                        $deactivate = $pdo->prepare(
                            'UPDATE parking_rates SET is_active = :inactive WHERE rate_id = :rate_id'
                        );
                        $deactivate->execute([
                            'inactive' => 0,
                            'rate_id' => (int) $activeRateId,
                        ]);
                        record_activity($pdo, $actorId, 'parking_rate_deactivated');
                    }

                    $insert = $pdo->prepare(
                        'INSERT INTO parking_rates (vehicle_type, hourly_rate, is_active, is_sample)
                        VALUES (:vehicle_type, :hourly_rate, :is_active, :is_sample)'
                    );
                    $insert->execute([
                        'vehicle_type' => $formVehicleType,
                        'hourly_rate' => parking_cents_to_decimal($hourlyRateCents),
                        'is_active' => 1,
                        'is_sample' => 0,
                    ]);
                    record_activity($pdo, $actorId, 'parking_rate_created');
                    $pdo->commit();
                    redirect('admin_rates.php?saved=created');
                } else {
                    $existing = $pdo->prepare(
                        'SELECT rate_id FROM parking_rates WHERE rate_id = :rate_id FOR UPDATE'
                    );
                    $existing->execute(['rate_id' => (int) $rateId]);
                    if ($existing->fetch() === false) {
                        $pdo->rollBack();
                        $errors[] = 'That rate no longer exists. Refresh and try again.';
                    } else {
                        $update = $pdo->prepare(
                            'UPDATE parking_rates
                            SET hourly_rate = :hourly_rate, is_sample = :is_sample
                            WHERE rate_id = :rate_id'
                        );
                        $update->execute([
                            'hourly_rate' => parking_cents_to_decimal($hourlyRateCents),
                            'is_sample' => 0,
                            'rate_id' => (int) $rateId,
                        ]);
                        record_activity($pdo, $actorId, 'parking_rate_updated');
                        $pdo->commit();
                        redirect('admin_rates.php?saved=updated');
                    }
                }
            } catch (PDOException $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($exception->getCode() === '23000' && $action === 'create') {
                    $errors[] = 'Another request changed this vehicle type rate. Refresh and try again.';
                } else {
                    throw $exception;
                }
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $exception;
            }
        }
    } elseif ($action === 'toggle') {
        $rateId = filter_var(post_string('rate_id'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);
        $targetState = post_string('is_active');
        if ($rateId === false) {
            $errors[] = 'Select a valid rate.';
        } elseif (!in_array($targetState, ['0', '1'], true)) {
            $errors[] = 'Choose a valid rate status.';
        } else {
            try {
                $pdo->beginTransaction();
                $existing = $pdo->prepare(
                    'SELECT vehicle_type, is_active FROM parking_rates WHERE rate_id = :rate_id FOR UPDATE'
                );
                $existing->execute(['rate_id' => (int) $rateId]);
                $currentRate = $existing->fetch();
                if ($currentRate === false) {
                    $pdo->rollBack();
                    $errors[] = 'That rate no longer exists. Refresh and try again.';
                } elseif ((int) $currentRate['is_active'] !== (int) $targetState) {
                    if ((int) $targetState === 1) {
                        $activeRate = $pdo->prepare(
                            'SELECT rate_id
                            FROM parking_rates
                            WHERE vehicle_type = :vehicle_type
                                AND is_active = :active
                                AND rate_id <> :rate_id
                            FOR UPDATE'
                        );
                        $activeRate->execute([
                            'vehicle_type' => (string) $currentRate['vehicle_type'],
                            'active' => 1,
                            'rate_id' => (int) $rateId,
                        ]);
                        $previousActiveRateId = $activeRate->fetchColumn();
                        if ($previousActiveRateId !== false) {
                            $deactivate = $pdo->prepare(
                                'UPDATE parking_rates SET is_active = :inactive WHERE rate_id = :rate_id'
                            );
                            $deactivate->execute([
                                'inactive' => 0,
                                'rate_id' => (int) $previousActiveRateId,
                            ]);
                            record_activity($pdo, $actorId, 'parking_rate_deactivated');
                        }
                    }

                    $update = $pdo->prepare(
                        'UPDATE parking_rates SET is_active = :is_active WHERE rate_id = :rate_id'
                    );
                    $update->execute([
                        'is_active' => (int) $targetState,
                        'rate_id' => (int) $rateId,
                    ]);
                    record_activity(
                        $pdo,
                        $actorId,
                        (int) $targetState === 1 ? 'parking_rate_activated' : 'parking_rate_deactivated'
                    );
                    $pdo->commit();
                    redirect('admin_rates.php?saved=' . ((int) $targetState === 1 ? 'activated' : 'deactivated'));
                } else {
                    $pdo->commit();
                    redirect('admin_rates.php');
                }
            } catch (PDOException $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($exception->getCode() === '23000') {
                    $errors[] = 'Another request changed this vehicle type rate. Refresh and try again.';
                } else {
                    throw $exception;
                }
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $exception;
            }
        }
    } else {
        $errors[] = 'Choose a valid rate action.';
    }
}

$ratesQuery = $pdo->prepare(
    "SELECT rate_id, vehicle_type, hourly_rate, is_active, is_sample
    FROM parking_rates
    ORDER BY CASE vehicle_type
        WHEN 'Motorcycle' THEN 1
        WHEN 'Car' THEN 2
        ELSE 3
    END"
);
$ratesQuery->execute();
$rates = $ratesQuery->fetchAll();

$notices = [
    'created' => 'Hourly rate added.',
    'updated' => 'Hourly rate updated.',
    'activated' => 'Hourly rate activated.',
    'deactivated' => 'Hourly rate deactivated.',
];
$noticeKey = is_string($_GET['saved'] ?? null) ? $_GET['saved'] : '';
$notice = $notices[$noticeKey] ?? '';

$pageTitle = 'Parking rates';
$adminLayout = true;
$adminSection = 'rates';
require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'header.php';
?>
<main class="admin-page-content">
    <section class="dashboard-heading">
        <p class="eyebrow">Admin · Pricing</p>
        <h1>Parking rates</h1>
        <p>Set an hourly price for each vehicle type. Parking time is rounded up to the next hour; zero minutes is free.</p>
    </section>

    <?php if ($notice !== ''): ?><div class="form-success" role="status"><?= h($notice) ?></div><?php endif; ?>
    <?php if ($errors !== []): ?>
        <div class="form-error" role="alert"><?php foreach ($errors as $error): ?><p><?= h($error) ?></p><?php endforeach; ?></div>
    <?php endif; ?>

    <div class="admin-two-column">
        <section class="panel form-panel">
            <p class="eyebrow">New hourly rate</p>
            <h2>Add a vehicle rate</h2>
            <p class="form-subtitle">Adding a rate makes it active and keeps the previous rate in the list as inactive.</p>
            <form method="post" action="admin_rates.php">
                <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                <input type="hidden" name="action" value="create">
                <div class="field">
                    <label for="new_vehicle_type">Vehicle type</label>
                    <select id="new_vehicle_type" name="vehicle_type" required>
                        <option value="">Select a vehicle type</option>
                        <?php foreach ($vehicleTypes as $vehicleType): ?>
                            <option value="<?= h($vehicleType) ?>"<?= $formVehicleType === $vehicleType ? ' selected' : '' ?>><?= h($vehicleType) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field">
                    <label for="new_hourly_rate">Hourly rate (PHP)</label>
                    <input id="new_hourly_rate" name="hourly_rate" type="number" min="0.01" max="99999999.99" step="0.01" value="<?= h($formHourlyRate) ?>" required>
                </div>
                <button class="button button-primary button-full" type="submit">Add rate</button>
            </form>
        </section>

        <section class="panel rate-history-panel">
            <p class="eyebrow">Rate list</p>
            <h2>Hourly rates</h2>
            <?php if ($rates === []): ?>
                <div class="empty-state">
                    <h3>No rates configured</h3>
                    <p>Add a rate for a supported vehicle type to make it available for future fee calculations.</p>
                </div>
            <?php else: ?>
                <div class="table-scroll">
                    <table class="data-table">
                        <thead>
                            <tr><th>Vehicle type</th><th>Hourly rate</th><th>Status</th><th>Actions</th></tr>
                        </thead>
                        <tbody>
                        <?php foreach ($rates as $rate): ?>
                            <?php $rateId = (int) $rate['rate_id']; ?>
                            <tr>
                                <td>
                                    <strong><?= h((string) $rate['vehicle_type']) ?></strong>
                                    <?php if ((int) $rate['is_sample'] === 1): ?><small class="field-hint">Sample rate</small><?php endif; ?>
                                </td>
                                <td>
                                    <form method="post" action="admin_rates.php" class="rate-edit-form">
                                        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                                        <input type="hidden" name="action" value="update">
                                        <input type="hidden" name="rate_id" value="<?= $rateId ?>">
                                        <label class="visually-hidden" for="rate-<?= $rateId ?>">Hourly rate for <?= h((string) $rate['vehicle_type']) ?></label>
                                        <input id="rate-<?= $rateId ?>" name="hourly_rate" type="number" min="0.01" max="99999999.99" step="0.01" value="<?= h((string) $rate['hourly_rate']) ?>" required>
                                        <button class="button button-secondary" type="submit">Save</button>
                                    </form>
                                </td>
                                <td>
                                    <?php if ((int) $rate['is_active'] === 1): ?>
                                        <span class="rate-status rate-status--active">Active</span>
                                    <?php else: ?>
                                        <span class="rate-status rate-status--inactive">Inactive</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <form method="post" action="admin_rates.php">
                                        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                                        <input type="hidden" name="action" value="toggle">
                                        <input type="hidden" name="rate_id" value="<?= $rateId ?>">
                                        <input type="hidden" name="is_active" value="<?= (int) $rate['is_active'] === 1 ? '0' : '1' ?>">
                                        <button class="button button-secondary" type="submit"><?= (int) $rate['is_active'] === 1 ? 'Deactivate' : 'Activate' ?></button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    </div>
</main>
<?php require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
