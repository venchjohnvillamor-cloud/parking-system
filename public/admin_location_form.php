<?php

declare(strict_types=1);

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'bootstrap.php';
require_role('admin');

function location_form_time_is_valid(string $time): bool
{
    return preg_match('/\A(?:[01]\d|2[0-3]):[0-5]\d\z/', $time) === 1;
}

$errors = [];
$validParkingTypes = [
    'Open Lot',
    'Shopping Center',
    'Street',
    'Multi-Level Building',
    'Hospital',
];
$fields = [
    'location_name' => '',
    'location_code' => '',
    'address' => '',
    'parking_type' => 'Open Lot',
    'opening_time' => '06:00',
    'closing_time' => '22:00',
    'status' => 'Active',
    'latitude' => '',
    'longitude' => '',
];
$locationId = null;
$formLoadFailed = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedLocationId = $_POST['location_id'] ?? null;
    $idWasProvided = !is_string($postedLocationId)
        || !array_key_exists('location_id', $_POST)
        || $postedLocationId !== '';
    $rawLocationId = is_string($postedLocationId) ? $postedLocationId : '';
} else {
    $idWasProvided = array_key_exists('id', $_GET);
    $rawLocationId = is_string($_GET['id'] ?? null) ? $_GET['id'] : '';
}

if ($idWasProvided) {
    $parsedLocationId = filter_var($rawLocationId, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1],
    ]);
    if ($parsedLocationId === false) {
        $errors[] = 'Choose a valid parking location.';
        $formLoadFailed = true;
    } else {
        $locationId = (int) $parsedLocationId;
        $locationQuery = $pdo->prepare(
            'SELECT location_name, location_code, address, parking_type,
                opening_time, closing_time, status, latitude, longitude
            FROM parking_locations
            WHERE location_id = :location_id'
        );
        $locationQuery->execute(['location_id' => $locationId]);
        $location = $locationQuery->fetch();
        if ($location === false) {
            $errors[] = 'That location no longer exists. Return to the locations list.';
            $formLoadFailed = true;
        } elseif ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            foreach ($fields as $field => $default) {
                if ($field === 'opening_time' || $field === 'closing_time') {
                    $fields[$field] = substr((string) $location[$field], 0, 5);
                } elseif ($field === 'latitude' || $field === 'longitude') {
                    $fields[$field] = $location[$field] === null
                        ? ''
                        : (string) $location[$field];
                } else {
                    $fields[$field] = (string) $location[$field];
                }
            }
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_is_valid($_POST['csrf_token'] ?? null)) {
        csrf_failure();
    }

    if (post_string('action') !== 'save') {
        $errors[] = 'Choose a valid location action.';
    }

    $fields['location_name'] = trim(post_string('location_name'));
    $fields['location_code'] = strtoupper(trim(post_string('location_code')));
    $fields['address'] = trim(post_string('address'));
    $fields['parking_type'] = post_string('parking_type');
    $fields['opening_time'] = post_string('opening_time');
    $fields['closing_time'] = post_string('closing_time');
    $fields['status'] = post_string('status');
    $fields['latitude'] = trim(post_string('latitude'));
    $fields['longitude'] = trim(post_string('longitude'));

    if ($fields['location_name'] === '' || mb_strlen($fields['location_name']) > 150) {
        $errors[] = 'Enter a location name up to 150 characters.';
    }
    if (
        $fields['location_code'] === ''
        || strlen($fields['location_code']) > 20
        || preg_match('/\A[A-Z0-9][A-Z0-9_-]*\z/', $fields['location_code']) !== 1
    ) {
        $errors[] = 'Use a location code of up to 20 letters, numbers, dashes, or underscores.';
    }
    if ($fields['address'] === '' || mb_strlen($fields['address']) > 255) {
        $errors[] = 'Enter an address up to 255 characters.';
    }
    if (!in_array($fields['parking_type'], $validParkingTypes, true)) {
        $errors[] = 'Choose a valid parking type.';
    }
    if (
        !location_form_time_is_valid($fields['opening_time'])
        || !location_form_time_is_valid($fields['closing_time'])
        || $fields['opening_time'] >= $fields['closing_time']
    ) {
        $errors[] = 'Enter valid operating hours with opening time before closing time.';
    }
    if (!in_array($fields['status'], ['Active', 'Inactive'], true)) {
        $errors[] = 'Choose Active or Inactive status.';
    }

    $latitude = null;
    $longitude = null;
    if (($fields['latitude'] === '') !== ($fields['longitude'] === '')) {
        $errors[] = 'Enter both coordinates, or leave both blank.';
    } elseif ($fields['latitude'] !== '' && $fields['longitude'] !== '') {
        if (
            !is_numeric($fields['latitude'])
            || !is_numeric($fields['longitude'])
            || !is_finite((float) $fields['latitude'])
            || !is_finite((float) $fields['longitude'])
        ) {
            $errors[] = 'Latitude and longitude must be valid numbers.';
        } else {
            $latitude = (float) $fields['latitude'];
            $longitude = (float) $fields['longitude'];
            if ($latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
                $errors[] = 'Latitude must be between -90 and 90, and longitude between -180 and 180.';
            }
        }
    }

    if ($errors === [] && !$formLoadFailed) {
        try {
            $pdo->beginTransaction();
            if ($locationId === null) {
                $statement = $pdo->prepare(
                    'INSERT INTO parking_locations (
                        location_name, location_code, address, parking_type,
                        opening_time, closing_time, latitude, longitude, status
                    ) VALUES (
                        :location_name, :location_code, :address, :parking_type,
                        :opening_time, :closing_time, :latitude, :longitude, :status
                    )'
                );
                $statement->execute([
                    'location_name' => $fields['location_name'],
                    'location_code' => $fields['location_code'],
                    'address' => $fields['address'],
                    'parking_type' => $fields['parking_type'],
                    'opening_time' => $fields['opening_time'],
                    'closing_time' => $fields['closing_time'],
                    'latitude' => $latitude,
                    'longitude' => $longitude,
                    'status' => $fields['status'],
                ]);
                record_activity($pdo, (int) current_user()['user_id'], 'location_created');
                $pdo->commit();
                redirect('admin_locations.php?created=1');
            }

            $lockLocation = $pdo->prepare(
                'SELECT location_id FROM parking_locations
                WHERE location_id = :location_id
                FOR UPDATE'
            );
            $lockLocation->execute(['location_id' => $locationId]);
            if ($lockLocation->fetchColumn() === false) {
                $pdo->rollBack();
                $errors[] = 'That location no longer exists. Return to the locations list.';
            } else {
                $statement = $pdo->prepare(
                    'UPDATE parking_locations
                    SET location_name = :location_name, location_code = :location_code,
                        address = :address, parking_type = :parking_type,
                        opening_time = :opening_time, closing_time = :closing_time,
                        latitude = :latitude, longitude = :longitude, status = :status
                    WHERE location_id = :location_id'
                );
                $statement->execute([
                    'location_name' => $fields['location_name'],
                    'location_code' => $fields['location_code'],
                    'address' => $fields['address'],
                    'parking_type' => $fields['parking_type'],
                    'opening_time' => $fields['opening_time'],
                    'closing_time' => $fields['closing_time'],
                    'latitude' => $latitude,
                    'longitude' => $longitude,
                    'status' => $fields['status'],
                    'location_id' => $locationId,
                ]);
                record_activity($pdo, (int) current_user()['user_id'], 'location_updated');
                $pdo->commit();
                redirect('admin_locations.php?updated=1');
            }
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($exception->getCode() === '23000') {
                $errors[] = 'That location code is already in use.';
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
}

$pageTitle = $locationId === null ? 'Add Parking Location' : 'Edit Parking Location';
$adminLayout = true;
$adminSection = 'locations';
require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'header.php';
?>
<main class="admin-page-content">
    <section class="dashboard-heading">
        <p class="eyebrow">Admin · Locations</p>
        <h1><?= h($pageTitle) ?></h1>
        <p>Update location details, operating hours, coordinates, and status.</p>
    </section>

    <?php if ($errors !== []): ?>
        <div class="form-error" role="alert">
            <?php foreach ($errors as $error): ?><p><?= h($error) ?></p><?php endforeach; ?>
        </div>
    <?php endif; ?>

    <?php if (!$formLoadFailed): ?>
        <section class="admin-form-panel" aria-label="<?= h($pageTitle) ?>">
            <form method="post" action="admin_location_form.php" class="admin-location-form">
                <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                <input type="hidden" name="action" value="save">
                <input type="hidden" name="location_id" value="<?= $locationId !== null ? $locationId : '' ?>">
                <div class="row g-3">
                    <div class="col-12 col-md-8">
                        <div class="field">
                            <label for="location_name">Location name</label>
                            <input id="location_name" name="location_name" type="text" maxlength="150" value="<?= h($fields['location_name']) ?>" required>
                        </div>
                    </div>
                    <div class="col-12 col-md-4">
                        <div class="field">
                            <label for="location_code">Location code</label>
                            <input id="location_code" name="location_code" type="text" maxlength="20" pattern="[A-Za-z0-9][A-Za-z0-9_-]*" value="<?= h($fields['location_code']) ?>" required>
                        </div>
                    </div>
                    <div class="col-12">
                        <div class="field">
                            <label for="address">Address</label>
                            <input id="address" name="address" type="text" maxlength="255" value="<?= h($fields['address']) ?>" required>
                        </div>
                    </div>
                    <div class="col-12 col-md-6">
                        <div class="field">
                            <label for="parking_type">Parking type</label>
                            <select id="parking_type" name="parking_type" required>
                                <?php foreach ($validParkingTypes as $parkingType): ?>
                                    <option value="<?= h($parkingType) ?>"<?= $fields['parking_type'] === $parkingType ? ' selected' : '' ?>><?= h($parkingType) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="field">
                            <label for="opening_time">Opening time</label>
                            <input id="opening_time" name="opening_time" type="time" value="<?= h($fields['opening_time']) ?>" required>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="field">
                            <label for="closing_time">Closing time</label>
                            <input id="closing_time" name="closing_time" type="time" value="<?= h($fields['closing_time']) ?>" required>
                        </div>
                    </div>
                    <div class="col-12 col-md-4">
                        <div class="field">
                            <label for="latitude">Latitude</label>
                            <input id="latitude" name="latitude" type="number" step="any" min="-90" max="90" value="<?= h($fields['latitude']) ?>">
                        </div>
                    </div>
                    <div class="col-12 col-md-4">
                        <div class="field">
                            <label for="longitude">Longitude</label>
                            <input id="longitude" name="longitude" type="number" step="any" min="-180" max="180" value="<?= h($fields['longitude']) ?>">
                        </div>
                    </div>
                    <div class="col-12 col-md-4">
                        <div class="field">
                            <label for="status">Status</label>
                            <select id="status" name="status" required>
                                <option value="Active"<?= $fields['status'] === 'Active' ? ' selected' : '' ?>>Active</option>
                                <option value="Inactive"<?= $fields['status'] === 'Inactive' ? ' selected' : '' ?>>Inactive</option>
                            </select>
                        </div>
                    </div>
                </div>
                <p class="field-hint">Enter both coordinates or leave both blank. Location codes must be unique.</p>
                <div class="d-flex flex-wrap gap-2">
                    <button class="button button-primary" type="submit"><?= $locationId === null ? 'Add location' : 'Save changes' ?></button>
                    <a class="button button-secondary" href="admin_locations.php">Cancel</a>
                </div>
            </form>
        </section>
    <?php else: ?>
        <a class="button button-secondary" href="admin_locations.php">Back to locations</a>
    <?php endif; ?>
</main>
<?php require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
