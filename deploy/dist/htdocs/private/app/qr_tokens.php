<?php

declare(strict_types=1);

use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use chillerlan\QRCode\Output\QRMarkupSVG;

require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'helpers.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'configuration.php';

final class VehicleQrConfigurationException extends RuntimeException
{
}

function vehicle_qr_signing_key(): string
{
    $configPath = parkwise_config_file_path();
    if (!is_file($configPath)) {
        throw new VehicleQrConfigurationException(
            'Vehicle QR codes need a local signing secret. Copy config.example.php to config.local.php and configure security.vehicle_qr_secret.'
        );
    }

    $config = parkwise_config();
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

function derive_qr_context_token(
    string $contextType,
    int $contextId,
    int $tokenVersion,
    string $signingKey
): string {
    if (
        !in_array($contextType, ['vehicle', 'reservation', 'session'], true)
        || $contextId < 1
        || $tokenVersion < 1
        || $tokenVersion > 4294967295
        || strlen($signingKey) < 32
    ) {
        throw new InvalidArgumentException('A valid QR context, version, and 32-byte signing key are required.');
    }

    return hash_hmac(
        'sha256',
        $contextType . '|' . $contextId . '|' . $tokenVersion,
        $signingKey
    );
}

function derive_permanent_vehicle_qr_token(
    int $vehicleId,
    string $signingKey,
    int $tokenVersion = 1
): string
{
    return derive_qr_context_token('vehicle', $vehicleId, $tokenVersion, $signingKey);
}

function derive_qr_token_for_row(array $qr, ?string $signingKey = null): string
{
    $context = match ($qr['token_type'] ?? null) {
        'Vehicle' => ['vehicle', $qr['vehicle_id'] ?? null],
        'Reservation' => ['reservation', $qr['reservation_id'] ?? null],
        'Session' => ['session', $qr['session_id'] ?? null],
        default => throw new DomainException('This QR code type is not valid for token verification.'),
    };
    if (!is_numeric($context[1]) || (int) $context[1] < 1) {
        throw new DomainException('This QR code is missing its context identifier.');
    }

    return derive_qr_context_token(
        $context[0],
        (int) $context[1],
        (int) ($qr['token_version'] ?? 0),
        $signingKey ?? vehicle_qr_signing_key()
    );
}

function verify_qr_token_matches_row(string $token, array $qr, ?string $signingKey = null): void
{
    $expectedToken = derive_qr_token_for_row($qr, $signingKey);
    $expectedHash = hash('sha256', $expectedToken);
    if (
        !hash_equals($expectedToken, strtolower(trim($token)))
        || !is_string($qr['token_hash'] ?? null)
        || !hash_equals((string) $qr['token_hash'], $expectedHash)
    ) {
        throw new DomainException('This QR code is invalid or has been replaced.');
    }
}

function ensure_permanent_vehicle_qr_token(PDO $pdo, int $vehicleId, ?int $actorId = null): string
{
    if ($vehicleId < 1 || ($actorId !== null && $actorId < 1)) {
        throw new InvalidArgumentException('Vehicle and actor IDs must be positive.');
    }

    $signingKey = vehicle_qr_signing_key();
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
            "SELECT qr_id, token_version, token_hash, expires_at, is_single_use, is_used, used_at
            FROM qr_codes
            WHERE vehicle_id = :vehicle_id
                AND token_type = 'Vehicle'
                AND status = 'Active'
            LIMIT 1
            FOR UPDATE"
        );
        $existing->execute(['vehicle_id' => $vehicleId]);
        $existingCode = $existing->fetch();
        if ($existingCode !== false) {
            $version = (int) $existingCode['token_version'];
            $token = derive_permanent_vehicle_qr_token($vehicleId, $signingKey, $version);
            $tokenHash = hash('sha256', $token);
            if (
                !hash_equals((string) $existingCode['token_hash'], $tokenHash)
                || $existingCode['expires_at'] !== null
                || (int) $existingCode['is_single_use'] !== 0
                || (int) $existingCode['is_used'] !== 0
                || $existingCode['used_at'] !== null
            ) {
                $migrate = $pdo->prepare(
                    "UPDATE qr_codes
                    SET token_hash = :token_hash, expires_at = NULL,
                        is_single_use = 0, is_used = 0, used_at = NULL
                    WHERE qr_id = :qr_id AND status = 'Active'"
                );
                $migrate->execute([
                    'token_hash' => $tokenHash,
                    'qr_id' => (int) $existingCode['qr_id'],
                ]);
                if ($migrate->rowCount() !== 1) {
                    throw new DomainException('The permanent vehicle QR changed while it was being updated.');
                }
                if ($actorId !== null) {
                    record_activity($pdo, $actorId, 'vehicle_qr_reissued');
                }
            }
            if ($ownsTransaction) {
                $pdo->commit();
            }

            return $token;
        }

        $history = $pdo->prepare(
            "SELECT token_version
            FROM qr_codes
            WHERE vehicle_id = :vehicle_id AND token_type = 'Vehicle'
            ORDER BY token_version DESC, qr_id DESC
            LIMIT 1
            FOR UPDATE"
        );
        $history->execute(['vehicle_id' => $vehicleId]);
        $previousVersion = $history->fetchColumn();
        $version = $previousVersion === false ? 1 : (int) $previousVersion + 1;
        if ($version > 4294967295) {
            throw new RuntimeException('The permanent vehicle QR version limit has been reached.');
        }

        $token = derive_permanent_vehicle_qr_token($vehicleId, $signingKey, $version);
        $insert = $pdo->prepare(
            "INSERT INTO qr_codes (
                vehicle_id, token_type, reservation_id, session_id, token_hash,
                token_version, expires_at, is_single_use, is_used, status
            ) VALUES (
                :vehicle_id, 'Vehicle', NULL, NULL, :token_hash,
                :token_version, NULL, 0, 0, 'Active'
            )"
        );
        $insert->execute([
            'vehicle_id' => $vehicleId,
            'token_hash' => hash('sha256', $token),
            'token_version' => $version,
        ]);

        if ($actorId !== null) {
            record_activity($pdo, $actorId, $previousVersion === false
                ? 'vehicle_qr_generated'
                : 'vehicle_qr_reissued');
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

    $tokenType = $contextType === 'reservation' ? 'Reservation' : 'Session';
    $contextColumn = $contextType === 'reservation' ? 'reservation_id' : 'session_id';
    $contextTable = $contextType === 'reservation' ? 'reservations' : 'parking_sessions';
    $contextCheck = $pdo->prepare(
        "SELECT {$contextColumn}
        FROM {$contextTable}
        WHERE {$contextColumn} = :context_id AND vehicle_id = :vehicle_id"
    );
    $contextCheck->execute([
        'context_id' => $contextId,
        'vehicle_id' => $vehicleId,
    ]);
    if ($contextCheck->fetchColumn() === false) {
        throw new DomainException('The QR context was not found for this vehicle.');
    }

    $history = $pdo->prepare(
        "SELECT qr_id, token_version, token_hash, expires_at, is_single_use, is_used, status
        FROM qr_codes
        WHERE {$contextColumn} = :context_id AND token_type = :token_type
        ORDER BY token_version DESC, qr_id DESC
        FOR UPDATE"
    );
    $history->execute([
        'context_id' => $contextId,
        'token_type' => $tokenType,
    ]);
    $rows = $history->fetchAll();
    $maxVersion = 0;
    $activeRows = [];
    $currentToken = null;
    foreach ($rows as $row) {
        $version = (int) $row['token_version'];
        $maxVersion = max($maxVersion, $version);
        if ($row['status'] !== 'Active') {
            continue;
        }

        $activeRows[] = $row;
        $token = derive_qr_context_token($contextType, $contextId, $version, vehicle_qr_signing_key());
        $expectedHash = hash('sha256', $token);
        $rowExpiry = $row['expires_at'] === null
            ? null
            : new DateTimeImmutable((string) $row['expires_at']);
        if (
            is_string($row['token_hash'])
            && hash_equals((string) $row['token_hash'], $expectedHash)
            && (int) $row['is_used'] === 0
            && (int) $row['is_single_use'] === ($singleUse ? 1 : 0)
            && $rowExpiry !== null
            && $rowExpiry > $now
        ) {
            $currentToken = $token;
        }
    }
    if (count($activeRows) === 1 && $currentToken !== null) {
        return $currentToken;
    }

    if ($maxVersion >= 4294967295) {
        throw new RuntimeException('The temporary QR version limit has been reached.');
    }
    $revoke = $pdo->prepare(
        "UPDATE qr_codes
        SET status = 'Revoked'
        WHERE {$contextColumn} = :context_id
            AND token_type = :token_type
            AND status = 'Active'"
    );
    $revoke->execute([
        'context_id' => $contextId,
        'token_type' => $tokenType,
    ]);

    return create_temporary_qr_token_at_version(
        $pdo,
        $vehicleId,
        $contextType,
        $contextId,
        $expiry,
        $singleUse,
        $maxVersion + 1
    );
}

function create_temporary_qr_token_at_version(
    PDO $pdo,
    int $vehicleId,
    string $contextType,
    int $contextId,
    DateTimeInterface $expiresAt,
    bool $singleUse,
    int $tokenVersion
): string {
    if ($vehicleId < 1 || $contextId < 1) {
        throw new InvalidArgumentException('Vehicle and context IDs must be positive.');
    }
    if (
        !in_array($contextType, ['reservation', 'session'], true)
        || $tokenVersion < 1
        || $tokenVersion > 4294967295
    ) {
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

    $token = derive_qr_context_token(
        $contextType,
        $contextId,
        $tokenVersion,
        vehicle_qr_signing_key()
    );
    $statement = $pdo->prepare(
        'INSERT INTO qr_codes (
            vehicle_id, token_type, reservation_id, session_id, token_hash,
            token_version, expires_at, is_single_use, is_used, status
        ) VALUES (
            :vehicle_id, :token_type, :reservation_id, :session_id, :token_hash,
            :token_version, :expires_at, :is_single_use, :is_used, :status
        )'
    );
    $statement->execute([
        'vehicle_id' => $vehicleId,
        'token_type' => $contextType === 'reservation' ? 'Reservation' : 'Session',
        'reservation_id' => $contextType === 'reservation' ? $contextId : null,
        'session_id' => $contextType === 'session' ? $contextId : null,
        'token_hash' => hash('sha256', $token),
        'token_version' => $tokenVersion,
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
