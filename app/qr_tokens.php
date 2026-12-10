<?php

declare(strict_types=1);

use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use chillerlan\QRCode\Output\QRMarkupSVG;

require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'helpers.php';

final class VehicleQrConfigurationException extends RuntimeException
{
}

function vehicle_qr_signing_key(): string
{
    $configPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config.local.php';
    if (!is_file($configPath)) {
        throw new VehicleQrConfigurationException(
            'Vehicle QR codes need a local signing secret. Copy config.example.php to config.local.php and configure security.vehicle_qr_secret.'
        );
    }

    $config = require $configPath;
    $securityConfig = is_array($config) ? ($config['security'] ?? null) : null;
    $secret = is_array($securityConfig) ? ($securityConfig['vehicle_qr_secret'] ?? null) : null;
    if (!is_string($secret) || preg_match('/\A[a-f0-9]{64}\z/i', $secret) !== 1) {
        throw new VehicleQrConfigurationException(
            'Set security.vehicle_qr_secret in config.local.php to a unique 64-character hexadecimal secret.'
        );
    }

    $key = hex2bin($secret);
    if ($key === false || strlen($key) !== 32) {
        throw new VehicleQrConfigurationException('The local vehicle QR signing secret is invalid.');
    }

    return $key;
}

function derive_permanent_vehicle_qr_token(int $vehicleId, string $signingKey): string
{
    if ($vehicleId < 1 || strlen($signingKey) < 32) {
        throw new InvalidArgumentException('A vehicle ID and a 32-byte signing key are required.');
    }

    return hash_hmac('sha256', 'parkwise:vehicle:' . $vehicleId, $signingKey);
}

function ensure_permanent_vehicle_qr_token(PDO $pdo, int $vehicleId, ?int $actorId = null): string
{
    if ($vehicleId < 1 || ($actorId !== null && $actorId < 1)) {
        throw new InvalidArgumentException('Vehicle and actor IDs must be positive.');
    }

    $token = derive_permanent_vehicle_qr_token($vehicleId, vehicle_qr_signing_key());
    $tokenHash = hash('sha256', $token);
    $ownsTransaction = !$pdo->inTransaction();

    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }

    try {
        $vehicle = $pdo->prepare(
            'SELECT vehicle_id FROM vehicles WHERE vehicle_id = :vehicle_id FOR UPDATE'
        );
        $vehicle->execute(['vehicle_id' => $vehicleId]);
        if ($vehicle->fetchColumn() === false) {
            throw new DomainException('Vehicle was not found.');
        }

        $existing = $pdo->prepare(
            'SELECT qr_id, vehicle_id, token_type, status
            FROM qr_codes
            WHERE token_hash = :token_hash
            FOR UPDATE'
        );
        $existing->execute(['token_hash' => $tokenHash]);
        $existingCode = $existing->fetch();
        if (
            $existingCode !== false
            && (
                (int) $existingCode['vehicle_id'] !== $vehicleId
                || $existingCode['token_type'] !== 'Vehicle'
            )
        ) {
            throw new RuntimeException('The generated vehicle QR token conflicts with another code.');
        }

        if ($existingCode !== false && $existingCode['status'] === 'Active') {
            if ($ownsTransaction) {
                $pdo->commit();
            }

            return $token;
        }

        $revoke = $pdo->prepare(
            "UPDATE qr_codes
            SET status = :revoked
            WHERE vehicle_id = :vehicle_id
                AND token_type = :token_type
                AND status = :active"
        );
        $revoke->execute([
            'revoked' => 'Revoked',
            'vehicle_id' => $vehicleId,
            'token_type' => 'Vehicle',
            'active' => 'Active',
        ]);
        $reissued = $revoke->rowCount() > 0 || $existingCode !== false;

        if ($existingCode !== false) {
            $restore = $pdo->prepare(
                'UPDATE qr_codes
                SET status = :active, expires_at = NULL, is_single_use = :reusable,
                    is_used = :unused, used_at = NULL
                WHERE qr_id = :qr_id'
            );
            $restore->execute([
                'active' => 'Active',
                'reusable' => 0,
                'unused' => 0,
                'qr_id' => (int) $existingCode['qr_id'],
            ]);
        } else {
            $insert = $pdo->prepare(
                'INSERT INTO qr_codes (
                    vehicle_id, token_type, reservation_id, session_id, token_hash,
                    expires_at, is_single_use, is_used, status
                ) VALUES (
                    :vehicle_id, :token_type, NULL, NULL, :token_hash,
                    NULL, :is_single_use, :is_used, :status
                )'
            );
            $insert->execute([
                'vehicle_id' => $vehicleId,
                'token_type' => 'Vehicle',
                'token_hash' => $tokenHash,
                'is_single_use' => 0,
                'is_used' => 0,
                'status' => 'Active',
            ]);
        }

        if ($actorId !== null) {
            record_activity($pdo, $actorId, $reissued ? 'vehicle_qr_reissued' : 'vehicle_qr_generated');
        }
        if ($ownsTransaction) {
            $pdo->commit();
        }

        return $token;
    } catch (Throwable $exception) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function create_temporary_qr_token(
    PDO $pdo,
    int $vehicleId,
    string $contextType,
    int $contextId,
    DateTimeInterface $expiresAt,
    bool $singleUse = true
): string {
    if ($vehicleId < 1 || $contextId < 1) {
        throw new InvalidArgumentException('Vehicle and context IDs must be positive.');
    }
    if (!in_array($contextType, ['reservation', 'session'], true)) {
        throw new InvalidArgumentException('Temporary QR context must be a reservation or session.');
    }

    $timezone = new DateTimeZone(date_default_timezone_get());
    $expiry = DateTimeImmutable::createFromInterface($expiresAt)->setTimezone($timezone);
    $now = new DateTimeImmutable('now', $timezone);
    if ($expiry <= $now) {
        throw new InvalidArgumentException('Temporary QR expiry must be in the future.');
    }

    if ($contextType === 'reservation') {
        $context = $pdo->prepare(
            'SELECT reservation_id FROM reservations
            WHERE reservation_id = :context_id AND vehicle_id = :vehicle_id'
        );
    } else {
        $context = $pdo->prepare(
            'SELECT session_id FROM parking_sessions
            WHERE session_id = :context_id AND vehicle_id = :vehicle_id'
        );
    }
    $context->execute([
        'context_id' => $contextId,
        'vehicle_id' => $vehicleId,
    ]);
    if ($context->fetchColumn() === false) {
        throw new DomainException('The QR context was not found for this vehicle.');
    }

    $token = bin2hex(random_bytes(32));
    $statement = $pdo->prepare(
        'INSERT INTO qr_codes (
            vehicle_id, token_type, reservation_id, session_id, token_hash,
            expires_at, is_single_use, is_used, status
        ) VALUES (
            :vehicle_id, :token_type, :reservation_id, :session_id, :token_hash,
            :expires_at, :is_single_use, :is_used, :status
        )'
    );
    $statement->execute([
        'vehicle_id' => $vehicleId,
        'token_type' => $contextType === 'reservation' ? 'Reservation' : 'Session',
        'reservation_id' => $contextType === 'reservation' ? $contextId : null,
        'session_id' => $contextType === 'session' ? $contextId : null,
        'token_hash' => hash('sha256', $token),
        'expires_at' => $expiry->format('Y-m-d H:i:s'),
        'is_single_use' => $singleUse ? 1 : 0,
        'is_used' => 0,
        'status' => 'Active',
    ]);

    return $token;
}

function qr_code_data_uri(string $token): string
{
    $autoload = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';
    if (!is_file($autoload)) {
        throw new RuntimeException('QR code dependencies are missing. Run composer install in the project folder.');
    }

    require_once $autoload;
    $options = new QROptions([
        'outputInterface' => QRMarkupSVG::class,
        'scale' => 6,
    ]);
    $dataUri = (new QRCode($options))->render($token);
    if (!is_string($dataUri) || !str_starts_with($dataUri, 'data:image/svg+xml;base64,')) {
        throw new RuntimeException('The QR code image could not be generated.');
    }

    return $dataUri;
}
