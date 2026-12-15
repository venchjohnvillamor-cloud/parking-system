<?php

declare(strict_types=1);

require __DIR__ . DIRECTORY_SEPARATOR . 'app_bootstrap.php';

if (current_user() !== null) {
    redirect_to_dashboard();
}

$error = '';
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_is_valid($_POST['csrf_token'] ?? null)) {
        csrf_failure();
    }

    $email = strtolower(trim(post_string('email')));
    $password = post_string('password');
    $account = false;

    if (
        filter_var($email, FILTER_VALIDATE_EMAIL)
        && strlen($email) <= 190
        && $password !== ''
        && strlen($password) <= 72
    ) {
        $statement = $pdo->prepare(
            'SELECT user_id, name, email, `password`, role, must_change_password
            FROM users WHERE email = :email LIMIT 1'
        );
        $statement->execute(['email' => $email]);
        $account = $statement->fetch();
    }

    if ($account !== false && password_verify($password, (string) $account['password'])) {
        if (!session_regenerate_id(true)) {
            throw new RuntimeException('Unable to secure the login session. Please try again.');
        }
        record_activity($pdo, (int) $account['user_id'], 'login_success');
        $_SESSION = [];
        $_SESSION['user'] = [
            'user_id' => (int) $account['user_id'],
            'name' => (string) $account['name'],
            'email' => (string) $account['email'],
            'role' => (string) $account['role'],
            'must_change_password' => (int) $account['must_change_password'] === 1,
        ];
        csrf_token();
        if (
            forced_password_change_enabled()
            && (int) $account['must_change_password'] === 1
        ) {
            redirect('change_password.php');
        }
        redirect(dashboard_path((string) $account['role']));
    }

    record_activity(
        $pdo,
        $account === false ? null : (int) $account['user_id'],
        'login_failed'
    );
    $error = 'We could not sign you in with those details.';
}

$pageTitle = 'Log in';
$authHeroEyebrow = 'Welcome back';
$authHeroCopy = 'Find a spot, manage your reservations, and get moving.';
$authCardHeading = 'Welcome back';
$authCardSubtitle = 'Log in to manage your parking';
ob_start();
?>
<?php if ($error !== ''): ?>
    <div class="auth-alert" role="alert" aria-live="polite">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
            <circle cx="12" cy="12" r="9"/>
            <path d="M12 8v4m0 4h.01"/>
        </svg>
        <p><?= h($error) ?></p>
    </div>
<?php endif; ?>
<form class="auth-form" method="post" action="login.php" data-auth-form>
    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
    <div class="auth-field">
        <label for="email">Email address</label>
        <div class="auth-input-shell">
            <svg class="auth-leading-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <rect x="3" y="5" width="18" height="14" rx="2"/>
                <path d="m3 7 9 6 9-6"/>
            </svg>
            <input id="email" name="email" type="email" maxlength="190" autocomplete="username" value="<?= h($email) ?>" required>
        </div>
    </div>
    <div class="auth-field">
        <label for="password">Password</label>
        <div class="auth-input-shell">
            <svg class="auth-leading-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <rect x="4" y="10" width="16" height="11" rx="2"/>
                <path d="M8 10V7a4 4 0 0 1 8 0v3m-4 5v2"/>
            </svg>
            <input id="password" name="password" type="password" autocomplete="current-password" required>
        </div>
    </div>
    <button class="auth-submit" type="submit" data-auth-submit>
        <span>Log in</span>
        <span class="auth-spinner" aria-hidden="true"></span>
    </button>
</form>
<p class="auth-switch">New to ParkEase? <a href="register.php">Create a customer account</a></p>
<?php
$authFormMarkup = ob_get_clean();
require APP_ROOT . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'header.php';
require APP_ROOT . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'auth_layout.php';
?>
<?php require APP_ROOT . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
