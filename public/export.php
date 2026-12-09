<?php

declare(strict_types=1);

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'bootstrap.php';
require_role('admin');
redirect_to_dashboard();
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'analytics.php';

$query = [
    'range' => 'custom',
    'from' => is_string($_GET['from'] ?? null) ? $_GET['from'] : '',
    'to' => is_string($_GET['to'] ?? null) ? $_GET['to'] : '',
    'include_test_data' => is_string($_GET['include_test_data'] ?? null) ? $_GET['include_test_data'] : '0',
];
$range = analytics_range($query);
if ($range['error'] !== null) {
    http_response_code(400);
    exit(h($range['error']));
}

$testCondition = analytics_test_condition($range['include_test_data'], 'b');
$statement = $pdo->prepare(
    "SELECT b.id, b.plate_number, b.booking_type, b.status, b.booking_time,
        b.scheduled_at, b.expires_at, b.checked_in_at, b.checked_out_at,
        b.amount, b.payment_method, b.payment_status, b.paid_at,
        b.receipt_number, b.is_test_data, s.slot_code, s.zone,
        u.name AS driver_name, u.email AS driver_email
    FROM bookings AS b
    INNER JOIN parking_slots AS s ON s.id = b.slot_id
    LEFT JOIN users AS u ON u.id = b.driver_id
    WHERE b.booking_time >= :range_start
        AND b.booking_time < :range_end
        AND {$testCondition}
    ORDER BY b.booking_time, b.id"
);
$statement->execute([
    'range_start' => $range['from']->format('Y-m-d 00:00:00'),
    'range_end' => $range['to']->modify('+1 day')->format('Y-m-d 00:00:00'),
]);

$filename = sprintf(
    'parking-records-%s-to-%s.csv',
    $range['from']->format('Y-m-d'),
    $range['to']->format('Y-m-d')
);
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: no-store, private');

$output = fopen('php://output', 'wb');
if ($output === false) {
    throw new RuntimeException('Unable to open the CSV output stream.');
}
fwrite($output, "\xEF\xBB\xBF");
$headers = [
    'Booking ID', 'Plate', 'Slot', 'Zone', 'Booking type', 'Status', 'Booking time',
    'Scheduled at', 'Expires at', 'Checked in at', 'Checked out at', 'Amount PHP',
    'Payment method', 'Payment status', 'Paid at', 'Receipt number', 'Driver name',
    'Driver email', 'Test data',
];
fputcsv($output, $headers, ',', '"', '');

while ($row = $statement->fetch()) {
    $values = [
        (int) $row['id'],
        $row['plate_number'],
        $row['slot_code'],
        $row['zone'],
        $row['booking_type'],
        $row['status'],
        $row['booking_time'],
        $row['scheduled_at'],
        $row['expires_at'],
        $row['checked_in_at'],
        $row['checked_out_at'],
        number_format((float) $row['amount'], 2, '.', ''),
        $row['payment_method'],
        $row['payment_status'],
        $row['paid_at'],
        $row['receipt_number'],
        $row['driver_name'],
        $row['driver_email'],
        (int) $row['is_test_data'] === 1 ? 'yes' : 'no',
    ];
    fputcsv($output, array_map('csv_safe_value', $values), ',', '"', '');
}

fclose($output);
