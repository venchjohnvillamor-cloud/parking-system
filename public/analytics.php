<?php

declare(strict_types=1);

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'bootstrap.php';
require_role('admin');
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'analytics.php';

$range = analytics_range($_GET);
$report = $range['error'] === null ? analytics_report_data($pdo, $range) : null;
$averageDuration = '—';
if ($report !== null && $report['average_duration_minutes'] !== null) {
    $hours = intdiv($report['average_duration_minutes'], 60);
    $minutes = $report['average_duration_minutes'] % 60;
    $averageDuration = $hours . 'h ' . $minutes . 'm';
}

$exportParameters = [
    'range' => $range['period'],
    'from' => $range['from']->format('Y-m-d'),
    'to' => $range['to']->format('Y-m-d'),
    'include_test_data' => $range['include_test_data'] ? '1' : '0',
];
$pdfUrl = 'analytics_export.php?' . http_build_query($exportParameters + ['format' => 'pdf']);
$excelUrl = 'analytics_export.php?' . http_build_query($exportParameters + ['format' => 'xlsx']);
$pageTitle = 'Reports and Analytics';
$adminLayout = true;
$adminSection = 'analytics';
require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'header.php';
?>
<main class="admin-page-content analytics-page">
    <section>
        <div class="analytics-heading">
            <div>
                <p class="eyebrow">Admin · Insights</p>
                <h1>Reports and Analytics</h1>
                <p>Parking activity and completed payments for the selected period.</p>
            </div>
            <?php if ($range['error'] === null): ?>
                <div class="analytics-export-actions">
                    <a class="button button-secondary" href="<?= h($pdfUrl) ?>">Export PDF</a>
                    <a class="button button-primary" href="<?= h($excelUrl) ?>">Export Excel</a>
                </div>
            <?php endif; ?>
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
                <div class="field">
                    <label for="from">From</label>
                    <input id="from" name="from" type="date" value="<?= h($range['from']->format('Y-m-d')) ?>">
                </div>
                <div class="field">
                    <label for="to">To</label>
                    <input id="to" name="to" type="date" value="<?= h($range['to']->format('Y-m-d')) ?>">
                </div>
            </div>
            <label class="checkbox-field">
                <input type="checkbox" name="include_test_data" value="1" <?= $range['include_test_data'] ? 'checked' : '' ?>>
                Include seeded test data
            </label>
            <button class="button button-primary" type="submit">Apply</button>
        </form>

        <?php if ($range['error'] !== null): ?>
            <div class="form-error" role="alert"><p><?= h($range['error']) ?></p></div>
        <?php elseif ($range['include_test_data']): ?>
            <div class="test-data-banner">Seeded analytics test records are included in this report.</div>
        <?php endif; ?>

        <?php if ($report !== null): ?>
            <div class="stat-grid" aria-label="Selected period summary">
                <article class="stat-card">
                    <span>Paid revenue</span>
                    <strong>PHP <?= h(number_format($report['paid_revenue'], 2)) ?></strong>
                    <small>Paid transactions for completed sessions only</small>
                </article>
                <article class="stat-card">
                    <span>Completed payments</span>
                    <strong><?= number_format($report['paid_transactions']) ?></strong>
                    <small>In the selected date range</small>
                </article>
                <article class="stat-card">
                    <span>Occupancy now</span>
                    <strong><?= h(number_format($report['occupancy_now'], 1)) ?>%</strong>
                    <small><?= number_format($report['occupied_now']) ?> occupied / <?= number_format($report['usable_slots']) ?> usable slots</small>
                </article>
                <article class="stat-card">
                    <span>Average parking duration</span>
                    <strong><?= h($averageDuration) ?></strong>
                    <small><?= number_format($report['completed_sessions']) ?> completed sessions</small>
                </article>
            </div>

            <?php if (!$report['has_data']): ?>
                <div class="empty-state analytics-empty">
                    <span class="empty-state-icon" aria-hidden="true">P</span>
                    <h2>No report data for this range</h2>
                    <p>Try a wider date range or include seeded test data after running the local analytics seeder.</p>
                </div>
            <?php else: ?>
                <div class="chart-grid analytics-chart-grid">
                    <article class="chart-card chart-card-wide">
                        <div class="chart-title"><h2>Daily paid revenue</h2><span>PHP</span></div>
                        <?php if ($report['paid_transactions'] === 0): ?><p class="chart-empty">No completed paid transactions in this period.</p><?php else: ?>
                            <div class="chart-box"><canvas id="dailyRevenueChart" aria-label="Daily paid revenue"></canvas></div>
                        <?php endif; ?>
                    </article>
                    <article class="chart-card">
                        <div class="chart-title"><h2>Monthly paid revenue</h2><span>PHP</span></div>
                        <?php if ($report['paid_transactions'] === 0): ?><p class="chart-empty">No completed paid transactions in this period.</p><?php else: ?>
                            <div class="chart-box"><canvas id="monthlyRevenueChart" aria-label="Monthly paid revenue"></canvas></div>
                        <?php endif; ?>
                    </article>
                    <article class="chart-card">
                        <div class="chart-title"><h2>Daily occupancy rate</h2><span>Occupied / usable slots</span></div>
                        <div class="chart-box"><canvas id="occupancyChart" aria-label="Daily occupancy rate"></canvas></div>
                    </article>
                    <article class="chart-card">
                        <div class="chart-title"><h2>Peak entry hours</h2><span>Check-ins</span></div>
                        <?php if (array_sum($report['checkins_by_hour']) === 0): ?><p class="chart-empty">No check-ins in this period.</p><?php else: ?>
                            <div class="chart-box"><canvas id="peakHoursChart" aria-label="Check-ins by hour"></canvas></div>
                        <?php endif; ?>
                    </article>
                    <article class="chart-card">
                        <div class="chart-title"><h2>Vehicle type statistics</h2><span>Sessions</span></div>
                        <?php if ($report['vehicle_types'] === []): ?><p class="chart-empty">No vehicle sessions in this period.</p><?php else: ?>
                            <div class="chart-box chart-box-doughnut"><canvas id="vehicleTypesChart" aria-label="Sessions by vehicle type"></canvas></div>
                        <?php endif; ?>
                    </article>
                    <article class="chart-card chart-card-wide">
                        <div class="chart-title"><h2>Slot utilization</h2><span>Occupied time in selected period</span></div>
                        <?php if ($report['slot_utilization'] === []): ?><p class="chart-empty">No slot use in this period.</p><?php else: ?>
                            <div class="chart-box"><canvas id="slotUtilizationChart" aria-label="Slot utilization percentages"></canvas></div>
                        <?php endif; ?>
                    </article>
                </div>
                <p class="analytics-note">
                    Revenue is grouped by payment time and includes only Paid transactions linked to Completed sessions.
                    Check-ins and vehicle types use entry time. Occupancy uses each day’s end-of-day snapshot
                    (today uses the current time); maintenance slots are excluded. Slot utilization is occupied
                    time divided by elapsed hours in the selected range. Seeded test rows are excluded by default.
                </p>
            <?php endif; ?>
        <?php endif; ?>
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
const chartTheme = {accent: '#c86a45', navy: '#172a3a', green: '#2f755f', grid: '#e5e9e5', blue: '#668cb1'};
const chartOptions = {
    responsive: true,
    maintainAspectRatio: false,
    plugins: {legend: {display: false}},
    scales: {y: {beginAtZero: true, grid: {color: chartTheme.grid}}, x: {grid: {display: false}}}
};
<?php if ($report !== null && $report['has_data']): ?>
<?php if ($report['paid_transactions'] > 0): ?>
new Chart(document.getElementById('dailyRevenueChart'), {
    type: 'line',
    data: {labels: <?= json_encode($report['daily_revenue']['labels'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?>,
        datasets: [{label: 'Revenue (PHP)', data: <?= json_encode($report['daily_revenue']['values'], JSON_THROW_ON_ERROR) ?>,
            borderColor: chartTheme.accent, backgroundColor: 'rgba(200, 106, 69, 0.12)', fill: true, tension: 0.3}]},
    options: chartOptions
});
new Chart(document.getElementById('monthlyRevenueChart'), {
    type: 'bar',
    data: {labels: <?= json_encode($report['monthly_revenue']['labels'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?>,
        datasets: [{label: 'Revenue (PHP)', data: <?= json_encode($report['monthly_revenue']['values'], JSON_THROW_ON_ERROR) ?>,
            backgroundColor: chartTheme.navy, borderRadius: 5}]},
    options: chartOptions
});
<?php endif; ?>
new Chart(document.getElementById('occupancyChart'), {
    type: 'line',
    data: {labels: <?= json_encode(array_column($report['daily_occupancy'], 'label'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?>,
        datasets: [{label: 'Occupancy %', data: <?= json_encode(array_column($report['daily_occupancy'], 'rate'), JSON_THROW_ON_ERROR) ?>,
            borderColor: chartTheme.green, backgroundColor: 'rgba(47, 117, 95, 0.1)', fill: true, tension: 0.25}]},
    options: {...chartOptions, scales: {...chartOptions.scales, y: {beginAtZero: true, max: 100, ticks: {callback: value => value + '%'}, grid: {color: chartTheme.grid}}}}
});
<?php if (array_sum($report['checkins_by_hour']) > 0): ?>
new Chart(document.getElementById('peakHoursChart'), {
    type: 'bar',
    data: {labels: <?= json_encode(array_map(static fn(int $hour): string => sprintf('%02d:00', $hour), range(0, 23)), JSON_THROW_ON_ERROR) ?>,
        datasets: [{label: 'Check-ins', data: <?= json_encode($report['checkins_by_hour'], JSON_THROW_ON_ERROR) ?>,
            backgroundColor: chartTheme.blue, borderRadius: 5}]},
    options: {...chartOptions, scales: {...chartOptions.scales, y: {beginAtZero: true, ticks: {precision: 0}, grid: {color: chartTheme.grid}}}}
});
<?php endif; ?>
<?php if ($report['vehicle_types'] !== []): ?>
new Chart(document.getElementById('vehicleTypesChart'), {
    type: 'doughnut',
    data: {labels: <?= json_encode(array_keys($report['vehicle_types']), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?>,
        datasets: [{data: <?= json_encode(array_values($report['vehicle_types']), JSON_THROW_ON_ERROR) ?>,
            backgroundColor: [chartTheme.navy, chartTheme.accent, chartTheme.green, chartTheme.blue], borderWidth: 0}]},
    options: {responsive: true, maintainAspectRatio: false, plugins: {legend: {position: 'bottom'}}}
});
<?php endif; ?>
<?php if ($report['slot_utilization'] !== []): ?>
new Chart(document.getElementById('slotUtilizationChart'), {
    type: 'bar',
    data: {labels: <?= json_encode(array_map(
        static fn(array $slot): string => $slot['location_name'] . ' · ' . $slot['slot_number'],
        $report['slot_utilization']
    ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?>,
        datasets: [{label: 'Utilization %', data: <?= json_encode(array_column($report['slot_utilization'], 'percent'), JSON_THROW_ON_ERROR) ?>,
            backgroundColor: chartTheme.green, borderRadius: 5}]},
    options: {...chartOptions, indexAxis: 'y', scales: {...chartOptions.scales, x: {beginAtZero: true, max: 100, ticks: {callback: value => value + '%'}, grid: {color: chartTheme.grid}}}}
});
<?php endif; ?>
<?php endif; ?>
</script>
<?php require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
