<?php

declare(strict_types=1);

function analytics_range(array $query): array
{
    $timezone = new DateTimeZone('Asia/Manila');
    $today = new DateTimeImmutable('today', $timezone);
    $period = is_string($query['range'] ?? null) ? $query['range'] : 'last7';
    $includeTestData = is_string($query['include_test_data'] ?? null)
        && $query['include_test_data'] === '1';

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
        ];
    }
    if ((int) $from->diff($to)->days > 365) {
        return [
            'error' => 'Custom date ranges are limited to 366 days.',
            'from' => $from,
            'to' => $to,
            'period' => $period,
            'include_test_data' => $includeTestData,
        ];
    }

    return [
        'error' => null,
        'from' => $from,
        'to' => $to,
        'period' => $period,
        'include_test_data' => $includeTestData,
    ];
}

function analytics_test_condition(bool $includeTestData, string $tableAlias): string
{
    if (!preg_match('/^[a-z][a-z0-9_]*$/', $tableAlias)) {
        throw new InvalidArgumentException('Invalid table alias.');
    }

    return $includeTestData ? '1 = 1' : $tableAlias . '.is_test_data = 0';
}

function csv_safe_value(mixed $value): string
{
    $text = (string) $value;
    if (preg_match('/^[\t\r\n ]*[=+\-@]/u', $text)) {
        return "'" . $text;
    }

    return $text;
}
