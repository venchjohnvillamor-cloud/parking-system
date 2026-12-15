<?php

declare(strict_types=1);

http_response_code(404);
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
    <title>Page not found · ParkEase</title>
    <link rel="stylesheet" href="assets/css/app.css">
    <link rel="stylesheet" href="assets/css/parkwise.css">
</head>
<body>
<main class="page-shell">
    <section class="empty-state" aria-labelledby="error-title">
        <div class="empty-state-icon" aria-hidden="true">404</div>
        <h1 id="error-title">We couldn’t find that page</h1>
        <p>The address may be outdated, or the page may have moved.</p>
        <a class="button button-primary" href="index.php">Return to ParkEase</a>
    </section>
</main>
</body>
</html>
