<?php

declare(strict_types=1);

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'fees.php';
require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'analytics.php';
require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'analytics_exports.php';
require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'auth.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'parking_sessions.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'payments.php';
require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'reservations.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'system_settings.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'parking_slots.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'qr_tokens.php';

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
if (
    parkwise_resolve_base_url(null, '/parking-system/public/login.php') !== '/parking-system/public'
    || parkwise_resolve_base_url(null, '/login.php') !== ''
    || parkwise_resolve_base_url('/parking', '/login.php') !== '/parking'
    || parkwise_resolve_base_url('https://example.test/parking', '/login.php') !== 'https://example.test/parking'
) {
    throw new RuntimeException('Application base URL resolution test failed.');
}
if (
    !password_meets_policy('1234567')
    || password_meets_policy('123456')
    || !password_meets_policy('ééééééé')
    || password_meets_policy(str_repeat('a', 73))
) {
    throw new RuntimeException('Password length policy boundary test failed.');
}
try {
    dashboard_path('unknown');
    throw new RuntimeException('Invalid role should not resolve to a dashboard.');
} catch (InvalidArgumentException) {
}

$hourlyRates = [
    'Motorcycle' => '20.00',
    'Car' => '40.00',
    'SUV/Van' => '50.00',
];
$entryTime = '2026-03-01 10:00:00';
$feeCases = [
    ['2026-03-01 10:00:00', 0],
    ['2026-03-01 10:59:00', 4000],
    ['2026-03-01 11:00:00', 4000],
    ['2026-03-01 13:00:00', 12000],
    ['2026-03-01 13:01:00', 16000],
];
foreach ($feeCases as [$exitTime, $expected]) {
    if (calculate_parking_fee($entryTime, $exitTime, 'Car', $hourlyRates) !== $expected) {
        throw new RuntimeException('Parking fee boundary test failed.');
    }
}
if (calculate_parking_fee($entryTime, '2026-03-01 11:00:00', 'Motorcycle', $hourlyRates) !== 2000) {
    throw new RuntimeException('Vehicle-specific hourly rate test failed.');
}

$invalidFeeRejected = false;
try {
    calculate_parking_fee($entryTime, '2026-03-01 09:59:00', 'Car', $hourlyRates);
} catch (InvalidArgumentException) {
    $invalidFeeRejected = true;
}
if (!$invalidFeeRejected) {
    throw new RuntimeException('Exit-before-entry fee calculation should be rejected.');
}

$testSigningKey = str_repeat("\xA5", 32);
$vehicleToken = derive_permanent_vehicle_qr_token(12, $testSigningKey);
$reservationToken = derive_qr_context_token('reservation', 23, 1, $testSigningKey);
if (
    strlen($vehicleToken) !== 64
    || $vehicleToken !== hash_hmac('sha256', 'vehicle|12|1', $testSigningKey)
    || $vehicleToken !== derive_permanent_vehicle_qr_token(12, $testSigningKey)
    || $vehicleToken === derive_permanent_vehicle_qr_token(12, $testSigningKey, 2)
    || $vehicleToken === derive_permanent_vehicle_qr_token(13, $testSigningKey)
    || $reservationToken !== hash_hmac('sha256', 'reservation|23|1', $testSigningKey)
    || $reservationToken === derive_qr_context_token('reservation', 23, 2, $testSigningKey)
) {
    throw new RuntimeException('Permanent vehicle QR token derivation test failed.');
}
$reservationQrRow = [
    'token_type' => 'Reservation',
    'reservation_id' => 23,
    'token_version' => 1,
    'token_hash' => hash('sha256', $reservationToken),
];
verify_qr_token_matches_row($reservationToken, $reservationQrRow, $testSigningKey);
$wrongReservationTokenRejected = false;
try {
    verify_qr_token_matches_row(str_repeat('0', 64), $reservationQrRow, $testSigningKey);
} catch (DomainException) {
    $wrongReservationTokenRejected = true;
}
if (!$wrongReservationTokenRejected) {
    throw new RuntimeException('QR token recomputation verification test failed.');
}
$qrDataUri = qr_code_data_uri($vehicleToken);
if (!str_starts_with($qrDataUri, 'data:image/svg+xml;base64,')) {
    throw new RuntimeException('QR image generation test failed.');
}

if (
    PARKWISE_SYSTEM_SETTING_DEFAULTS['reservation_grace_minutes'] !== 30
    || PARKWISE_SYSTEM_SETTING_DEFAULTS['reservation_early_arrival_minutes'] !== 15
    || PARKWISE_SYSTEM_SETTING_DEFAULTS['reservation_window_days'] !== 7
    || PARKWISE_SYSTEM_SETTING_DEFAULTS['cancellation_cutoff_minutes'] !== 60
    || PARKWISE_SYSTEM_SETTING_DEFAULTS['max_slots_per_location'] !== 20
    || location_slots_remaining(0, 1) !== 1
    || location_slots_remaining(12, 20) !== 8
    || location_slots_remaining(20, 20) !== 0
    || location_slots_remaining(23, 20) !== 0
    || location_slots_remaining(499, 500) !== 1
    || parse_system_setting_integer('0') !== 0
    || parse_system_setting_integer('007') !== 7
    || parse_system_setting_integer('-1', true) !== -1
    || parse_system_setting_integer('-0') !== 0
    || parse_system_setting_integer('1.5') !== null
    || parse_system_setting_integer('-1') !== null
    || parse_system_setting_integer('-2', true) !== null
) {
    throw new RuntimeException('System setting integer validation test failed.');
}

$invalidSlotLimitRejections = 0;
foreach ([[0, 0], [0, 501], [-1, 20]] as [$slotCount, $slotLimit]) {
    try {
        location_slots_remaining($slotCount, $slotLimit);
    } catch (InvalidArgumentException) {
        $invalidSlotLimitRejections++;
    }
}
if ($invalidSlotLimitRejections !== 3) {
    throw new RuntimeException('Slot limit range validation test failed.');
}

$reservationStart = new DateTimeImmutable('2026-03-01 11:00:00', new DateTimeZone('Asia/Manila'));
$reservationNow = new DateTimeImmutable('2026-03-01 10:00:00', new DateTimeZone('Asia/Manila'));
if (
    reservation_expiry($reservationStart, 30)->format('Y-m-d H:i:s') !== '2026-03-01 11:30:00'
    || reservation_arrival_window(
        $reservationStart,
        15,
        30
    )['opens_at']->format('Y-m-d H:i:s') !== '2026-03-01 10:45:00'
    || reservation_arrival_window(
        $reservationStart,
        15,
        30
    )['closes_at']->format('Y-m-d H:i:s') !== '2026-03-01 11:30:00'
    || reservation_arrival_window_message($reservationStart, 15, 30)
        !== 'You can arrive between 10:45 AM and 11:30 AM.'
    || reservation_may_be_cancelled($reservationStart, 60, $reservationNow)
    || !reservation_may_be_cancelled(
        $reservationStart,
        60,
        new DateTimeImmutable('2026-03-01 09:59:00', new DateTimeZone('Asia/Manila'))
    )
    || reservation_cancellation_block_reason('Confirmed', $reservationStart, 60, $reservationNow)
        !== 'Cancellation closed at 10:00 AM, 60 minutes before the start time.'
    || reservation_cancellation_timing_message(
        'Confirmed',
        $reservationStart,
        60,
        new DateTimeImmutable('2026-03-01 09:59:00', new DateTimeZone('Asia/Manila'))
    ) !== 'Cancellation closes at 10:00 AM, 60 minutes before the start time.'
    || reservation_cancellation_timing_message(
        'Confirmed',
        $reservationStart,
        0,
        new DateTimeImmutable('2026-03-01 10:59:00', new DateTimeZone('Asia/Manila'))
    ) !== 'Cancellation closes at 11:00 AM (the reservation start time).'
    || reservation_cancellation_timing_message(
        'Confirmed',
        $reservationStart,
        0,
        $reservationStart
    ) !== 'Cancellation closed at 11:00 AM (the reservation start time).'
    || reservation_cancellation_block_reason('Checked-in', $reservationStart, 0, $reservationNow)
        !== 'This reservation has been checked in and cannot be cancelled.'
    || reservation_may_be_cancelled(
        $reservationStart,
        60,
        new DateTimeImmutable('2026-03-01 10:01:00', new DateTimeZone('Asia/Manila'))
    )
    || reservation_may_be_cancelled($reservationStart, 0, $reservationStart)
    || reservation_may_be_cancelled($reservationStart, -1, $reservationNow)
) {
    throw new RuntimeException('Reservation expiry or cancellation boundary test failed.');
}
$operatingHoursTests = [
    [
        new DateTimeImmutable('2026-03-01 06:00:00', new DateTimeZone('Asia/Manila')),
        new DateTimeImmutable('2026-03-01 06:30:00', new DateTimeZone('Asia/Manila')),
        '06:00',
        '22:00',
        true,
    ],
    [
        new DateTimeImmutable('2026-03-01 05:59:00', new DateTimeZone('Asia/Manila')),
        new DateTimeImmutable('2026-03-01 06:29:00', new DateTimeZone('Asia/Manila')),
        '06:00',
        '22:00',
        false,
    ],
    [
        new DateTimeImmutable('2026-03-01 21:45:00', new DateTimeZone('Asia/Manila')),
        new DateTimeImmutable('2026-03-01 22:15:00', new DateTimeZone('Asia/Manila')),
        '06:00',
        '22:00',
        false,
    ],
    [
        new DateTimeImmutable('2026-03-01 10:00:00', new DateTimeZone('Asia/Manila')),
        new DateTimeImmutable('2026-03-01 10:30:00', new DateTimeZone('Asia/Manila')),
        '22:00',
        '06:00',
        false,
    ],
];
foreach ($operatingHoursTests as [$windowStart, $windowEnd, $openingTime, $closingTime, $expected]) {
    if (reservation_fits_location_hours(
        $windowStart,
        $windowEnd,
        $openingTime,
        $closingTime
    ) !== $expected) {
        throw new RuntimeException('Reservation operating-hours boundary test failed.');
    }
}

$validVehicleQr = [
    'token_version' => 1,
    'status' => 'Active',
    'is_used' => 0,
    'expires_at' => null,
    'token_type' => 'Vehicle',
    'is_single_use' => 0,
];
validate_active_qr_row($validVehicleQr);
$usedQrRejected = false;
try {
    validate_active_qr_row(array_merge($validVehicleQr, ['is_used' => 1]));
} catch (DomainException) {
    $usedQrRejected = true;
}
$expiredQrRejected = false;
try {
    validate_active_qr_row(array_merge(
        $validVehicleQr,
        [
            'token_type' => 'Session',
            'is_single_use' => 1,
            'expires_at' => '2020-01-01 00:00:00',
        ]
    ));
} catch (DomainException) {
    $expiredQrRejected = true;
}
if (!$usedQrRejected || !$expiredQrRejected) {
    throw new RuntimeException('QR used/expiry validation test failed.');
}

$paymentAmountCases = [
    ['0', 0],
    ['0.05', 5],
    ['100.1', 10010],
    ['99999999.99', 9999999999],
];
foreach ($paymentAmountCases as [$amount, $expected]) {
    if (payment_amount_to_cents($amount) !== $expected) {
        throw new RuntimeException('Payment amount parsing test failed.');
    }
}
$invalidPaymentAmountRejected = false;
try {
    payment_amount_to_cents('100.001');
} catch (InvalidArgumentException) {
    $invalidPaymentAmountRejected = true;
}
$underpaymentRejected = false;
try {
    payment_change_cents(1000, 999, 'Cash');
} catch (DomainException) {
    $underpaymentRejected = true;
}
$nonCashOverpaymentRejected = false;
try {
    payment_change_cents(1000, 1001, 'Card');
} catch (DomainException) {
    $nonCashOverpaymentRejected = true;
}
if (
    !$invalidPaymentAmountRejected
    || !$underpaymentRejected
    || !$nonCashOverpaymentRejected
    || payment_change_cents(1000, 1500, 'Cash') !== 500
    || payment_change_cents(1000, 1000, 'GCash') !== 0
    || payment_receipt_number(['payment_id' => 42, 'created_at' => '2026-12-10 12:34:56'])
        !== 'PW-20261210-00000042'
) {
    throw new RuntimeException('Payment validation or receipt numbering test failed.');
}
$receiptPdf = render_payment_receipt_pdf([
    'payment_id' => 42,
    'amount' => '40.00',
    'amount_received' => '50.00',
    'hourly_rate' => '40.00',
    'payment_method' => 'Cash',
    'payment_status' => 'Paid',
    'created_at' => '2026-12-10 12:34:56',
    'entry_time' => '2026-12-10 10:00:00',
    'exit_time' => '2026-12-10 11:00:00',
    'total_fee' => '40.00',
    'plate_number' => 'TEST-123',
    'vehicle_type' => 'Car',
    'slot_number' => 'A-01',
    'location_name' => 'ParkEase Test Lot',
    'address' => 'Local test address',
    'attendant_name' => 'Test Attendant',
]);
if (!str_starts_with($receiptPdf, '%PDF-') || strlen($receiptPdf) < 500) {
    throw new RuntimeException('TCPDF receipt generation test failed.');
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

$locationRange = analytics_range([
    'range' => 'today',
    'location_id' => '42',
]);
$invalidLocationRange = analytics_range([
    'range' => 'today',
    'location_id' => '0',
]);
if (
    $locationRange['error'] !== null
    || $locationRange['location_id'] !== 42
    || $invalidLocationRange['error'] === null
) {
    throw new RuntimeException('Analytics location filter validation test failed.');
}

$invalidRange = analytics_range([
    'range' => 'custom',
    'from' => '2026-02-01',
    'to' => '2026-01-01',
]);
if ($invalidRange['error'] === null) {
    throw new RuntimeException('Analytics invalid range test failed.');
}

if (
    analytics_occupancy_percent(3, 8) !== 37.5
    || analytics_occupancy_percent(0, 0) !== 0.0
    || analytics_test_condition(false, 'ps') !== 'ps.is_test_data = 0'
    || analytics_test_condition(true, 'ps') !== '1 = 1'
) {
    throw new RuntimeException('Analytics occupancy or test-data filter test failed.');
}

$occupancySeries = analytics_daily_occupancy_series(
    [
        ['entry_time' => '2026-03-01 08:00:00', 'exit_time' => '2026-03-01 10:00:00'],
        ['entry_time' => '2026-03-01 23:00:00', 'exit_time' => '2026-03-02 02:00:00'],
        ['entry_time' => '2026-03-02 12:00:00', 'exit_time' => null],
    ],
    new DateTimeImmutable('2026-03-01', new DateTimeZone('Asia/Manila')),
    new DateTimeImmutable('2026-03-02', new DateTimeZone('Asia/Manila')),
    2,
    new DateTimeImmutable('2026-03-03 08:00:00', new DateTimeZone('Asia/Manila'))
);
if (
    count($occupancySeries) !== 2
    || $occupancySeries[0]['occupied'] !== 1
    || $occupancySeries[0]['rate'] !== 50.0
    || $occupancySeries[1]['occupied'] !== 1
    || $occupancySeries[1]['rate'] !== 50.0
) {
    throw new RuntimeException('Analytics daily occupancy snapshot test failed.');
}

$analyticsReportFixture = [
    'paid_revenue' => 100.0,
    'paid_transactions' => 1,
    'sessions_count' => 1,
    'average_duration_minutes' => 60,
    'occupancy_now' => 50.0,
    'occupied_now' => 1,
    'usable_slots' => 2,
    'daily_revenue' => ['labels' => ['Mar 1'], 'values' => [100.0]],
    'monthly_revenue' => ['labels' => ['Mar 2026'], 'values' => [100.0]],
    'daily_occupancy' => [
        ['date' => '2026-03-01', 'occupied' => 1, 'rate' => 50.0],
    ],
    'vehicle_types' => ['Car' => 1],
    'checkins_by_hour' => array_replace(array_fill(0, 24, 0), [8 => 1]),
    'slot_utilization' => [
        ['location_name' => 'ParkEase Test Lot', 'slot_number' => 'A-01', 'percent' => 12.5],
    ],
];
$analyticsRangeFixture = [
    'from' => new DateTimeImmutable('2026-03-01', new DateTimeZone('Asia/Manila')),
    'to' => new DateTimeImmutable('2026-03-01', new DateTimeZone('Asia/Manila')),
    'include_test_data' => false,
];
$analyticsPdf = render_analytics_pdf($analyticsReportFixture, $analyticsRangeFixture);
if (!str_starts_with($analyticsPdf, '%PDF-')) {
    throw new RuntimeException('Analytics PDF generation test failed.');
}
$analyticsXlsx = render_analytics_excel(
    $analyticsReportFixture,
    [
        'sessions' => [[
            'session_id' => 7,
            'plate_number' => 'TEST-123',
            'vehicle_type' => 'Car',
            'customer_name' => '=1+1',
            'location_name' => 'ParkEase Test Lot',
            'slot_number' => 'A-01',
            'entry_time' => '2026-03-01 08:00:00',
            'exit_time' => '2026-03-01 09:00:00',
            'status' => 'Completed',
            'total_fee' => '100.00',
            'is_test_data' => 1,
        ]],
        'payments' => [[
            'payment_id' => 9,
            'session_id' => 7,
            'plate_number' => 'TEST-123',
            'vehicle_type' => 'Car',
            'location_name' => 'ParkEase Test Lot',
            'slot_number' => 'A-01',
            'created_at' => '2026-03-01 09:00:00',
            'amount' => '100.00',
            'amount_received' => '100.00',
            'payment_method' => 'Cash',
            'payment_status' => 'Paid',
            'is_test_data' => 1,
        ]],
    ],
    $analyticsRangeFixture
);
if (!str_starts_with($analyticsXlsx, 'PK')) {
    throw new RuntimeException('Analytics Excel generation test failed.');
}
$temporaryWorkbook = tempnam(sys_get_temp_dir(), 'parkwise-analytics-');
if ($temporaryWorkbook === false) {
    throw new RuntimeException('Unable to create the temporary Excel test file.');
}
try {
    if (file_put_contents($temporaryWorkbook, $analyticsXlsx) === false) {
        throw new RuntimeException('Unable to write the temporary Excel test file.');
    }
    $loadedWorkbook = \PhpOffice\PhpSpreadsheet\IOFactory::load($temporaryWorkbook);
    $customerNameCell = $loadedWorkbook->getSheetByName('Sessions')?->getCell('D2');
    if (
        $customerNameCell === null
        || $customerNameCell->getValue() !== '=1+1'
        || $customerNameCell->getDataType() !== \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING
        || $loadedWorkbook->getSheetByName('Daily Revenue') === null
        || $loadedWorkbook->getSheetByName('Monthly Revenue') === null
        || $loadedWorkbook->getSheetByName('Occupancy') === null
        || $loadedWorkbook->getSheetByName('Vehicle Types') === null
        || $loadedWorkbook->getSheetByName('Peak Hours') === null
        || $loadedWorkbook->getSheetByName('Slot Utilization') === null
        || $loadedWorkbook->getSheetByName('Paid Payments') === null
    ) {
        throw new RuntimeException('Analytics Excel content or formula-safety test failed.');
    }
    $loadedWorkbook->disconnectWorksheets();
} finally {
    unlink($temporaryWorkbook);
}

echo "All parking helper tests passed.\n";
