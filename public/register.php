<?php

declare(strict_types=1);

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'bootstrap.php';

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
                'INSERT INTO users (name, email, `password`, role)
                VALUES (:name, :email, :password, :role)'
            );
            $statement->execute([
                'name' => $name,
                'email' => $email,
                'password' => password_hash($password, PASSWORD_DEFAULT),
                'role' => 'customer',
            ]);
            $userId = (int) $pdo->lastInsertId();
            record_activity($pdo, $userId, 'customer_registered');
            $pdo->commit();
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
require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'header.php';
?>
<main class="page-shell">
    <section class="auth-layout">
        <div class="intro">
            <p class="eyebrow">Your parking, in one place</p>
            <h1>Welcome to PARKWISE.</h1>
            <p class="intro-copy">Create a customer account to reserve parking and keep your vehicle details together.</p>
            <div class="trust-note"><span class="trust-dot" aria-hidden="true"></span>Attendant and admin access is invitation-only.</div>
        </div>
        <div class="panel form-panel">
            <p class="eyebrow">Customer registration</p>
            <h2>Create your account</h2>
            <p class="form-subtitle">A few details and you're ready to get started.</p>
            <?php if ($errors !== []): ?>
                <div class="form-error" role="alert">
                    <?php foreach ($errors as $error): ?><p><?= h($error) ?></p><?php endforeach; ?>
                </div>
            <?php endif; ?>
            <form method="post" action="register.php">
                <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                <div class="field">
                    <label for="name">Full name</label>
                    <input id="name" name="name" type="text" maxlength="120" autocomplete="name" value="<?= h($name) ?>" required>
                </div>
                <div class="field">
                    <label for="email">Email address</label>
                    <input id="email" name="email" type="email" maxlength="190" autocomplete="email" value="<?= h($email) ?>" required>
                </div>
                <div class="field">
                    <label for="password">Password</label>
                    <input id="password" name="password" type="password" minlength="7" maxlength="72" autocomplete="new-password" required>
                    <span class="field-hint">Use at least 7 characters; passwords are limited to 72 bytes.</span>
                </div>
                <div class="field">
                    <label for="password_confirmation">Confirm password</label>
                    <input id="password_confirmation" name="password_confirmation" type="password" minlength="7" maxlength="72" autocomplete="new-password" required>
                </div>
                <button class="button button-primary button-full" type="submit">Create customer account</button>
            </form>
            <p class="form-switch">Already have an account? <a href="login.php">Log in</a></p>
        </div>
    </section>
</main>
<?php require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
