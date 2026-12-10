<?php

declare(strict_types=1);

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'bootstrap.php';
require_role('admin');

$validSlotTypes = ['Regular', 'Motorcycle', 'PWD'];
$validSlotStatuses = ['Available', 'Occupied', 'Reserved', 'Maintenance'];
$errors = [];
$notice = '';
$action = '';

function slot_form_id(string $key): int|false
{
    return filter_var(post_string($key), FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1],
    ]);
}

function slot_number_is_valid(string $slotNumber): bool
{
    return $slotNumber !== ''
        && strlen($slotNumber) <= 32
        && preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]*$/', $slotNumber) === 1;
}

$locationsStatement = $pdo->prepare(
    'SELECT location_id, location_name FROM parking_locations ORDER BY location_name, location_id'
);
$locationsStatement->execute();
$locations = $locationsStatement->fetchAll();
$locationIds = array_map(static fn(array $location): int => (int) $location['location_id'], $locations);

$requestedLocation = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? post_string('location_id')
    : (is_string($_GET['location_id'] ?? null) ? $_GET['location_id'] : '');
$selectedLocationId = filter_var($requestedLocation, FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1],
]);
if ($selectedLocationId === false || !in_array((int) $selectedLocationId, $locationIds, true)) {
    $selectedLocationId = $locationIds[0] ?? null;
}
$actorId = (int) current_user()['user_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_is_valid($_POST['csrf_token'] ?? null)) {
        csrf_failure();
    }

    $action = post_string('action');
    $postedLocationId = slot_form_id('location_id');
    if ($postedLocationId === false || !in_array($postedLocationId, $locationIds, true)) {
        $errors[] = 'Select a valid parking location.';
    } else {
        $selectedLocationId = $postedLocationId;
    }

    if ($action === 'add' || $action === 'update') {
        $slotNumber = strtoupper(trim(post_string('slot_number')));
        $floor = trim(post_string('floor'));
        $slotType = post_string('slot_type');
        $slotStatus = post_string('status');
        if (!slot_number_is_valid($slotNumber)) {
            $errors[] = 'Use a slot number of up to 32 letters, numbers, dashes, or underscores.';
        }
        if (!in_array($slotType, $validSlotTypes, true)) {
            $errors[] = 'Choose a valid slot type.';
        }
        if (!in_array($slotStatus, $validSlotStatuses, true)) {
            $errors[] = 'Choose a valid slot status.';
        }
        if (mb_strlen($floor) > 20 || preg_match('/[\x00-\x1F\x7F]/', $floor) === 1) {
            $errors[] = 'Enter a floor label up to 20 characters.';
        }
        $floor = $floor === '' ? null : $floor;

        $slotId = null;
        if ($action === 'update') {
            $slotId = slot_form_id('slot_id');
            if ($slotId === false) {
                $errors[] = 'Select a valid slot to update.';
            } else {
                $exists = $pdo->prepare(
                    'SELECT slot_id FROM parking_slots
                    WHERE slot_id = :slot_id AND location_id = :location_id'
                );
                $exists->execute([
                    'slot_id' => $slotId,
                    'location_id' => $selectedLocationId,
                ]);
                if ($exists->fetch() === false) {
                    $errors[] = 'That slot no longer exists in this location. Refresh and try again.';
                }
            }
        }

        if ($errors === []) {
            try {
                $pdo->beginTransaction();
                if ($action === 'add') {
                    $statement = $pdo->prepare(
                        'INSERT INTO parking_slots (location_id, slot_number, floor, slot_type, status)
                        VALUES (:location_id, :slot_number, :floor, :slot_type, :status)'
                    );
                    $statement->execute([
                        'location_id' => $selectedLocationId,
                        'slot_number' => $slotNumber,
                        'floor' => $floor,
                        'slot_type' => $slotType,
                        'status' => $slotStatus,
                    ]);
                    record_activity($pdo, $actorId, 'slot_created');
                    $pdo->commit();
                    redirect('admin_slots.php?location_id=' . (int) $selectedLocationId . '&created=1');
                }

                $statement = $pdo->prepare(
                    'UPDATE parking_slots
                    SET slot_number = :slot_number, floor = :floor, slot_type = :slot_type, status = :status
                    WHERE slot_id = :slot_id AND location_id = :location_id'
                );
                $statement->execute([
                    'slot_number' => $slotNumber,
                    'floor' => $floor,
                    'slot_type' => $slotType,
                    'status' => $slotStatus,
                    'slot_id' => (int) $slotId,
                    'location_id' => $selectedLocationId,
                ]);
                record_activity($pdo, $actorId, 'slot_updated');
                $pdo->commit();
                redirect('admin_slots.php?location_id=' . (int) $selectedLocationId . '&updated=1');
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($exception instanceof PDOException && $exception->getCode() === '23000') {
                    $errors[] = 'That slot number is already in use at this location, or the slot is protected by parking history.';
                } else {
                    throw $exception;
                }
            }
        }
    } elseif ($action === 'delete' && $errors === []) {
        $slotId = slot_form_id('slot_id');
        if ($slotId === false) {
            $errors[] = 'Select a valid slot to remove.';
        } else {
            try {
                $pdo->beginTransaction();
                $delete = $pdo->prepare(
                    'DELETE FROM parking_slots
                    WHERE slot_id = :slot_id AND location_id = :location_id'
                );
                $delete->execute([
                    'slot_id' => $slotId,
                    'location_id' => $selectedLocationId,
                ]);
                if ($delete->rowCount() !== 1) {
                    $pdo->rollBack();
                    $errors[] = 'That slot no longer exists. Refresh and try again.';
                } else {
                    record_activity($pdo, $actorId, 'slot_deleted');
                    $pdo->commit();
                    redirect('admin_slots.php?location_id=' . (int) $selectedLocationId . '&deleted=1');
                }
            } catch (PDOException $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($exception->getCode() === '23000') {
                    $errors[] = 'This slot is referenced by parking history and cannot be removed.';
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
    } elseif ($action === 'position' && $errors === []) {
        $slotId = slot_form_id('slot_id');
        if ($slotId === false) {
            $errors[] = 'Select a valid slot to place on the lot picture.';
        } else {
            $slotLookup = $pdo->prepare(
                'SELECT slot_id FROM parking_slots
                WHERE slot_id = :slot_id AND location_id = :location_id'
            );
            $slotLookup->execute([
                'slot_id' => $slotId,
                'location_id' => $selectedLocationId,
            ]);
            if ($slotLookup->fetch() === false) {
                $errors[] = 'That slot no longer exists in this location. Refresh and try again.';
            }

            $positionValues = [];
            foreach (['pos_x', 'pos_y', 'slot_width', 'slot_height'] as $fieldName) {
                $rawValue = post_string($fieldName);
                if ($rawValue === '' || !is_numeric($rawValue) || !is_finite((float) $rawValue)) {
                    $errors[] = 'Place the selected slot on the lot picture before saving.';
                    break;
                }
                $positionValues[$fieldName] = round((float) $rawValue, 2);
            }
            if (
                $errors === []
                && (
                    $positionValues['pos_x'] < 0
                    || $positionValues['pos_x'] > 100
                    || $positionValues['pos_y'] < 0
                    || $positionValues['pos_y'] > 100
                    || $positionValues['slot_width'] <= 0
                    || $positionValues['slot_width'] > 100
                    || $positionValues['slot_height'] <= 0
                    || $positionValues['slot_height'] > 100
                    || $positionValues['pos_x'] < $positionValues['slot_width'] / 2
                    || $positionValues['pos_x'] > 100 - $positionValues['slot_width'] / 2
                    || $positionValues['pos_y'] < $positionValues['slot_height'] / 2
                    || $positionValues['pos_y'] > 100 - $positionValues['slot_height'] / 2
                )
            ) {
                $errors[] = 'Slot position and size must fit within the lot picture.';
            }

            if ($errors === []) {
                try {
                    $pdo->beginTransaction();
                    $positionUpdate = $pdo->prepare(
                        'UPDATE parking_slots
                        SET pos_x = :pos_x, pos_y = :pos_y, `width` = :slot_width, `height` = :slot_height
                        WHERE slot_id = :slot_id AND location_id = :location_id'
                    );
                    $positionUpdate->execute([
                        'pos_x' => $positionValues['pos_x'],
                        'pos_y' => $positionValues['pos_y'],
                        'slot_width' => $positionValues['slot_width'],
                        'slot_height' => $positionValues['slot_height'],
                        'slot_id' => $slotId,
                        'location_id' => $selectedLocationId,
                    ]);
                    record_activity($pdo, $actorId, 'slot_position_updated');
                    $pdo->commit();
                    redirect(
                        'admin_slots.php?location_id=' . (int) $selectedLocationId
                        . '&slot_id=' . $slotId . '&position_updated=1'
                    );
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $exception;
                }
            }
        }
    } elseif (!in_array($action, ['add', 'update', 'delete', 'position'], true)) {
        $errors[] = 'Choose a valid slot action.';
    }
}

if (isset($_GET['created'])) {
    $notice = 'Parking slot added.';
} elseif (isset($_GET['updated'])) {
    $notice = 'Slot details updated.';
} elseif (isset($_GET['deleted'])) {
    $notice = 'Parking slot removed.';
} elseif (isset($_GET['position_updated'])) {
    $notice = 'Slot position and size saved.';
}

$selectedLocation = null;
$slots = [];
if ($selectedLocationId !== null) {
    $locationQuery = $pdo->prepare(
        'SELECT location_id, location_name, image_path
        FROM parking_locations WHERE location_id = :location_id'
    );
    $locationQuery->execute(['location_id' => $selectedLocationId]);
    $selectedLocation = $locationQuery->fetch();
    if ($selectedLocation !== false) {
        $slotsQuery = $pdo->prepare(
            'SELECT slot_id, location_id, slot_number, floor, slot_type, status, pos_x, pos_y, `width`, `height`
            FROM parking_slots
            WHERE location_id = :location_id
            ORDER BY slot_number, slot_id'
        );
        $slotsQuery->execute(['location_id' => $selectedLocationId]);
        $slots = $slotsQuery->fetchAll();
    } else {
        $selectedLocation = null;
    }
}

$placementSlotId = null;
$requestedSlotId = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? post_string('slot_id')
    : (is_string($_GET['slot_id'] ?? null) ? $_GET['slot_id'] : '');
$validRequestedSlotId = filter_var($requestedSlotId, FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1],
]);
if ($validRequestedSlotId !== false) {
    foreach ($slots as $slot) {
        if ((int) $slot['slot_id'] === $validRequestedSlotId) {
            $placementSlotId = $validRequestedSlotId;
            break;
        }
    }
}
if ($placementSlotId === null) {
    foreach ($slots as $slot) {
        if ($slot['pos_x'] === null) {
            $placementSlotId = (int) $slot['slot_id'];
            break;
        }
    }
}
if ($placementSlotId === null && $slots !== []) {
    $placementSlotId = (int) $slots[0]['slot_id'];
}

$placementSlot = null;
foreach ($slots as $slot) {
    if ((int) $slot['slot_id'] === $placementSlotId) {
        $placementSlot = $slot;
        break;
    }
}

$lotImagePath = 'assets/images/lot-placeholder.svg';
$hasCustomLotImage = false;
if (
    $selectedLocation !== null
    && is_string($selectedLocation['image_path'])
    && preg_match('~\Auploads/lots/[a-f0-9]{32}\.(?:jpg|png)\z~D', $selectedLocation['image_path'])
    && is_file(__DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $selectedLocation['image_path']))
) {
    $lotImagePath = $selectedLocation['image_path'];
    $hasCustomLotImage = true;
}

$pageTitle = 'Parking Slots';
$adminLayout = true;
$adminSection = 'slots';
require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'header.php';
?>
<main class="admin-page-content">
    <section class="dashboard-heading">
        <p class="eyebrow">Admin · Parking setup</p>
        <h1>Parking slots</h1>
        <p>Add, update, and remove parking slots. Select a location to manage its lot layout.</p>
    </section>

    <?php if ($notice !== ''): ?><div class="form-success" role="status"><?= h($notice) ?></div><?php endif; ?>
    <?php if ($errors !== []): ?>
        <div class="form-error" role="alert">
            <?php foreach ($errors as $error): ?><p><?= h($error) ?></p><?php endforeach; ?>
        </div>
    <?php endif; ?>

    <?php if ($locations === []): ?>
        <div class="empty-state">
            <span class="empty-state-icon" aria-hidden="true">+</span>
            <h2>Add a location first</h2>
            <p>Slots belong to a parking location. Create a location before adding slots.</p>
            <a class="button button-primary" href="admin_locations.php">Manage locations</a>
        </div>
    <?php else: ?>
        <form class="admin-form-panel admin-slot-filter" method="get" action="admin_slots.php">
            <div class="field">
                <label for="location_filter">Parking location</label>
                <select id="location_filter" name="location_id" required>
                    <?php foreach ($locations as $location): ?>
                        <option value="<?= (int) $location['location_id'] ?>"<?= (int) $location['location_id'] === $selectedLocationId ? ' selected' : '' ?>><?= h((string) $location['location_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button class="button button-secondary" type="submit">Show location</button>
        </form>

        <section class="admin-card-grid">
            <section class="admin-form-panel">
                <p class="eyebrow">New parking space</p>
                <h2>Add a slot</h2>
                <form method="post" action="admin_slots.php">
                    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                    <input type="hidden" name="action" value="add">
                    <div class="field">
                        <label for="new_slot_location">Location</label>
                        <select id="new_slot_location" name="location_id" required>
                            <?php foreach ($locations as $location): ?>
                                <option value="<?= (int) $location['location_id'] ?>"<?= (int) $location['location_id'] === $selectedLocationId ? ' selected' : '' ?>><?= h((string) $location['location_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field">
                        <label for="new_slot_number">Slot number</label>
                        <input id="new_slot_number" name="slot_number" type="text" maxlength="32" pattern="[A-Za-z0-9][A-Za-z0-9_-]*" placeholder="A-01" required>
                        <span class="field-hint">Unique within the selected location.</span>
                    </div>
                    <div class="field">
                        <label for="new_slot_floor">Floor (optional)</label>
                        <input id="new_slot_floor" name="floor" type="text" maxlength="20" placeholder="Level 1">
                    </div>
                    <div class="field">
                        <label for="new_slot_type">Slot type</label>
                        <select id="new_slot_type" name="slot_type" required>
                            <?php foreach ($validSlotTypes as $slotType): ?><option value="<?= h($slotType) ?>"><?= h($slotType) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field">
                        <label for="new_slot_status">Status</label>
                        <select id="new_slot_status" name="status" required>
                            <?php foreach ($validSlotStatuses as $slotStatus): ?><option value="<?= h($slotStatus) ?>"><?= h($slotStatus) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <button class="button button-primary" type="submit">Add slot</button>
                </form>
            </section>

            <section class="admin-card">
                <div class="section-title-row">
                    <h2><?= h((string) $selectedLocation['location_name']) ?> slots</h2>
                    <span><?= count($slots) ?> total</span>
                </div>
                <?php if ($slots === []): ?>
                    <div class="empty-state empty-state-compact">
                        <h2>No slots at this location</h2>
                        <p>Add a slot to start arranging the lot picture.</p>
                    </div>
                <?php else: ?>
                    <?php foreach ($slots as $slot): ?>
                        <?php
                        $slotId = (int) $slot['slot_id'];
                        $statusClass = strtolower(str_replace(' ', '-', (string) $slot['status']));
                        ?>
                        <article class="admin-slot-card">
                            <div class="slot-admin-card-header">
                                <div>
                                    <strong><?= h((string) $slot['slot_number']) ?></strong>
                                    <span class="admin-slot-meta"><?= h((string) $slot['slot_type']) ?></span>
                                    <?php if ($slot['floor'] !== null): ?><span class="admin-slot-meta"><?= h((string) $slot['floor']) ?></span><?php endif; ?>
                                </div>
                                <span class="lot-status-label lot-status-label--<?= h($statusClass) ?>"><?= h((string) $slot['status']) ?></span>
                            </div>
                            <form class="admin-slot-form" method="post" action="admin_slots.php">
                                <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                                <input type="hidden" name="action" value="update">
                                <input type="hidden" name="location_id" value="<?= (int) $selectedLocationId ?>">
                                <input type="hidden" name="slot_id" value="<?= $slotId ?>">
                                <div class="field">
                                    <label for="slot_number_<?= $slotId ?>">Slot number</label>
                                    <input id="slot_number_<?= $slotId ?>" name="slot_number" type="text" maxlength="32" pattern="[A-Za-z0-9][A-Za-z0-9_-]*" value="<?= h((string) $slot['slot_number']) ?>" required>
                                </div>
                                <div class="field">
                                    <label for="slot_floor_<?= $slotId ?>">Floor (optional)</label>
                                    <input id="slot_floor_<?= $slotId ?>" name="floor" type="text" maxlength="20" value="<?= h($slot['floor'] !== null ? (string) $slot['floor'] : '') ?>">
                                </div>
                                <div class="field">
                                    <label for="slot_type_<?= $slotId ?>">Slot type</label>
                                    <select id="slot_type_<?= $slotId ?>" name="slot_type">
                                        <?php foreach ($validSlotTypes as $slotType): ?>
                                            <option value="<?= h($slotType) ?>"<?= $slot['slot_type'] === $slotType ? ' selected' : '' ?>><?= h($slotType) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="field">
                                    <label for="slot_status_<?= $slotId ?>">Status</label>
                                    <select id="slot_status_<?= $slotId ?>" name="status">
                                        <?php foreach ($validSlotStatuses as $slotStatus): ?>
                                            <option value="<?= h($slotStatus) ?>"<?= $slot['status'] === $slotStatus ? ' selected' : '' ?>><?= h($slotStatus) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <button class="button button-secondary" type="submit">Save slot</button>
                            </form>
                            <form class="admin-inline-form mt-2" method="post" action="admin_slots.php" onsubmit="return confirm('Remove this slot? Slots with parking history cannot be removed.');">
                                <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="location_id" value="<?= (int) $selectedLocationId ?>">
                                <input type="hidden" name="slot_id" value="<?= $slotId ?>">
                                <button class="admin-danger-button" type="submit">Remove slot</button>
                            </form>
                        </article>
                    <?php endforeach; ?>
                <?php endif; ?>
            </section>
        </section>

        <section class="admin-form-panel mt-3" aria-labelledby="lot-layout-title">
            <div class="lot-section-heading">
                <div>
                    <p class="eyebrow">Lot layout</p>
                    <h2 id="lot-layout-title">Place slots on the lot picture</h2>
                    <p>Choose a slot, then drag a rectangle on the picture. A tap places it using the selected width and height.</p>
                </div>
                <button class="button button-secondary" id="lot-zoom-toggle" type="button" aria-pressed="false">Zoom picture</button>
            </div>

            <?php if ($slots === []): ?>
                <div class="empty-state empty-state-compact">
                    <h2>No slots to place</h2>
                    <p>Add a slot above to begin arranging the lot.</p>
                </div>
            <?php else: ?>
                <form class="admin-slot-filter" method="get" action="admin_slots.php">
                    <input type="hidden" name="location_id" value="<?= (int) $selectedLocationId ?>">
                    <div class="field">
                        <label for="placement_slot_id">Slot to place</label>
                        <select id="placement_slot_id" name="slot_id" required>
                            <?php foreach ($slots as $slot): ?>
                                <option value="<?= (int) $slot['slot_id'] ?>"<?= (int) $slot['slot_id'] === $placementSlotId ? ' selected' : '' ?>>
                                    <?= h((string) $slot['slot_number']) ?> · <?= h((string) $slot['status']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <button class="button button-secondary" type="submit">Load slot</button>
                </form>
                <div class="lot-placement-viewport" id="lot-placement-viewport">
                    <div class="lot-editor-canvas is-placement-mode" id="lot-editor-canvas" tabindex="0" aria-label="Tap or drag to set the selected slot position">
                        <img src="<?= h($lotImagePath) ?>" alt="Top-down parking lot layout for <?= h((string) $selectedLocation['location_name']) ?>" draggable="false">
                        <?php foreach ($slots as $slot): ?>
                            <?php
                            $isPlacementSlot = (int) $slot['slot_id'] === $placementSlotId;
                            if (!$isPlacementSlot && $slot['pos_x'] === null) {
                                continue;
                            }
                            $centerX = $slot['pos_x'] !== null ? (float) $slot['pos_x'] : 50.0;
                            $centerY = $slot['pos_y'] !== null ? (float) $slot['pos_y'] : 50.0;
                            $slotWidth = $slot['width'] !== null ? (float) $slot['width'] : 8.0;
                            $slotHeight = $slot['height'] !== null ? (float) $slot['height'] : 12.0;
                            $markerClass = 'lot-editor-marker lot-editor-marker--' . strtolower((string) $slot['status']);
                            if ($isPlacementSlot) {
                                $markerClass .= ' lot-editor-marker--selected';
                            }
                            ?>
                            <span
                                class="<?= h($markerClass) ?>"
                                style="left: <?= h(number_format($centerX, 2, '.', '')) ?>%; top: <?= h(number_format($centerY, 2, '.', '')) ?>%; width: <?= h(number_format($slotWidth, 2, '.', '')) ?>%; height: <?= h(number_format($slotHeight, 2, '.', '')) ?>%;"
                                <?= $isPlacementSlot ? 'id="lot-placement-draft"' : '' ?>
                                aria-label="<?= h((string) $slot['slot_number'] . ', ' . (string) $slot['status']) ?>"
                            ><strong><?= h((string) $slot['slot_number']) ?></strong><span><?= h((string) $slot['status']) ?></span></span>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php if (!$hasCustomLotImage): ?>
                    <p class="field-hint mt-2">This is the built-in placeholder drawing. Upload a top-down JPG or PNG from Parking Locations to use your lot image.</p>
                <?php endif; ?>
                <form class="lot-placement-tools" id="lot-placement-form" method="post" action="admin_slots.php">
                    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                    <input type="hidden" name="action" value="position">
                    <input type="hidden" name="location_id" value="<?= (int) $selectedLocationId ?>">
                    <input type="hidden" name="slot_id" value="<?= $placementSlotId ?>">
                    <input type="hidden" name="pos_x" id="placement-pos-x" value="<?= $placementSlot['pos_x'] !== null ? h((string) $placementSlot['pos_x']) : '' ?>">
                    <input type="hidden" name="pos_y" id="placement-pos-y" value="<?= $placementSlot['pos_y'] !== null ? h((string) $placementSlot['pos_y']) : '' ?>">
                    <div class="lot-placement-fields">
                        <div class="field lot-placement-slot">
                            <label for="placement-selected-name">Selected slot</label>
                            <input id="placement-selected-name" type="text" value="<?= h((string) $placementSlot['slot_number'] . ' · ' . (string) $placementSlot['status']) ?>" readonly>
                        </div>
                        <div class="field">
                            <label for="placement-width">Width (%)</label>
                            <input id="placement-width" name="slot_width" type="number" min="0.5" max="100" step="0.01" value="<?= $placementSlot['width'] !== null ? h((string) $placementSlot['width']) : '8.00' ?>" required>
                        </div>
                        <div class="field">
                            <label for="placement-height">Height (%)</label>
                            <input id="placement-height" name="slot_height" type="number" min="0.5" max="100" step="0.01" value="<?= $placementSlot['height'] !== null ? h((string) $placementSlot['height']) : '12.00' ?>" required>
                        </div>
                        <button class="button button-primary" type="submit">Save slot placement</button>
                    </div>
                    <p class="field-hint mt-2">Position, width, and height are stored as percentages of the picture, so they scale on different screens.</p>
                </form>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</main>
<?php if ($placementSlot !== null): ?><script src="assets/js/lot-editor.js" defer></script><?php endif; ?>
<?php require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
