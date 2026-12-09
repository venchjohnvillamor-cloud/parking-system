<?php

declare(strict_types=1);

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'bootstrap.php';
require_role('admin');

function stored_lot_image_file(?string $relativePath): ?string
{
    if (
        $relativePath === null
        || !preg_match('~\Auploads/lots/[a-f0-9]{32}\.(?:jpg|png)\z~D', $relativePath)
    ) {
        return null;
    }

    return __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
}

function remove_stored_lot_image(?string $relativePath): bool
{
    $imageFile = stored_lot_image_file($relativePath);
    if ($imageFile === null || !is_file($imageFile)) {
        return true;
    }

    return unlink($imageFile);
}

$errors = [];
$notice = '';
$action = '';
$formName = '';
$formAddress = '';
$formLatitude = '';
$formLongitude = '';
$actorId = (int) current_user()['user_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_is_valid($_POST['csrf_token'] ?? null)) {
        csrf_failure();
    }

    $action = post_string('action');
    $formName = trim(post_string('location_name'));
    $formAddress = trim(post_string('address'));
    $formLatitude = trim(post_string('latitude'));
    $formLongitude = trim(post_string('longitude'));

    if (in_array($action, ['add', 'update'], true)) {
        $locationId = filter_var(post_string('location_id'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);
        if ($action === 'update' && $locationId === false) {
            $errors[] = 'Select a valid location to update.';
        }
        if ($formName === '' || mb_strlen($formName) > 150) {
            $errors[] = 'Enter a location name up to 150 characters.';
        }
        if ($formAddress === '' || mb_strlen($formAddress) > 255) {
            $errors[] = 'Enter an address up to 255 characters.';
        }

        $latitude = null;
        $longitude = null;
        if (($formLatitude === '') !== ($formLongitude === '')) {
            $errors[] = 'Enter both coordinates, or leave both blank.';
        } elseif ($formLatitude !== '' && $formLongitude !== '') {
            if (
                !is_numeric($formLatitude)
                || !is_numeric($formLongitude)
                || !is_finite((float) $formLatitude)
                || !is_finite((float) $formLongitude)
            ) {
                $errors[] = 'Latitude and longitude must be valid numbers.';
            } else {
                $latitude = (float) $formLatitude;
                $longitude = (float) $formLongitude;
                if ($latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
                    $errors[] = 'Latitude must be between -90 and 90, and longitude between -180 and 180.';
                }
            }
        }

        if ($errors === []) {
            try {
                $pdo->beginTransaction();
                if ($action === 'add') {
                    $statement = $pdo->prepare(
                        'INSERT INTO parking_locations (location_name, address, latitude, longitude)
                        VALUES (:location_name, :address, :latitude, :longitude)'
                    );
                    $statement->execute([
                        'location_name' => $formName,
                        'address' => $formAddress,
                        'latitude' => $latitude,
                        'longitude' => $longitude,
                    ]);
                    record_activity($pdo, $actorId, 'location_created');
                    $pdo->commit();
                    redirect('admin_locations.php?created=1');
                }

                $statement = $pdo->prepare(
                    'UPDATE parking_locations
                    SET location_name = :location_name, address = :address,
                        latitude = :latitude, longitude = :longitude
                    WHERE location_id = :location_id'
                );
                $statement->execute([
                    'location_name' => $formName,
                    'address' => $formAddress,
                    'latitude' => $latitude,
                    'longitude' => $longitude,
                    'location_id' => (int) $locationId,
                ]);
                if ($statement->rowCount() === 0) {
                    $exists = $pdo->prepare(
                        'SELECT location_id FROM parking_locations WHERE location_id = :location_id'
                    );
                    $exists->execute(['location_id' => (int) $locationId]);
                    if ($exists->fetch() === false) {
                        $pdo->rollBack();
                        $errors[] = 'That location no longer exists. Refresh and try again.';
                    }
                }
                if ($errors === []) {
                    record_activity($pdo, $actorId, 'location_updated');
                    $pdo->commit();
                    redirect('admin_locations.php?updated=1');
                }
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $exception;
            }
        }
    } elseif ($action === 'delete') {
        $locationId = filter_var(post_string('location_id'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);
        if ($locationId === false) {
            $errors[] = 'Select a valid location to remove.';
        } else {
            $find = $pdo->prepare(
                'SELECT image_path FROM parking_locations WHERE location_id = :location_id'
            );
            $find->execute(['location_id' => (int) $locationId]);
            $locationToDelete = $find->fetch();
            if ($locationToDelete === false) {
                $errors[] = 'That location no longer exists. Refresh and try again.';
            } else {
                try {
                    $pdo->beginTransaction();
                    $delete = $pdo->prepare(
                        'DELETE FROM parking_locations WHERE location_id = :location_id'
                    );
                    $delete->execute(['location_id' => (int) $locationId]);
                    record_activity($pdo, $actorId, 'location_deleted');
                    $pdo->commit();
                    $cleanupFailed = !remove_stored_lot_image(
                        $locationToDelete['image_path'] !== null
                            ? (string) $locationToDelete['image_path']
                            : null
                    );
                    if ($cleanupFailed) {
                        error_log('Parkwise could not remove a deleted location image.');
                    }
                    redirect('admin_locations.php?deleted=1' . ($cleanupFailed ? '&cleanup=1' : ''));
                } catch (PDOException $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    if ($exception->getCode() === '23000') {
                        $errors[] = 'This location still has parking slots. Remove its slots before deleting the location.';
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
    } elseif ($action === 'upload_image') {
        $locationId = filter_var(post_string('location_id'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);
        if ($locationId === false) {
            $errors[] = 'Select a valid location for the lot image.';
        } else {
            $find = $pdo->prepare(
                'SELECT image_path FROM parking_locations WHERE location_id = :location_id'
            );
            $find->execute(['location_id' => (int) $locationId]);
            $locationForImage = $find->fetch();
            if ($locationForImage === false) {
                $errors[] = 'That location no longer exists. Refresh and try again.';
            } else {
                $file = $_FILES['lot_image'] ?? null;
                if (
                    !is_array($file)
                    || !isset($file['error'], $file['tmp_name'], $file['size'])
                    || !is_int($file['error'])
                    || !is_string($file['tmp_name'])
                    || !is_int($file['size'])
                ) {
                    $errors[] = 'Choose a JPG or PNG lot image to upload.';
                } elseif ((int) $file['error'] !== UPLOAD_ERR_OK) {
                    $errors[] = match ((int) $file['error']) {
                        UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The image must be no larger than 5 MB.',
                        UPLOAD_ERR_NO_FILE => 'Choose a JPG or PNG lot image to upload.',
                        default => 'The image upload did not complete. Please try again.',
                    };
                } elseif (!is_uploaded_file($file['tmp_name'])) {
                    $errors[] = 'The selected file is not a valid uploaded image.';
                } else {
                    $actualFileSize = filesize($file['tmp_name']);
                    if ($actualFileSize === false || $actualFileSize < 1 || $actualFileSize > 5 * 1024 * 1024) {
                        $errors[] = 'The image must be no larger than 5 MB.';
                    } else {
                        $fileInfo = new finfo(FILEINFO_MIME_TYPE);
                        $mimeType = $fileInfo->file($file['tmp_name']);
                        $imageInfo = @getimagesize($file['tmp_name']);
                        $allowedTypes = [
                            'image/jpeg' => 'jpg',
                            'image/png' => 'png',
                        ];
                        if (
                            !is_string($mimeType)
                            || !isset($allowedTypes[$mimeType])
                            || $imageInfo === false
                            || !isset($imageInfo['mime'])
                            || $imageInfo['mime'] !== $mimeType
                        ) {
                            $errors[] = 'Only a valid JPG or PNG image can be uploaded.';
                        } else {
                            $filename = bin2hex(random_bytes(16)) . '.' . $allowedTypes[$mimeType];
                            $relativeImagePath = 'uploads/lots/' . $filename;
                            $absoluteImagePath = __DIR__ . DIRECTORY_SEPARATOR . 'uploads'
                                . DIRECTORY_SEPARATOR . 'lots' . DIRECTORY_SEPARATOR . $filename;
                            if (!move_uploaded_file($file['tmp_name'], $absoluteImagePath)) {
                                $errors[] = 'The uploaded image could not be saved. Check the uploads folder permissions.';
                            } else {
                                try {
                                    $pdo->beginTransaction();
                                    $updateImage = $pdo->prepare(
                                        'UPDATE parking_locations SET image_path = :image_path
                                        WHERE location_id = :location_id'
                                    );
                                    $updateImage->execute([
                                        'image_path' => $relativeImagePath,
                                        'location_id' => (int) $locationId,
                                    ]);
                                    if ($updateImage->rowCount() !== 1) {
                                        throw new RuntimeException('The location could not be updated with its new lot image.');
                                    }
                                    record_activity($pdo, $actorId, 'lot_image_updated');
                                    $pdo->commit();
                                    $cleanupFailed = !remove_stored_lot_image(
                                        $locationForImage['image_path'] !== null
                                            ? (string) $locationForImage['image_path']
                                            : null
                                    );
                                    if ($cleanupFailed) {
                                        error_log('Parkwise could not remove a replaced location image.');
                                    }
                                    redirect(
                                        'admin_locations.php?image_updated=1'
                                        . ($cleanupFailed ? '&cleanup=1' : '')
                                    );
                                } catch (Throwable $exception) {
                                    if ($pdo->inTransaction()) {
                                        $pdo->rollBack();
                                    }
                                    if (is_file($absoluteImagePath) && !unlink($absoluteImagePath)) {
                                        error_log('Parkwise could not remove an image after a failed database update.');
                                    }
                                    throw $exception;
                                }
                            }
                        }
                    }
                }
            }
        }
    } else {
        $errors[] = 'Choose a valid location action.';
    }
}

if (isset($_GET['created'])) {
    $notice = 'Parking location added.';
} elseif (isset($_GET['updated'])) {
    $notice = 'Location details updated.';
} elseif (isset($_GET['deleted'])) {
    $notice = 'Parking location removed.';
} elseif (isset($_GET['image_updated'])) {
    $notice = 'Lot picture updated.';
}
if (isset($_GET['cleanup'])) {
    $errors[] = 'The database update succeeded, but an older image file could not be removed.';
}

$locationsStatement = $pdo->prepare(
    'SELECT location_id, location_name, address, latitude, longitude, image_path
    FROM parking_locations
    ORDER BY location_name, location_id'
);
$locationsStatement->execute();
$locations = $locationsStatement->fetchAll();

$mapLocations = [];
foreach ($locations as $location) {
    $hasCoordinates = $location['latitude'] !== null && $location['longitude'] !== null;
    $mapLocations[] = [
        'id' => (int) $location['location_id'],
        'latitude' => $hasCoordinates ? (float) $location['latitude'] : null,
        'longitude' => $hasCoordinates ? (float) $location['longitude'] : null,
    ];
}

$pageTitle = 'Parking Locations';
$adminLayout = true;
$adminSection = 'locations';
$includeLeaflet = true;
require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'header.php';
?>
<main class="admin-page-content">
    <section class="dashboard-heading">
        <p class="eyebrow">Admin · Locations</p>
        <h1>Parking locations</h1>
        <p>Add parking sites, set their map coordinates, and manage each lot picture.</p>
    </section>

    <?php if ($notice !== ''): ?><div class="form-success" role="status"><?= h($notice) ?></div><?php endif; ?>
    <?php if ($errors !== []): ?>
        <div class="form-error" role="alert">
            <?php foreach ($errors as $error): ?><p><?= h($error) ?></p><?php endforeach; ?>
        </div>
    <?php endif; ?>

    <section class="admin-form-panel" aria-labelledby="add-location-title">
        <p class="eyebrow">New parking site</p>
        <h2 id="add-location-title">Add a location</h2>
        <form method="post" action="admin_locations.php" class="admin-location-edit-form">
            <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
            <input type="hidden" name="action" value="add">
            <div class="row g-2">
                <div class="col-12 col-md-6">
                    <div class="field">
                        <label for="new_location_name">Location name</label>
                        <input id="new_location_name" name="location_name" type="text" maxlength="150" value="<?= $action === 'add' ? h($formName) : '' ?>" required>
                    </div>
                </div>
                <div class="col-12 col-md-6">
                    <div class="field">
                        <label for="new_location_address">Address</label>
                        <input id="new_location_address" name="address" type="text" maxlength="255" value="<?= $action === 'add' ? h($formAddress) : '' ?>" required>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="field">
                        <label for="new_location_latitude">Latitude</label>
                        <input id="new_location_latitude" name="latitude" type="number" step="any" min="-90" max="90" value="<?= $action === 'add' ? h($formLatitude) : '' ?>">
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="field">
                        <label for="new_location_longitude">Longitude</label>
                        <input id="new_location_longitude" name="longitude" type="number" step="any" min="-180" max="180" value="<?= $action === 'add' ? h($formLongitude) : '' ?>">
                    </div>
                </div>
                <div class="col-12 col-md-6 d-flex align-items-end pb-3">
                    <button class="button button-primary" type="submit">Add parking location</button>
                </div>
            </div>
            <p class="field-hint">Coordinates are optional, but both are required to place a map marker and provide directions.</p>
        </form>
    </section>

    <section class="admin-card-grid mt-3" aria-label="Parking locations">
        <?php if ($locations === []): ?>
            <div class="empty-state admin-empty-state">
                <span class="empty-state-icon" aria-hidden="true">+</span>
                <h2>No locations yet</h2>
                <p>Add your first parking location to start organizing slots.</p>
            </div>
        <?php else: ?>
            <?php foreach ($locations as $location): ?>
                <?php
                $locationId = (int) $location['location_id'];
                $hasCoordinates = $location['latitude'] !== null && $location['longitude'] !== null;
                $latitude = $hasCoordinates ? (float) $location['latitude'] : null;
                $longitude = $hasCoordinates ? (float) $location['longitude'] : null;
                $storedImagePath = is_string($location['image_path']) ? $location['image_path'] : null;
                $storedImageFile = stored_lot_image_file($storedImagePath);
                $hasUploadedImage = $storedImageFile !== null && is_file($storedImageFile);
                ?>
                <article class="admin-card">
                    <div class="lot-section-heading">
                        <div>
                            <p class="eyebrow">Location #<?= $locationId ?></p>
                            <h2><?= h((string) $location['location_name']) ?></h2>
                        </div>
                    </div>
                    <div class="admin-location-details">
                        <address><?= h((string) $location['address']) ?></address>
                        <?php if ($hasCoordinates): ?>
                            <strong>Coordinates:</strong> <?= h(number_format((float) $latitude, 6, '.', '')) ?>, <?= h(number_format((float) $longitude, 6, '.', '')) ?>
                        <?php else: ?>
                            <span>Coordinates not set</span>
                        <?php endif; ?>
                    </div>
                    <div class="admin-location-map" id="location-map-<?= $locationId ?>" role="region" aria-label="Map for <?= h((string) $location['location_name']) ?>"></div>
                    <?php if ($hasCoordinates): ?>
                        <?php
                        $directionsUrl = 'https://www.google.com/maps/dir/?api=1&destination='
                            . rawurlencode(number_format((float) $latitude, 7, '.', '') . ',' . number_format((float) $longitude, 7, '.', ''));
                        ?>
                        <a class="admin-map-directions" href="<?= h($directionsUrl) ?>" target="_blank" rel="noopener noreferrer">Get directions</a>
                    <?php else: ?>
                        <p class="admin-map-note">Map preview only. Add coordinates to show the marker and directions.</p>
                    <?php endif; ?>

                    <?php if ($hasUploadedImage && $storedImagePath !== null): ?>
                        <img class="admin-lot-preview mt-3" src="<?= h($storedImagePath) ?>" alt="Top-down lot picture for <?= h((string) $location['location_name']) ?>">
                    <?php else: ?>
                        <img class="admin-lot-preview mt-3" src="assets/images/lot-placeholder.svg" alt="Illustrated placeholder parking lot for <?= h((string) $location['location_name']) ?>">
                    <?php endif; ?>
                    <form class="admin-lot-image-form" method="post" action="admin_locations.php" enctype="multipart/form-data">
                        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                        <input type="hidden" name="action" value="upload_image">
                        <input type="hidden" name="location_id" value="<?= $locationId ?>">
                        <div class="field">
                            <label for="lot_image_<?= $locationId ?>">Lot picture (JPG or PNG, up to 5 MB)</label>
                            <input id="lot_image_<?= $locationId ?>" name="lot_image" type="file" accept=".jpg,.jpeg,.png,image/jpeg,image/png" required>
                        </div>
                        <button class="button button-secondary" type="submit"><?= $hasUploadedImage ? 'Replace lot picture' : 'Upload lot picture' ?></button>
                    </form>

                    <form class="admin-location-edit-form" method="post" action="admin_locations.php">
                        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                        <input type="hidden" name="action" value="update">
                        <input type="hidden" name="location_id" value="<?= $locationId ?>">
                        <div class="field">
                            <label for="location_name_<?= $locationId ?>">Location name</label>
                            <input id="location_name_<?= $locationId ?>" name="location_name" type="text" maxlength="150" value="<?= h((string) $location['location_name']) ?>" required>
                        </div>
                        <div class="field">
                            <label for="address_<?= $locationId ?>">Address</label>
                            <input id="address_<?= $locationId ?>" name="address" type="text" maxlength="255" value="<?= h((string) $location['address']) ?>" required>
                        </div>
                        <div class="row g-2">
                            <div class="col-6">
                                <div class="field">
                                    <label for="latitude_<?= $locationId ?>">Latitude</label>
                                    <input id="latitude_<?= $locationId ?>" name="latitude" type="number" step="any" min="-90" max="90" value="<?= $hasCoordinates ? h(number_format((float) $latitude, 7, '.', '')) : '' ?>">
                                </div>
                            </div>
                            <div class="col-6">
                                <div class="field">
                                    <label for="longitude_<?= $locationId ?>">Longitude</label>
                                    <input id="longitude_<?= $locationId ?>" name="longitude" type="number" step="any" min="-180" max="180" value="<?= $hasCoordinates ? h(number_format((float) $longitude, 7, '.', '')) : '' ?>">
                                </div>
                            </div>
                        </div>
                        <button class="button button-primary" type="submit">Save location</button>
                    </form>
                    <form class="admin-inline-form mt-2" method="post" action="admin_locations.php" onsubmit="return confirm('Remove this location? It must not have any parking slots.');">
                        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="location_id" value="<?= $locationId ?>">
                        <button class="admin-danger-button" type="submit">Remove location</button>
                    </form>
                </article>
            <?php endforeach; ?>
        <?php endif; ?>
    </section>
</main>
<script id="parking-location-map-data" type="application/json"><?= json_encode($mapLocations, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_THROW_ON_ERROR) ?></script>
<script src="assets/leaflet/leaflet.js"></script>
<script src="assets/js/location-maps.js" defer></script>
<?php require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
