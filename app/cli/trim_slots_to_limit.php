<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$arguments = array_slice($argv, 1);
$apply = $arguments === ['--apply'];
$dryRun = $arguments === ['--dry-run'];
if (!$apply && !$dryRun) {
    fwrite(STDERR, 'Usage: php app/cli/trim_slots_to_limit.php --dry-run|--apply' . PHP_EOL);
    exit(2);
}

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'bootstrap.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'system_settings.php';

$slotLimit = load_parkwise_system_settings($pdo)['max_slots_per_location'];
$locations = $pdo->query(
    'SELECT location_id, location_name FROM parking_locations ORDER BY location_id'
)->fetchAll();

$slotQuery = $pdo->prepare(
    'SELECT s.slot_id, s.slot_number, s.slot_type, s.status,
        EXISTS (
            SELECT 1 FROM reservations r WHERE r.slot_id = s.slot_id
        ) AS has_reservations,
        EXISTS (
            SELECT 1 FROM parking_sessions ps WHERE ps.slot_id = s.slot_id
        ) AS has_sessions
    FROM parking_slots AS s
    WHERE s.location_id = :location_id
    ORDER BY s.slot_id
    FOR UPDATE'
);
$lockLocation = $pdo->prepare(
    'SELECT location_id FROM parking_locations
    WHERE location_id = :location_id
    FOR UPDATE'
);
$deleteSlot = $pdo->prepare(
    "DELETE FROM parking_slots
    WHERE slot_id = :slot_id
        AND location_id = :location_id
        AND status NOT IN ('Occupied', 'Reserved')
        AND NOT EXISTS (
            SELECT 1 FROM reservations r WHERE r.slot_id = parking_slots.slot_id
        )
        AND NOT EXISTS (
            SELECT 1 FROM parking_sessions ps WHERE ps.slot_id = parking_slots.slot_id
        )"
);
$countSlots = $pdo->prepare(
    'SELECT COUNT(*) FROM parking_slots WHERE location_id = :location_id'
);
$slotTypes = ['Regular', 'Motorcycle', 'PWD'];
$targetMix = ['Regular' => 14, 'Motorcycle' => 4, 'PWD' => 2];
$sortSlots = static function (array &$slots): void {
    usort(
        $slots,
        static fn(array $left, array $right): int =>
            strnatcasecmp((string) $left['slot_number'], (string) $right['slot_number'])
            ?: ((int) $left['slot_id'] <=> (int) $right['slot_id'])
    );
};
$groupSlots = static function (array $slots) use ($slotTypes): array {
    $grouped = array_fill_keys($slotTypes, []);
    foreach ($slots as $slot) {
        if (!isset($grouped[$slot['slot_type']])) {
            throw new RuntimeException('Unexpected slot type: ' . (string) $slot['slot_type']);
        }
        $grouped[$slot['slot_type']][] = $slot;
    }

    return $grouped;
};
$printGroupedSlots = static function (string $label, array $grouped) use ($slotTypes): void {
    fwrite(STDOUT, '  ' . $label . PHP_EOL);
    foreach ($slotTypes as $type) {
        $numbers = array_map(
            static fn(array $slot): string => (string) $slot['slot_number'],
            $grouped[$type]
        );
        fwrite(
            STDOUT,
            '    ' . $type . ' (' . count($numbers) . '): '
            . ($numbers === [] ? '(none)' : implode(', ', $numbers))
            . PHP_EOL
        );
    }
};

fwrite(STDOUT, 'Mode: ' . ($dryRun ? 'dry run; no rows will be changed' : 'apply') . PHP_EOL);
fwrite(STDOUT, 'Configured limit: ' . $slotLimit . ' slots per location' . PHP_EOL);
fwrite(STDOUT, 'Target mix: 14 Regular, 4 Motorcycle, 2 PWD' . PHP_EOL);

try {
    foreach ($locations as $location) {
        $locationId = (int) $location['location_id'];
        $locationName = (string) $location['location_name'];
        $pdo->beginTransaction();

        $lockLocation->execute(['location_id' => $locationId]);
        if ($lockLocation->fetchColumn() === false) {
            $pdo->rollBack();
            fwrite(STDOUT, $locationName . ': location no longer exists; skipped.' . PHP_EOL);
            continue;
        }

        $slotQuery->execute(['location_id' => $locationId]);
        $slots = $slotQuery->fetchAll();
        $slotsByType = $groupSlots($slots);
        foreach ($slotsByType as &$typedSlots) {
            $sortSlots($typedSlots);
        }
        unset($typedSlots);
        $currentCount = count($slots);
        $protected = array_values(array_filter(
            $slots,
            static fn(array $slot): bool =>
                in_array($slot['status'], ['Occupied', 'Reserved'], true)
                || (int) $slot['has_reservations'] === 1
                || (int) $slot['has_sessions'] === 1
        ));

        fwrite(
            STDOUT,
            $locationName . ': ' . $currentCount . ' slots; '
            . count($protected) . ' protected; limit ' . $slotLimit . '.'
            . PHP_EOL
        );

        if ($currentCount <= $slotLimit) {
            $printGroupedSlots('Kept slots (unchanged):', $slotsByType);
            fwrite(STDOUT, '  Slots to delete: none; location is within the limit.' . PHP_EOL);
            $pdo->rollBack();
            continue;
        }

        if (count($protected) > $slotLimit) {
            $printGroupedSlots('Kept slots (unchanged):', $slotsByType);
            fwrite(
                STDOUT,
                '  Slots to delete: none. Skipped without changes because protected slots '
                . 'exceed the configured limit.'
                . PHP_EOL
            );
            $pdo->rollBack();
            continue;
        }

        $protectedByType = $groupSlots($protected);
        $candidatesByType = [];
        foreach ($slotTypes as $type) {
            $candidatesByType[$type] = array_values(array_filter(
                $slotsByType[$type],
                static fn(array $slot): bool =>
                    !in_array($slot['status'], ['Occupied', 'Reserved'], true)
                    && (int) $slot['has_reservations'] === 0
                    && (int) $slot['has_sessions'] === 0
            ));
        }

        $adjustedMix = $targetMix;
        foreach (['Motorcycle', 'PWD'] as $type) {
            $shortage = max(0, $targetMix[$type] - count($slotsByType[$type]));
            $adjustedMix[$type] -= $shortage;
            $adjustedMix['Regular'] += $shortage;
        }

        $keptCandidateIds = [];
        $remainingCapacity = $slotLimit - count($protected);
        foreach ($slotTypes as $type) {
            $needed = max(0, $adjustedMix[$type] - count($protectedByType[$type]));
            $keepCount = min($needed, count($candidatesByType[$type]), $remainingCapacity);
            foreach (array_slice($candidatesByType[$type], 0, $keepCount) as $slot) {
                $keptCandidateIds[(int) $slot['slot_id']] = true;
            }
            $remainingCapacity -= $keepCount;
            $candidatesByType[$type] = array_slice($candidatesByType[$type], $keepCount);
        }

        if ($remainingCapacity > 0) {
            foreach ($slotTypes as $type) {
                $keepCount = min(count($candidatesByType[$type]), $remainingCapacity);
                foreach (array_slice($candidatesByType[$type], 0, $keepCount) as $slot) {
                    $keptCandidateIds[(int) $slot['slot_id']] = true;
                }
                $remainingCapacity -= $keepCount;
                $candidatesByType[$type] = array_slice($candidatesByType[$type], $keepCount);
                if ($remainingCapacity === 0) {
                    break;
                }
            }
        }

        $candidates = [];
        foreach ($candidatesByType as $typeCandidates) {
            array_push($candidates, ...$typeCandidates);
        }
        $toDelete = array_values(array_filter(
            $candidates,
            static fn(array $slot): bool => !isset($keptCandidateIds[(int) $slot['slot_id']])
        ));
        $kept = array_values(array_filter(
            $slots,
            static fn(array $slot): bool =>
                in_array($slot['status'], ['Occupied', 'Reserved'], true)
                || (int) $slot['has_reservations'] === 1
                || (int) $slot['has_sessions'] === 1
                || isset($keptCandidateIds[(int) $slot['slot_id']])
        ));
        $keptByType = $groupSlots($kept);
        foreach ($keptByType as &$typedSlots) {
            $sortSlots($typedSlots);
        }
        unset($typedSlots);
        $toDeleteByType = $groupSlots($toDelete);
        foreach ($toDeleteByType as &$typedSlots) {
            $sortSlots($typedSlots);
        }
        unset($typedSlots);

        $printGroupedSlots('Kept slots:', $keptByType);
        $printGroupedSlots('Slots to delete:', $toDeleteByType);

        foreach ($toDelete as $slot) {
            fwrite(
                STDOUT,
                '  ' . ($dryRun ? 'Would delete' : 'Deleting')
                . ' slot ' . (string) $slot['slot_number']
                . ' (ID ' . (int) $slot['slot_id'] . ').'
                . PHP_EOL
            );
        }

        if ($dryRun) {
            $pdo->rollBack();
            continue;
        }

        foreach ($toDelete as $slot) {
            $deleteSlot->execute([
                'slot_id' => (int) $slot['slot_id'],
                'location_id' => $locationId,
            ]);
            if ($deleteSlot->rowCount() !== 1) {
                throw new RuntimeException(
                    'Slot ' . (string) $slot['slot_number'] . ' changed or became protected. '
                    . 'The current location transaction was rolled back.'
                );
            }
            record_activity($pdo, null, 'slot_trimmed_to_limit');
            fwrite(STDOUT, '  Deleted slot ' . (string) $slot['slot_number'] . '.' . PHP_EOL);
        }

        $countSlots->execute(['location_id' => $locationId]);
        $finalCount = (int) $countSlots->fetchColumn();
        if ($finalCount > $slotLimit) {
            throw new RuntimeException(
                $locationName . ' still has ' . $finalCount . ' slots after trimming.'
            );
        }

        $pdo->commit();
        fwrite(STDOUT, '  Result: ' . $finalCount . ' slots.' . PHP_EOL);
    }

    if ($dryRun) {
        fwrite(STDOUT, 'Dry run complete. Re-run with --apply to delete the listed slots.' . PHP_EOL);
    } else {
        fwrite(STDOUT, 'Slot trimming complete.' . PHP_EOL);
    }
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'Slot trimming failed: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
