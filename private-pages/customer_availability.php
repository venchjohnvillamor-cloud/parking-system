<?php

declare(strict_types=1);

require __DIR__ . DIRECTORY_SEPARATOR . 'app_bootstrap.php';
require_role('customer');
require_once APP_ROOT . DIRECTORY_SEPARATOR . 'customer_portal.php';

header('Cache-Control: no-store, private');
header('Content-Type: application/json; charset=utf-8');

echo json_encode(
    [
        'locations' => customer_availability_snapshot($pdo),
        'updated_at' => (new DateTimeImmutable('now'))->format(DATE_ATOM),
    ],
    JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
);
