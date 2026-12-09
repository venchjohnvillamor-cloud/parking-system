<?php

declare(strict_types=1);

use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

function expire_reservations(PDO $pdo): void
{
    $slotQuery = $pdo->prepare(
        "SELECT DISTINCT slot_id
        FROM bookings
        WHERE status = :status AND expires_at <= CURRENT_TIMESTAMP
        ORDER BY slot_id"
    );
    $slotQuery->execute(['status' => 'reserved']);
    $slotIds = $slotQuery->fetchAll(PDO::FETCH_COLUMN);

    foreach ($slotIds as $slotId) {
        $pdo->beginTransaction();

        try {
            $lockSlot = $pdo->prepare('SELECT id FROM parking_slots WHERE id = :id FOR UPDATE');
            $lockSlot->execute(['id' => $slotId]);
            if ($lockSlot->fetch() === false) {
                $pdo->commit();
                continue;
            }

            $expiredQuery = $pdo->prepare(
                "SELECT id
                FROM bookings
                WHERE slot_id = :slot_id
                    AND status = :status
                    AND expires_at <= CURRENT_TIMESTAMP
                FOR UPDATE"
            );
            $expiredQuery->execute([
                'slot_id' => $slotId,
                'status' => 'reserved',
            ]);
            $expiredBookings = $expiredQuery->fetchAll(PDO::FETCH_COLUMN);

            $expireBooking = $pdo->prepare(
                "UPDATE bookings
                SET status = :expired
                WHERE id = :id
                    AND status = :reserved
                    AND expires_at <= CURRENT_TIMESTAMP"
            );
            $expiredAny = false;
            foreach ($expiredBookings as $bookingId) {
                $expireBooking->execute([
                    'expired' => 'expired',
                    'id' => $bookingId,
                    'reserved' => 'reserved',
                ]);
                $expiredAny = $expiredAny || $expireBooking->rowCount() === 1;
            }

            if ($expiredAny) {
                $freeSlot = $pdo->prepare(
                    "UPDATE parking_slots
                    SET status = :available
                    WHERE id = :id
                        AND status = :reserved
                        AND NOT EXISTS (
                            SELECT 1
                            FROM bookings
                            WHERE slot_id = :booking_slot_id
                                AND status IN (:booking_reserved, :occupied)
                        )"
                );
                $freeSlot->execute([
                    'available' => 'available',
                    'id' => $slotId,
                    'reserved' => 'reserved',
                    'booking_slot_id' => $slotId,
                    'booking_reserved' => 'reserved',
                    'occupied' => 'occupied',
                ]);
            }

            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }
}

function booking_qr_data_uri(string $token): string
{
    $autoloadPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';
    if (!is_file($autoloadPath)) {
        throw new RuntimeException('QR code dependencies are missing. Run composer install in the project folder.');
    }

    require_once $autoloadPath;
    $options = new QROptions([
        'scale' => 5,
    ]);

    return (new QRCode($options))->render($token);
}
