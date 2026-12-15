<?php

return [
    'app' => [
        'env' => 'production',
        'base_url' => '/',
    ],
    'database' => [
        'host' => 'REPLACE_WITH_INFINITYFREE_DATABASE_HOST',
        'name' => 'REPLACE_WITH_DATABASE_NAME',
        'username' => 'REPLACE_WITH_DATABASE_USERNAME',
        'password' => 'REPLACE_WITH_DATABASE_PASSWORD',
        'charset' => 'utf8mb4',
    ],
    'security' => [
        'vehicle_qr_secret' => 'replace-with-a-unique-64-character-hex-secret',
        'force_password_change' => false,
    ],
];
