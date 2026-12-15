<?php

declare(strict_types=1);

require __DIR__ . DIRECTORY_SEPARATOR . 'app_bootstrap.php';
require_role('admin');
require_once APP_ROOT . DIRECTORY_SEPARATOR . 'analytics.php';

$locations = $pdo->query(
    'SELECT location_id, location_name, opening_time, closing_time
    FROM parking_locations
    ORDER BY location_name, location_id'
)->fetchAll();
$locationsById = [];
foreach ($locations as $location) {
    $locationsById[(int) $location['location_id']] = $location;
}

$range = analytics_range($_GET);
if (
    $range['error'] === null
    && $range['location_id'] !== null
    && !isset($locationsById[$range['location_id']])
) {
    $range['error'] = 'The selected parking location is no longer available.';
}
$report = $range['error'] === null ? analytics_report_data($pdo, $range) : null;
$previousReport = null;
$comparisonPeriod = '';
$periodDays = 0;
if ($report !== null) {
    $periodDays = (int) $range['from']->diff($range['to'])->days + 1;
    $previousTo = $range['from']->modify('-1 day');
    $previousFrom = $previousTo->modify('-' . ($periodDays - 1) . ' days');
    $previousRange = $range;
    $previousRange['from'] = $previousFrom;
    $previousRange['to'] = $previousTo;
    $previousReport = analytics_report_data($pdo, $previousRange);
    $comparisonPeriod = $range['period'] === 'today' || $periodDays === 1
        ? 'previous day'
        : 'previous ' . $periodDays . ' days';
}

$compareMetric = static function (
    ?float $current,
    ?float $previous,
    bool $hasPreviousData
) use ($comparisonPeriod): array {
    if (!$hasPreviousData || $current === null || $previous === null || $previous <= 0) {
        return ['text' => 'No data', 'direction' => 'none', 'icon' => ''];
    }

    $change = (($current - $previous) / abs($previous)) * 100;
    $direction = $change > 0 ? 'up' : ($change < 0 ? 'down' : 'same');
    $icon = $direction === 'up'
        ? 'arrow-up-right'
        : ($direction === 'down' ? 'arrow-down-right' : 'dash');

    return [
        'text' => sprintf('%s%d%% vs %s', $change > 0 ? '+' : '', (int) round($change), $comparisonPeriod),
        'direction' => $direction,
        'icon' => $icon,
    ];
};

$exportParameters = [
    'range' => $range['period'],
    'from' => $range['from']->format('Y-m-d'),
    'to' => $range['to']->format('Y-m-d'),
    'location_id' => $range['location_id'] === null ? 'all' : (string) $range['location_id'],
    'include_test_data' => $range['include_test_data'] ? '1' : '0',
];
$pdfUrl = 'analytics_export.php?' . http_build_query($exportParameters + ['format' => 'pdf']);
$excelUrl = 'analytics_export.php?' . http_build_query($exportParameters + ['format' => 'xlsx']);

$chartData = null;
$hourOptions = range(6, 23);
$peakHourLabel = null;
$sparklinePoints = '';
$monthlyVisible = false;
if ($report !== null) {
    if ($range['location_id'] !== null) {
        $selectedLocation = $locationsById[$range['location_id']];
        $hourOptions = range(
            (int) substr((string) $selectedLocation['opening_time'], 0, 2),
            (int) substr((string) $selectedLocation['closing_time'], 0, 2)
        );
    }
    $hourValues = array_map(
        static fn(int $hour): int => (int) ($report['checkins_by_hour'][$hour] ?? 0),
        $hourOptions
    );
    if ($hourValues !== [] && max($hourValues) > 0) {
        $peakHour = $hourOptions[(int) array_search(max($hourValues), $hourValues, true)];
        $hour12 = $peakHour % 12 === 0 ? 12 : $peakHour % 12;
        $peakHourLabel = $hour12 . ' ' . ($peakHour < 12 ? 'AM' : 'PM');
    }

    $revenueValues = $report['daily_revenue']['values'];
    if ($revenueValues !== []) {
        $maxRevenue = max(1.0, ...$revenueValues);
        $lastIndex = count($revenueValues) - 1;
        $points = [];
        foreach ($revenueValues as $index => $value) {
            $x = $lastIndex === 0 ? 60 : ($index / $lastIndex) * 120;
            $y = 34 - (((float) $value / $maxRevenue) * 28);
            $points[] = number_format($x, 2, '.', '') . ',' . number_format($y, 2, '.', '');
        }
        $sparklinePoints = implode(' ', $points);
    }
    $monthlyVisible = $range['from']->format('Y-m') !== $range['to']->format('Y-m');

    $revenueLabels = $report['daily_revenue']['labels'];
    $revenueChartValues = $revenueValues;
    if ($periodDays > 31) {
        $weeklyRevenue = [];
        foreach ($report['daily_revenue']['dates'] as $index => $date) {
            $day = new DateTimeImmutable($date, new DateTimeZone('Asia/Manila'));
            $weekStart = $day->modify('monday this week');
            $weekKey = $weekStart->format('Y-m-d');
            if (!isset($weeklyRevenue[$weekKey])) {
                $weeklyRevenue[$weekKey] = [
                    'label' => 'Week of ' . $weekStart->format('M j'),
                    'revenue' => 0.0,
                ];
            }
            $weeklyRevenue[$weekKey]['revenue'] += (float) $revenueValues[$index];
        }
        $revenueLabels = array_column(array_values($weeklyRevenue), 'label');
        $revenueChartValues = array_column(array_values($weeklyRevenue), 'revenue');
    }

    $chartData = [
        'revenue' => [
            'labels' => $revenueLabels,
            'values' => $revenueChartValues,
            'dates' => $report['daily_revenue']['dates'],
            'amounts' => $revenueValues,
        ],
        'revenueByLocation' => [
            'labels' => array_column($report['revenue_by_location'], 'location_name'),
            'values' => array_column($report['revenue_by_location'], 'revenue'),
        ],
        'peakHours' => [
            'labels' => array_map(
                static function (int $hour): string {
                    $hour12 = $hour % 12 === 0 ? 12 : $hour % 12;
                    return $hour12 . ' ' . ($hour < 12 ? 'AM' : 'PM');
                },
                $hourOptions
            ),
            'values' => $hourValues,
            'peak' => $peakHourLabel,
        ],
        'occupancy' => [
            'labels' => array_column($report['daily_occupancy'], 'label'),
            'values' => array_column($report['daily_occupancy'], 'rate'),
        ],
        'vehicleTypes' => [
            'labels' => array_keys($report['vehicle_types']),
            'values' => array_values($report['vehicle_types']),
            'total' => array_sum($report['vehicle_types']),
        ],
        'slotUtilization' => [
            'labels' => array_map(
                static fn(array $slot): string => $slot['location_name'] . ' · ' . $slot['slot_number'],
                $report['slot_utilization']
            ),
            'values' => array_column($report['slot_utilization'], 'percent'),
        ],
        'monthlyRevenue' => [
            'labels' => $report['monthly_revenue']['labels'],
            'values' => $report['monthly_revenue']['values'],
        ],
    ];
}

$averageDuration = static function (?int $minutes): string {
    if ($minutes === null) {
        return 'No data';
    }
    return intdiv($minutes, 60) . 'h ' . ($minutes % 60) . 'm';
};
$previousOccupancy = null;
if ($previousReport !== null && $previousReport['daily_occupancy'] !== []) {
    $previousOccupancyDay = $previousReport['daily_occupancy'][array_key_last($previousReport['daily_occupancy'])];
    $previousOccupancy = (float) $previousOccupancyDay['rate'];
}
$pageTitle = 'Reports and Analytics';
$adminLayout = true;
$adminSection = 'analytics';
require APP_ROOT . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'header.php';
?>
<main class="admin-page-content analytics-page">
    <header class="analytics-heading">
        <div>
            <p class="eyebrow">Admin · Insights</p>
            <h1>Reports and Analytics</h1>
            <p>Understand paid revenue, parking activity, and capacity at a glance.</p>
        </div>
        <?php if ($report !== null): ?>
            <details class="analytics-export">
                <summary class="button button-secondary"><i class="bi bi-download" aria-hidden="true"></i> Export <i class="bi bi-chevron-down" aria-hidden="true"></i></summary>
                <div class="analytics-export-menu">
                    <a class="button button-secondary" href="<?= h($pdfUrl) ?>"><i class="bi bi-filetype-pdf" aria-hidden="true"></i> PDF</a>
                    <a class="button button-secondary" href="<?= h($excelUrl) ?>"><i class="bi bi-file-earmark-spreadsheet" aria-hidden="true"></i> Excel</a>
                </div>
            </details>
        <?php endif; ?>
    </header>

    <form class="analytics-filter" id="analyticsFilters" method="get" action="analytics.php">
        <input type="hidden" name="range" id="analyticsRange" value="<?= h($range['period']) ?>">
        <div class="analytics-range-scroll">
            <nav class="analytics-range-segments" aria-label="Report date range">
                <?php foreach (['today' => 'Today', 'last7' => '7 days', 'last30' => '30 days', 'custom' => 'Custom'] as $rangeValue => $rangeLabel): ?>
                    <button class="<?= $range['period'] === $rangeValue ? 'is-active' : '' ?>"
                        type="button" data-analytics-range="<?= h($rangeValue) ?>"
                        aria-pressed="<?= $range['period'] === $rangeValue ? 'true' : 'false' ?>"><?= h($rangeLabel) ?></button>
                <?php endforeach; ?>
            </nav>
        </div>
        <div class="analytics-location-filter">
            <label for="analyticsLocation">Location</label>
            <select id="analyticsLocation" name="location_id">
                <option value="all" <?= $range['location_id'] === null ? 'selected' : '' ?>>All locations</option>
                <?php foreach ($locations as $location): ?>
                    <option value="<?= (int) $location['location_id'] ?>"
                        <?= $range['location_id'] === (int) $location['location_id'] ? 'selected' : '' ?>>
                        <?= h((string) $location['location_name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="analytics-custom-dates" id="customDateFields" <?= $range['period'] === 'custom' ? '' : 'hidden' ?>>
            <label for="analyticsFrom">From</label>
            <input id="analyticsFrom" name="from" type="date" value="<?= h($range['from']->format('Y-m-d')) ?>">
            <label for="analyticsTo">To</label>
            <input id="analyticsTo" name="to" type="date" value="<?= h($range['to']->format('Y-m-d')) ?>">
        </div>
        <label class="analytics-sample-switch">
            <input type="checkbox" name="include_test_data" value="1" <?= $range['include_test_data'] ? 'checked' : '' ?>>
            <span class="analytics-switch-track" aria-hidden="true"></span>
            <span>Include sample data</span>
        </label>
        <?php if ($range['include_test_data']): ?>
            <span class="analytics-sample-chip"><i class="bi bi-database-check" aria-hidden="true"></i> Sample data included</span>
        <?php endif; ?>
    </form>

    <?php if ($range['error'] !== null): ?>
        <div class="form-error analytics-error" role="alert"><p><?= h($range['error']) ?></p></div>
    <?php elseif ($report !== null): ?>
        <?php
        $previousHasPayments = $previousReport['paid_transactions'] > 0;
        $previousHasDuration = $previousReport['average_duration_minutes'] !== null;
        $previousHasOccupancy = $previousReport['daily_occupancy_has_data'];
        $revenueChange = $compareMetric(
            (float) $report['paid_revenue'],
            (float) $previousReport['paid_revenue'],
            $previousHasPayments
        );
        $paymentsChange = $compareMetric(
            (float) $report['paid_transactions'],
            (float) $previousReport['paid_transactions'],
            $previousHasPayments
        );
        $occupancyChange = $compareMetric(
            (float) $report['occupancy_now'],
            $previousOccupancy,
            $previousHasOccupancy
        );
        $durationChange = $compareMetric(
            $report['average_duration_minutes'] === null ? null : (float) $report['average_duration_minutes'],
            $previousReport['average_duration_minutes'] === null
                ? null
                : (float) $previousReport['average_duration_minutes'],
            $previousHasDuration
        );
        $comparisonIcon = static fn(array $change): string => $change['icon'] === ''
            ? ''
            : '<i class="bi bi-' . h($change['icon']) . '" aria-hidden="true"></i>';
        ?>
        <section class="analytics-kpi-grid" aria-label="Selected period performance">
            <article class="analytics-kpi-card analytics-kpi-revenue">
                <span class="analytics-kpi-icon"><i class="bi bi-cash-stack" aria-hidden="true"></i></span>
                <span class="analytics-kpi-label">Paid revenue</span>
                <strong>PHP <?= h(number_format((float) $report['paid_revenue'], 2)) ?></strong>
                <div class="analytics-kpi-foot">
                    <small class="analytics-change is-<?= h($revenueChange['direction']) ?>"><?= $comparisonIcon($revenueChange) ?> <?= h($revenueChange['text']) ?></small>
                    <?php if ($sparklinePoints !== ''): ?>
                        <svg class="analytics-sparkline" viewBox="0 0 120 36" role="img" aria-label="Revenue trend over the selected period">
                            <polyline points="<?= h($sparklinePoints) ?>" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"></polyline>
                        </svg>
                    <?php endif; ?>
                </div>
            </article>
            <article class="analytics-kpi-card">
                <span class="analytics-kpi-icon"><i class="bi bi-credit-card-2-front" aria-hidden="true"></i></span>
                <span class="analytics-kpi-label">Completed payments</span>
                <strong><?= number_format((int) $report['paid_transactions']) ?></strong>
                <small class="analytics-change is-<?= h($paymentsChange['direction']) ?>"><?= $comparisonIcon($paymentsChange) ?> <?= h($paymentsChange['text']) ?></small>
            </article>
            <article class="analytics-kpi-card">
                <span class="analytics-kpi-icon"><i class="bi bi-pie-chart" aria-hidden="true"></i></span>
                <span class="analytics-kpi-label">Occupancy now</span>
                <strong><?= h(number_format((float) $report['occupancy_now'], 1)) ?>%</strong>
                <small class="analytics-kpi-meta"><?= number_format((int) $report['occupied_now']) ?> occupied / <?= number_format((int) $report['usable_slots']) ?> usable</small>
                <small class="analytics-change is-<?= h($occupancyChange['direction']) ?>"><?= $comparisonIcon($occupancyChange) ?> <?= h($occupancyChange['text']) ?></small>
            </article>
            <article class="analytics-kpi-card">
                <span class="analytics-kpi-icon"><i class="bi bi-clock-history" aria-hidden="true"></i></span>
                <span class="analytics-kpi-label">Average parking duration</span>
                <strong><?= h($averageDuration($report['average_duration_minutes'])) ?></strong>
                <small class="analytics-kpi-meta"><?= number_format((int) $report['completed_sessions']) ?> completed sessions</small>
                <small class="analytics-change is-<?= h($durationChange['direction']) ?>"><?= $comparisonIcon($durationChange) ?> <?= h($durationChange['text']) ?></small>
            </article>
        </section>

        <div class="analytics-dashboard-grid">
            <article class="chart-card analytics-span-8">
                <header class="analytics-chart-heading">
                    <div><h2>Daily paid revenue</h2><p><?= $periodDays > 31 ? 'Paid revenue grouped by week' : 'Paid revenue grouped by payment date' ?></p></div>
                    <details class="analytics-chart-info">
                        <summary aria-label="How daily paid revenue is calculated">i</summary>
                        <p>Sum of Paid payments linked to Completed sessions, grouped by payment date. Amounts are shown in PHP.</p>
                    </details>
                </header>
                <?php if ($report['paid_transactions'] === 0): ?>
                    <div class="analytics-chart-empty"><i class="bi bi-graph-up" aria-hidden="true"></i><strong>No completed sessions in this period</strong><span>Try a longer date range to find paid revenue.</span></div>
                <?php else: ?>
                    <div class="analytics-chart-viewport" data-chart-viewport>
                        <div class="analytics-chart-skeleton" aria-hidden="true"><span></span><span></span><span></span><span></span></div>
                        <canvas id="dailyRevenueChart" aria-label="Daily paid revenue in PHP"></canvas>
                    </div>
                    <table class="visually-hidden"><caption>Paid revenue by date or week</caption><thead><tr><th>Date or week</th><th>Revenue in PHP</th></tr></thead><tbody>
                        <?php foreach ($chartData['revenue']['labels'] as $index => $label): ?>
                            <tr><th scope="row"><?= h($label) ?></th><td><?= h(number_format((float) $chartData['revenue']['values'][$index], 2)) ?></td></tr>
                        <?php endforeach; ?>
                    </tbody></table>
                <?php endif; ?>
            </article>

            <article class="chart-card analytics-span-4">
                <header class="analytics-chart-heading">
                    <div><h2>Revenue by location</h2><p>Paid revenue, sorted high to low</p></div>
                    <details class="analytics-chart-info">
                        <summary aria-label="How revenue by location is calculated">i</summary>
                        <p>Paid payments linked to Completed sessions, grouped by the session's parking location.</p>
                    </details>
                </header>
                <?php if ($report['revenue_by_location'] === []): ?>
                    <div class="analytics-chart-empty"><i class="bi bi-geo-alt" aria-hidden="true"></i><strong>No completed sessions in this period</strong><span>Try a longer date range to see location revenue.</span></div>
                <?php else: ?>
                    <div class="analytics-chart-viewport" data-chart-viewport>
                        <div class="analytics-chart-skeleton" aria-hidden="true"><span></span><span></span><span></span></div>
                        <canvas id="revenueByLocationChart" aria-label="Paid revenue by location"></canvas>
                    </div>
                    <table class="visually-hidden"><caption>Paid revenue by location</caption><thead><tr><th>Location</th><th>Revenue in PHP</th></tr></thead><tbody>
                        <?php foreach ($report['revenue_by_location'] as $location): ?>
                            <tr><th scope="row"><?= h($location['location_name']) ?></th><td><?= h(number_format((float) $location['revenue'], 2)) ?></td></tr>
                        <?php endforeach; ?>
                    </tbody></table>
                <?php endif; ?>
            </article>

            <article class="chart-card analytics-span-6">
                <header class="analytics-chart-heading">
                    <div><h2>Peak entry hours</h2><p><?= $peakHourLabel === null ? 'Check-ins during operating hours' : 'Busiest hour: ' . h($peakHourLabel) ?></p></div>
                    <details class="analytics-chart-info">
                        <summary aria-label="How peak entry hours are calculated">i</summary>
                        <p>Sessions counted by entry hour within the selected period. Hours follow the selected location's schedule, or 6 AM–11 PM for all locations.</p>
                    </details>
                </header>
                <?php if (array_sum($hourValues) === 0): ?>
                    <div class="analytics-chart-empty"><i class="bi bi-clock" aria-hidden="true"></i><strong>No completed sessions in this period</strong><span>Try a longer date range to see entry patterns.</span></div>
                <?php else: ?>
                    <div class="analytics-chart-viewport" data-chart-viewport>
                        <div class="analytics-chart-skeleton" aria-hidden="true"><span></span><span></span><span></span></div>
                        <canvas id="peakHoursChart" aria-label="Session entries by operating hour"></canvas>
                    </div>
                    <table class="visually-hidden"><caption>Session entries by hour</caption><thead><tr><th>Hour</th><th>Entries</th></tr></thead><tbody>
                        <?php foreach ($hourOptions as $index => $hour): ?>
                            <tr><th scope="row"><?= h($chartData['peakHours']['labels'][$index]) ?></th><td><?= (int) $hourValues[$index] ?></td></tr>
                        <?php endforeach; ?>
                    </tbody></table>
                <?php endif; ?>
            </article>

            <article class="chart-card analytics-span-6">
                <header class="analytics-chart-heading">
                    <div><h2>Daily occupancy rate</h2><p>Occupied sessions as a share of usable slots</p></div>
                    <details class="analytics-chart-info">
                        <summary aria-label="How daily occupancy is calculated">i</summary>
                        <p>Each point is the occupied-session count at that day's end (today uses the current time) divided by usable slots. Maintenance slots are excluded; the dashed line marks 80%.</p>
                    </details>
                </header>
                <?php if (!$report['daily_occupancy_has_data']): ?>
                    <div class="analytics-chart-empty"><i class="bi bi-pie-chart" aria-hidden="true"></i><strong>No session data in this period</strong><span>Try a longer date range to see occupancy.</span></div>
                <?php else: ?>
                    <div class="analytics-chart-viewport" data-chart-viewport>
                        <div class="analytics-chart-skeleton" aria-hidden="true"><span></span><span></span><span></span></div>
                        <canvas id="occupancyChart" aria-label="Daily occupancy rate, percentage"></canvas>
                    </div>
                    <table class="visually-hidden"><caption>Daily occupancy rate</caption><thead><tr><th>Date</th><th>Occupied slots</th><th>Rate</th></tr></thead><tbody>
                        <?php foreach ($report['daily_occupancy'] as $day): ?>
                            <tr><th scope="row"><?= h($day['date']) ?></th><td><?= (int) $day['occupied'] ?></td><td><?= h(number_format((float) $day['rate'], 1)) ?>%</td></tr>
                        <?php endforeach; ?>
                    </tbody></table>
                <?php endif; ?>
            </article>

            <article class="chart-card analytics-span-4">
                <header class="analytics-chart-heading">
                    <div><h2>Vehicle types</h2><p>Sessions by vehicle type</p></div>
                    <details class="analytics-chart-info">
                        <summary aria-label="How vehicle types are calculated">i</summary>
                        <p>Counts sessions by the registered vehicle type, using the session entry date and selected filters.</p>
                    </details>
                </header>
                <?php if ($report['vehicle_types'] === []): ?>
                    <div class="analytics-chart-empty"><i class="bi bi-car-front" aria-hidden="true"></i><strong>No sessions in this period</strong><span>Try a longer date range to compare vehicle types.</span></div>
                <?php else: ?>
                    <div class="analytics-vehicle-chart">
                        <div class="analytics-chart-viewport" data-chart-viewport>
                            <div class="analytics-chart-skeleton" aria-hidden="true"><span></span><span></span><span></span></div>
                            <canvas id="vehicleTypesChart" aria-label="Sessions by vehicle type"></canvas>
                        </div>
                        <ul class="analytics-vehicle-legend" id="vehicleTypesLegend" aria-label="Vehicle type counts">
                            <?php foreach ($report['vehicle_types'] as $type => $count): ?>
                                <?php $percentage = $report['sessions_count'] > 0 ? round(((int) $count / $report['sessions_count']) * 100) : 0; ?>
                                <li><span class="analytics-legend-swatch" aria-hidden="true"></span><span><?= h($type) ?></span><strong><?= number_format((int) $count) ?></strong><small><?= $percentage ?>%</small></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                    <table class="visually-hidden"><caption>Sessions by vehicle type</caption><thead><tr><th>Vehicle type</th><th>Sessions</th><th>Percentage</th></tr></thead><tbody>
                        <?php foreach ($report['vehicle_types'] as $type => $count): ?>
                            <?php $percentage = $report['sessions_count'] > 0 ? round(((int) $count / $report['sessions_count']) * 100, 1) : 0; ?>
                            <tr><th scope="row"><?= h($type) ?></th><td><?= (int) $count ?></td><td><?= h(number_format($percentage, 1)) ?>%</td></tr>
                        <?php endforeach; ?>
                    </tbody></table>
                <?php endif; ?>
            </article>

            <article class="chart-card analytics-span-8">
                <header class="analytics-chart-heading">
                    <div><h2>Slot utilization</h2><p>Top 10 slots by occupied time</p></div>
                    <details class="analytics-chart-info">
                        <summary aria-label="How slot utilization is calculated">i</summary>
                        <p>Occupied time divided by elapsed hours in the selected range, capped at 100%. Maintenance slots are excluded.</p>
                    </details>
                </header>
                <?php if ($report['slot_utilization'] === []): ?>
                    <div class="analytics-chart-empty"><i class="bi bi-grid-3x3-gap" aria-hidden="true"></i><strong>No slot use in this period</strong><span>Try a longer date range to find utilized slots.</span></div>
                <?php else: ?>
                    <div class="analytics-chart-viewport" data-chart-viewport>
                        <div class="analytics-chart-skeleton" aria-hidden="true"><span></span><span></span><span></span></div>
                        <canvas id="slotUtilizationChart" aria-label="Top slots by utilization percentage"></canvas>
                    </div>
                    <table class="visually-hidden"><caption>Slot utilization</caption><thead><tr><th>Location and slot</th><th>Utilization</th></tr></thead><tbody>
                        <?php foreach ($report['slot_utilization'] as $slot): ?>
                            <tr><th scope="row"><?= h($slot['location_name'] . ' · ' . $slot['slot_number']) ?></th><td><?= h(number_format((float) $slot['percent'], 1)) ?>%</td></tr>
                        <?php endforeach; ?>
                    </tbody></table>
                <?php endif; ?>
            </article>

            <?php if ($monthlyVisible): ?>
                <article class="chart-card analytics-span-12">
                    <header class="analytics-chart-heading">
                        <div><h2>Monthly paid revenue</h2><p>Paid revenue grouped by payment month</p></div>
                        <details class="analytics-chart-info">
                            <summary aria-label="How monthly paid revenue is calculated">i</summary>
                            <p>Sum of Paid payments linked to Completed sessions, grouped by the payment's calendar month.</p>
                        </details>
                    </header>
                    <?php if ($report['paid_transactions'] === 0): ?>
                        <div class="analytics-chart-empty"><i class="bi bi-calendar3" aria-hidden="true"></i><strong>No completed sessions in this period</strong><span>Try another date range to see monthly revenue.</span></div>
                    <?php else: ?>
                        <div class="analytics-chart-viewport" data-chart-viewport>
                            <div class="analytics-chart-skeleton" aria-hidden="true"><span></span><span></span><span></span></div>
                            <canvas id="monthlyRevenueChart" aria-label="Monthly paid revenue in PHP"></canvas>
                        </div>
                        <table class="visually-hidden"><caption>Paid revenue by month</caption><thead><tr><th>Month</th><th>Revenue in PHP</th></tr></thead><tbody>
                            <?php foreach ($report['monthly_revenue']['labels'] as $index => $monthLabel): ?>
                                <tr><th scope="row"><?= h($monthLabel) ?></th><td><?= h(number_format((float) $report['monthly_revenue']['values'][$index], 2)) ?></td></tr>
                            <?php endforeach; ?>
                        </tbody></table>
                    <?php endif; ?>
                </article>
            <?php endif; ?>
        </div>
        <script id="analyticsChartData" type="application/json"><?= json_encode($chartData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?></script>
    <?php endif; ?>
</main>
<script src="assets/js/chart.umd.min.js"></script>
<script src="assets/js/analytics.js"></script>
<?php require APP_ROOT . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
