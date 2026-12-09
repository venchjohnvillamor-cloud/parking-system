<?php

declare(strict_types=1);

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'bootstrap.php';
require_role('admin');
redirect_to_dashboard();
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'operations.php';

$errors = [];
$notice = '';
$firstHoursInput = '';
$firstAmountInput = '';
$extraAmountInput = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_is_valid($_POST['csrf_token'] ?? null)) {
        csrf_failure();
    }

    $firstHoursInput = post_string('first_period_hours');
    $firstAmountInput = trim(post_string('first_period_amount'));
    $extraAmountInput = trim(post_string('additional_hour_amount'));
    $firstHours = filter_var($firstHoursInput, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1, 'max_range' => 24],
    ]);

    if ($firstHours === false) {
        $errors[] = 'First period must be between 1 and 24 hours.';
    }

    try {
        $firstAmountCents = amount_to_cents($firstAmountInput);
        $extraAmountCents = amount_to_cents($extraAmountInput);
        if ($firstAmountCents > 99999999 || $extraAmountCents > 99999999) {
            $errors[] = 'Rate amounts must not exceed PHP 999,999.99.';
        }
    } catch (UnexpectedValueException $exception) {
        $errors[] = 'Enter rate amounts with up to two decimal places.';
        $firstAmountCents = 0;
        $extraAmountCents = 0;
    }

    if ($errors === []) {
        $pdo->beginTransaction();
        try {
            $deactivate = $pdo->prepare('UPDATE parking_rates SET is_active = :inactive WHERE is_active = :active');
            $deactivate->execute(['inactive' => 0, 'active' => 1]);
            $insert = $pdo->prepare(
                'INSERT INTO parking_rates (
                    first_period_hours, first_period_amount, additional_hour_amount,
                    effective_from, is_active, created_by
                ) VALUES (
                    :first_hours, :first_amount, :extra_amount,
                    CURRENT_TIMESTAMP, :active, :created_by
                )'
            );
            $insert->execute([
                'first_hours' => $firstHours,
                'first_amount' => format_cents($firstAmountCents),
                'extra_amount' => format_cents($extraAmountCents),
                'active' => 1,
                'created_by' => (int) current_user()['id'],
            ]);
            $pdo->commit();
            redirect('admin_rates.php?updated=1');
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }
}

if (isset($_GET['updated'])) {
    $notice = 'Parking rate updated. New check-ins will use this rate; vehicles already parked keep their rate snapshot.';
}

$activeRate = active_parking_rate($pdo);
$historyQuery = $pdo->prepare(
    "SELECT r.first_period_hours, r.first_period_amount, r.additional_hour_amount,
        r.effective_from, r.is_active, u.name AS changed_by
    FROM parking_rates AS r
    LEFT JOIN users AS u ON u.id = r.created_by
    ORDER BY r.effective_from DESC, r.id DESC"
);
$historyQuery->execute();
$rateHistory = $historyQuery->fetchAll();

$pageTitle = 'Manage parking rates';
require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'header.php';
?>
<main class="page-shell dashboard-shell">
    <section>
        <div class="dashboard-heading">
            <p class="eyebrow">Admin · Pricing</p>
            <h1>Parking rates</h1>
            <p>Rates are saved with each vehicle’s check-in so later edits don’t change an active parking fee.</p>
        </div>
        <?php if ($notice !== ''): ?><div class="form-success" role="status"><?= h($notice) ?></div><?php endif; ?>
        <?php if ($errors !== []): ?>
            <div class="form-error" role="alert"><?php foreach ($errors as $error): ?><p><?= h($error) ?></p><?php endforeach; ?></div>
        <?php endif; ?>
        <div class="admin-two-column">
            <section class="panel form-panel">
                <p class="eyebrow">Active rate</p>
                <h2>Update pricing</h2>
                <p class="form-subtitle">Current: PHP <?= h(number_format((float) $activeRate['first_period_amount'], 2)) ?> for <?= (int) $activeRate['first_period_hours'] ?> hours, then PHP <?= h(number_format((float) $activeRate['additional_hour_amount'], 2)) ?> per extra hour or part.</p>
                <form method="post" action="admin_rates.php">
                    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                    <div class="field">
                        <label for="first_period_hours">First period (hours)</label>
                        <input id="first_period_hours" name="first_period_hours" type="number" min="1" max="24" step="1" value="<?= h($firstHoursInput !== '' ? $firstHoursInput : (string) $activeRate['first_period_hours']) ?>" required>
                    </div>
                    <div class="field">
                        <label for="first_period_amount">First period amount (PHP)</label>
                        <input id="first_period_amount" name="first_period_amount" type="number" min="0" max="999999.99" step="0.01" value="<?= h($firstAmountInput !== '' ? $firstAmountInput : (string) $activeRate['first_period_amount']) ?>" required>
                    </div>
                    <div class="field">
                        <label for="additional_hour_amount">Each additional hour or part (PHP)</label>
                        <input id="additional_hour_amount" name="additional_hour_amount" type="number" min="0" max="999999.99" step="0.01" value="<?= h($extraAmountInput !== '' ? $extraAmountInput : (string) $activeRate['additional_hour_amount']) ?>" required>
                    </div>
                    <button class="button button-primary button-full" type="submit">Save new rate</button>
                </form>
            </section>
            <section class="panel rate-history-panel">
                <p class="eyebrow">Rate history</p>
                <h2>Previous rates</h2>
                <div class="table-scroll">
                    <table class="data-table">
                        <thead><tr><th>Effective</th><th>First period</th><th>Extra hour</th><th>Status</th></tr></thead>
                        <tbody>
                        <?php foreach ($rateHistory as $rate): ?>
                            <tr>
                                <td><?= h((string) $rate['effective_from']) ?></td>
                                <td><?= h(number_format((float) $rate['first_period_amount'], 2)) ?> / <?= (int) $rate['first_period_hours'] ?>h</td>
                                <td><?= h(number_format((float) $rate['additional_hour_amount'], 2)) ?></td>
                                <td><?= $rate['is_active'] ? 'Active' : 'Previous' ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    </section>
</main>
<?php require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
