<?php

declare(strict_types=1);

require __DIR__ . DIRECTORY_SEPARATOR . 'app_bootstrap.php';

if (current_user() !== null) {
    redirect_to_dashboard();
}

$errors = [];
$name = '';
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_is_valid($_POST['csrf_token'] ?? null)) {
        csrf_failure();
    }

    $name = trim(post_string('name'));
    $email = strtolower(trim(post_string('email')));
    $password = post_string('password');
    $passwordConfirmation = post_string('password_confirmation');

    if ($name === '' || mb_strlen($name) > 120) {
        $errors[] = 'Enter your name (up to 120 characters).';
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
        $errors[] = 'Enter a valid email address.';
    }
    if (!password_meets_policy($password)) {
        $errors[] = 'Use a password with at least 7 characters and no more than 72 bytes.';
    }
    if (!hash_equals($password, $passwordConfirmation)) {
        $errors[] = 'The password confirmation does not match.';
    }

    if ($errors === []) {
        try {
            $pdo->beginTransaction();
            $statement = $pdo->prepare(
                'INSERT INTO users (name, email, password, role)
                VALUES (:name, :email, :password, :role)
                RETURNING user_id'
            );
            $statement->execute([
                'name' => $name,
                'email' => $email,
                'password' => password_hash($password, PASSWORD_DEFAULT),
                'role' => 'customer',
            ]);
            $insertedUser = $statement->fetch();
            if (!is_array($insertedUser) || !isset($insertedUser['user_id'])) {
                throw new RuntimeException('Unable to retrieve the newly registered account.');
            }
            $userId = (int) $insertedUser['user_id'];
            record_activity($pdo, $userId, 'customer_registered');
            $pdo->commit();
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if (in_array($exception->getCode(), ['23505', '23000'], true)) {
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

        if ($errors === []) {
            if (!session_regenerate_id(true)) {
                throw new RuntimeException('Your account was created, but the session could not be secured. Please log in.');
            }
            $_SESSION = [];
            $_SESSION['user'] = [
                'user_id' => $userId,
                'name' => $name,
                'email' => $email,
                'role' => 'customer',
            ];
            csrf_token();
            redirect('customer.php');
        }
    }
}

$pageTitle = 'Create customer account';
$authHeroEyebrow = 'Welcome to ParkEase';
$authHeroCopy = 'Reserve a spot, keep vehicle details close, and enjoy a smoother arrival.';
$authCardHeading = 'Create your account';
$authCardSubtitle = 'Sign up to manage your parking';
ob_start();
?>
<?php if ($errors !== []): ?>
    <div class="auth-alert" role="alert" aria-live="polite">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
            <circle cx="12" cy="12" r="9"/>
            <path d="M12 8v4m0 4h.01"/>
        </svg>
        <ul><?php foreach ($errors as $error): ?><li><?= h($error) ?></li><?php endforeach; ?></ul>
    </div>
<?php endif; ?>
<form class="auth-form" method="post" action="register.php" data-auth-form>
    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
    <div class="auth-field">
        <label for="name">Full name</label>
        <div class="auth-input-shell">
            <svg class="auth-leading-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <circle cx="12" cy="8" r="4"/>
                <path d="M4 21a8 8 0 0 1 16 0"/>
            </svg>
            <input id="name" name="name" type="text" maxlength="120" autocomplete="name" value="<?= h($name) ?>" required>
        </div>
    </div>
    <div class="auth-field">
        <label for="email">Email address</label>
        <div class="auth-input-shell">
            <svg class="auth-leading-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <rect x="3" y="5" width="18" height="14" rx="2"/>
                <path d="m3 7 9 6 9-6"/>
            </svg>
            <input id="email" name="email" type="email" maxlength="190" autocomplete="email" value="<?= h($email) ?>" required>
        </div>
    </div>
    <div class="auth-field">
        <label for="password">Password</label>
        <div class="auth-input-shell">
            <svg class="auth-leading-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <rect x="4" y="10" width="16" height="11" rx="2"/>
                <path d="M8 10V7a4 4 0 0 1 8 0v3m-4 5v2"/>
            </svg>
            <input id="password" name="password" type="password" minlength="7" maxlength="72" autocomplete="new-password" required>
        </div>
        <span class="auth-field-hint">Use at least 7 characters; passwords are limited to 72 bytes.</span>
    </div>
    <div class="auth-field">
        <label for="password_confirmation">Confirm password</label>
        <div class="auth-input-shell">
            <svg class="auth-leading-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <rect x="4" y="10" width="16" height="11" rx="2"/>
                <path d="M8 10V7a4 4 0 0 1 8 0v3m-4 5v2"/>
            </svg>
            <input id="password_confirmation" name="password_confirmation" type="password" minlength="7" maxlength="72" autocomplete="new-password" required>
        </div>
    </div>
    <button class="auth-submit" type="submit" data-auth-submit>
        <span>Create customer account</span>
        <span class="auth-spinner" aria-hidden="true"></span>
    </button>
</form>
<p class="auth-switch">Already have an account? <a href="login.php">Log in</a></p>
<?php
$authFormMarkup = ob_get_clean();
require APP_ROOT . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'header.php';
require APP_ROOT . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'auth_layout.php';
?>
<?php require APP_ROOT . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
