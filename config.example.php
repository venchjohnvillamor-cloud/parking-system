<?php

return [
    'app' => [
        'env' => 'local',
        'base_url' => '/parking-system/public',
    ],
    'database' => [
        'host' => '127.0.0.1',
        'name' => 'parking_system',
        'username' => 'root',
        'password' => 'your-local-password',
        'charset' => 'utf8mb4',
    ],
    'security' => [
        'vehicle_qr_secret' => 'replace-with-a-unique-64-character-hex-secret',
        'force_password_change' => false,
    ],
];
