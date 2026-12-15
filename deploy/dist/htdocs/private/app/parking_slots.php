<?php

declare(strict_types=1);

function location_slots_remaining(int $slotCount, int $slotLimit): int
{
    if ($slotCount < 0 || $slotLimit < 1 || $slotLimit > 500) {
        throw new InvalidArgumentException('Slot count or location limit is invalid.');
    }

    return max(0, $slotLimit - $slotCount);
}
