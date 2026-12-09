<?php

declare(strict_types=1);

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'bootstrap.php';

if (current_user() !== null) {
    redirect_to_dashboard();
}

$pageTitle = 'Parking made easy';
require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'header.php';
?>
<main class="page-shell">
    <section class="auth-layout">
        <div class="intro">
            <p class="eyebrow">Welcome to PARKWISE</p>
            <h1>Parking, made easier.</h1>
            <p class="intro-copy">Keep your parking reservations, vehicles, and receipts together in one place.</p>
            <div class="trust-note"><span class="trust-dot" aria-hidden="true"></span>Thoughtful parking, from arrival to exit</div>
        </div>
        <div class="panel form-panel">
            <p class="eyebrow">PARKWISE</p>
            <h2>Your parking, organized.</h2>
            <p class="form-subtitle">Create a customer account or sign in to continue.</p>
            <a class="button button-primary button-full" href="register.php">Create a customer account</a>
            <p class="form-switch">Already registered? <a href="login.php">Log in</a></p>
        </div>
    </section>
</main>
<?php require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
