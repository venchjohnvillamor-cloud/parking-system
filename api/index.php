<?php

declare(strict_types=1);

$requestPath = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$requestPath = is_string($requestPath) ? $requestPath : '/';
$requestPath = '/' . ltrim(rawurldecode($requestPath), '/');

if ($requestPath === '/' || $requestPath === '') {
    $requestPath = '/index.php';
}

$relativePath = ltrim($requestPath, '/');
$candidate = realpath(__DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'public'
    . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath));

$publicRoot = realpath(__DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'public');
if ($candidate === false || $publicRoot === false || !str_starts_with($candidate, $publicRoot)) {
    http_response_code(404);
    require $publicRoot . DIRECTORY_SEPARATOR . 'errors' . DIRECTORY_SEPARATOR . '404.php';
    return;
}

if (!is_file($candidate) || strtolower(pathinfo($candidate, PATHINFO_EXTENSION)) !== 'php') {
    http_response_code(404);
    require $publicRoot . DIRECTORY_SEPARATOR . 'errors' . DIRECTORY_SEPARATOR . '404.php';
    return;
}

$_SERVER['SCRIPT_NAME'] = $requestPath;
$_SERVER['PHP_SELF'] = $requestPath;
$_SERVER['SCRIPT_FILENAME'] = $candidate;

chdir(dirname($candidate));
require $candidate;
