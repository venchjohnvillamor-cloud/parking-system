<?php

declare(strict_types=1);

$requestPath = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$requestPath = is_string($requestPath) ? $requestPath : '/';
$requestPath = '/' . ltrim(rawurldecode($requestPath), '/');

if ($requestPath === '/' || $requestPath === '') {
    $requestPath = '/index.php';
}

$relativePath = ltrim($requestPath, '/');
$publicRoot = realpath(__DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'public');
$pageRoot = realpath(__DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'private-pages');
$relativeFilesystemPath = str_replace('/', DIRECTORY_SEPARATOR, $relativePath);

$staticCandidate = $publicRoot === false
    ? false
    : realpath($publicRoot . DIRECTORY_SEPARATOR . $relativeFilesystemPath);
$pageCandidate = $pageRoot === false
    ? false
    : realpath($pageRoot . DIRECTORY_SEPARATOR . $relativeFilesystemPath);

if (
    $staticCandidate !== false
    && $publicRoot !== false
    && str_starts_with($staticCandidate, $publicRoot)
    && is_file($staticCandidate)
) {
    $candidate = $staticCandidate;
} elseif (
    $pageCandidate !== false
    && $pageRoot !== false
    && str_starts_with($pageCandidate, $pageRoot)
    && is_file($pageCandidate)
) {
    $candidate = $pageCandidate;
} else {
    http_response_code(404);
    if ($pageRoot !== false) {
        require $pageRoot . DIRECTORY_SEPARATOR . 'errors' . DIRECTORY_SEPARATOR . '404.php';
    } else {
        exit('Not found');
    }
    return;
}

if (strtolower(pathinfo($candidate, PATHINFO_EXTENSION)) !== 'php') {
    $extension = strtolower(pathinfo($candidate, PATHINFO_EXTENSION));
    $contentTypes = [
        'css' => 'text/css; charset=UTF-8',
        'js' => 'text/javascript; charset=UTF-8',
        'json' => 'application/json; charset=UTF-8',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'ico' => 'image/x-icon',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf' => 'font/ttf',
        'pdf' => 'application/pdf',
    ];
    header('Content-Type: ' . ($contentTypes[$extension] ?? 'application/octet-stream'));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: public, max-age=3600');
    readfile($candidate);
    return;
}

$_SERVER['SCRIPT_NAME'] = $requestPath;
$_SERVER['PHP_SELF'] = $requestPath;
$_SERVER['SCRIPT_FILENAME'] = $candidate;

chdir(dirname($candidate));
require $candidate;
