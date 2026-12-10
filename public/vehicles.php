<?php

declare(strict_types=1);

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'bootstrap.php';
require_role('customer');
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'qr_tokens.php';

$customerId = (int) current_user()['user_id'];
$vehicleTypes = ['Motorcycle', 'Car', 'SUV/Van'];
$errors = [];
$action = '';
$editingVehicleId = null;
$plateNumber = '';
$vehicleType = '';
$model = '';
$color = '';

if (isset($_GET['edit'])) {
    $requestedVehicleId = filter_var($_GET['edit'], FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1],
    ]);
    if ($requestedVehicleId === false) {
        http_response_code(404);
        $errors[] = 'Vehicle not found.';
    } else {
        $findVehicle = $pdo->prepare(
            'SELECT vehicle_id, plate_number, vehicle_type, model, color
            FROM vehicles
            WHERE vehicle_id = :vehicle_id AND user_id = :user_id'
        );
        $findVehicle->execute([
            'vehicle_id' => (int) $requestedVehicleId,
            'user_id' => $customerId,
        ]);
        $vehicleToEdit = $findVehicle->fetch();
        if ($vehicleToEdit === false) {
            http_response_code(404);
            $errors[] = 'Vehicle not found.';
        } else {
            $editingVehicleId = (int) $vehicleToEdit['vehicle_id'];
            $plateNumber = (string) $vehicleToEdit['plate_number'];
            $vehicleType = (string) $vehicleToEdit['vehicle_type'];
            $model = (string) ($vehicleToEdit['model'] ?? '');
            $color = (string) ($vehicleToEdit['color'] ?? '');
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_is_valid($_POST['csrf_token'] ?? null)) {
        csrf_failure();
    }

    $action = post_string('action');
    $plateNumber = strtoupper(trim(post_string('plate_number')));
    $vehicleType = post_string('vehicle_type');
    $model = trim(post_string('model'));
    $color = trim(post_string('color'));

    if ($action === 'create' || $action === 'update') {
        if (preg_match('/\A[A-Z0-9][A-Z0-9 -]{0,19}\z/', $plateNumber) !== 1) {
            $errors[] = 'Enter a plate number using up to 20 letters, numbers, spaces, or hyphens.';
        }
        if (!in_array($vehicleType, $vehicleTypes, true)) {
            $errors[] = 'Choose a supported vehicle type.';
        }
        if (
            !mb_check_encoding($model, 'UTF-8')
            || mb_strlen($model) > 100
            || preg_match('/[\x00-\x1F\x7F]/', $model) === 1
        ) {
            $errors[] = 'Model must be 100 characters or fewer and cannot contain control characters.';
        }
        if (
            !mb_check_encoding($color, 'UTF-8')
            || mb_strlen($color) > 50
            || preg_match('/[\x00-\x1F\x7F]/', $color) === 1
        ) {
            $errors[] = 'Color must be 50 characters or fewer and cannot contain control characters.';
        }

        $editingVehicleId = null;
        if ($action === 'update') {
            $editingVehicleId = filter_var(post_string('vehicle_id'), FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1],
            ]);
            if ($editingVehicleId === false) {
                $errors[] = 'Select a valid vehicle to update.';
                $editingVehicleId = 0;
            } else {
                $editingVehicleId = (int) $editingVehicleId;
            }
        }

        if ($errors === []) {
            try {
                $pdo->beginTransaction();
                if ($action === 'create') {
                    $insert = $pdo->prepare(
                        'INSERT INTO vehicles (user_id, plate_number, vehicle_type, model, color)
                        VALUES (:user_id, :plate_number, :vehicle_type, :model, :color)'
                    );
                    $insert->execute([
                        'user_id' => $customerId,
                        'plate_number' => $plateNumber,
                        'vehicle_type' => $vehicleType,
                        'model' => $model === '' ? null : $model,
                        'color' => $color === '' ? null : $color,
                    ]);
                    $createdVehicleId = (int) $pdo->lastInsertId();
                    ensure_permanent_vehicle_qr_token($pdo, $createdVehicleId, $customerId);
                    record_activity($pdo, $customerId, 'vehicle_created');
                    $pdo->commit();
                    redirect('vehicles.php?created=1');
                }

                $lockVehicle = $pdo->prepare(
                    'SELECT vehicle_id FROM vehicles
                    WHERE vehicle_id = :vehicle_id AND user_id = :user_id
                    FOR UPDATE'
                );
                $lockVehicle->execute([
                    'vehicle_id' => (int) $editingVehicleId,
                    'user_id' => $customerId,
                ]);
                if ($lockVehicle->fetch() === false) {
                    $pdo->rollBack();
                    $errors[] = 'That vehicle no longer exists. Refresh and try again.';
                } else {
                    $update = $pdo->prepare(
                        'UPDATE vehicles
                        SET plate_number = :plate_number, vehicle_type = :vehicle_type,
                            model = :model, color = :color
                        WHERE vehicle_id = :vehicle_id AND user_id = :user_id'
                    );
                    $update->execute([
                        'plate_number' => $plateNumber,
                        'vehicle_type' => $vehicleType,
                        'model' => $model === '' ? null : $model,
                        'color' => $color === '' ? null : $color,
                        'vehicle_id' => (int) $editingVehicleId,
                        'user_id' => $customerId,
                    ]);
                    record_activity($pdo, $customerId, 'vehicle_updated');
                    $pdo->commit();
                    redirect('vehicles.php?updated=1');
                }
            } catch (VehicleQrConfigurationException $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $errors[] = $exception->getMessage();
            } catch (PDOException $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($exception->getCode() === '23000' && $action !== 'delete') {
                    $errors[] = 'That plate number is already registered. Use a unique plate number.';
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
    } elseif ($action === 'delete') {
        $vehicleId = filter_var(post_string('vehicle_id'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);
        if ($vehicleId === false) {
            $errors[] = 'Select a valid vehicle to delete.';
        } else {
            try {
                $pdo->beginTransaction();
                $lockVehicle = $pdo->prepare(
                    'SELECT vehicle_id FROM vehicles
                    WHERE vehicle_id = :vehicle_id AND user_id = :user_id
                    FOR UPDATE'
                );
                $lockVehicle->execute([
                    'vehicle_id' => (int) $vehicleId,
                    'user_id' => $customerId,
                ]);
                if ($lockVehicle->fetch() === false) {
                    $pdo->rollBack();
                    $errors[] = 'That vehicle no longer exists. Refresh and try again.';
                } else {
                    $deleteQrCodes = $pdo->prepare(
                        'DELETE FROM qr_codes WHERE vehicle_id = :vehicle_id'
                    );
                    $deleteQrCodes->execute(['vehicle_id' => (int) $vehicleId]);
                    $deleteVehicle = $pdo->prepare(
                        'DELETE FROM vehicles
                        WHERE vehicle_id = :vehicle_id AND user_id = :user_id'
                    );
                    $deleteVehicle->execute([
                        'vehicle_id' => (int) $vehicleId,
                        'user_id' => $customerId,
                    ]);
                    record_activity($pdo, $customerId, 'vehicle_deleted');
                    $pdo->commit();
                    redirect('vehicles.php?deleted=1');
                }
            } catch (PDOException $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($exception->getCode() === '23000') {
                    $errors[] = 'This vehicle is linked to parking history and cannot be deleted.';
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
        $errors[] = 'Choose a valid vehicle action.';
    }
}

$vehiclesQuery = $pdo->prepare(
    'SELECT vehicle_id, plate_number, vehicle_type, model, color, created_at
    FROM vehicles
    WHERE user_id = :user_id
    ORDER BY created_at DESC, vehicle_id DESC'
);
$vehiclesQuery->execute(['user_id' => $customerId]);
$vehicles = $vehiclesQuery->fetchAll();

$notices = [
    'created' => 'Vehicle added. Its permanent QR code is ready to view.',
    'updated' => 'Vehicle details updated.',
    'deleted' => 'Vehicle deleted.',
];
$noticeKey = is_string($_GET['created'] ?? null) ? 'created'
    : (is_string($_GET['updated'] ?? null) ? 'updated'
        : (is_string($_GET['deleted'] ?? null) ? 'deleted' : ''));
$notice = $notices[$noticeKey] ?? '';

$pageTitle = 'My vehicles';
require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'header.php';
?>
<main class="page-shell dashboard-shell">
    <section>
        <div class="dashboard-heading">
            <p class="eyebrow">Customer account</p>
            <h1>My vehicles</h1>
            <p>Keep your vehicle details current and show its permanent QR code when needed.</p>
        </div>
        <?php if ($notice !== ''): ?><div class="form-success" role="status"><?= h($notice) ?></div><?php endif; ?>
        <?php if ($errors !== []): ?>
            <div class="form-error" role="alert"><?php foreach ($errors as $error): ?><p><?= h($error) ?></p><?php endforeach; ?></div>
        <?php endif; ?>

        <div class="vehicle-management-layout">
            <section class="panel form-panel">
                <p class="eyebrow"><?= $editingVehicleId !== null ? 'Vehicle details' : 'New vehicle' ?></p>
                <h2><?= $editingVehicleId !== null ? 'Edit vehicle' : 'Add a vehicle' ?></h2>
                <form method="post" action="vehicles.php">
                    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                    <input type="hidden" name="action" value="<?= $editingVehicleId !== null ? 'update' : 'create' ?>">
                    <?php if ($editingVehicleId !== null): ?><input type="hidden" name="vehicle_id" value="<?= (int) $editingVehicleId ?>"><?php endif; ?>
                    <div class="field">
                        <label for="plate_number">Plate number</label>
                        <input id="plate_number" name="plate_number" type="text" maxlength="20" autocomplete="off" value="<?= h($plateNumber) ?>" required>
                    </div>
                    <div class="field">
                        <label for="vehicle_type">Vehicle type</label>
                        <select id="vehicle_type" name="vehicle_type" required>
                            <option value="">Select a vehicle type</option>
                            <?php foreach ($vehicleTypes as $type): ?>
                                <option value="<?= h($type) ?>"<?= $vehicleType === $type ? ' selected' : '' ?>><?= h($type) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field">
                        <label for="model">Model (optional)</label>
                        <input id="model" name="model" type="text" maxlength="100" value="<?= h($model) ?>">
                    </div>
                    <div class="field">
                        <label for="color">Color (optional)</label>
                        <input id="color" name="color" type="text" maxlength="50" value="<?= h($color) ?>">
                    </div>
                    <button class="button button-primary button-full" type="submit"><?= $editingVehicleId !== null ? 'Save changes' : 'Add vehicle' ?></button>
                    <?php if ($editingVehicleId !== null): ?><a class="button button-secondary button-full vehicle-cancel-edit" href="vehicles.php">Cancel editing</a><?php endif; ?>
                </form>
            </section>

            <section class="vehicle-list-section">
                <div class="section-title-row"><h2>Registered vehicles</h2><span><?= count($vehicles) ?></span></div>
                <?php if ($vehicles === []): ?>
                    <div class="empty-state">
                        <span class="empty-state-icon" aria-hidden="true">V</span>
                        <h2>No vehicles yet</h2>
                        <p>Add your vehicle to create its permanent PARKWISE QR code.</p>
                    </div>
                <?php else: ?>
                    <div class="vehicle-card-list">
                        <?php foreach ($vehicles as $vehicle): ?>
                            <?php $vehicleId = (int) $vehicle['vehicle_id']; ?>
                            <article class="vehicle-card">
                                <div class="vehicle-card-heading">
                                    <div>
                                        <p class="eyebrow"><?= h((string) $vehicle['vehicle_type']) ?></p>
                                        <h3><?= h((string) $vehicle['plate_number']) ?></h3>
                                    </div>
                                    <span class="vehicle-card-mark" aria-hidden="true">V</span>
                                </div>
                                <p class="vehicle-card-details">
                                    <?= $vehicle['model'] !== null && $vehicle['model'] !== '' ? h((string) $vehicle['model']) : 'Model not provided' ?>
                                    ·
                                    <?= $vehicle['color'] !== null && $vehicle['color'] !== '' ? h((string) $vehicle['color']) : 'Color not provided' ?>
                                </p>
                                <div class="vehicle-card-actions">
                                    <a class="button button-primary" href="vehicle_qr.php?vehicle_id=<?= $vehicleId ?>">View QR code</a>
                                    <a class="button button-secondary" href="vehicles.php?edit=<?= $vehicleId ?>">Edit</a>
                                    <form method="post" action="vehicles.php">
                                        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="vehicle_id" value="<?= $vehicleId ?>">
                                        <button class="button button-secondary" type="submit">Delete</button>
                                    </form>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>
        </div>
    </section>
</main>
<?php require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
