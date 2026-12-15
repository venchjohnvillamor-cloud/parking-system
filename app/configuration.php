<?php

declare(strict_types=1);

if (!defined('APP_ROOT')) {
    define('APP_ROOT', __DIR__);
}

if (!defined('APP_PUBLIC_ROOT')) {
    define('APP_PUBLIC_ROOT', dirname(APP_ROOT) . DIRECTORY_SEPARATOR . 'public');
}

function parkwise_config_file_path(): string
{
    return dirname(APP_ROOT) . DIRECTORY_SEPARATOR . 'config.local.php';
}

function parkwise_config(): array
{
    static $config = null;
    if (is_array($config)) {
        return $config;
    }

    $configPath = parkwise_config_file_path();
    if (!is_file($configPath)) {
        return $config = [];
    }

    $loadedConfig = require $configPath;
    if (!is_array($loadedConfig)) {
        throw new RuntimeException('Local configuration must return an array.');
    }

    return $config = $loadedConfig;
}

function parkwise_app_environment(): string
{
    $config = parkwise_config();
    $appConfig = $config['app'] ?? [];
    if (!is_array($appConfig)) {
        throw new RuntimeException('App configuration is invalid.');
    }

    $environment = $appConfig['env'] ?? 'local';
    if (!is_string($environment) || !in_array($environment, ['local', 'production'], true)) {
        throw new RuntimeException('app.env must be either local or production.');
    }

    return $environment;
}

function parkwise_resolve_base_url(?string $configuredBaseUrl, ?string $scriptName): string
{
    $configuredBaseUrl = trim((string) $configuredBaseUrl);
    if ($configuredBaseUrl !== '') {
        $parts = parse_url($configuredBaseUrl);
        if (
            $parts === false
            || isset($parts['query'])
            || isset($parts['fragment'])
            || isset($parts['user'])
            || isset($parts['pass'])
        ) {
            throw new RuntimeException('app.base_url must not contain credentials, a query, or a fragment.');
        }

        if (isset($parts['scheme'])) {
            if (
                !in_array(strtolower((string) $parts['scheme']), ['http', 'https'], true)
                || empty($parts['host'])
            ) {
                throw new RuntimeException('app.base_url must be an HTTP(S) URL or an absolute path.');
            }
        } elseif (!str_starts_with($configuredBaseUrl, '/') || str_starts_with($configuredBaseUrl, '//')) {
            throw new RuntimeException('app.base_url must be an HTTP(S) URL or an absolute path.');
        }

        return rtrim($configuredBaseUrl, '/');
    }

    $scriptName = str_replace('\\', '/', (string) $scriptName);
    if ($scriptName === '') {
        return '';
    }

    $scriptDirectory = rtrim(str_replace('\\', '/', dirname($scriptName)), '/');
    return $scriptDirectory === '.' ? '' : $scriptDirectory;
}

function parkwise_base_url(): string
{
    $config = parkwise_config();
    $appConfig = $config['app'] ?? [];
    if (!is_array($appConfig)) {
        throw new RuntimeException('App configuration is invalid.');
    }

    $configuredBaseUrl = $appConfig['base_url'] ?? null;
    if ($configuredBaseUrl !== null && !is_string($configuredBaseUrl)) {
        throw new RuntimeException('app.base_url must be a string.');
    }

    return parkwise_resolve_base_url(
        $configuredBaseUrl,
        (string) ($_SERVER['SCRIPT_NAME'] ?? '')
    );
}

function app_url(string $path = ''): string
{
    if (preg_match('/\A(?:[a-z][a-z0-9+.-]*:|\/\/)/i', $path) === 1) {
        throw new InvalidArgumentException('Application URLs must be relative paths.');
    }

    $baseUrl = parkwise_base_url();
    $path = ltrim($path, '/');
    if ($path === '') {
        return ($baseUrl === '' ? '' : $baseUrl) . '/';
    }

    return ($baseUrl === '' ? '' : $baseUrl) . '/' . $path;
}
