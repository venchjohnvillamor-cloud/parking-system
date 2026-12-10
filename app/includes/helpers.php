<?php

declare(strict_types=1);

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function password_meets_policy(string $password): bool
{
    return mb_strlen($password, 'UTF-8') >= 7 && strlen($password) <= 72;
}

function csrf_token(): string
{
    if (!isset($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function csrf_is_valid(mixed $submittedToken): bool
{
    return isset($_SESSION['csrf_token'])
        && is_string($submittedToken)
        && hash_equals($_SESSION['csrf_token'], $submittedToken);
}

function post_string(string $key): string
{
    $value = $_POST[$key] ?? '';

    return is_string($value) ? $value : '';
}

function record_activity(PDO $pdo, ?int $userId, string $action): void
{
    if ($userId !== null && $userId < 1) {
        throw new InvalidArgumentException('Activity user ID must be positive.');
    }
    if (!preg_match('/^[a-z][a-z0-9_]{0,254}$/', $action)) {
        throw new InvalidArgumentException('Activity action is invalid.');
    }

    $statement = $pdo->prepare(
        'INSERT INTO activity_logs (user_id, action) VALUES (:user_id, :action)'
    );
    $statement->execute([
        'user_id' => $userId,
        'action' => $action,
    ]);
}

function csrf_failure(): never
{
    http_response_code(400);
    $pageTitle = 'Request expired';
    require __DIR__ . DIRECTORY_SEPARATOR . 'header.php';
    echo '<main class="page-shell"><section class="panel message-panel"><p class="eyebrow">Please try again</p>';
    echo '<h1>That form has expired</h1><p>Reload the page and submit the form again.</p>';
    echo '<a class="button button-primary" href="javascript:history.back()">Return to form</a></section></main>';
    require __DIR__ . DIRECTORY_SEPARATOR . 'footer.php';
    exit;
}
