<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'database.php';
require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'helpers.php';
$pdo = database_connection();

$lockName = 'parkwise:first_admin';
$lockQuery = $pdo->prepare('SELECT GET_LOCK(:lock_name, :timeout_seconds)');
$lockQuery->execute(['lock_name' => $lockName, 'timeout_seconds' => 10]);
if ((int) $lockQuery->fetchColumn() !== 1) {
    fwrite(STDERR, "Could not obtain the first-admin setup lock. Try again shortly.\n");
    exit(1);
}

$exitCode = 0;
try {
    $adminCountQuery = $pdo->prepare('SELECT COUNT(*) FROM users WHERE role = :role');
    $adminCountQuery->execute(['role' => 'admin']);
    if ((int) $adminCountQuery->fetchColumn() > 0) {
        throw new RuntimeException('An admin account already exists; this setup can only be used once.');
    }

    fwrite(STDOUT, "Create the first local administrator\n");
    fwrite(STDOUT, "Name: ");
    $name = trim((string) fgets(STDIN));
    fwrite(STDOUT, "Email [admin@gmail.com]: ");
    $emailInput = trim((string) fgets(STDIN));
    $email = strtolower($emailInput === '' ? 'admin@gmail.com' : $emailInput);

    if ($name === '' || mb_strlen($name) > 120) {
        throw new InvalidArgumentException('Name must be between 1 and 120 characters.');
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
        throw new InvalidArgumentException('Enter a valid email address (maximum 190 characters).');
    }

    if (PHP_OS_FAMILY === 'Windows') {
        $passwordCommand = 'powershell -NoProfile -Command "$p=Read-Host -Prompt \'Admin password\' -AsSecureString; $b=[Runtime.InteropServices.Marshal]::SecureStringToBSTR($p); try {[Runtime.InteropServices.Marshal]::PtrToStringBSTR($b)} finally {[Runtime.InteropServices.Marshal]::ZeroFreeBSTR($b)}"';
        $password = shell_exec($passwordCommand);
        if (!is_string($password)) {
            throw new RuntimeException('Unable to read a hidden password. Run this from PowerShell or XAMPP Shell.');
        }
        $password = rtrim($password, "\r\n");
    } else {
        fwrite(STDOUT, "Password (input hidden): ");
        exec('stty -echo');
        $password = rtrim((string) fgets(STDIN), "\r\n");
        exec('stty echo');
        fwrite(STDOUT, "\n");
    }

    if (!password_meets_policy($password)) {
        throw new InvalidArgumentException('Password must be at least 7 characters and no more than 72 bytes.');
    }

    $pdo->beginTransaction();
    $insert = $pdo->prepare(
        'INSERT INTO users (name, email, `password`, role)
        VALUES (:name, :email, :password, :role)'
    );
    $insert->execute([
        'name' => $name,
        'email' => $email,
        'password' => password_hash($password, PASSWORD_DEFAULT),
        'role' => 'admin',
    ]);
    $adminId = (int) $pdo->lastInsertId();
    record_activity($pdo, $adminId, 'admin_created');
    $pdo->commit();
    fwrite(STDOUT, "Administrator created. Sign in at http://localhost/parking-system/public/login.php\n");
} catch (PDOException $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ($exception->getCode() === '23000') {
        fwrite(STDERR, "That email address is already in use.\n");
    } else {
        error_log('First administrator creation failed: ' . $exception->getMessage());
        fwrite(STDERR, "Administrator creation failed. Check the PHP error log.\n");
    }
    $exitCode = 1;
} catch (InvalidArgumentException | RuntimeException $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, $exception->getMessage() . "\n");
    $exitCode = 1;
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('First administrator creation failed: ' . $exception->getMessage());
    fwrite(STDERR, "Administrator creation failed. Check the PHP error log.\n");
    $exitCode = 1;
} finally {
    $releaseLock = $pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
    $releaseLock->execute(['lock_name' => $lockName]);
}

exit($exitCode);
