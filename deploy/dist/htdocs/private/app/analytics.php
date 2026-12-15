<?php

declare(strict_types=1);

function analytics_range(array $query): array
{
    $timezone = new DateTimeZone('Asia/Manila');
    $today = new DateTimeImmutable('today', $timezone);
    $period = is_string($query['range'] ?? null) ? $query['range'] : 'last7';
    $includeTestData = is_string($query['include_test_data'] ?? null)
        && $query['include_test_data'] === '1';
    $locationValue = $query['location_id'] ?? 'all';
    $locationId = null;
    if ($locationValue !== '' && $locationValue !== 'all') {
        $validatedLocationId = is_string($locationValue)
            ? filter_var($locationValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;
        if ($validatedLocationId === false) {
            return [
                'error' => 'Choose a valid parking location.',
                'from' => $today,
                'to' => $today,
                'period' => $period,
                'include_test_data' => $includeTestData,
                'location_id' => null,
            ];
        }
        $locationId = (int) $validatedLocationId;
    }

    if ($period === 'today') {
        $from = $today;
        $to = $today;
    } elseif ($period === 'last30') {
        $from = $today->modify('-29 days');
        $to = $today;
    } elseif ($period === 'custom') {
        $fromValue = is_string($query['from'] ?? null) ? $query['from'] : '';
        $toValue = is_string($query['to'] ?? null) ? $query['to'] : '';
        $from = DateTimeImmutable::createFromFormat('!Y-m-d', $fromValue, $timezone);
        $to = DateTimeImmutable::createFromFormat('!Y-m-d', $toValue, $timezone);
        $fromErrors = DateTimeImmutable::getLastErrors();
        $toErrors = DateTimeImmutable::getLastErrors();
        if (
            $from === false
            || $to === false
            || ($fromErrors !== false && ($fromErrors['warning_count'] > 0 || $fromErrors['error_count'] > 0))
            || ($toErrors !== false && ($toErrors['warning_count'] > 0 || $toErrors['error_count'] > 0))
            || $from->format('Y-m-d') !== $fromValue
            || $to->format('Y-m-d') !== $toValue
        ) {
            return [
                'error' => 'Choose valid start and end dates.',
                'from' => $today,
                'to' => $today,
                'period' => $period,
                'include_test_data' => $includeTestData,
                'location_id' => $locationId,
            ];
        }
    } else {
        $period = 'last7';
        $from = $today->modify('-6 days');
        $to = $today;
    }

    if ($from > $to) {
        return [
            'error' => 'Start date must be on or before end date.',
            'from' => $from,
            'to' => $to,
            'period' => $period,
            'include_test_data' => $includeTestData,
            'location_id' => $locationId,
        ];
    }
    if ((int) $from->diff($to)->days > 365) {
        return [
            'error' => 'Custom date ranges are limited to 366 days.',
            'from' => $from,
            'to' => $to,
            'period' => $period,
            'include_test_data' => $includeTestData,
            'location_id' => $locationId,
        ];
    }

    return [
        'error' => null,
        'from' => $from,
        'to' => $to,
        'period' => $period,
        'include_test_data' => $includeTestData,
        'location_id' => $locationId,
    ];
}

function analytics_test_condition(bool $includeTestData, string $tableAlias): string
{
    if (!preg_match('/^[a-z][a-z0-9_]*$/', $tableAlias)) {
        throw new InvalidArgumentException('Invalid table alias.');
    }

    return $includeTestData ? '1 = 1' : $tableAlias . '.is_test_data = 0';
}

function analytics_occupancy_percent(int $occupied, int $usable): float
{
    if ($occupied < 0 || $usable < 0) {
        throw new InvalidArgumentException('Occupancy counts cannot be negative.');
    }

    return $usable === 0 ? 0.0 : round(($occupied / $usable) * 100, 1);
}

function analytics_daily_occupancy_series(
    array $sessions,
    DateTimeImmutable $from,
    DateTimeImmutable $to,
    int $usableSlots,
    DateTimeImmutable $now
): array {
    $series = [];
    for ($day = $from; $day <= $to; $day = $day->modify('+1 day')) {
        $snapshot = $day->format('Y-m-d') === $now->format('Y-m-d')
            ? $now
            : $day->modify('+1 day');
        $occupied = 0;
        foreach ($sessions as $session) {
            $entry = new DateTimeImmutable((string) $session['entry_time'], $day->getTimezone());
            $exit = $session['exit_time'] === null
                ? null
                : new DateTimeImmutable((string) $session['exit_time'], $day->getTimezone());
            if ($entry <= $snapshot && ($exit === null || $exit > $snapshot)) {
                $occupied++;
            }
        }
        $series[] = [
            'date' => $day->format('Y-m-d'),
            'label' => $day->format('M j'),
            'occupied' => $occupied,
            'rate' => analytics_occupancy_percent($occupied, $usableSlots),
        ];
    }

    return $series;
}

function analytics_report_data(PDO $pdo, array $range): array
{
    if (
        ($range['error'] ?? null) !== null
        || !(($range['from'] ?? null) instanceof DateTimeImmutable)
        || !(($range['to'] ?? null) instanceof DateTimeImmutable)
    ) {
        throw new InvalidArgumentException('A valid analytics date range is required.');
    }

    $from = $range['from'];
    $to = $range['to'];
    $includeTestData = (bool) ($range['include_test_data'] ?? false);
    $rangeStart = $from->format('Y-m-d 00:00:00');
    $rangeEnd = $to->modify('+1 day')->format('Y-m-d 00:00:00');
    $testPayment = analytics_test_condition($includeTestData, 'p');
    $testSession = analytics_test_condition($includeTestData, 'ps');
    $locationId = $range['location_id'] ?? null;
    $locationFilter = $locationId === null ? '' : ' AND s.location_id = :location_id';
    $locationParameters = $locationId === null ? [] : ['location_id' => $locationId];
    $parameters = ['range_start' => $rangeStart, 'range_end' => $rangeEnd] + $locationParameters;

    $revenueQuery = $pdo->prepare(
        "SELECT DATE(p.created_at) AS period_date, l.location_id, l.location_name,
            SUM(p.amount) AS revenue, COUNT(*) AS transactions
        FROM payments AS p
        INNER JOIN parking_sessions AS ps ON ps.session_id = p.session_id
        INNER JOIN parking_slots AS s ON s.slot_id = ps.slot_id
        INNER JOIN parking_locations AS l ON l.location_id = s.location_id
        WHERE p.payment_status = 'Paid'
            AND ps.status = 'Completed'
            AND ps.exit_time IS NOT NULL
            AND p.created_at >= :range_start
            AND p.created_at < :range_end
            AND {$testPayment}
            AND {$testSession}
            {$locationFilter}
        GROUP BY DATE(p.created_at), l.location_id, l.location_name
        ORDER BY period_date, l.location_name"
    );
    $revenueQuery->execute($parameters);
    $dailyRevenue = [];
    $revenueByLocation = [];
    $paidRevenue = 0.0;
    $paidTransactions = 0;
    foreach ($revenueQuery->fetchAll() as $row) {
        $date = (string) $row['period_date'];
        $locationKey = (int) $row['location_id'];
        $revenue = (float) $row['revenue'];
        $dailyRevenue[$date] = ($dailyRevenue[$date] ?? 0.0) + $revenue;
        $paidRevenue += (float) $row['revenue'];
        $paidTransactions += (int) $row['transactions'];
        if (!isset($revenueByLocation[$locationKey])) {
            $revenueByLocation[$locationKey] = [
                'location_name' => (string) $row['location_name'],
                'revenue' => 0.0,
            ];
        }
        $revenueByLocation[$locationKey]['revenue'] += $revenue;
    }
    usort(
        $revenueByLocation,
        static fn(array $left, array $right): int => $right['revenue'] <=> $left['revenue']
    );

    $monthlyQuery = $pdo->prepare(
        "SELECT DATE_FORMAT(p.created_at, '%Y-%m') AS period_month, SUM(p.amount) AS revenue
        FROM payments AS p
        INNER JOIN parking_sessions AS ps ON ps.session_id = p.session_id
        INNER JOIN parking_slots AS s ON s.slot_id = ps.slot_id
        WHERE p.payment_status = 'Paid'
            AND ps.status = 'Completed'
            AND ps.exit_time IS NOT NULL
            AND p.created_at >= :range_start
            AND p.created_at < :range_end
            AND {$testPayment}
            AND {$testSession}
            {$locationFilter}
        GROUP BY DATE_FORMAT(p.created_at, '%Y-%m')
        ORDER BY period_month"
    );
    $monthlyQuery->execute($parameters);
    $monthlyRevenue = [];
    foreach ($monthlyQuery->fetchAll() as $row) {
        $monthlyRevenue[(string) $row['period_month']] = (float) $row['revenue'];
    }

    $sessionQuery = $pdo->prepare(
        "SELECT ps.session_id, ps.entry_time, ps.exit_time, ps.total_fee, ps.status,
            v.vehicle_type
        FROM parking_sessions AS ps
        INNER JOIN vehicles AS v ON v.vehicle_id = ps.vehicle_id
        INNER JOIN parking_slots AS s ON s.slot_id = ps.slot_id
        WHERE ps.entry_time >= :range_start
            AND ps.entry_time < :range_end
            AND {$testSession}
            {$locationFilter}
        ORDER BY ps.entry_time"
    );
    $sessionQuery->execute($parameters);
    $sessionsInRange = $sessionQuery->fetchAll();
    $checkinsByHour = array_fill(0, 24, 0);
    $vehicleTypes = [];
    $completedDurations = [];
    foreach ($sessionsInRange as $session) {
        $hour = (int) (new DateTimeImmutable((string) $session['entry_time']))->format('G');
        $checkinsByHour[$hour]++;
        $vehicleType = (string) $session['vehicle_type'];
        $vehicleTypes[$vehicleType] = ($vehicleTypes[$vehicleType] ?? 0) + 1;
        if ($session['status'] === 'Completed' && $session['exit_time'] !== null) {
            $entry = new DateTimeImmutable((string) $session['entry_time']);
            $exit = new DateTimeImmutable((string) $session['exit_time']);
            $completedDurations[] = max(0, $exit->getTimestamp() - $entry->getTimestamp()) / 60;
        }
    }
    ksort($vehicleTypes);

    $usableSlotsQuery = $pdo->prepare(
        "SELECT COUNT(*)
        FROM parking_slots
        WHERE status <> 'Maintenance'"
        . ($locationId === null ? '' : ' AND location_id = :location_id')
    );
    $usableSlotsQuery->execute($locationParameters);
    $usableSlots = (int) $usableSlotsQuery->fetchColumn();

    $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
    $activeQuery = $pdo->prepare(
        "SELECT COUNT(*)
        FROM parking_sessions AS ps
        INNER JOIN parking_slots AS s ON s.slot_id = ps.slot_id
        WHERE ps.status = 'Active'
            AND ps.exit_time IS NULL
            AND s.status <> 'Maintenance'
            AND {$testSession}"
            . $locationFilter
    );
    $activeQuery->execute($locationParameters);
    $occupiedNow = (int) $activeQuery->fetchColumn();

    $effectiveEnd = new DateTimeImmutable($rangeEnd, new DateTimeZone('Asia/Manila'));
    if ($effectiveEnd > $now) {
        $effectiveEnd = $now;
    }
    $overlapStart = new DateTimeImmutable($rangeStart, new DateTimeZone('Asia/Manila'));
    $slotUtilization = [];
    $rangeSeconds = max(1, $effectiveEnd->getTimestamp() - $overlapStart->getTimestamp());
    if ($effectiveEnd > $overlapStart) {
        $overlapQuery = $pdo->prepare(
            "SELECT ps.slot_id, ps.entry_time, ps.exit_time,
                s.slot_number, l.location_name
            FROM parking_sessions AS ps
            INNER JOIN parking_slots AS s ON s.slot_id = ps.slot_id
            INNER JOIN parking_locations AS l ON l.location_id = s.location_id
            WHERE s.status <> 'Maintenance'
                AND ps.entry_time < :effective_end
                AND (ps.exit_time IS NULL OR ps.exit_time > :overlap_start)
                AND {$testSession}
                {$locationFilter}
            ORDER BY l.location_name, s.slot_number"
        );
        $overlapQuery->execute([
            'effective_end' => $effectiveEnd->format('Y-m-d H:i:s'),
            'overlap_start' => $rangeStart,
        ] + $locationParameters);
        foreach ($overlapQuery->fetchAll() as $session) {
            $slotId = (int) $session['slot_id'];
            $entry = new DateTimeImmutable((string) $session['entry_time']);
            $exit = $session['exit_time'] === null
                ? $effectiveEnd
                : new DateTimeImmutable((string) $session['exit_time']);
            $clippedStart = max($entry->getTimestamp(), $overlapStart->getTimestamp());
            $clippedEnd = min($exit->getTimestamp(), $effectiveEnd->getTimestamp());
            if ($clippedEnd <= $clippedStart) {
                continue;
            }
            if (!isset($slotUtilization[$slotId])) {
                $slotUtilization[$slotId] = [
                    'slot_number' => (string) $session['slot_number'],
                    'location_name' => (string) $session['location_name'],
                    'seconds' => 0,
                ];
            }
            $slotUtilization[$slotId]['seconds'] += $clippedEnd - $clippedStart;
        }
    }
    foreach ($slotUtilization as &$slot) {
        $slot['percent'] = min(100.0, round(($slot['seconds'] / $rangeSeconds) * 100, 1));
    }
    unset($slot);
    usort($slotUtilization, static fn(array $left, array $right): int =>
        $right['percent'] <=> $left['percent']
    );
    $slotUtilization = array_slice($slotUtilization, 0, 10);

    $overlapSessionsQuery = $pdo->prepare(
        "SELECT ps.entry_time, ps.exit_time
        FROM parking_sessions AS ps
        INNER JOIN parking_slots AS s ON s.slot_id = ps.slot_id
        WHERE ps.entry_time < :effective_end
            AND (ps.exit_time IS NULL OR ps.exit_time > :overlap_start)
            AND s.status <> 'Maintenance'
            AND {$testSession}
            {$locationFilter}"
    );
    $overlapSessionsQuery->execute([
        'effective_end' => $effectiveEnd->format('Y-m-d H:i:s'),
        'overlap_start' => $rangeStart,
    ] + $locationParameters);
    $occupancySessions = $overlapSessionsQuery->fetchAll();
    $dailyOccupancy = analytics_daily_occupancy_series(
        $occupancySessions,
        $from,
        $to,
        $usableSlots,
        $now
    );

    $dailyLabels = [];
    $dailyDates = [];
    $dailyValues = [];
    for ($day = $from; $day <= $to; $day = $day->modify('+1 day')) {
        $key = $day->format('Y-m-d');
        $dailyDates[] = $key;
        $dailyLabels[] = $day->format('M j');
        $dailyValues[] = $dailyRevenue[$key] ?? 0.0;
    }

    $monthlyLabels = [];
    $monthlyValues = [];
    $month = $from->modify('first day of this month');
    $lastMonth = $to->modify('first day of this month');
    while ($month <= $lastMonth) {
        $key = $month->format('Y-m');
        $monthlyLabels[] = $month->format('M Y');
        $monthlyValues[] = $monthlyRevenue[$key] ?? 0.0;
        $month = $month->modify('+1 month');
    }

    return [
        'from' => $from,
        'to' => $to,
        'include_test_data' => $includeTestData,
        'location_id' => $locationId,
        'paid_revenue' => $paidRevenue,
        'paid_transactions' => $paidTransactions,
        'daily_revenue' => [
            'dates' => $dailyDates,
            'labels' => $dailyLabels,
            'values' => $dailyValues,
        ],
        'revenue_by_location' => $revenueByLocation,
        'monthly_revenue' => ['labels' => $monthlyLabels, 'values' => $monthlyValues],
        'checkins_by_hour' => $checkinsByHour,
        'vehicle_types' => $vehicleTypes,
        'sessions_count' => count($sessionsInRange),
        'completed_sessions' => count($completedDurations),
        'average_duration_minutes' => $completedDurations === []
            ? null
            : (int) round(array_sum($completedDurations) / count($completedDurations)),
        'usable_slots' => $usableSlots,
        'occupied_now' => $occupiedNow,
        'occupancy_now' => analytics_occupancy_percent($occupiedNow, $usableSlots),
        'daily_occupancy' => $dailyOccupancy,
        'daily_occupancy_has_data' => $occupancySessions !== [],
        'slot_utilization' => $slotUtilization,
        'has_data' => $sessionsInRange !== [] || $paidTransactions > 0,
    ];
}

function analytics_export_records(PDO $pdo, array $range): array
{
    if (
        ($range['error'] ?? null) !== null
        || !(($range['from'] ?? null) instanceof DateTimeImmutable)
        || !(($range['to'] ?? null) instanceof DateTimeImmutable)
    ) {
        throw new InvalidArgumentException('A valid analytics date range is required.');
    }

    $rangeStart = $range['from']->format('Y-m-d 00:00:00');
    $rangeEnd = $range['to']->modify('+1 day')->format('Y-m-d 00:00:00');
    $includeTestData = (bool) ($range['include_test_data'] ?? false);
    $testSession = analytics_test_condition($includeTestData, 'ps');
    $testPayment = analytics_test_condition($includeTestData, 'p');
    $locationId = $range['location_id'] ?? null;
    $locationFilter = $locationId === null ? '' : ' AND s.location_id = :location_id';
    $parameters = [
        'range_start' => $rangeStart,
        'range_end' => $rangeEnd,
    ];
    if ($locationId !== null) {
        $parameters['location_id'] = $locationId;
    }

    $sessionsQuery = $pdo->prepare(
        "SELECT ps.session_id, v.plate_number, v.vehicle_type, u.name AS customer_name,
            l.location_name, s.slot_number, ps.entry_time, ps.exit_time, ps.status,
            ps.total_fee, ps.is_test_data
        FROM parking_sessions AS ps
        INNER JOIN vehicles AS v ON v.vehicle_id = ps.vehicle_id
        INNER JOIN users AS u ON u.user_id = v.user_id
        INNER JOIN parking_slots AS s ON s.slot_id = ps.slot_id
        INNER JOIN parking_locations AS l ON l.location_id = s.location_id
        WHERE ps.entry_time >= :range_start
            AND ps.entry_time < :range_end
            AND {$testSession}
            {$locationFilter}
        ORDER BY ps.entry_time, ps.session_id"
    );
    $sessionsQuery->execute($parameters);

    $paymentsQuery = $pdo->prepare(
        "SELECT p.payment_id, p.session_id, v.plate_number, v.vehicle_type,
            l.location_name, s.slot_number, p.created_at, p.amount,
            p.amount_received, p.payment_method, p.payment_status, p.is_test_data
        FROM payments AS p
        INNER JOIN parking_sessions AS ps ON ps.session_id = p.session_id
        INNER JOIN vehicles AS v ON v.vehicle_id = ps.vehicle_id
        INNER JOIN parking_slots AS s ON s.slot_id = ps.slot_id
        INNER JOIN parking_locations AS l ON l.location_id = s.location_id
        WHERE p.payment_status = 'Paid'
            AND ps.status = 'Completed'
            AND ps.exit_time IS NOT NULL
            AND p.created_at >= :range_start
            AND p.created_at < :range_end
            AND {$testPayment}
            AND {$testSession}
            {$locationFilter}
        ORDER BY p.created_at, p.payment_id"
    );
    $paymentsQuery->execute($parameters);

    return [
        'sessions' => $sessionsQuery->fetchAll(),
        'payments' => $paymentsQuery->fetchAll(),
    ];
}

function csv_safe_value(mixed $value): string
{
    $text = (string) $value;
    if (preg_match('/^[\t\r\n ]*[=+\-@]/u', $text)) {
        return "'" . $text;
    }

    return $text;
}
