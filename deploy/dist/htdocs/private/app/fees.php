<?php

declare(strict_types=1);

function parking_rate_to_cents(string $rate): int
{
    if (!preg_match('/\A([0-9]+)(?:\.([0-9]{1,2}))?\z/', $rate, $matches)) {
        throw new InvalidArgumentException('Hourly rate must be a positive amount with up to two decimal places.');
    }

    $whole = ltrim($matches[1], '0');
    $whole = $whole === '' ? '0' : $whole;
    if (strlen($whole) > 8) {
        throw new InvalidArgumentException('Hourly rate cannot exceed PHP 99,999,999.99.');
    }

    $cents = ((int) $whole * 100)
        + (int) str_pad($matches[2] ?? '', 2, '0', STR_PAD_RIGHT);
    if ($cents < 1) {
        throw new InvalidArgumentException('Hourly rate must be greater than zero.');
    }

    return $cents;
}

function parking_cents_to_decimal(int $cents): string
{
    if ($cents < 0) {
        throw new InvalidArgumentException('A parking rate cannot be negative.');
    }

    return intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
}

function parking_format_cents(int $cents): string
{
    return number_format($cents / 100, 2, '.', ',');
}

function calculate_parking_fee(
    string $entryTime,
    string $exitTime,
    string $vehicleType,
    array $hourlyRates
): int {
    if (!array_key_exists($vehicleType, $hourlyRates) || !is_string($hourlyRates[$vehicleType])) {
        throw new InvalidArgumentException('No active hourly rate is configured for this vehicle type.');
    }

    $timezone = new DateTimeZone(date_default_timezone_get());
    $entry = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $entryTime, $timezone);
    $entryErrors = DateTimeImmutable::getLastErrors();
    $exit = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $exitTime, $timezone);
    $exitErrors = DateTimeImmutable::getLastErrors();

    if (
        $entry === false
        || ($entryErrors !== false && ($entryErrors['warning_count'] > 0 || $entryErrors['error_count'] > 0))
        || $entry->format('Y-m-d H:i:s') !== $entryTime
        || $exit === false
        || ($exitErrors !== false && ($exitErrors['warning_count'] > 0 || $exitErrors['error_count'] > 0))
        || $exit->format('Y-m-d H:i:s') !== $exitTime
    ) {
        throw new InvalidArgumentException('Entry and exit times must be valid dates in YYYY-MM-DD HH:MM:SS format.');
    }

    $durationSeconds = $exit->getTimestamp() - $entry->getTimestamp();
    if ($durationSeconds < 0) {
        throw new InvalidArgumentException('Exit time cannot be earlier than entry time.');
    }

    $billableHours = intdiv($durationSeconds + 3599, 3600);

    return $billableHours * parking_rate_to_cents($hourlyRates[$vehicleType]);
}
