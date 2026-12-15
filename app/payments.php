<?php

declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'parking_sessions.php';

function payment_amount_to_cents(string $amount): int
{
    $amount = trim($amount);
    if (!preg_match('/\A(0|[1-9][0-9]{0,7})(?:\.([0-9]{1,2}))?\z/', $amount, $matches)) {
        throw new InvalidArgumentException('Enter an amount with up to two decimal places.');
    }

    return ((int) $matches[1] * 100)
        + (int) str_pad($matches[2] ?? '', 2, '0', STR_PAD_RIGHT);
}

function payment_change_cents(int $feeCents, int $receivedCents, string $method): int
{
    if ($feeCents < 0 || $receivedCents < 0) {
        throw new InvalidArgumentException('Payment amounts cannot be negative.');
    }
    if ($receivedCents < $feeCents) {
        throw new DomainException('The amount received does not cover the parking fee.');
    }
    if ($method !== 'Cash' && $receivedCents !== $feeCents) {
        throw new DomainException('For non-cash payments, enter the exact parking fee.');
    }

    return $receivedCents - $feeCents;
}

function payment_operation_failure(PDO $pdo, int $attendantId, string $message): array
{
    record_activity($pdo, $attendantId, 'parking_payment_checkout_rejected');

    return ['ok' => false, 'message' => $message];
}

function complete_session_checkout(
    PDO $pdo,
    string $rawToken,
    int $attendantId,
    string $paymentMethod,
    string $amountReceived
): array {
    if ($attendantId < 1) {
        throw new InvalidArgumentException('A valid attendant account is required to record payment.');
    }

    $token = strtolower(trim($rawToken));
    if (preg_match('/\A[a-f0-9]{64}\z/', $token) !== 1) {
        return payment_operation_failure($pdo, $attendantId, 'Scan a valid active session QR code.');
    }

    try {
        if (!in_array($paymentMethod, ['Cash', 'GCash', 'Card', 'Other'], true)) {
            throw new DomainException('Choose an accepted payment method.');
        }
        $receivedCents = payment_amount_to_cents($amountReceived);

        $pdo->beginTransaction();
        $probe = $pdo->prepare(
            'SELECT qr_id, vehicle_id, token_type, session_id
            FROM qr_codes
            WHERE token_hash = :token_hash'
        );
        $probe->execute(['token_hash' => hash('sha256', $token)]);
        $qrProbe = $probe->fetch();
        if (
            $qrProbe === false
            || $qrProbe['token_type'] !== 'Session'
            || $qrProbe['session_id'] === null
        ) {
            throw new DomainException('This QR code is not linked to a parking session.');
        }

        $context = $pdo->prepare(
            'SELECT slot_id
            FROM parking_sessions
            WHERE session_id = :session_id'
        );
        $context->execute(['session_id' => (int) $qrProbe['session_id']]);
        $slotId = $context->fetchColumn();
        if ($slotId === false) {
            throw new DomainException('The parking session was not found.');
        }

        $slotLock = $pdo->prepare(
            'SELECT slot_id, status
            FROM parking_slots
            WHERE slot_id = :slot_id
            FOR UPDATE'
        );
        $slotLock->execute(['slot_id' => (int) $slotId]);
        $slot = $slotLock->fetch();
        if ($slot === false) {
            throw new DomainException('The parking slot was not found.');
        }

        $sessionLock = $pdo->prepare(
            'SELECT session_id, vehicle_id, slot_id, reservation_id, entry_time, exit_time, status
            FROM parking_sessions
            WHERE session_id = :session_id
            FOR UPDATE'
        );
        $sessionLock->execute(['session_id' => (int) $qrProbe['session_id']]);
        $session = $sessionLock->fetch();
        if (
            $session === false
            || (int) $session['vehicle_id'] !== (int) $qrProbe['vehicle_id']
            || (int) $session['slot_id'] !== (int) $slotId
            || $session['status'] !== 'Active'
            || $session['exit_time'] !== null
            || $slot['status'] !== 'Occupied'
        ) {
            throw new DomainException('This vehicle is not currently parked in an occupied slot.');
        }

        $qr = lock_qr_by_id($pdo, (int) $qrProbe['qr_id']);
        verify_qr_token_matches_row($token, $qr);
        if (
            $qr['token_type'] !== 'Session'
            || (int) $qr['vehicle_id'] !== (int) $session['vehicle_id']
            || (int) $qr['session_id'] !== (int) $session['session_id']
        ) {
            throw new DomainException('The session QR code does not match this parking session.');
        }

        $vehicleQuery = $pdo->prepare(
            'SELECT vehicle_type
            FROM vehicles
            WHERE vehicle_id = :vehicle_id'
        );
        $vehicleQuery->execute(['vehicle_id' => (int) $session['vehicle_id']]);
        $vehicleType = $vehicleQuery->fetchColumn();
        if ($vehicleType === false) {
            throw new DomainException('The vehicle for this session was not found.');
        }

        $rateQuery = $pdo->prepare(
            'SELECT hourly_rate
            FROM parking_rates
            WHERE vehicle_type = :vehicle_type AND is_active = 1
            LIMIT 1
            FOR UPDATE'
        );
        $rateQuery->execute(['vehicle_type' => (string) $vehicleType]);
        $hourlyRate = $rateQuery->fetchColumn();
        if ($hourlyRate === false) {
            throw new DomainException('No active hourly rate is configured for this vehicle type.');
        }

        $paidPaymentQuery = $pdo->prepare(
            "SELECT payment_id
            FROM payments
            WHERE session_id = :session_id AND payment_status = 'Paid'
            LIMIT 1
            FOR UPDATE"
        );
        $paidPaymentQuery->execute(['session_id' => (int) $session['session_id']]);
        if ($paidPaymentQuery->fetchColumn() !== false) {
            throw new DomainException('A paid transaction already exists for this session. Check payment history before retrying.');
        }

        $nowQuery = $pdo->prepare('SELECT CURRENT_TIMESTAMP');
        $nowQuery->execute();
        $exitTime = (new DateTimeImmutable((string) $nowQuery->fetchColumn()))
            ->format('Y-m-d H:i:s');
        $hourlyRate = (string) $hourlyRate;
        $feeCents = calculate_parking_fee(
            (string) $session['entry_time'],
            $exitTime,
            (string) $vehicleType,
            [(string) $vehicleType => $hourlyRate]
        );
        if ($feeCents > 9999999999) {
            throw new DomainException('The calculated fee exceeds the supported payment amount.');
        }
        $changeCents = payment_change_cents($feeCents, $receivedCents, $paymentMethod);

        $insertPayment = $pdo->prepare(
            "INSERT INTO payments (
                session_id, amount, amount_received, hourly_rate, attendant_id,
                payment_method, payment_status
            ) VALUES (
                :session_id, :amount, :amount_received, :hourly_rate, :attendant_id,
                :payment_method, 'Paid'
            )"
        );
        $insertPayment->execute([
            'session_id' => (int) $session['session_id'],
            'amount' => parking_cents_to_decimal($feeCents),
            'amount_received' => parking_cents_to_decimal($receivedCents),
            'hourly_rate' => $hourlyRate,
            'attendant_id' => $attendantId,
            'payment_method' => $paymentMethod,
        ]);
        $paymentId = (int) $pdo->lastInsertId();

        $completeSession = $pdo->prepare(
            "UPDATE parking_sessions
            SET exit_time = :exit_time, total_fee = :total_fee, status = 'Completed'
            WHERE session_id = :session_id AND status = 'Active' AND exit_time IS NULL"
        );
        $completeSession->execute([
            'exit_time' => $exitTime,
            'total_fee' => parking_cents_to_decimal($feeCents),
            'session_id' => (int) $session['session_id'],
        ]);
        if ($completeSession->rowCount() !== 1) {
            throw new DomainException('The parking session could not be checked out.');
        }

        if ($session['reservation_id'] !== null) {
            $completeReservation = $pdo->prepare(
                "UPDATE reservations
                SET status = 'Completed'
                WHERE reservation_id = :reservation_id AND status = 'Checked-in'"
            );
            $completeReservation->execute([
                'reservation_id' => (int) $session['reservation_id'],
            ]);
            if ($completeReservation->rowCount() !== 1) {
                throw new DomainException('The linked reservation could not be completed.');
            }
        }

        $releaseSlot = $pdo->prepare(
            "UPDATE parking_slots
            SET status = 'Available'
            WHERE slot_id = :slot_id AND status = 'Occupied'"
        );
        $releaseSlot->execute(['slot_id' => (int) $session['slot_id']]);
        if ($releaseSlot->rowCount() !== 1) {
            throw new DomainException('The parking slot could not be released.');
        }

        mark_qr_token_used($pdo, (int) $qr['qr_id']);
        $revokeOtherSessionQrs = $pdo->prepare(
            "UPDATE qr_codes
            SET status = 'Revoked'
            WHERE session_id = :session_id
                AND token_type = 'Session'
                AND status = 'Active'"
        );
        $revokeOtherSessionQrs->execute(['session_id' => (int) $session['session_id']]);
        record_activity($pdo, $attendantId, 'parking_payment_checkout_completed');
        $pdo->commit();

        return [
            'ok' => true,
            'message' => 'Payment recorded and the vehicle has checked out.',
            'session_id' => (int) $session['session_id'],
            'payment_id' => $paymentId,
            'fee_cents' => $feeCents,
            'amount_received_cents' => $receivedCents,
            'change_cents' => $changeCents,
            'payment_method' => $paymentMethod,
            'exit_time' => $exitTime,
        ];
    } catch (DomainException | InvalidArgumentException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        return payment_operation_failure($pdo, $attendantId, $exception->getMessage());
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($exception->getCode() === '23000') {
            return payment_operation_failure(
                $pdo,
                $attendantId,
                'The payment could not be recorded because the session state changed. Rescan the active session QR.'
            );
        }
        throw $exception;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function payment_receipt_number(array $payment): string
{
    $paymentId = (int) ($payment['payment_id'] ?? 0);
    $createdAt = new DateTimeImmutable((string) ($payment['created_at'] ?? ''));
    if ($paymentId < 1) {
        throw new InvalidArgumentException('A receipt requires a valid payment ID.');
    }

    return 'PW-' . $createdAt->format('Ymd') . '-' . str_pad((string) $paymentId, 8, '0', STR_PAD_LEFT);
}

function find_payment_receipt(PDO $pdo, int $paymentId, ?int $customerId = null): ?array
{
    if ($paymentId < 1 || ($customerId !== null && $customerId < 1)) {
        return null;
    }

    $customerCondition = $customerId === null
        ? ''
        : ' AND v.user_id = :customer_id AND p.is_test_data = 0 AND ps.is_test_data = 0';
    $statement = $pdo->prepare(
        "SELECT p.payment_id, p.amount, p.amount_received, p.hourly_rate,
            p.payment_method, p.payment_status, p.created_at,
            ps.entry_time, ps.exit_time, ps.total_fee, ps.status AS session_status,
            v.plate_number, v.vehicle_type,
            s.slot_number, l.location_name, l.address,
            a.name AS attendant_name
        FROM payments AS p
        INNER JOIN parking_sessions AS ps ON ps.session_id = p.session_id
        INNER JOIN vehicles AS v ON v.vehicle_id = ps.vehicle_id
        INNER JOIN parking_slots AS s ON s.slot_id = ps.slot_id
        INNER JOIN parking_locations AS l ON l.location_id = s.location_id
        LEFT JOIN users AS a ON a.user_id = p.attendant_id
        WHERE p.payment_id = :payment_id
            AND p.payment_status = 'Paid'
            AND ps.status = 'Completed'
            AND ps.exit_time IS NOT NULL{$customerCondition}"
    );
    $parameters = ['payment_id' => $paymentId];
    if ($customerId !== null) {
        $parameters['customer_id'] = $customerId;
    }
    $statement->execute($parameters);
    $payment = $statement->fetch();

    return $payment === false ? null : $payment;
}

function render_payment_receipt_pdf(array $payment): string
{
    $autoload = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';
    if (!is_file($autoload)) {
        throw new RuntimeException('Receipt dependencies are missing. Run composer install in the project folder.');
    }
    require_once $autoload;
    if (!class_exists(TCPDF::class)) {
        throw new RuntimeException('TCPDF is not installed. Run composer install in the project folder.');
    }

    $entry = new DateTimeImmutable((string) $payment['entry_time']);
    $exit = new DateTimeImmutable((string) $payment['exit_time']);
    $durationSeconds = max(0, $exit->getTimestamp() - $entry->getTimestamp());
    $durationHours = intdiv($durationSeconds, 3600);
    $durationMinutes = intdiv($durationSeconds % 3600, 60);
    $billableHours = intdiv($durationSeconds + 3599, 3600);
    $receiptNumber = payment_receipt_number($payment);
    $hourlyRate = $payment['hourly_rate'] === null
        ? 'Not recorded for this legacy payment'
        : 'PHP ' . number_format((float) $payment['hourly_rate'], 2) . ' / hour';
    $amountDue = 'PHP ' . number_format((float) $payment['amount'], 2);
    $amountReceived = 'PHP ' . number_format((float) $payment['amount_received'], 2);
    $change = (float) $payment['amount_received'] - (float) $payment['amount'];
    $changeText = 'PHP ' . number_format(max(0, $change), 2);

    $rows = [
        ['Location', h((string) $payment['location_name'])],
        ['Address', h((string) $payment['address'])],
        ['Plate number', h((string) $payment['plate_number'])],
        ['Entry time', h((string) $payment['entry_time'])],
        ['Exit time', h((string) $payment['exit_time'])],
        ['Duration', $durationHours . 'h ' . str_pad((string) $durationMinutes, 2, '0', STR_PAD_LEFT)
            . 'm (' . $billableHours . ' billable hour' . ($billableHours === 1 ? '' : 's') . ')'],
        ['Rate', h($hourlyRate)],
        ['Total', h($amountDue)],
        ['Amount received', h($amountReceived)],
        ['Change', h($changeText)],
        ['Payment method', h((string) $payment['payment_method'])],
        ['Attendant', h((string) ($payment['attendant_name'] ?? '—'))],
    ];
    $html = '<h1 style="text-align:center;">ParkEase</h1>'
        . '<p style="text-align:center;">Parking payment receipt</p>'
        . '<p><strong>Receipt:</strong> ' . h($receiptNumber) . '<br>'
        . '<strong>Paid at:</strong> ' . h((string) $payment['created_at']) . '</p>'
        . '<table cellpadding="4" cellspacing="0" border="0">';
    foreach ($rows as [$label, $value]) {
        $html .= '<tr><td width="34%"><strong>' . h($label) . '</strong></td><td width="66%">' . $value . '</td></tr>';
    }
    $html .= '</table><p style="text-align:center;">Thank you for parking with ParkEase.</p>';

    $pdf = new TCPDF('P', 'mm', [80, 230], true, 'UTF-8', false);
    $pdf->SetCreator('ParkEase');
    $pdf->SetAuthor('ParkEase');
    $pdf->SetTitle('Receipt ' . $receiptNumber);
    $pdf->SetSubject('Parking payment receipt');
    $pdf->SetPrintHeader(false);
    $pdf->SetPrintFooter(false);
    $pdf->SetMargins(6, 8, 6);
    $pdf->SetAutoPageBreak(true, 8);
    $pdf->AddPage();
    $pdf->SetFont('helvetica', '', 9);
    $pdf->writeHTML($html, true, false, true, false, '');
    $document = $pdf->Output('', 'S');
    if (!is_string($document) || !str_starts_with($document, '%PDF-')) {
        throw new RuntimeException('The PDF receipt could not be generated.');
    }

    return $document;
}
