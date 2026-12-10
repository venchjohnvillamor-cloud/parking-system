<?php

declare(strict_types=1);

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'bootstrap.php';
require_role('admin');
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'system_settings.php';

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
        'reservation_window_days' => [
            'allow_negative_one' => false,
            'error' => 'Reservation window must be a whole number of 0 or greater.',
        ],
        'cancellation_cutoff_minutes' => [
            'allow_negative_one' => true,
            'error' => 'Cancellation cutoff must be a whole number of -1 or greater.',
        ],
    ];
    $validatedSettings = [];

    foreach ($settingRules as $name => $rule) {
        $formValues[$name] = trim(post_string($name));
        $value = parse_system_setting_integer($formValues[$name], $rule['allow_negative_one']);
        if ($value === null) {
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
require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'header.php';
?>
<main class="admin-page-content">
    <section class="dashboard-heading">
        <p class="eyebrow">Admin · Configuration</p>
        <h1>Reservation settings</h1>
        <p>These values are saved for reservation workflows. Enforcement will be added with the reservation feature.</p>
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
                <label for="reservation_window_days">Reservation window (days)</label>
                <input id="reservation_window_days" name="reservation_window_days" type="number" min="0" step="1" value="<?= h($formValues['reservation_window_days']) ?>" required>
                <small class="field-hint">Maximum number of days ahead a customer may reserve. Use 0 for no limit.</small>
            </div>
            <div class="field">
                <label for="cancellation_cutoff_minutes">Cancellation cutoff (minutes)</label>
                <input id="cancellation_cutoff_minutes" name="cancellation_cutoff_minutes" type="number" min="-1" step="1" value="<?= h($formValues['cancellation_cutoff_minutes']) ?>" required>
                <small class="field-hint">Customers must cancel at least this many minutes before the start; after the cutoff, only an admin can cancel. Use 0 for any time before start, or -1 to disallow customer cancellation after confirmation.</small>
            </div>
            <button class="button button-primary" type="submit">Save settings</button>
        </form>
    </section>
</main>
<?php require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
