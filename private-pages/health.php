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
$database = [
    'connected' => false,
    'tables_visible' => false,
];

if (in_array('pgsql', $availableDrivers, true) && !in_array(false, $configured, true)) {
    $dsn = sprintf(
        'pgsql:host=%s;port=%s;dbname=%s;sslmode=%s',
        getenv('DB_HOST'),
        getenv('DB_PORT') ?: '5432',
        getenv('DB_NAME') ?: 'postgres',
        getenv('DB_SSLMODE') ?: 'require'
    );

    try {
        $pdo = new PDO(
            $dsn,
            (string) getenv('DB_USER'),
            (string) getenv('DB_PASSWORD'),
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => 10,
            ]
        );
        $pdo->query('SELECT 1')->fetchColumn();
        $database['connected'] = true;

        $requiredTables = [
            'users',
            'vehicles',
            'parking_locations',
            'parking_slots',
            'reservations',
            'parking_sessions',
            'payments',
            'activity_logs',
            'system_settings',
        ];
        $missingTables = [];
        foreach ($requiredTables as $table) {
            $statement = $pdo->prepare(
                'SELECT EXISTS (
                    SELECT 1 FROM information_schema.tables
                    WHERE table_schema = \'public\' AND table_name = :table_name
                )'
            );
            $statement->execute(['table_name' => $table]);
            if ((bool) $statement->fetchColumn() === false) {
                $missingTables[] = $table;
            }
        }
        $database['missing_tables'] = $missingTables;
        $database['tables_visible'] = $missingTables === [];
    } catch (PDOException $exception) {
        $database['error'] = 'database_connection_failed';
        $database['error_code'] = (string) $exception->getCode();
    }
}

echo json_encode([
    'status' => $database['connected'] && $database['tables_visible']
        ? 'ready'
        : 'not_ready',
    'required_variables' => $configured,
    'pdo_drivers' => $availableDrivers,
    'database' => $database,
], JSON_UNESCAPED_SLASHES);
