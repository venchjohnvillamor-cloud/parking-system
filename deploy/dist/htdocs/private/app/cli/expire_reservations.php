<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'bootstrap.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'reservations.php';

$expiredCount = expire_parkwise_reservations($pdo);
fwrite(STDOUT, 'Expired reservations: ' . $expiredCount . PHP_EOL);
