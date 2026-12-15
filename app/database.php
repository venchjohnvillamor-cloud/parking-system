<?php

declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'configuration.php';

function database_connection(): PDO
{
    static $connection = null;
    if ($connection instanceof PDO) {
        return $connection;
    }

    $config = parkwise_config();
    if (!is_array($config) || !isset($config['database']) || !is_array($config['database'])) {
        throw new RuntimeException('Database configuration is invalid.');
    }

    $database = $config['database'];
    foreach (['host', 'name', 'username', 'password'] as $requiredKey) {
        if (!isset($database[$requiredKey]) || !is_string($database[$requiredKey])) {
            throw new RuntimeException('Database configuration is missing a required value.');
        }
    }

    $driver = strtolower((string) ($database['driver'] ?? 'mysql'));
    $charset = (string) ($database['charset'] ?? 'utf8mb4');
    $port = (string) ($database['port'] ?? ($driver === 'pgsql' ? '5432' : '3306'));
    $sslmode = (string) ($database['sslmode'] ?? 'prefer');
    if ($driver === 'pgsql') {
        $dsn = sprintf(
            'pgsql:host=%s;port=%s;dbname=%s;sslmode=%s',
            $database['host'],
            $port,
            $database['name'],
            $sslmode
        );
    } elseif ($driver === 'mysql') {
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=%s',
            $database['host'],
            $port,
            $database['name'],
            $charset
        );
    } else {
        throw new RuntimeException('Database driver must be mysql or pgsql.');
    }

    try {
        $newConnection = new PDO($dsn, $database['username'], $database['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $timezoneStatement = $newConnection->prepare(
            $driver === 'pgsql'
                ? "SET TIME ZONE 'Asia/Manila'"
                : "SET time_zone = '+08:00'"
        );
        $timezoneStatement->execute();
    } catch (PDOException $exception) {
        error_log('ParkEase database connection failed: ' . $exception->getMessage());
        throw new RuntimeException(
            'Unable to connect to the database. Check config.local.php and confirm MySQL is running.',
            0,
            $exception
        );
    }

    $connection = $newConnection;
    return $connection;
}
