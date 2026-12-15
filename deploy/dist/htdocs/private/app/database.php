<?php

declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'configuration.php';

function database_connection(): PDO
{
    static $connection = null;
    if ($connection instanceof PDO) {
        return $connection;
    }

    $configPath = parkwise_config_file_path();
    if (!is_file($configPath)) {
        throw new RuntimeException(
            'Missing config.local.php. Copy config.example.php and set your local database credentials.'
        );
    }

    $config = parkwise_config();
    if (!is_array($config) || !isset($config['database']) || !is_array($config['database'])) {
        throw new RuntimeException('Database configuration is invalid.');
    }

    $database = $config['database'];
    foreach (['host', 'name', 'username', 'password', 'charset'] as $requiredKey) {
        if (!isset($database[$requiredKey]) || !is_string($database[$requiredKey])) {
            throw new RuntimeException('Database configuration is missing a required value.');
        }
    }

    $dsn = sprintf(
        'mysql:host=%s;dbname=%s;charset=%s',
        $database['host'],
        $database['name'],
        $database['charset']
    );

    try {
        $newConnection = new PDO($dsn, $database['username'], $database['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $timezoneStatement = $newConnection->prepare("SET time_zone = '+08:00'");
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
