<?php

declare(strict_types=1);

http_response_code(500);
$errorBaseHref = defined('APP_BASE_URL')
    ? (APP_BASE_URL === '' ? '/' : APP_BASE_URL . '/')
    : '../';
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <base href="<?= htmlspecialchars($errorBaseHref, ENT_QUOTES, 'UTF-8') ?>">
    <title>Service unavailable · ParkEase</title>
    <link rel="stylesheet" href="assets/css/app.css">
    <link rel="stylesheet" href="assets/css/parkwise.css">
</head>
<body>
<main class="page-shell">
    <section class="empty-state" aria-labelledby="error-title">
        <div class="empty-state-icon" aria-hidden="true">!</div>
        <h1 id="error-title">We’re having trouble right now</h1>
        <p>Please try again in a few minutes. The team has been notified.</p>
        <a class="button button-primary" href="index.php">Return to ParkEase</a>
    </section>
</main>
</body>
</html>
