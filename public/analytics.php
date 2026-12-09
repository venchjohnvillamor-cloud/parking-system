<?php

declare(strict_types=1);

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'bootstrap.php';
require_role('admin');
redirect_to_dashboard();
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'analytics.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'booking.php';

expire_reservations($pdo);

$range = analytics_range($_GET);
$includeTestData = $range['include_test_data'];
$testCondition = analytics_test_condition($includeTestData, 'b');
$todayStart = (new DateTimeImmutable('today', new DateTimeZone('Asia/Manila')))->format('Y-m-d H:i:s');
$tomorrowStart = (new DateTimeImmutable('tomorrow', new DateTimeZone('Asia/Manila')))->format('Y-m-d H:i:s');

$todayRevenueQuery = $pdo->prepare(
    "SELECT COALESCE(SUM(amount), 0)
    FROM bookings
    WHERE payment_status = :paid
        AND paid_at >= :today_start AND paid_at < :tomorrow_start
        AND " . analytics_test_condition($includeTestData, 'bookings')
);
$todayRevenueQuery->execute([
    'paid' => 'paid',
    'today_start' => $todayStart,
    'tomorrow_start' => $tomorrowStart,
]);
$revenueToday = (string) $todayRevenueQuery->fetchColumn();

$vehiclesQuery = $pdo->prepare(
    'SELECT COUNT(*) FROM bookings WHERE status = :occupied AND ' . analytics_test_condition($includeTestData, 'bookings')
);
$vehiclesQuery->execute(['occupied' => 'occupied']);
$vehiclesParked = (int) $vehiclesQuery->fetchColumn();

$availableQuery = $pdo->prepare(
    'SELECT COUNT(*) FROM parking_slots WHERE status = :available AND is_enabled = :enabled'
);
$availableQuery->execute(['available' => 'available', 'enabled' => 1]);
$availableSlots = (int) $availableQuery->fetchColumn();

$bookingsTodayQuery = $pdo->prepare(
    'SELECT COUNT(*) FROM bookings WHERE booking_time >= :today_start AND booking_time < :tomorrow_start AND '
        . analytics_test_condition($includeTestData, 'bookings')
);
$bookingsTodayQuery->execute([
    'today_start' => $todayStart,
    'tomorrow_start' => $tomorrowStart,
]);
$bookingsToday = (int) $bookingsTodayQuery->fetchColumn();

$metrics = [
    'bookings' => 0,
    'expired' => 0,
    'average_minutes' => null,
    'walk_ins' => 0,
    'reservations' => 0,
];
$dailyRevenue = [];
$checkinsByHour = [];
$mostUsedSlots = [];
$paymentMix = [];
$rangeStart = $range['from']->format('Y-m-d 00:00:00');
$rangeEnd = $range['to']->modify('+1 day')->format('Y-m-d 00:00:00');

if ($range['error'] === null) {
    $summaryQuery = $pdo->prepare(
        "SELECT
            COUNT(*) AS bookings,
            SUM(CASE WHEN status = :expired THEN 1 ELSE 0 END) AS expired,
            AVG(CASE WHEN status = :completed AND checked_in_at IS NOT NULL AND checked_out_at IS NOT NULL
                THEN TIMESTAMPDIFF(MINUTE, checked_in_at, checked_out_at) END) AS average_minutes,
            SUM(CASE WHEN booking_type = :walk_in THEN 1 ELSE 0 END) AS walk_ins,
            SUM(CASE WHEN booking_type = :reservation THEN 1 ELSE 0 END) AS reservations
        FROM bookings AS b
        WHERE booking_time >= :range_start AND booking_time < :range_end
            AND {$testCondition}"
    );
    $summaryQuery->execute([
        'expired' => 'expired',
        'completed' => 'completed',
        'walk_in' => 'walk_in',
        'reservation' => 'reservation',
        'range_start' => $rangeStart,
        'range_end' => $rangeEnd,
    ]);
    $summary = $summaryQuery->fetch();
    $metrics = [
        'bookings' => (int) $summary['bookings'],
        'expired' => (int) $summary['expired'],
        'average_minutes' => $summary['average_minutes'] === null ? null : (int) round((float) $summary['average_minutes']),
        'walk_ins' => (int) $summary['walk_ins'],
        'reservations' => (int) $summary['reservations'],
    ];

    $revenueQuery = $pdo->prepare(
        "SELECT DATE(paid_at) AS revenue_date, SUM(amount) AS revenue
        FROM bookings AS b
        WHERE payment_status = :paid
            AND paid_at >= :range_start AND paid_at < :range_end
            AND {$testCondition}
        GROUP BY DATE(paid_at)
        ORDER BY revenue_date"
    );
    $revenueQuery->execute([
        'paid' => 'paid',
        'range_start' => $rangeStart,
        'range_end' => $rangeEnd,
    ]);
    foreach ($revenueQuery->fetchAll() as $row) {
        $dailyRevenue[(string) $row['revenue_date']] = (float) $row['revenue'];
    }

    $checkinsQuery = $pdo->prepare(
        "SELECT HOUR(checked_in_at) AS checkin_hour, COUNT(*) AS total
        FROM bookings AS b
        WHERE checked_in_at >= :range_start AND checked_in_at < :range_end
            AND {$testCondition}
        GROUP BY HOUR(checked_in_at)
        ORDER BY checkin_hour"
    );
    $checkinsQuery->execute(['range_start' => $rangeStart, 'range_end' => $rangeEnd]);
    $checkinsByHour = array_fill(0, 24, 0);
    foreach ($checkinsQuery->fetchAll() as $row) {
        $checkinsByHour[(int) $row['checkin_hour']] = (int) $row['total'];
    }

    $mostUsedQuery = $pdo->prepare(
        "SELECT s.slot_code, COUNT(*) AS total
        FROM bookings AS b
        INNER JOIN parking_slots AS s ON s.id = b.slot_id
        WHERE checked_in_at >= :range_start AND checked_in_at < :range_end
            AND {$testCondition}
        GROUP BY s.id, s.slot_code
        ORDER BY total DESC, s.slot_code
        LIMIT 8"
    );
    $mostUsedQuery->execute(['range_start' => $rangeStart, 'range_end' => $rangeEnd]);
    $mostUsedSlots = $mostUsedQuery->fetchAll();

    $paymentsQuery = $pdo->prepare(
        "SELECT payment_method, COUNT(*) AS total, SUM(amount) AS revenue
        FROM bookings AS b
        WHERE payment_status = :paid
            AND paid_at >= :range_start AND paid_at < :range_end
            AND {$testCondition}
        GROUP BY payment_method"
    );
    $paymentsQuery->execute([
        'paid' => 'paid',
        'range_start' => $rangeStart,
        'range_end' => $rangeEnd,
    ]);
    $paymentMix = $paymentsQuery->fetchAll();
}

$revenueLabels = [];
$revenueValues = [];
for ($day = $range['from']; $day <= $range['to']; $day = $day->modify('+1 day')) {
    $key = $day->format('Y-m-d');
    $revenueLabels[] = $day->format('M j');
    $revenueValues[] = $dailyRevenue[$key] ?? 0;
}

$paymentLabels = [];
$paymentValues = [];
foreach ($paymentMix as $payment) {
    $paymentLabels[] = $payment['payment_method'] === 'gcash_demo' ? 'GCash (Demo)' : 'Cash';
    $paymentValues[] = (int) $payment['total'];
}

$averageDuration = '—';
if ($metrics['average_minutes'] !== null) {
    $averageHours = intdiv($metrics['average_minutes'], 60);
    $averageMinutes = $metrics['average_minutes'] % 60;
    $averageDuration = $averageHours . 'h ' . $averageMinutes . 'm';
}
$hasAnalyticsData = $metrics['bookings'] > 0
    || $dailyRevenue !== []
    || array_sum($checkinsByHour) > 0
    || $mostUsedSlots !== []
    || $paymentMix !== [];

$exportQuery = [
    'from' => $range['from']->format('Y-m-d'),
    'to' => $range['to']->format('Y-m-d'),
    'include_test_data' => $includeTestData ? '1' : '0',
];
$exportUrl = 'export.php?' . http_build_query($exportQuery);
$pageTitle = 'Analytics';
require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'header.php';
?>
<main class="page-shell dashboard-shell">
    <section>
        <div class="dashboard-heading analytics-heading">
            <div>
                <p class="eyebrow">Admin · Insights</p>
                <h1>Analytics</h1>
                <p>Parking activity and paid revenue for the selected period.</p>
            </div>
            <a class="button button-secondary" href="<?= h($exportUrl) ?>">Export filtered CSV</a>
        </div>

        <form class="analytics-filter" method="get" action="analytics.php">
            <div class="field">
                <label for="range">Date range</label>
                <select id="range" name="range">
                    <option value="today" <?= $range['period'] === 'today' ? 'selected' : '' ?>>Today</option>
                    <option value="last7" <?= $range['period'] === 'last7' ? 'selected' : '' ?>>Last 7 days</option>
                    <option value="last30" <?= $range['period'] === 'last30' ? 'selected' : '' ?>>Last 30 days</option>
                    <option value="custom" <?= $range['period'] === 'custom' ? 'selected' : '' ?>>Custom range</option>
                </select>
            </div>
            <div class="custom-date-fields" id="customDateFields" <?= $range['period'] === 'custom' ? '' : 'hidden' ?>>
                <div class="field"><label for="from">From</label><input id="from" name="from" type="date" value="<?= h($range['from']->format('Y-m-d')) ?>"></div>
                <div class="field"><label for="to">To</label><input id="to" name="to" type="date" value="<?= h($range['to']->format('Y-m-d')) ?>"></div>
            </div>
            <label class="checkbox-field"><input type="checkbox" name="include_test_data" value="1" <?= $includeTestData ? 'checked' : '' ?>> Include seeded test data</label>
            <button class="button button-primary" type="submit">Apply</button>
        </form>

        <?php if ($range['error'] !== null): ?>
            <div class="form-error" role="alert"><p><?= h($range['error']) ?></p></div>
        <?php endif; ?>
        <?php if ($includeTestData): ?>
            <div class="test-data-banner">Seeded test records are included in these analytics.</div>
        <?php endif; ?>

        <div class="stat-grid">
            <article class="stat-card"><span>Revenue today</span><strong>PHP <?= h(number_format((float) $revenueToday, 2)) ?></strong><small>Paid transactions only</small></article>
            <article class="stat-card"><span>Vehicles parked now</span><strong><?= $vehiclesParked ?></strong><small>Currently checked in</small></article>
            <article class="stat-card"><span>Available slots</span><strong><?= $availableSlots ?></strong><small>Enabled spaces</small></article>
            <article class="stat-card"><span>Bookings today</span><strong><?= $bookingsToday ?></strong><small>Reservations and walk-ins</small></article>
        </div>

        <div class="metric-grid">
            <article class="metric-card"><span>Average parking duration</span><strong><?= h($averageDuration) ?></strong></article>
            <article class="metric-card"><span>Expired reservations</span><strong><?= $metrics['expired'] ?></strong></article>
            <article class="metric-card"><span>Walk-ins vs. bookings</span><strong><?= $metrics['walk_ins'] ?> / <?= $metrics['reservations'] ?></strong><small>For selected dates</small></article>
        </div>

        <?php if ($range['error'] === null && !$hasAnalyticsData): ?>
            <div class="empty-state analytics-empty">
                <span class="empty-state-icon" aria-hidden="true">P</span>
                <h2>No parking activity for this range</h2>
                <p>Try a wider date range or include seeded test data after running the local seed script.</p>
            </div>
        <?php elseif ($range['error'] === null): ?>
            <div class="chart-grid">
                <article class="chart-card chart-card-wide">
                    <div class="chart-title"><h2>Daily paid revenue</h2><span>PHP</span></div>
                    <?php if ($dailyRevenue === []): ?><p class="chart-empty">No paid transactions in this period.</p><?php else: ?>
                        <div class="chart-box"><canvas id="revenueChart" aria-label="Daily revenue chart"></canvas></div>
                    <?php endif; ?>
                </article>
                <article class="chart-card">
                    <div class="chart-title"><h2>Check-ins by hour</h2></div>
                    <?php if (array_sum($checkinsByHour) === 0): ?><p class="chart-empty">No check-ins in this period.</p><?php else: ?>
                        <div class="chart-box"><canvas id="checkinsChart" aria-label="Check-ins by hour chart"></canvas></div>
                    <?php endif; ?>
                </article>
                <article class="chart-card">
                    <div class="chart-title"><h2>Most used slots</h2></div>
                    <?php if ($mostUsedSlots === []): ?><p class="chart-empty">No slot use in this period.</p><?php else: ?>
                        <div class="chart-box"><canvas id="slotsChart" aria-label="Most used slots chart"></canvas></div>
                    <?php endif; ?>
                </article>
                <article class="chart-card chart-card-wide">
                    <div class="chart-title"><h2>Cash vs. demo GCash</h2><span>Paid transactions</span></div>
                    <?php if ($paymentMix === []): ?><p class="chart-empty">No paid transactions in this period.</p><?php else: ?>
                        <div class="chart-box chart-box-doughnut"><canvas id="paymentsChart" aria-label="Payment method breakdown chart"></canvas></div>
                    <?php endif; ?>
                </article>
            </div>
        <?php endif; ?>
        <p class="analytics-note">Daily revenue and payment mix use <em>paid_at</em>; bookings, expired reservations, and walk-in counts use booking date; check-ins and slot use use check-in time. Test data is excluded unless selected.</p>
    </section>
</main>
<script src="assets/js/chart.umd.min.js"></script>
<script>
const rangeSelect = document.getElementById('range');
const customDateFields = document.getElementById('customDateFields');
if (rangeSelect && customDateFields) {
    rangeSelect.addEventListener('change', () => {
        customDateFields.hidden = rangeSelect.value !== 'custom';
    });
}
Chart.defaults.font.family = '"Manrope", "Segoe UI", sans-serif';
Chart.defaults.color = '#526371';
const chartTheme = {accent: '#c86a45', navy: '#172a3a', green: '#2f755f', grid: '#e5e9e5'};
<?php if ($range['error'] === null && $hasAnalyticsData): ?>
<?php if ($dailyRevenue !== []): ?>
new Chart(document.getElementById('revenueChart'), {
    type: 'line',
    data: {labels: <?= json_encode($revenueLabels, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?>,
        datasets: [{label: 'Revenue (PHP)', data: <?= json_encode($revenueValues, JSON_THROW_ON_ERROR) ?>,
            borderColor: chartTheme.accent, backgroundColor: 'rgba(200, 106, 69, 0.12)', fill: true, tension: 0.3}]},
    options: {responsive: true, maintainAspectRatio: false, plugins: {legend: {display: false}},
        scales: {y: {beginAtZero: true, grid: {color: chartTheme.grid}}, x: {grid: {display: false}}}}
});
<?php endif; ?>
<?php if (array_sum($checkinsByHour) > 0): ?>
new Chart(document.getElementById('checkinsChart'), {
    type: 'bar',
    data: {labels: <?= json_encode(array_map(static fn(int $hour): string => sprintf('%02d:00', $hour), range(0, 23)), JSON_THROW_ON_ERROR) ?>,
        datasets: [{label: 'Check-ins', data: <?= json_encode($checkinsByHour, JSON_THROW_ON_ERROR) ?>,
            backgroundColor: chartTheme.navy, borderRadius: 5}]},
    options: {responsive: true, maintainAspectRatio: false, plugins: {legend: {display: false}},
        scales: {y: {beginAtZero: true, ticks: {precision: 0}, grid: {color: chartTheme.grid}}, x: {grid: {display: false}}}}
});
<?php endif; ?>
<?php if ($mostUsedSlots !== []): ?>
new Chart(document.getElementById('slotsChart'), {
    type: 'bar',
    data: {labels: <?= json_encode(array_column($mostUsedSlots, 'slot_code'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?>,
        datasets: [{label: 'Check-ins', data: <?= json_encode(array_map('intval', array_column($mostUsedSlots, 'total')), JSON_THROW_ON_ERROR) ?>,
            backgroundColor: chartTheme.green, borderRadius: 5}]},
    options: {indexAxis: 'y', responsive: true, maintainAspectRatio: false, plugins: {legend: {display: false}},
        scales: {x: {beginAtZero: true, ticks: {precision: 0}, grid: {color: chartTheme.grid}}, y: {grid: {display: false}}}}
});
<?php endif; ?>
<?php if ($paymentMix !== []): ?>
new Chart(document.getElementById('paymentsChart'), {
    type: 'doughnut',
    data: {labels: <?= json_encode($paymentLabels, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?>,
        datasets: [{data: <?= json_encode($paymentValues, JSON_THROW_ON_ERROR) ?>,
            backgroundColor: [chartTheme.navy, chartTheme.accent], borderWidth: 0}]},
    options: {responsive: true, maintainAspectRatio: false, plugins: {legend: {position: 'bottom'}}}
});
<?php endif; ?>
<?php endif; ?>
</script>
<?php require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
