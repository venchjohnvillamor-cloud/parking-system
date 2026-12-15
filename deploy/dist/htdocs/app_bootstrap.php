<?php

declare(strict_types=1);

$localAppRoot = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app';
$hostedAppRoot = __DIR__ . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'app';

if (is_file($localAppRoot . DIRECTORY_SEPARATOR . 'bootstrap.php')) {
    $appRoot = $localAppRoot;
} elseif (is_file($hostedAppRoot . DIRECTORY_SEPARATOR . 'bootstrap.php')) {
    $appRoot = $hostedAppRoot;
} else {
    throw new RuntimeException('Unable to locate the application bootstrap.');
}

if (!defined('APP_ROOT')) {
    define('APP_ROOT', $appRoot);
}
if (!defined('APP_PUBLIC_ROOT')) {
    define('APP_PUBLIC_ROOT', __DIR__);
}

require APP_ROOT . DIRECTORY_SEPARATOR . 'bootstrap.php';
