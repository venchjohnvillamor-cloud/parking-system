<?php

declare(strict_types=1);

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'operations.php';
require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'analytics.php';
require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'auth.php';

$dashboardPaths = [
    'admin' => 'admin.php',
    'attendant' => 'attendant.php',
    'customer' => 'customer.php',
];
foreach ($dashboardPaths as $role => $expectedPath) {
    if (dashboard_path($role) !== $expectedPath) {
        throw new RuntimeException('Role dashboard routing test failed.');
    }
}
try {
    dashboard_path('unknown');
    throw new RuntimeException('Invalid role should not resolve to a dashboard.');
} catch (InvalidArgumentException) {
}

$rate = [
    'rate_first_period_hours' => 3,
    'rate_first_period_amount' => '30.00',
    'rate_additional_hour_amount' => '10.00',
];
$feeCases = [
    [0, 3000],
    [3 * 3600, 3000],
    [(3 * 3600) + 1, 4000],
    [4 * 3600, 4000],
    [(4 * 3600) + 1, 5000],
];
foreach ($feeCases as [$duration, $expected]) {
    if (parking_fee_cents($duration, $rate) !== $expected) {
        throw new RuntimeException('Parking fee boundary test failed.');
    }
}

if (csv_safe_value('=1+1') !== "'=1+1") {
    throw new RuntimeException('CSV formula-injection guard test failed.');
}

$customRange = analytics_range([
    'range' => 'custom',
    'from' => '2026-01-01',
    'to' => '2026-01-31',
    'include_test_data' => '1',
]);
if (
    $customRange['error'] !== null
    || $customRange['from']->format('Y-m-d') !== '2026-01-01'
    || $customRange['to']->format('Y-m-d') !== '2026-01-31'
    || !$customRange['include_test_data']
) {
    throw new RuntimeException('Analytics custom date range test failed.');
}

$invalidRange = analytics_range([
    'range' => 'custom',
    'from' => '2026-02-01',
    'to' => '2026-01-01',
]);
if ($invalidRange['error'] === null) {
    throw new RuntimeException('Analytics invalid range test failed.');
}

echo "All parking helper tests passed.\n";
