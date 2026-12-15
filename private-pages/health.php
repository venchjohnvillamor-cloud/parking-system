<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=UTF-8');

$requiredVariables = [
    'APP_ENV',
    'DB_DRIVER',
    'DB_HOST',
    'DB_PORT',
    'DB_NAME',
    'DB_USER',
    'DB_PASSWORD',
];

$configured = [];
foreach ($requiredVariables as $variable) {
    $configured[$variable] = getenv($variable) !== false && getenv($variable) !== '';
}

$availableDrivers = PDO::getAvailableDrivers();

echo json_encode([
    'status' => in_array('pgsql', $availableDrivers, true) && !in_array(false, $configured, true)
        ? 'ready'
        : 'configuration_incomplete',
    'required_variables' => $configured,
    'pdo_drivers' => $availableDrivers,
], JSON_UNESCAPED_SLASHES);
