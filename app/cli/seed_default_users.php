<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'bootstrap.php';

$accounts = [
    [
        'name' => 'Admin',
        'email' => 'admin@gmail.com',
        'password' => 'admin123',
        'role' => 'admin',
    ],
    [
        'name' => 'Attendant',
        'email' => 'attendant@gmail.com',
        'password' => 'attendant123',
        'role' => 'attendant',
    ],
];
$insert = $pdo->prepare(
    'INSERT INTO users (name, email, `password`, role, must_change_password)
    VALUES (:name, :email, :password, :role, 1)
    ON DUPLICATE KEY UPDATE user_id = user_id'
);

$created = 0;
$skipped = 0;
$pdo->beginTransaction();
try {
    foreach ($accounts as $account) {
        if (!password_meets_policy($account['password'])) {
            throw new RuntimeException('A default test password does not meet the configured password policy.');
        }
        $insert->execute([
            'name' => $account['name'],
            'email' => $account['email'],
            'password' => password_hash($account['password'], PASSWORD_DEFAULT),
            'role' => $account['role'],
        ]);
        if ($insert->rowCount() === 1) {
            record_activity($pdo, (int) $pdo->lastInsertId(), 'default_test_account_seeded');
            $created++;
        } else {
            $skipped++;
        }
    }

    $pdo->commit();
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    throw $exception;
}

fwrite(STDOUT, sprintf(
    "Default local test account seed complete: %d created, %d skipped.\n",
    $created,
    $skipped
));
