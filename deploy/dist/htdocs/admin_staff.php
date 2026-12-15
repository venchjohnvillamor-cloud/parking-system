<?php

declare(strict_types=1);

require __DIR__ . DIRECTORY_SEPARATOR . 'app_bootstrap.php';
require_role('admin');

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
        $errors[] = 'Enter a name up to 120 characters.';
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
        $errors[] = 'Enter a valid email address.';
    }
    if (!password_meets_policy($password)) {
        $errors[] = 'Use a temporary password with at least 7 characters and no more than 72 bytes.';
    }
    if (!hash_equals($password, $passwordConfirmation)) {
        $errors[] = 'The password confirmation does not match.';
    }

    if ($errors === []) {
        try {
            $pdo->beginTransaction();
            $insert = $pdo->prepare(
                'INSERT INTO users (name, email, `password`, role)
                VALUES (:name, :email, :password, :role)'
            );
            $insert->execute([
                'name' => $name,
                'email' => $email,
                'password' => password_hash($password, PASSWORD_DEFAULT),
                'role' => 'attendant',
            ]);
            record_activity($pdo, (int) current_user()['user_id'], 'attendant_created');
            $pdo->commit();
            redirect('admin_staff.php?created=1');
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
    }
}

$notice = isset($_GET['created']) ? 'Attendant account created.' : '';
$attendantsQuery = $pdo->prepare(
    'SELECT user_id, name, email, created_at
    FROM users
    WHERE role = :role
    ORDER BY name, user_id'
);
$attendantsQuery->execute(['role' => 'attendant']);
$attendants = $attendantsQuery->fetchAll();

$pageTitle = 'User Management';
$adminLayout = true;
$adminSection = 'users';
require APP_ROOT . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'header.php';
?>
<main class="admin-page-content">
    <section>
        <div class="dashboard-heading">
            <p class="eyebrow">Admin · Team</p>
            <h1>Attendant accounts</h1>
            <p>Create staff access for on-site parking operations. This form cannot create another administrator.</p>
        </div>
        <?php if ($notice !== ''): ?><div class="form-success" role="status"><?= h($notice) ?></div><?php endif; ?>
        <?php if ($errors !== []): ?>
            <div class="form-error" role="alert"><?php foreach ($errors as $error): ?><p><?= h($error) ?></p><?php endforeach; ?></div>
        <?php endif; ?>
        <div class="admin-two-column">
            <section class="panel form-panel">
                <p class="eyebrow">New team member</p>
                <h2>Create attendant</h2>
                <p class="form-subtitle">Set an initial password and share it with the attendant securely.</p>
                <form method="post" action="admin_staff.php">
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
                        <label for="password">Temporary password</label>
                        <input id="password" name="password" type="password" minlength="7" maxlength="72" autocomplete="new-password" required>
                    </div>
                    <div class="field">
                        <label for="password_confirmation">Confirm temporary password</label>
                        <input id="password_confirmation" name="password_confirmation" type="password" minlength="7" maxlength="72" autocomplete="new-password" required>
                    </div>
                    <button class="button button-primary button-full" type="submit">Create attendant account</button>
                </form>
            </section>
            <section class="staff-list-section">
                <div class="section-title-row"><h2>Current attendants</h2><span><?= count($attendants) ?></span></div>
                <?php if ($attendants === []): ?>
                    <div class="empty-state empty-state-compact"><h2>No attendants yet</h2><p>Create an attendant account for on-site check-in and payment tasks.</p></div>
                <?php else: ?>
                    <div class="table-scroll panel admin-staff-table-panel">
                        <table class="data-table">
                            <thead><tr><th>Name</th><th>Email</th><th>Role</th><th>Created</th></tr></thead>
                            <tbody>
                                <?php foreach ($attendants as $attendant): ?>
                                    <tr>
                                        <td><strong><?= h((string) $attendant['name']) ?></strong></td>
                                        <td><?= h((string) $attendant['email']) ?></td>
                                        <td><span class="pw-role-badge">Attendant</span></td>
                                        <td><?= h((string) $attendant['created_at']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
        </div>
    </section>
</main>
<?php require APP_ROOT . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
