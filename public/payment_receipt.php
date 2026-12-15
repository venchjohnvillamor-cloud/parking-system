<?php

declare(strict_types=1);

require __DIR__ . DIRECTORY_SEPARATOR . 'app_bootstrap.php';
$user = require_authenticated_user();
require_once APP_ROOT . DIRECTORY_SEPARATOR . 'payments.php';

$paymentId = filter_var($_GET['payment_id'] ?? null, FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1],
]);
if ($paymentId === false) {
    http_response_code(404);
    exit('Receipt not found.');
}

$customerId = $user['role'] === 'customer' ? (int) $user['user_id'] : null;
$payment = find_payment_receipt($pdo, (int) $paymentId, $customerId);
if ($payment === null) {
    http_response_code(404);
    exit('Receipt not found.');
}

header('Cache-Control: no-store, private');
$document = render_payment_receipt_pdf($payment);
$receiptNumber = payment_receipt_number($payment);
header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="ParkEase-' . $receiptNumber . '.pdf"');
header('Content-Length: ' . strlen($document));
echo $document;
exit;
