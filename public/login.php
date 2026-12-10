<?php

declare(strict_types=1);

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'bootstrap.php';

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
require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'header.php';
?>
<main class="page-shell">
    <section class="auth-layout">
        <div class="intro">
            <p class="eyebrow">Welcome back</p>
            <h1>Your parking, all in one place.</h1>
            <p class="intro-copy">Sign in to continue to your PARKWISE dashboard.</p>
            <div class="trust-note"><span class="trust-dot" aria-hidden="true"></span>Your account, ready when you are.</div>
        </div>
        <div class="panel form-panel">
            <p class="eyebrow">Good to see you again</p>
            <h2>Log in to PARKWISE</h2>
            <p class="form-subtitle">Enter the email and password for your account.</p>
            <?php if ($error !== ''): ?>
                <div class="form-error" role="alert"><p><?= h($error) ?></p></div>
            <?php endif; ?>
            <form method="post" action="login.php">
                <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                <div class="field">
                    <label for="email">Email address</label>
                    <input id="email" name="email" type="email" maxlength="190" autocomplete="username" value="<?= h($email) ?>" required>
                </div>
                <div class="field">
                    <label for="password">Password</label>
                    <input id="password" name="password" type="password" autocomplete="current-password" required>
                </div>
                <button class="button button-primary button-full" type="submit">Log in</button>
            </form>
            <p class="form-switch">New to PARKWISE? <a href="register.php">Create a customer account</a></p>
        </div>
    </section>
</main>
<?php require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
