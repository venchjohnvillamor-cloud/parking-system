<?php

declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'configuration.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'helpers.php';

function current_user(): ?array
{
    return isset($_SESSION['user']) && is_array($_SESSION['user'])
        ? $_SESSION['user']
        : null;
}

function forced_password_change_enabled(): bool
{
    static $enabled = null;
    if ($enabled !== null) {
        return $enabled;
    }

    $configPath = parkwise_config_file_path();
    if (!is_file($configPath)) {
        return $enabled = false;
    }

    $config = parkwise_config();
    if (!is_array($config) || (isset($config['security']) && !is_array($config['security']))) {
        throw new RuntimeException('Local security configuration is invalid.');
    }
    $value = $config['security']['force_password_change'] ?? false;
    if (!is_bool($value)) {
        throw new RuntimeException('security.force_password_change must be a boolean.');
    }

    return $enabled = $value;
}

function require_authenticated_user(): array
{
    global $pdo;

    $sessionUser = current_user();
    $userId = filter_var(
        $sessionUser['user_id'] ?? null,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );
    if ($userId === false) {
        invalidate_session();
    }

    $statement = $pdo->prepare(
        'SELECT user_id, name, email, role, must_change_password
        FROM users WHERE user_id = :user_id LIMIT 1'
    );
    $statement->execute(['user_id' => $userId]);
    $account = $statement->fetch();
    if ($account === false || !in_array($account['role'], ['admin', 'attendant', 'customer'], true)) {
        invalidate_session();
    }

    $user = [
        'user_id' => (int) $account['user_id'],
        'name' => (string) $account['name'],
        'email' => (string) $account['email'],
        'role' => (string) $account['role'],
        'must_change_password' => (int) $account['must_change_password'] === 1,
    ];
    $_SESSION['user'] = $user;

    $currentPage = basename(str_replace(
        '\\',
        '/',
        (string) ($_SERVER['SCRIPT_NAME'] ?? '')
    ));
    if (
        forced_password_change_enabled()
        && $user['must_change_password']
        && $currentPage !== 'change_password.php'
    ) {
        redirect('change_password.php');
    }

    return $user;
}

function invalidate_session(): never
{
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
    redirect('login.php');
}

function dashboard_path(string $role): string
{
    $paths = [
        'admin' => 'admin.php',
        'attendant' => 'attendant.php',
        'customer' => 'customer.php',
    ];

    if (!isset($paths[$role])) {
        throw new InvalidArgumentException('Unknown account role.');
    }

    return $paths[$role];
}

function redirect(string $path): never
{
    header('Location: ' . app_url($path));
    exit;
}

function redirect_to_dashboard(): never
{
    $user = require_authenticated_user();
    redirect(dashboard_path((string) $user['role']));
}

function require_role(string $role): void
{
    if (!in_array($role, ['admin', 'attendant', 'customer'], true)) {
        throw new InvalidArgumentException('Unknown account role.');
    }

    $user = require_authenticated_user();
    if ($user['role'] === $role) {
        return;
    }

    http_response_code(403);
    $pageTitle = 'Access denied';
    require __DIR__ . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'header.php';
    echo '<main class="page-shell"><section class="panel message-panel"><p class="eyebrow">403 · Access denied</p>';
    echo '<h1>This page is not available for your account</h1>';
    echo '<p>Your role does not have access to this page.</p>';
    echo '<a class="button button-primary" href="' . h(dashboard_path((string) $user['role'])) . '">Go to your dashboard</a>';
    echo '</section></main>';
    require __DIR__ . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'footer.php';
    exit;
}
