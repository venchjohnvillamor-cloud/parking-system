<?php

declare(strict_types=1);

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'bootstrap.php';
require_role('customer');

$user = current_user();
$name = (string) $user['name'];
$email = (string) $user['email'];
$errors = [];
$notice = match ($_GET['updated'] ?? '') {
    'profile' => 'Your profile information has been updated.',
    'password' => 'Your password has been changed.',
    default => '',
};
$formAction = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_is_valid($_POST['csrf_token'] ?? null)) {
        csrf_failure();
    }

    $formAction = post_string('action');
    if ($formAction === 'update_profile') {
        $name = trim(post_string('name'));
        $email = strtolower(trim(post_string('email')));

        if ($name === '' || mb_strlen($name) > 120) {
            $errors[] = 'Enter your name (up to 120 characters).';
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
            $errors[] = 'Enter a valid email address.';
        }

        if ($errors === [] && ($name !== $user['name'] || $email !== $user['email'])) {
            try {
                $pdo->beginTransaction();
                $update = $pdo->prepare(
                    'UPDATE users SET name = :name, email = :email WHERE user_id = :user_id'
                );
                $update->execute([
                    'name' => $name,
                    'email' => $email,
                    'user_id' => (int) $user['user_id'],
                ]);
                record_activity($pdo, (int) $user['user_id'], 'profile_updated');
                $pdo->commit();
                $_SESSION['user']['name'] = $name;
                $_SESSION['user']['email'] = $email;
                redirect('profile.php?updated=profile');
            } catch (PDOException $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($exception->getCode() === '23000') {
                    $errors[] = 'An account with that email already exists.';
                } else {
                    throw $exception;
                }
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $exception;
            }
        } elseif ($errors === []) {
            $notice = 'No profile information changed.';
        }
    } elseif ($formAction === 'change_password') {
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
                $errors[] = 'Choose a password you have not used for this account.';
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
                unset($_SESSION['csrf_token']);
                csrf_token();
                redirect('profile.php?updated=password');
            }
            $pdo->rollBack();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    } else {
        $errors[] = 'Choose a valid account action.';
    }
}

$pageTitle = 'Customer profile';
require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'header.php';
?>
<main class="page-shell dashboard-shell">
    <section>
        <div class="dashboard-heading">
            <p class="eyebrow">Customer account</p>
            <h1>Your profile</h1>
            <p>Update your contact details and keep your password secure.</p>
        </div>
        <?php if ($notice !== ''): ?><div class="form-success" role="status"><?= h($notice) ?></div><?php endif; ?>
        <?php if ($errors !== []): ?>
            <div class="form-error" role="alert"><?php foreach ($errors as $error): ?><p><?= h($error) ?></p><?php endforeach; ?></div>
        <?php endif; ?>
        <div class="admin-two-column">
            <section class="panel form-panel">
                <p class="eyebrow">Personal information</p>
                <h2>Profile details</h2>
                <form method="post" action="profile.php">
                    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                    <input type="hidden" name="action" value="update_profile">
                    <div class="field">
                        <label for="name">Full name</label>
                        <input id="name" name="name" type="text" maxlength="120" autocomplete="name" value="<?= h($name) ?>" required>
                    </div>
                    <div class="field">
                        <label for="email">Email address</label>
                        <input id="email" name="email" type="email" maxlength="190" autocomplete="email" value="<?= h($email) ?>" required>
                    </div>
                    <button class="button button-primary button-full" type="submit">Save profile</button>
                </form>
            </section>
            <section class="panel form-panel">
                <p class="eyebrow">Account security</p>
                <h2>Change password</h2>
                <form method="post" action="profile.php">
                    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                    <input type="hidden" name="action" value="change_password">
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
                        <span class="field-hint">Use at least 7 characters; passwords are limited to 72 bytes.</span>
                    </div>
                    <button class="button button-primary button-full" type="submit">Change password</button>
                </form>
            </section>
        </div>
    </section>
</main>
<?php require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
