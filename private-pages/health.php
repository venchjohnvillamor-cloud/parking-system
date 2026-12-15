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

        try {
            $availability = $pdo->prepare(
                "SELECT l.location_id,
                    COUNT(s.slot_id) AS capacity_count,
                    COUNT(s.slot_id) FILTER (
                        WHERE s.status = 'Available'
                        AND NOT EXISTS (
                            SELECT 1 FROM parking_sessions ps
                            WHERE ps.slot_id = s.slot_id
                            AND ps.status = 'Active'
                            AND ps.exit_time IS NULL
                        )
                    ) AS available_count
                FROM parking_locations l
                LEFT JOIN parking_slots s ON s.location_id = l.location_id
                    AND s.status <> 'Maintenance'
                WHERE l.status = 'Active'
                GROUP BY l.location_id
                ORDER BY l.location_id"
            );
            $availability->execute();
            $availability->fetchAll();
            $database['customer_dashboard_queries'] = 'ok';
        } catch (Throwable $exception) {
            $database['customer_dashboard_queries'] = 'failed';
            $database['customer_dashboard_error'] = $exception->getMessage();
        }

        $dashboardChecks = [
            'vehicles' => 'SELECT vehicle_id, plate_number, vehicle_type, model, color FROM vehicles LIMIT 1',
            'reservations' => "SELECT reservation_id, status, start_time, end_time FROM reservations LIMIT 1",
            'active_sessions' => "SELECT session_id, status, exit_time FROM parking_sessions LIMIT 1",
            'history' => "SELECT ps.session_id, ps.entry_time, ps.exit_time FROM parking_sessions ps LIMIT 1",
            'payments' => "SELECT payment_id, amount, payment_status FROM payments LIMIT 1",
            'settings' => "SELECT setting_name, setting_value FROM system_settings LIMIT 1",
        ];
        $database['dashboard_checks'] = [];
        foreach ($dashboardChecks as $name => $sql) {
            try {
                $pdo->query($sql)->fetchAll();
                $database['dashboard_checks'][$name] = 'ok';
            } catch (Throwable $exception) {
                $database['dashboard_checks'][$name] = 'failed';
                $database['dashboard_errors'][$name] = $exception->getMessage();
            }
        }

        $pdo->beginTransaction();
        try {
            $statement = $pdo->prepare(
                'INSERT INTO users (name, email, password, role)
                VALUES (:name, :email, :password, :role)
                RETURNING user_id'
            );
            $statement->execute([
                'name' => 'Health Check',
                'email' => 'health-' . bin2hex(random_bytes(8)) . '@example.com',
                'password' => password_hash('HealthCheck123', PASSWORD_DEFAULT),
                'role' => 'customer',
            ]);
            $inserted = $statement->fetch();
            $activity = $pdo->prepare(
                'INSERT INTO activity_logs (user_id, action) VALUES (:user_id, :action)'
            );
            $activity->execute([
                'user_id' => (int) $inserted['user_id'],
                'action' => 'customer_registered',
            ]);
            $pdo->rollBack();
            $database['registration_insert'] = 'ok';
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $database['registration_insert'] = 'failed';
            $database['registration_error'] = get_class($exception);
            $database['registration_error_code'] = (string) $exception->getCode();
            $database['registration_error_message'] = $exception->getMessage();
        }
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
