<?php

declare(strict_types=1);

if (!defined('APP_ROOT')) {
    define('APP_ROOT', __DIR__);
}
if (!defined('APP_PUBLIC_ROOT')) {
    define('APP_PUBLIC_ROOT', dirname(APP_ROOT) . DIRECTORY_SEPARATOR . 'public');
}

require_once APP_ROOT . DIRECTORY_SEPARATOR . 'configuration.php';

$appEnvironment = parkwise_app_environment();
if (!defined('APP_BASE_URL')) {
    define('APP_BASE_URL', parkwise_base_url());
}

if ($appEnvironment === 'production') {
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
    set_exception_handler(static function (Throwable $exception): void {
        error_log('Uncaught ' . get_class($exception) . ': ' . $exception->getMessage());
        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, "An unexpected error occurred.\n");
            return;
        }

        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: text/html; charset=UTF-8');
        }

        require APP_PUBLIC_ROOT . DIRECTORY_SEPARATOR . 'errors' . DIRECTORY_SEPARATOR . '500.php';
    });
    register_shutdown_function(static function (): void {
        $error = error_get_last();
        if (
            $error === null
            || !in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)
        ) {
            return;
        }

        error_log(
            'Fatal error: ' . $error['message']
            . ' in ' . $error['file'] . ':' . $error['line']
        );
        if (PHP_SAPI !== 'cli') {
            if (!headers_sent()) {
                http_response_code(500);
                header('Content-Type: text/html; charset=UTF-8');
            }
            require APP_PUBLIC_ROOT . DIRECTORY_SEPARATOR . 'errors' . DIRECTORY_SEPARATOR . '500.php';
        }
    });

    if (getenv('VERCEL') !== '1') {
        $logDirectory = dirname(APP_ROOT) . DIRECTORY_SEPARATOR . 'logs';
        if (!is_dir($logDirectory) && !mkdir($logDirectory, 0700, true) && !is_dir($logDirectory)) {
            throw new RuntimeException('The private PHP error log directory could not be created.');
        }
        if (!is_writable($logDirectory)) {
            throw new RuntimeException('The private PHP error log directory is not writable.');
        }
        if (ini_set('error_log', $logDirectory . DIRECTORY_SEPARATOR . 'php-errors.log') === false) {
            throw new RuntimeException('PHP could not configure the private error log.');
        }
    } else {
        ini_set('error_log', 'php://stderr');
    }
}

require_once APP_ROOT . DIRECTORY_SEPARATOR . 'database.php';
$pdo = database_connection();

date_default_timezone_set('Asia/Manila');

if (session_status() !== PHP_SESSION_ACTIVE) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_set_cookie_params([
        'httponly' => true,
        'secure' => $appEnvironment === 'production',
        'samesite' => 'Lax',
        'path' => '/',
    ]);
    session_start();
}

require_once APP_ROOT . DIRECTORY_SEPARATOR . 'auth.php';
