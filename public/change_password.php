<?php

declare(strict_types=1);

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'bootstrap.php';
$user = require_authenticated_user();
if (!forced_password_change_enabled() || !$user['must_change_password']) {
    redirect_to_dashboard();
}

$errors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_is_valid($_POST['csrf_token'] ?? null)) {
        csrf_failure();
    }

    $currentPassword = post_string('current_password');
    $newPassword = post_string('new_password');
    $passwordConfirmation = post_string('password_confirmation');

    try {
        $pdo->beginTransaction();
        $passwordQuery = $pdo->prepare(
            'SELECT `password` FROM users WHERE user_id = :user_id FOR UPDATE'
        );
        $passwordQuery->execute(['user_id' => (int) $user['user_id']]);
        $passwordHash = $passwordQuery->fetchColumn();

        if (!is_string($passwordHash) || !password_verify($currentPassword, $passwordHash)) {
            $errors[] = 'The current password is incorrect.';
        }
        if (!password_meets_policy($newPassword)) {
            $errors[] = 'Use a new password with at least 7 characters and no more than 72 bytes.';
        }
        if (!hash_equals($newPassword, $passwordConfirmation)) {
            $errors[] = 'The new password confirmation does not match.';
        }
        if (
            is_string($passwordHash)
            && $newPassword !== ''
            && password_verify($newPassword, $passwordHash)
        ) {
            $errors[] = 'Choose a password different from your current password.';
        }

        if ($errors === []) {
            $update = $pdo->prepare(
                'UPDATE users
                SET `password` = :password, must_change_password = 0
                WHERE user_id = :user_id'
            );
            $update->execute([
                'password' => password_hash($newPassword, PASSWORD_DEFAULT),
                'user_id' => (int) $user['user_id'],
            ]);
            record_activity($pdo, (int) $user['user_id'], 'password_changed');
            $pdo->commit();

            if (!session_regenerate_id(true)) {
                $_SESSION = [];
                session_destroy();
                redirect('login.php');
            }
            $_SESSION['user']['must_change_password'] = false;
            unset($_SESSION['csrf_token']);
            csrf_token();
            redirect(dashboard_path((string) $user['role']));
        }

        $pdo->rollBack();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

$pageTitle = 'Change password';
require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'header.php';
?>
<main class="page-shell">
    <section class="auth-layout">
        <div class="intro">
            <p class="eyebrow">Account security</p>
            <h1>Set a new password to continue.</h1>
            <p class="intro-copy">This local test account must use a new password before accessing the rest of PARKWISE.</p>
        </div>
        <div class="panel form-panel">
            <p class="eyebrow">Password update required</p>
            <h2>Change your password</h2>
            <p class="form-subtitle">Choose a unique password with at least 7 characters.</p>
            <?php if ($errors !== []): ?>
                <div class="form-error" role="alert">
                    <?php foreach ($errors as $error): ?><p><?= h($error) ?></p><?php endforeach; ?>
                </div>
            <?php endif; ?>
            <form method="post" action="change_password.php">
                <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                <div class="field">
                    <label for="current_password">Current password</label>
                    <input id="current_password" name="current_password" type="password" autocomplete="current-password" required>
                </div>
                <div class="field">
                    <label for="new_password">New password</label>
                    <input id="new_password" name="new_password" type="password" minlength="7" maxlength="72" autocomplete="new-password" required>
                </div>
                <div class="field">
                    <label for="password_confirmation">Confirm new password</label>
                    <input id="password_confirmation" name="password_confirmation" type="password" minlength="7" maxlength="72" autocomplete="new-password" required>
                    <span class="field-hint">At least 7 characters; maximum 72 bytes.</span>
                </div>
                <button class="button button-primary button-full" type="submit">Save new password</button>
            </form>
        </div>
    </section>
</main>
<?php require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
