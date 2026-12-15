<?php

declare(strict_types=1);

const PARKWISE_SYSTEM_SETTING_DEFAULTS = [
    'reservation_grace_minutes' => 30,
    'reservation_early_arrival_minutes' => 15,
    'reservation_window_days' => 7,
    'cancellation_cutoff_minutes' => 60,
    'max_slots_per_location' => 20,
];

function parse_system_setting_integer(string $value, bool $allowNegativeOne = false): ?int
{
    $value = trim($value);
    if (!preg_match('/\A-?[0-9]+\z/', $value)) {
        return null;
    }

    if ($value[0] === '-') {
        $digits = ltrim(substr($value, 1), '0');
        if ($digits === '') {
            return 0;
        }

        return $allowNegativeOne && $digits === '1' ? -1 : null;
    }

    $digits = ltrim($value, '0');
    if ($digits === '') {
        return 0;
    }

    $maximum = (string) PHP_INT_MAX;
    if (strlen($digits) > strlen($maximum) || (strlen($digits) === strlen($maximum) && strcmp($digits, $maximum) > 0)) {
        return null;
    }

    return (int) $digits;
}

function load_parkwise_system_settings(PDO $pdo): array
{
    $statement = $pdo->prepare(
        'SELECT setting_name, setting_value
        FROM system_settings
        WHERE setting_name IN (
            :grace_minutes, :early_arrival_minutes, :window_days,
            :cancellation_cutoff, :max_slots_per_location
        )'
    );
    $statement->execute([
        'grace_minutes' => 'reservation_grace_minutes',
        'early_arrival_minutes' => 'reservation_early_arrival_minutes',
        'window_days' => 'reservation_window_days',
        'cancellation_cutoff' => 'cancellation_cutoff_minutes',
        'max_slots_per_location' => 'max_slots_per_location',
    ]);

    $settings = PARKWISE_SYSTEM_SETTING_DEFAULTS;
    foreach ($statement->fetchAll() as $row) {
        $name = (string) $row['setting_name'];
        $value = parse_system_setting_integer(
            (string) $row['setting_value'],
            $name === 'cancellation_cutoff_minutes'
        );
        if ($value === null) {
            throw new RuntimeException('Invalid stored value for system setting: ' . $name);
        }
        if ($name === 'max_slots_per_location' && ($value < 1 || $value > 500)) {
            throw new RuntimeException('Invalid stored value for system setting: ' . $name);
        }
        $settings[$name] = $value;
    }

    return $settings;
}

function save_parkwise_system_settings(PDO $pdo, array $settings): void
{
    foreach (PARKWISE_SYSTEM_SETTING_DEFAULTS as $name => $default) {
        $minimum = $name === 'cancellation_cutoff_minutes'
            ? -1
            : ($name === 'max_slots_per_location' ? 1 : 0);
        if (
            !isset($settings[$name])
            || !is_int($settings[$name])
            || $settings[$name] < $minimum
            || ($name === 'max_slots_per_location' && $settings[$name] > 500)
        ) {
            throw new InvalidArgumentException('Invalid value for system setting: ' . $name);
        }
    }

    $statement = $pdo->prepare(
        'INSERT INTO system_settings (setting_name, setting_value)
        VALUES (:setting_name, :setting_value)
        ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
    );
    foreach (PARKWISE_SYSTEM_SETTING_DEFAULTS as $name => $default) {
        $statement->execute([
            'setting_name' => $name,
            'setting_value' => (string) $settings[$name],
        ]);
    }
}
