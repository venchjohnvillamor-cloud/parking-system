<?php

declare(strict_types=1);

require __DIR__ . DIRECTORY_SEPARATOR . 'app_bootstrap.php';
require_role('admin');
require_once APP_ROOT . DIRECTORY_SEPARATOR . 'system_settings.php';

$settings = load_parkwise_system_settings($pdo);
$formValues = array_map(static fn(int $value): string => (string) $value, $settings);
$errors = [];
$saved = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_is_valid($_POST['csrf_token'] ?? null)) {
        csrf_failure();
    }

    $settingRules = [
        'reservation_grace_minutes' => [
            'allow_negative_one' => false,
            'error' => 'Reservation grace period must be a whole number of 0 or greater.',
        ],
        'reservation_early_arrival_minutes' => [
            'allow_negative_one' => false,
            'error' => 'Early-arrival allowance must be a whole number of 0 or greater.',
        ],
        'reservation_window_days' => [
            'allow_negative_one' => false,
            'error' => 'Reservation window must be a whole number of 0 or greater.',
        ],
        'cancellation_cutoff_minutes' => [
            'allow_negative_one' => true,
            'error' => 'Cancellation cutoff must be a whole number of -1 or greater.',
        ],
        'max_slots_per_location' => [
            'allow_negative_one' => false,
            'error' => 'Maximum slots per location must be a whole number from 1 to 500.',
        ],
    ];
    $validatedSettings = [];

    foreach ($settingRules as $name => $rule) {
        $formValues[$name] = trim(post_string($name));
        $value = parse_system_setting_integer($formValues[$name], $rule['allow_negative_one']);
        if ($value === null) {
            $errors[] = $rule['error'];
        } elseif (
            $name === 'max_slots_per_location'
            && ($value < 1 || $value > 500)
        ) {
            $errors[] = $rule['error'];
        } else {
            $validatedSettings[$name] = $value;
        }
    }

    if ($errors === []) {
        try {
            $pdo->beginTransaction();
            save_parkwise_system_settings($pdo, $validatedSettings);
            record_activity($pdo, (int) current_user()['user_id'], 'system_settings_updated');
            $pdo->commit();
            redirect('admin_settings.php?saved=1');
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }
}

$saved = is_string($_GET['saved'] ?? null) && $_GET['saved'] === '1';
$pageTitle = 'Settings';
$adminLayout = true;
$adminSection = 'settings';
require APP_ROOT . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'header.php';
?>
<main class="admin-page-content">
    <section class="dashboard-heading">
        <p class="eyebrow">Admin · Configuration</p>
        <h1>System settings</h1>
        <p>Configure reservation rules and per-location slot capacity.</p>
    </section>

    <?php if ($saved): ?><div class="form-success" role="status">Settings saved.</div><?php endif; ?>
    <?php if ($errors !== []): ?>
        <div class="form-error" role="alert"><?php foreach ($errors as $error): ?><p><?= h($error) ?></p><?php endforeach; ?></div>
    <?php endif; ?>

    <section class="panel form-panel admin-settings-panel">
        <form method="post" action="admin_settings.php">
            <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
            <div class="field">
                <label for="reservation_grace_minutes">Reservation grace period (minutes)</label>
                <input id="reservation_grace_minutes" name="reservation_grace_minutes" type="number" min="0" step="1" value="<?= h($formValues['reservation_grace_minutes']) ?>" required>
                <small class="field-hint">Minutes after the reservation start time before an unclaimed reservation expires and its slot is released.</small>
            </div>
            <div class="field">
                <label for="reservation_early_arrival_minutes">Early arrival allowance (minutes)</label>
                <input id="reservation_early_arrival_minutes" name="reservation_early_arrival_minutes" type="number" min="0" step="1" value="<?= h($formValues['reservation_early_arrival_minutes']) ?>" required>
                <small class="field-hint">How early a customer may arrive before the scheduled start time. The arrival window is start minus this value through start plus the grace period.</small>
            </div>
            <div class="field">
                <label for="reservation_window_days">Reservation window (days)</label>
                <input id="reservation_window_days" name="reservation_window_days" type="number" min="0" step="1" value="<?= h($formValues['reservation_window_days']) ?>" required>
                <small class="field-hint">Maximum number of days ahead a customer may reserve. Use 0 for no limit.</small>
            </div>
            <div class="field">
                <label for="cancellation_cutoff_minutes">Cancellation cutoff (minutes)</label>
                <input id="cancellation_cutoff_minutes" name="cancellation_cutoff_minutes" type="number" min="-1" step="1" value="<?= h($formValues['cancellation_cutoff_minutes']) ?>" required>
                <small class="field-hint">Positive values close customer cancellation this many minutes before the start. Use 0 for any time before start, or -1 to never allow customer cancellation. Admins may still cancel Pending or Confirmed reservations with a reason.</small>
            </div>
            <div class="field">
                <label for="max_slots_per_location">Maximum slots per location</label>
                <input id="max_slots_per_location" name="max_slots_per_location" type="number" min="1" max="500" step="1" value="<?= h($formValues['max_slots_per_location']) ?>" required>
                <small class="field-hint">Maximum number of slots a location can have, including slots in Maintenance. Choose a whole number from 1 to 500.</small>
            </div>
            <button class="button button-primary" type="submit">Save settings</button>
        </form>
    </section>
</main>
<?php require APP_ROOT . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
