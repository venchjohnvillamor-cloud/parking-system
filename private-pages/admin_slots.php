<?php

declare(strict_types=1);

require __DIR__ . DIRECTORY_SEPARATOR . 'app_bootstrap.php';
require_once APP_ROOT . DIRECTORY_SEPARATOR . 'system_settings.php';
require_once APP_ROOT . DIRECTORY_SEPARATOR . 'parking_slots.php';
require_role('admin');

$settings = load_parkwise_system_settings($pdo);
$maxSlotsPerLocation = $settings['max_slots_per_location'];
$validSlotTypes = ['Regular', 'Motorcycle', 'PWD'];
$validSlotStatuses = ['Available', 'Occupied', 'Reserved', 'Maintenance'];
$errors = [];
$notice = '';
$action = '';
$slotFormValues = [
    'slot_id' => '',
    'slot_number' => '',
    'floor' => '',
    'slot_type' => 'Regular',
    'status' => 'Available',
];
$bulkFormValues = [
    'prefix' => 'A-',
    'start_number' => '1',
    'end_number' => '20',
    'floor' => '',
    'slot_type' => 'Regular',
    'status' => 'Available',
];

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
        $slotFormValues = [
            'slot_id' => post_string('slot_id'),
            'slot_number' => $slotNumber,
            'floor' => $floor,
            'slot_type' => $slotType,
            'status' => $slotStatus,
        ];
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
            }
        }

        if ($errors === []) {
            try {
                $pdo->beginTransaction();
                $lockLocation = $pdo->prepare(
                    'SELECT location_id FROM parking_locations
                    WHERE location_id = :location_id
                    FOR UPDATE'
                );
                $lockLocation->execute(['location_id' => $selectedLocationId]);
                if ($lockLocation->fetchColumn() === false) {
                    $pdo->rollBack();
                    $errors[] = 'That parking location no longer exists. Refresh and try again.';
                } elseif ($action === 'add') {
                    $countSlots = $pdo->prepare(
                        'SELECT COUNT(*) FROM parking_slots WHERE location_id = :location_id'
                    );
                    $countSlots->execute(['location_id' => $selectedLocationId]);
                    $slotCount = (int) $countSlots->fetchColumn();
                    if (location_slots_remaining($slotCount, $maxSlotsPerLocation) === 0) {
                        $pdo->rollBack();
                        $errors[] = 'This location is full (' . $slotCount . ' of '
                            . $maxSlotsPerLocation . ' slots). Remove an unused slot before adding another.';
                    } else {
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
                } else {
                    $existingSlot = $pdo->prepare(
                        'SELECT slot_id FROM parking_slots
                        WHERE slot_id = :slot_id AND location_id = :location_id
                        FOR UPDATE'
                    );
                    $existingSlot->execute([
                        'slot_id' => (int) $slotId,
                        'location_id' => $selectedLocationId,
                    ]);
                    if ($existingSlot->fetchColumn() === false) {
                        $pdo->rollBack();
                        $errors[] = 'That slot no longer exists in this location. Refresh and try again.';
                    } else {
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
                    }
                }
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
    } elseif ($action === 'bulk' && $errors === []) {
        $prefix = strtoupper(trim(post_string('prefix')));
        $startValue = trim(post_string('start_number'));
        $endValue = trim(post_string('end_number'));
        $floor = trim(post_string('floor'));
        $slotType = post_string('slot_type');
        $slotStatus = post_string('status');
        $bulkFormValues = [
            'prefix' => $prefix,
            'start_number' => $startValue,
            'end_number' => $endValue,
            'floor' => $floor,
            'slot_type' => $slotType,
            'status' => $slotStatus,
        ];

        if ($prefix !== '' && preg_match('/^[A-Za-z0-9_-]+$/', $prefix) !== 1) {
            $errors[] = 'Use only letters, numbers, dashes, or underscores in the prefix.';
        }
        if (
            strlen($startValue) > 9
            || strlen($endValue) > 9
            || !ctype_digit($startValue)
            || !ctype_digit($endValue)
        ) {
            $errors[] = 'Enter a valid start and end number.';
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

        $slotNumbers = [];
        if (
            $errors === []
            && (int) $endValue < (int) $startValue
        ) {
            $errors[] = 'The end number must be greater than or equal to the start number.';
        }
        if ($errors === []) {
            $slotCount = (int) $endValue - (int) $startValue + 1;
            if ($slotCount > 200) {
                $errors[] = 'You can add up to 200 slots in one submission.';
            } else {
                $numberWidth = max(strlen($startValue), strlen($endValue));
                for ($number = (int) $startValue; $number <= (int) $endValue; $number++) {
                    $slotNumber = $prefix . str_pad((string) $number, $numberWidth, '0', STR_PAD_LEFT);
                    if (!slot_number_is_valid($slotNumber)) {
                        $errors[] = 'The generated slot numbers must be up to 32 letters, numbers, dashes, or underscores.';
                        break;
                    }
                    $slotNumbers[] = $slotNumber;
                }
            }
        }

        if ($errors === []) {
            try {
                $pdo->beginTransaction();
                $lockLocation = $pdo->prepare(
                    'SELECT location_id FROM parking_locations
                    WHERE location_id = :location_id
                    FOR UPDATE'
                );
                $lockLocation->execute(['location_id' => $selectedLocationId]);
                if ($lockLocation->fetchColumn() === false) {
                    $pdo->rollBack();
                    $errors[] = 'That parking location no longer exists. Refresh and try again.';
                } else {
                    $countSlots = $pdo->prepare(
                        'SELECT COUNT(*) FROM parking_slots WHERE location_id = :location_id'
                    );
                    $countSlots->execute(['location_id' => $selectedLocationId]);
                    $slotCount = (int) $countSlots->fetchColumn();
                    $placeholders = implode(', ', array_fill(0, count($slotNumbers), '?'));
                    $existingQuery = $pdo->prepare(
                        'SELECT slot_number FROM parking_slots
                        WHERE location_id = ? AND slot_number IN (' . $placeholders . ')
                        FOR UPDATE'
                    );
                    $existingQuery->execute(array_merge([$selectedLocationId], $slotNumbers));
                    $existingNumbers = array_fill_keys(
                        array_map('strtoupper', $existingQuery->fetchAll(PDO::FETCH_COLUMN)),
                        true
                    );
                    $newNumbers = array_values(array_filter(
                        $slotNumbers,
                        static fn(string $number): bool => !isset($existingNumbers[strtoupper($number)])
                    ));
                    $skippedCount = count($slotNumbers) - count($newNumbers);
                    $remainingSlots = location_slots_remaining($slotCount, $maxSlotsPerLocation);
                    if (count($newNumbers) > $remainingSlots) {
                        $pdo->rollBack();
                        $errors[] = 'This request would add ' . count($newNumbers) . ' new slots, but only '
                            . $remainingSlots . ' of ' . $maxSlotsPerLocation
                            . ' slots remain after skipping existing numbers. No slots were added.';
                    } else {
                        $insert = $pdo->prepare(
                            'INSERT INTO parking_slots (location_id, slot_number, floor, slot_type, status)
                            VALUES (:location_id, :slot_number, :floor, :slot_type, :status)'
                        );
                        foreach ($newNumbers as $slotNumber) {
                            $insert->execute([
                                'location_id' => $selectedLocationId,
                                'slot_number' => $slotNumber,
                                'floor' => $floor,
                                'slot_type' => $slotType,
                                'status' => $slotStatus,
                            ]);
                        }
                        if ($newNumbers !== []) {
                            record_activity($pdo, $actorId, 'slots_bulk_created');
                        }
                        $addedCount = count($newNumbers);
                        $pdo->commit();
                        redirect(
                            'admin_slots.php?location_id=' . (int) $selectedLocationId
                            . '&bulk_added=' . $addedCount . '&bulk_skipped=' . $skippedCount
                        );
                    }
                }
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($exception instanceof PDOException && $exception->getCode() === '23000') {
                    $errors[] = 'A slot number was added at this location during submission. Refresh and try again.';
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
                $lockLocation = $pdo->prepare(
                    'SELECT location_id FROM parking_locations
                    WHERE location_id = :location_id
                    FOR UPDATE'
                );
                $lockLocation->execute(['location_id' => $selectedLocationId]);
                if ($lockLocation->fetchColumn() === false) {
                    $pdo->rollBack();
                    $errors[] = 'That parking location no longer exists. Refresh and try again.';
                } else {
                    $slotCheck = $pdo->prepare(
                        'SELECT status,
                            EXISTS (SELECT 1 FROM parking_sessions ps WHERE ps.slot_id = parking_slots.slot_id) AS has_sessions,
                            EXISTS (SELECT 1 FROM reservations r WHERE r.slot_id = parking_slots.slot_id) AS has_reservations
                        FROM parking_slots
                        WHERE slot_id = :slot_id AND location_id = :location_id
                        FOR UPDATE'
                    );
                    $slotCheck->execute([
                        'slot_id' => $slotId,
                        'location_id' => $selectedLocationId,
                    ]);
                    $slotToRemove = $slotCheck->fetch();
                    if ($slotToRemove === false) {
                        $pdo->rollBack();
                        $errors[] = 'That slot no longer exists. Refresh and try again.';
                    } elseif (
                        $slotToRemove['status'] === 'Occupied'
                        || (int) $slotToRemove['has_sessions'] === 1
                        || (int) $slotToRemove['has_reservations'] === 1
                    ) {
                        $pdo->rollBack();
                        if ($slotToRemove['status'] === 'Occupied') {
                            $errors[] = 'This slot is Occupied and cannot be removed.';
                        }
                        if ((int) $slotToRemove['has_sessions'] === 1) {
                            $errors[] = 'This slot has parking sessions and cannot be removed.';
                        }
                        if ((int) $slotToRemove['has_reservations'] === 1) {
                            $errors[] = 'This slot has reservations and cannot be removed.';
                        }
                    } else {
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
                    }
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
    } elseif (!in_array($action, ['add', 'update', 'bulk', 'delete'], true)) {
        $errors[] = 'Choose a valid slot action.';
    }
}

if (isset($_GET['bulk_added'], $_GET['bulk_skipped'])) {
    $notice = (int) $_GET['bulk_added'] . ' slots added; ' . (int) $_GET['bulk_skipped'] . ' skipped because they already exist.';
} elseif (isset($_GET['created'])) {
    $notice = 'Parking slot added.';
} elseif (isset($_GET['updated'])) {
    $notice = 'Slot details updated.';
} elseif (isset($_GET['deleted'])) {
    $notice = 'Parking slot removed.';
}

$selectedLocation = null;
$slotRows = [];
$summary = ['total' => 0, 'Available' => 0, 'Occupied' => 0, 'Reserved' => 0, 'Maintenance' => 0];
$filterSlotNumber = is_string($_GET['slot_number'] ?? null) ? trim($_GET['slot_number']) : '';
$filterFloor = is_string($_GET['floor'] ?? null) ? trim($_GET['floor']) : '';
$filterType = is_string($_GET['slot_type'] ?? null) && in_array($_GET['slot_type'], $validSlotTypes, true)
    ? $_GET['slot_type'] : '';
$filterStatus = is_string($_GET['status'] ?? null) && in_array($_GET['status'], $validSlotStatuses, true)
    ? $_GET['status'] : '';
$pageSize = 20;
$page = max(1, filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 1);
if ($selectedLocationId !== null) {
    $locationQuery = $pdo->prepare(
        'SELECT location_id, location_name
        FROM parking_locations WHERE location_id = :location_id'
    );
    $locationQuery->execute(['location_id' => $selectedLocationId]);
    $selectedLocation = $locationQuery->fetch();
    if ($selectedLocation !== false) {
        $summaryQuery = $pdo->prepare(
            'SELECT COUNT(*) AS total,
                COUNT(CASE WHEN status = \'Available\' THEN 1 END) AS available,
                COUNT(CASE WHEN status = \'Occupied\' THEN 1 END) AS occupied,
                COUNT(CASE WHEN status = \'Reserved\' THEN 1 END) AS reserved,
                COUNT(CASE WHEN status = \'Maintenance\' THEN 1 END) AS maintenance
            FROM parking_slots WHERE location_id = :location_id'
        );
        $summaryQuery->execute(['location_id' => $selectedLocationId]);
        $summaryRow = $summaryQuery->fetch();
        $summary = [
            'total' => (int) $summaryRow['total'],
            'Available' => (int) $summaryRow['available'],
            'Occupied' => (int) $summaryRow['occupied'],
            'Reserved' => (int) $summaryRow['reserved'],
            'Maintenance' => (int) $summaryRow['maintenance'],
        ];

        $where = ['location_id = :location_id'];
        $filterParams = ['location_id' => $selectedLocationId];
        if ($filterSlotNumber !== '') {
            $where[] = 'slot_number LIKE :slot_number';
            $filterParams['slot_number'] = '%' . $filterSlotNumber . '%';
        }
        if ($filterFloor !== '') {
            $where[] = 'COALESCE(floor, \'\') LIKE :floor';
            $filterParams['floor'] = '%' . $filterFloor . '%';
        }
        if ($filterType !== '') {
            $where[] = 'slot_type = :slot_type';
            $filterParams['slot_type'] = $filterType;
        }
        if ($filterStatus !== '') {
            $where[] = 'status = :status';
            $filterParams['status'] = $filterStatus;
        }
        $whereSql = implode(' AND ', $where);
        $matchingCountQuery = $pdo->prepare('SELECT COUNT(*) FROM parking_slots WHERE ' . $whereSql);
        $matchingCountQuery->execute($filterParams);
        $matchingCount = (int) $matchingCountQuery->fetchColumn();
        $pageCount = max(1, (int) ceil($matchingCount / $pageSize));
        $page = min($page, $pageCount);
        $slotRowsQuery = $pdo->prepare(
            'SELECT slot_id, slot_number, floor, slot_type, status,
                EXISTS (SELECT 1 FROM parking_sessions ps WHERE ps.slot_id = parking_slots.slot_id) AS has_sessions,
                EXISTS (SELECT 1 FROM reservations r WHERE r.slot_id = parking_slots.slot_id) AS has_reservations
            FROM parking_slots
            WHERE ' . $whereSql . '
            ORDER BY slot_number, slot_id
            LIMIT :page_size OFFSET :offset'
        );
        foreach ($filterParams as $key => $value) {
            $slotRowsQuery->bindValue(':' . $key, $value);
        }
        $slotRowsQuery->bindValue(':page_size', $pageSize, PDO::PARAM_INT);
        $slotRowsQuery->bindValue(':offset', ($page - 1) * $pageSize, PDO::PARAM_INT);
        $slotRowsQuery->execute();
        $slotRows = $slotRowsQuery->fetchAll();

    } else {
        $selectedLocation = null;
    }
}

$queryFilters = [
    'location_id' => $selectedLocationId,
    'slot_number' => $filterSlotNumber,
    'floor' => $filterFloor,
    'slot_type' => $filterType,
    'status' => $filterStatus,
];
$paginationBase = http_build_query(array_filter(
    $queryFilters,
    static fn(mixed $value): bool => $value !== null && $value !== ''
));
$modalAction = in_array($action, ['add', 'update', 'bulk', 'delete'], true) && $errors !== [];
$slotCapacity = $summary['total'] . ' / ' . $maxSlotsPerLocation . ' slots';
$remainingSlots = location_slots_remaining($summary['total'], $maxSlotsPerLocation);
$isLocationFull = $remainingSlots === 0;

$pageTitle = 'Parking Slots';
$adminLayout = true;
$adminSection = 'slots';
require APP_ROOT . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'header.php';
?>
<main class="admin-page-content">
    <div class="slots-toolbar">
        <h1>Parking slots</h1>
        <?php if ($locations !== []): ?>
            <form class="slots-location-switcher" id="location-switcher" method="get" action="admin_slots.php">
                <label class="visually-hidden" for="location_filter">Parking location</label>
                <select class="form-select form-select-sm" id="location_filter" name="location_id" required>
                    <?php foreach ($locations as $location): ?>
                        <option value="<?= (int) $location['location_id'] ?>"<?= (int) $location['location_id'] === $selectedLocationId ? ' selected' : '' ?>><?= h((string) $location['location_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </form>
            <div class="slots-toolbar-actions">
                <span class="slot-capacity-count" id="slot-capacity" data-full="<?= $isLocationFull ? '1' : '0' ?>"><?= h($slotCapacity) ?></span>
                <button class="button button-primary button-small" type="button" data-open-slot-form<?= $isLocationFull ? ' disabled aria-disabled="true"' : '' ?>>Add slot</button>
                <button class="button button-secondary button-small" type="button" data-open-bulk-form<?= $isLocationFull ? ' disabled aria-disabled="true"' : '' ?>>Bulk add</button>
            </div>
        <?php endif; ?>
    </div>

    <?php if ($notice !== ''): ?><div class="form-success slots-notice" role="status"><?= h($notice) ?></div><?php endif; ?>
    <?php if ($errors !== [] && !$modalAction): ?>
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
        <section class="slot-summary-chips" aria-label="Slot summary for <?= h((string) $selectedLocation['location_name']) ?>">
            <?php foreach (['Total' => $summary['total'], 'Available' => $summary['Available'], 'Occupied' => $summary['Occupied'], 'Reserved' => $summary['Reserved'], 'Maintenance' => $summary['Maintenance']] as $label => $count): ?>
                <div class="slot-summary-chip slot-summary-chip--<?= strtolower($label) ?>">
                    <span><?= h($label) ?></span><strong><?= $count ?></strong>
                </div>
            <?php endforeach; ?>
        </section>

        <section class="admin-card slot-table-panel" aria-labelledby="slot-list-title">
            <div class="slot-table-heading">
                <div>
                    <h2 id="slot-list-title"><?= h((string) $selectedLocation['location_name']) ?> slots</h2>
                    <span><?= $matchingCount ?> matching <?= $matchingCount === 1 ? 'slot' : 'slots' ?> · <?= h($slotCapacity) ?></span>
                </div>
                <fieldset class="slot-view-toggle" aria-label="Slot display">
                    <label>
                        <input type="radio" name="slot_display" id="slot-display-table" checked>
                        <span><i class="bi bi-list-ul" aria-hidden="true"></i> Table</span>
                    </label>
                    <label>
                        <input type="radio" name="slot_display" id="slot-display-grid">
                        <span><i class="bi bi-grid-3x3-gap" aria-hidden="true"></i> Grid</span>
                    </label>
                </fieldset>
            </div>
            <form class="slot-filters" method="get" action="admin_slots.php">
                <input type="hidden" name="location_id" value="<?= (int) $selectedLocationId ?>">
                <div>
                    <label class="visually-hidden" for="filter-slot-number">Slot number</label>
                    <input class="form-control form-control-sm" id="filter-slot-number" name="slot_number" type="search" value="<?= h($filterSlotNumber) ?>" placeholder="Slot number">
                </div>
                <div>
                    <label class="visually-hidden" for="filter-floor">Floor</label>
                    <input class="form-control form-control-sm" id="filter-floor" name="floor" type="search" value="<?= h($filterFloor) ?>" placeholder="Floor">
                </div>
                <div>
                    <label class="visually-hidden" for="filter-type">Type</label>
                    <select class="form-select form-select-sm" id="filter-type" name="slot_type">
                        <option value="">All types</option>
                        <?php foreach ($validSlotTypes as $slotType): ?><option value="<?= h($slotType) ?>"<?= $filterType === $slotType ? ' selected' : '' ?>><?= h($slotType) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="visually-hidden" for="filter-status">Status</label>
                    <select class="form-select form-select-sm" id="filter-status" name="status">
                        <option value="">All statuses</option>
                        <?php foreach ($validSlotStatuses as $slotStatus): ?><option value="<?= h($slotStatus) ?>"<?= $filterStatus === $slotStatus ? ' selected' : '' ?>><?= h($slotStatus) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <button class="btn btn-success btn-sm" type="submit">Filter</button>
                <a class="btn btn-outline-secondary btn-sm" href="admin_slots.php?location_id=<?= (int) $selectedLocationId ?>">Clear</a>
            </form>
            <?php if ($slotRows === []): ?>
                <div class="empty-state empty-state-compact">
                    <h2><?= $summary['total'] === 0 ? 'No slots at this location' : 'No slots match these filters' ?></h2>
                    <p><?= $summary['total'] === 0 ? 'Add a slot to begin managing this location.' : 'Try changing or clearing the filters.' ?></p>
                </div>
            <?php else: ?>
                <div class="slot-view-table">
                <div class="table-responsive slot-table-wrap">
                    <table class="table table-sm align-middle slot-table">
                        <thead>
                            <tr><th scope="col">Slot number</th><th scope="col">Floor</th><th scope="col">Type</th><th scope="col">Status</th><th scope="col">Actions</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($slotRows as $slot): ?>
                                <?php
                                $slotId = (int) $slot['slot_id'];
                                $statusClass = strtolower((string) $slot['status']);
                                ?>
                                <tr>
                                    <td data-label="Slot number"><strong><?= h((string) $slot['slot_number']) ?></strong></td>
                                    <td data-label="Floor"><?= h($slot['floor'] !== null ? (string) $slot['floor'] : '—') ?></td>
                                    <td data-label="Type"><?= h((string) $slot['slot_type']) ?></td>
                                    <td data-label="Status"><span class="slot-status-badge slot-status-badge--<?= h($statusClass) ?>"><?= h((string) $slot['status']) ?></span></td>
                                    <td data-label="Actions" class="slot-row-actions">
                                        <button class="btn btn-outline-secondary btn-sm" type="button" data-edit-slot
                                            data-slot-id="<?= $slotId ?>"
                                            data-slot-number="<?= h((string) $slot['slot_number']) ?>"
                                            data-floor="<?= h($slot['floor'] !== null ? (string) $slot['floor'] : '') ?>"
                                            data-slot-type="<?= h((string) $slot['slot_type']) ?>"
                                            data-status="<?= h((string) $slot['status']) ?>">Edit</button>
                                        <button class="btn btn-outline-danger btn-sm" type="button" data-remove-slot
                                            data-slot-id="<?= $slotId ?>"
                                            data-slot-number="<?= h((string) $slot['slot_number']) ?>"
                                            data-status="<?= h((string) $slot['status']) ?>"
                                            data-has-sessions="<?= (int) $slot['has_sessions'] ?>"
                                            data-has-reservations="<?= (int) $slot['has_reservations'] ?>"
                                            aria-label="Remove slot <?= h((string) $slot['slot_number']) ?>">Remove</button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <nav class="slot-pagination" aria-label="Slot pages">
                    <span>Page <?= $page ?> of <?= $pageCount ?></span>
                    <div>
                        <?php if ($page > 1): ?><a class="btn btn-outline-secondary btn-sm" href="admin_slots.php?<?= h($paginationBase) ?>&amp;page=<?= $page - 1 ?>">Previous</a><?php endif; ?>
                        <?php if ($page < $pageCount): ?><a class="btn btn-outline-secondary btn-sm" href="admin_slots.php?<?= h($paginationBase) ?>&amp;page=<?= $page + 1 ?>">Next</a><?php endif; ?>
                    </div>
                </nav>
                </div>
                <div class="slot-view-grid">
                    <?php
                    $slotsByFloor = [];
                    foreach ($slotRows as $slot) {
                        $floorLabel = $slot['floor'] !== null && $slot['floor'] !== ''
                            ? (string) $slot['floor']
                            : 'Unassigned floor';
                        $slotsByFloor[$floorLabel][] = $slot;
                    }
                    ?>
                    <?php $floorGroupIndex = 0; ?>
                    <?php foreach ($slotsByFloor as $floorLabel => $floorSlots): ?>
                        <?php $floorGroupIndex++; ?>
                        <section class="slot-floor-group" aria-labelledby="slot-floor-<?= $floorGroupIndex ?>">
                            <h3 id="slot-floor-<?= $floorGroupIndex ?>">
                                <?= h($floorLabel) ?><span><?= count($floorSlots) ?></span>
                            </h3>
                            <div class="slot-grid-tiles">
                                <?php foreach ($floorSlots as $slot): ?>
                                    <button class="slot-grid-tile slot-grid-tile--<?= h(strtolower((string) $slot['status'])) ?>" type="button" data-edit-slot
                                        data-slot-id="<?= (int) $slot['slot_id'] ?>"
                                        data-slot-number="<?= h((string) $slot['slot_number']) ?>"
                                        data-floor="<?= h($slot['floor'] !== null ? (string) $slot['floor'] : '') ?>"
                                        data-slot-type="<?= h((string) $slot['slot_type']) ?>"
                                        data-status="<?= h((string) $slot['status']) ?>">
                                        <strong><?= h((string) $slot['slot_number']) ?></strong>
                                        <span><?= h((string) $slot['status']) ?></span>
                                    </button>
                                <?php endforeach; ?>
                            </div>
                        </section>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

        <dialog class="slot-dialog" id="slot-form-dialog" aria-labelledby="slot-form-title"<?= $modalAction && in_array($action, ['add', 'update'], true) ? ' data-open-on-load' : '' ?>>
            <div class="slot-dialog-heading">
                <h2 id="slot-form-title"><?= $action === 'update' && $modalAction ? 'Edit slot' : 'Add slot' ?></h2>
                <button class="slot-dialog-close" type="button" data-close-dialog aria-label="Close">×</button>
            </div>
            <form method="post" action="admin_slots.php" id="slot-form">
                <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                <input type="hidden" name="action" id="slot-form-action" value="<?= $action === 'update' && $modalAction ? 'update' : 'add' ?>">
                <input type="hidden" name="location_id" value="<?= (int) $selectedLocationId ?>">
                <input type="hidden" name="slot_id" id="slot-form-id" value="<?= h((string) $slotFormValues['slot_id']) ?>">
                <?php if ($modalAction && in_array($action, ['add', 'update'], true) && $errors !== []): ?>
                    <div class="alert alert-danger py-2 small" role="alert"><ul class="mb-0"><?php foreach ($errors as $error): ?><li><?= h($error) ?></li><?php endforeach; ?></ul></div>
                <?php endif; ?>
                <p class="field-hint">Location capacity: <?= h($slotCapacity) ?><?= $isLocationFull ? ' · full' : '' ?></p>
                <div class="slot-dialog-grid">
                    <div>
                        <label class="form-label" for="slot-form-number">Slot number</label>
                        <input class="form-control form-control-sm" id="slot-form-number" name="slot_number" type="text" maxlength="32" pattern="[A-Za-z0-9][A-Za-z0-9_-]*" value="<?= h((string) $slotFormValues['slot_number']) ?>" placeholder="A-01" required>
                    </div>
                    <div>
                        <label class="form-label" for="slot-form-floor">Floor <span class="text-secondary">(optional)</span></label>
                        <input class="form-control form-control-sm" id="slot-form-floor" name="floor" type="text" maxlength="20" value="<?= h((string) $slotFormValues['floor']) ?>" placeholder="Level 1">
                    </div>
                    <div>
                        <label class="form-label" for="slot-form-type">Type</label>
                        <select class="form-select form-select-sm" id="slot-form-type" name="slot_type" required>
                            <?php foreach ($validSlotTypes as $slotType): ?><option value="<?= h($slotType) ?>"<?= $slotFormValues['slot_type'] === $slotType ? ' selected' : '' ?>><?= h($slotType) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label class="form-label" for="slot-form-status">Status</label>
                        <select class="form-select form-select-sm" id="slot-form-status" name="status" required>
                            <?php foreach ($validSlotStatuses as $slotStatus): ?><option value="<?= h($slotStatus) ?>"<?= $slotFormValues['status'] === $slotStatus ? ' selected' : '' ?>><?= h($slotStatus) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="slot-dialog-actions">
                    <button class="btn btn-outline-secondary btn-sm" type="button" data-close-dialog>Cancel</button>
                    <button class="button button-primary button-small" type="submit" id="slot-form-submit"<?= $isLocationFull && !($action === 'update' && $modalAction) ? ' disabled aria-disabled="true"' : '' ?>><?= $action === 'update' && $modalAction ? 'Save changes' : 'Add slot' ?></button>
                </div>
            </form>
        </dialog>

        <dialog class="slot-dialog" id="bulk-form-dialog" aria-labelledby="bulk-form-title"<?= $modalAction && $action === 'bulk' ? ' data-open-on-load' : '' ?>>
            <div class="slot-dialog-heading">
                <h2 id="bulk-form-title">Bulk add slots</h2>
                <button class="slot-dialog-close" type="button" data-close-dialog aria-label="Close">×</button>
            </div>
            <form method="post" action="admin_slots.php" id="bulk-form">
                <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                <input type="hidden" name="action" value="bulk">
                <input type="hidden" name="location_id" value="<?= (int) $selectedLocationId ?>">
                <?php if ($modalAction && $action === 'bulk' && $errors !== []): ?>
                    <div class="alert alert-danger py-2 small" role="alert"><ul class="mb-0"><?php foreach ($errors as $error): ?><li><?= h($error) ?></li><?php endforeach; ?></ul></div>
                <?php endif; ?>
                <div class="slot-dialog-grid">
                    <div>
                        <label class="form-label" for="bulk-prefix">Prefix</label>
                        <input class="form-control form-control-sm" id="bulk-prefix" name="prefix" type="text" maxlength="31" value="<?= h((string) $bulkFormValues['prefix']) ?>" placeholder="A-">
                    </div>
                    <div>
                        <label class="form-label" for="bulk-floor">Floor</label>
                        <input class="form-control form-control-sm" id="bulk-floor" name="floor" type="text" maxlength="20" value="<?= h((string) $bulkFormValues['floor']) ?>" placeholder="Level 1">
                    </div>
                    <div>
                        <label class="form-label" for="bulk-start">Start number</label>
                        <input class="form-control form-control-sm" id="bulk-start" name="start_number" type="number" min="0" max="999999999" value="<?= h((string) $bulkFormValues['start_number']) ?>" required>
                    </div>
                    <div>
                        <label class="form-label" for="bulk-end">End number</label>
                        <input class="form-control form-control-sm" id="bulk-end" name="end_number" type="number" min="0" max="999999999" value="<?= h((string) $bulkFormValues['end_number']) ?>" required>
                    </div>
                    <div>
                        <label class="form-label" for="bulk-type">Type</label>
                        <select class="form-select form-select-sm" id="bulk-type" name="slot_type" required>
                            <?php foreach ($validSlotTypes as $slotType): ?><option value="<?= h($slotType) ?>"<?= $bulkFormValues['slot_type'] === $slotType ? ' selected' : '' ?>><?= h($slotType) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label class="form-label" for="bulk-status">Status</label>
                        <select class="form-select form-select-sm" id="bulk-status" name="status" required>
                            <?php foreach ($validSlotStatuses as $slotStatus): ?><option value="<?= h($slotStatus) ?>"<?= $bulkFormValues['status'] === $slotStatus ? ' selected' : '' ?>><?= h($slotStatus) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <p class="bulk-preview" id="bulk-preview" aria-live="polite"></p>
                <p class="field-hint"><?= $summary['total'] ?> of <?= $maxSlotsPerLocation ?> slots used, <?= $remainingSlots ?> left. Up to 200 slots per submission; existing slot numbers are skipped.</p>
                <div class="slot-dialog-actions">
                    <button class="btn btn-outline-secondary btn-sm" type="button" data-close-dialog>Cancel</button>
                    <button class="button button-primary button-small" type="submit"<?= $isLocationFull ? ' disabled aria-disabled="true"' : '' ?>>Add slots</button>
                </div>
            </form>
        </dialog>

        <dialog class="slot-dialog slot-remove-dialog" id="remove-dialog" aria-labelledby="remove-title"<?= $modalAction && $action === 'delete' ? ' data-open-on-load' : '' ?>>
            <div class="slot-dialog-heading">
                <h2 id="remove-title">Remove slot</h2>
                <button class="slot-dialog-close" type="button" data-close-dialog aria-label="Close">×</button>
            </div>
            <p id="remove-confirmation">Remove this slot?</p>
            <ul class="alert alert-danger py-2 small" id="remove-reasons" hidden></ul>
            <form method="post" action="admin_slots.php" id="remove-form">
                <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="location_id" value="<?= (int) $selectedLocationId ?>">
                <input type="hidden" name="slot_id" id="remove-slot-id" value="<?= h(post_string('slot_id')) ?>">
                <?php if ($modalAction && $action === 'delete' && $errors !== []): ?>
                    <div class="alert alert-danger py-2 small" role="alert"><ul class="mb-0"><?php foreach ($errors as $error): ?><li><?= h($error) ?></li><?php endforeach; ?></ul></div>
                <?php endif; ?>
                <div class="slot-dialog-actions">
                    <button class="btn btn-outline-secondary btn-sm" type="button" data-close-dialog>Cancel</button>
                    <button class="btn btn-danger btn-sm" type="submit" id="remove-submit">Remove</button>
                </div>
            </form>
        </dialog>

    <?php endif; ?>
</main>
<script src="assets/js/admin-slots.js" defer></script>
<?php require APP_ROOT . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
