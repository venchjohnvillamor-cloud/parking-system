<?php

declare(strict_types=1);

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

function analytics_load_export_dependencies(): void
{
    $autoload = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';
    if (!is_file($autoload)) {
        throw new RuntimeException('Report dependencies are missing. Run composer install in the project folder.');
    }

    require_once $autoload;
}

function render_analytics_pdf(array $report, array $range): string
{
    analytics_load_export_dependencies();
    if (!class_exists(TCPDF::class)) {
        throw new RuntimeException('TCPDF is not installed. Run composer install in the project folder.');
    }

    $dateLabel = $range['from']->format('Y-m-d') . ' to ' . $range['to']->format('Y-m-d');
    $escape = static fn(mixed $value): string => htmlspecialchars(
        (string) $value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
    $html = '<h1>ParkEase Analytics Report</h1>'
        . '<p>Period: ' . $escape($dateLabel) . '<br>'
        . 'Test data: ' . (!empty($range['include_test_data']) ? 'Included' : 'Excluded') . '</p>'
        . '<h2>Summary</h2><table border="1" cellpadding="5">'
        . '<tr><th>Paid revenue</th><td>PHP ' . number_format((float) $report['paid_revenue'], 2) . '</td></tr>'
        . '<tr><th>Completed payments</th><td>' . number_format((int) $report['paid_transactions']) . '</td></tr>'
        . '<tr><th>Sessions by entry date</th><td>' . number_format((int) $report['sessions_count']) . '</td></tr>'
        . '<tr><th>Average completed duration</th><td>'
        . ($report['average_duration_minutes'] === null
            ? '—'
            : intdiv((int) $report['average_duration_minutes'], 60) . 'h '
                . ((int) $report['average_duration_minutes'] % 60) . 'm')
        . '</td></tr>'
        . '<tr><th>Current occupancy</th><td>' . number_format((float) $report['occupancy_now'], 1) . '% ('
        . (int) $report['occupied_now'] . ' / ' . (int) $report['usable_slots'] . ' usable slots)</td></tr>'
        . '</table><h2>Daily paid revenue</h2><table border="1" cellpadding="4">'
        . '<tr><th>Date</th><th>Revenue (PHP)</th></tr>';
    foreach ($report['daily_revenue']['labels'] as $index => $label) {
        $html .= '<tr><td>' . $escape($label) . '</td><td>'
            . number_format((float) $report['daily_revenue']['values'][$index], 2) . '</td></tr>';
    }
    $html .= '</table><h2>Monthly paid revenue</h2><table border="1" cellpadding="4">'
        . '<tr><th>Month</th><th>Revenue (PHP)</th></tr>';
    foreach ($report['monthly_revenue']['labels'] as $index => $label) {
        $html .= '<tr><td>' . $escape($label) . '</td><td>'
            . number_format((float) $report['monthly_revenue']['values'][$index], 2) . '</td></tr>';
    }
    $html .= '</table><h2>Daily occupancy</h2><table border="1" cellpadding="4">'
        . '<tr><th>Date</th><th>Occupied slots</th><th>Occupancy</th></tr>';
    foreach ($report['daily_occupancy'] as $day) {
        $html .= '<tr><td>' . $escape($day['date']) . '</td><td>'
            . (int) $day['occupied'] . '</td><td>'
            . number_format((float) $day['rate'], 1) . '%</td></tr>';
    }
    $html .= '</table><h2>Vehicle type statistics</h2><table border="1" cellpadding="4">'
        . '<tr><th>Vehicle type</th><th>Sessions</th></tr>';
    foreach ($report['vehicle_types'] as $vehicleType => $count) {
        $html .= '<tr><td>' . $escape($vehicleType) . '</td><td>' . (int) $count . '</td></tr>';
    }
    $html .= '</table><h2>Peak entry hours</h2><table border="1" cellpadding="4">'
        . '<tr><th>Hour</th><th>Check-ins</th></tr>';
    foreach ($report['checkins_by_hour'] as $hour => $count) {
        if ($count === 0) {
            continue;
        }
        $html .= '<tr><td>' . sprintf('%02d:00', $hour) . '</td><td>' . (int) $count . '</td></tr>';
    }
    $html .= '</table><h2>Most utilized slots</h2><table border="1" cellpadding="4">'
        . '<tr><th>Location</th><th>Slot</th><th>Utilization</th></tr>';
    foreach ($report['slot_utilization'] as $slot) {
        $html .= '<tr><td>' . $escape($slot['location_name']) . '</td><td>'
            . $escape($slot['slot_number']) . '</td><td>'
            . number_format((float) $slot['percent'], 1) . '%</td></tr>';
    }
    $html .= '</table><p>Detailed session and paid-payment records are included in the Excel export.</p>';

    $pdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8', false);
    $pdf->SetCreator('ParkEase');
    $pdf->SetAuthor('ParkEase');
    $pdf->SetTitle('ParkEase Analytics Report');
    $pdf->SetPrintHeader(false);
    $pdf->SetPrintFooter(false);
    $pdf->SetMargins(15, 15, 15);
    $pdf->SetAutoPageBreak(true, 15);
    $pdf->AddPage();
    $pdf->SetFont('helvetica', '', 9);
    $pdf->writeHTML($html, true, false, true, false, '');
    $document = $pdf->Output('', 'S');
    if (!is_string($document) || !str_starts_with($document, '%PDF-')) {
        throw new RuntimeException('The analytics PDF could not be generated.');
    }

    return $document;
}

function analytics_excel_write_rows(Worksheet $sheet, array $headers, array $rows): void
{
    foreach ($headers as $index => $header) {
        $coordinate = Coordinate::stringFromColumnIndex($index + 1) . '1';
        $sheet->setCellValueExplicit($coordinate, (string) $header, DataType::TYPE_STRING);
    }
    foreach ($rows as $rowIndex => $row) {
        foreach (array_values($row) as $columnIndex => $value) {
            $coordinate = Coordinate::stringFromColumnIndex($columnIndex + 1) . ($rowIndex + 2);
            if (is_int($value) || is_float($value)) {
                $sheet->setCellValueExplicit($coordinate, $value, DataType::TYPE_NUMERIC);
            } else {
                $sheet->setCellValueExplicit($coordinate, (string) $value, DataType::TYPE_STRING);
            }
        }
    }

    $lastColumn = Coordinate::stringFromColumnIndex(count($headers));
    $sheet->getStyle('A1:' . $lastColumn . '1')->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
    $sheet->getStyle('A1:' . $lastColumn . '1')->getFill()
        ->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('172A3A');
    $sheet->freezePane('A2');
    if ($rows !== []) {
        $sheet->setAutoFilter('A1:' . $lastColumn . (count($rows) + 1));
    }
    for ($column = 1; $column <= count($headers); $column++) {
        $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($column))->setAutoSize(true);
    }
}

function render_analytics_excel(array $report, array $records, array $range): string
{
    analytics_load_export_dependencies();
    if (!class_exists(Spreadsheet::class)) {
        throw new RuntimeException('PhpSpreadsheet is not installed. Run composer install in the project folder.');
    }

    $dateLabel = $range['from']->format('Y-m-d') . ' to ' . $range['to']->format('Y-m-d');
    $spreadsheet = new Spreadsheet();
    $summarySheet = $spreadsheet->getActiveSheet();
    $summarySheet->setTitle('Summary');
    $summaryRows = [
        ['ParkEase Analytics Report', ''],
        ['Period', $dateLabel],
        ['Seeded test data', !empty($range['include_test_data']) ? 'Included' : 'Excluded'],
        ['Paid revenue (PHP)', (float) $report['paid_revenue']],
        ['Completed payments', (int) $report['paid_transactions']],
        ['Sessions by entry date', (int) $report['sessions_count']],
        ['Average duration (minutes)', $report['average_duration_minutes'] ?? 'No completed sessions'],
        ['Current occupancy (%)', (float) $report['occupancy_now']],
        ['Occupied slots', (int) $report['occupied_now']],
        ['Usable slots (excluding Maintenance)', (int) $report['usable_slots']],
    ];
    foreach ($summaryRows as $rowIndex => $row) {
        foreach ($row as $columnIndex => $value) {
            $coordinate = Coordinate::stringFromColumnIndex($columnIndex + 1) . ($rowIndex + 1);
            if (is_int($value) || is_float($value)) {
                $summarySheet->setCellValueExplicit($coordinate, $value, DataType::TYPE_NUMERIC);
            } else {
                $summarySheet->setCellValueExplicit($coordinate, (string) $value, DataType::TYPE_STRING);
            }
        }
    }
    $summarySheet->getStyle('A1:B1')->getFont()->setBold(true)->setSize(16);
    $summarySheet->getColumnDimension('A')->setAutoSize(true);
    $summarySheet->getColumnDimension('B')->setAutoSize(true);

    $dailyRevenueRows = [];
    foreach ($report['daily_revenue']['labels'] as $index => $label) {
        $dailyRevenueRows[] = [(string) $label, (float) $report['daily_revenue']['values'][$index]];
    }
    $dailyRevenueSheet = $spreadsheet->createSheet();
    $dailyRevenueSheet->setTitle('Daily Revenue');
    analytics_excel_write_rows($dailyRevenueSheet, ['Date', 'Revenue (PHP)'], $dailyRevenueRows);

    $monthlyRevenueRows = [];
    foreach ($report['monthly_revenue']['labels'] as $index => $label) {
        $monthlyRevenueRows[] = [(string) $label, (float) $report['monthly_revenue']['values'][$index]];
    }
    $monthlyRevenueSheet = $spreadsheet->createSheet();
    $monthlyRevenueSheet->setTitle('Monthly Revenue');
    analytics_excel_write_rows($monthlyRevenueSheet, ['Month', 'Revenue (PHP)'], $monthlyRevenueRows);

    $occupancyRows = array_map(
        static fn(array $day): array => [
            (string) $day['date'],
            (int) $day['occupied'],
            (float) $day['rate'],
        ],
        $report['daily_occupancy']
    );
    $occupancySheet = $spreadsheet->createSheet();
    $occupancySheet->setTitle('Occupancy');
    analytics_excel_write_rows(
        $occupancySheet,
        ['Date', 'Occupied slots', 'Occupancy (%)'],
        $occupancyRows
    );

    $vehicleTypeRows = [];
    foreach ($report['vehicle_types'] as $vehicleType => $count) {
        $vehicleTypeRows[] = [(string) $vehicleType, (int) $count];
    }
    $vehicleTypesSheet = $spreadsheet->createSheet();
    $vehicleTypesSheet->setTitle('Vehicle Types');
    analytics_excel_write_rows($vehicleTypesSheet, ['Vehicle type', 'Sessions'], $vehicleTypeRows);

    $peakHourRows = [];
    foreach ($report['checkins_by_hour'] as $hour => $count) {
        $peakHourRows[] = [sprintf('%02d:00', $hour), (int) $count];
    }
    $peakHoursSheet = $spreadsheet->createSheet();
    $peakHoursSheet->setTitle('Peak Hours');
    analytics_excel_write_rows($peakHoursSheet, ['Hour', 'Check-ins'], $peakHourRows);

    $slotUtilizationRows = array_map(
        static fn(array $slot): array => [
            (string) $slot['location_name'],
            (string) $slot['slot_number'],
            (float) $slot['percent'],
        ],
        $report['slot_utilization']
    );
    $slotUtilizationSheet = $spreadsheet->createSheet();
    $slotUtilizationSheet->setTitle('Slot Utilization');
    analytics_excel_write_rows(
        $slotUtilizationSheet,
        ['Location', 'Slot', 'Utilization (%)'],
        $slotUtilizationRows
    );

    $sessionRows = array_map(
        static fn(array $row): array => [
            (int) $row['session_id'],
            (string) $row['plate_number'],
            (string) $row['vehicle_type'],
            (string) $row['customer_name'],
            (string) $row['location_name'],
            (string) $row['slot_number'],
            (string) $row['entry_time'],
            (string) ($row['exit_time'] ?? ''),
            (string) $row['status'],
            (float) $row['total_fee'],
            (int) $row['is_test_data'] === 1 ? 'Yes' : 'No',
        ],
        $records['sessions']
    );
    $sessionSheet = $spreadsheet->createSheet();
    $sessionSheet->setTitle('Sessions');
    analytics_excel_write_rows(
        $sessionSheet,
        ['Session ID', 'Plate', 'Vehicle type', 'Customer', 'Location', 'Slot', 'Entry time', 'Exit time', 'Status', 'Fee (PHP)', 'Test data'],
        $sessionRows
    );

    $paymentRows = array_map(
        static fn(array $row): array => [
            (int) $row['payment_id'],
            (int) $row['session_id'],
            (string) $row['plate_number'],
            (string) $row['vehicle_type'],
            (string) $row['location_name'],
            (string) $row['slot_number'],
            (string) $row['created_at'],
            (float) $row['amount'],
            (float) $row['amount_received'],
            (string) $row['payment_method'],
            (string) $row['payment_status'],
            (int) $row['is_test_data'] === 1 ? 'Yes' : 'No',
        ],
        $records['payments']
    );
    $paymentSheet = $spreadsheet->createSheet();
    $paymentSheet->setTitle('Paid Payments');
    analytics_excel_write_rows(
        $paymentSheet,
        ['Payment ID', 'Session ID', 'Plate', 'Vehicle type', 'Location', 'Slot', 'Paid at', 'Amount (PHP)', 'Received (PHP)', 'Method', 'Status', 'Test data'],
        $paymentRows
    );

    $stream = fopen('php://temp', 'w+b');
    if ($stream === false) {
        throw new RuntimeException('Unable to create the Excel report stream.');
    }
    try {
        (new Xlsx($spreadsheet))->save($stream);
        rewind($stream);
        $document = stream_get_contents($stream);
    } finally {
        fclose($stream);
        $spreadsheet->disconnectWorksheets();
    }
    if (!is_string($document) || !str_starts_with($document, 'PK')) {
        throw new RuntimeException('The analytics Excel report could not be generated.');
    }

    return $document;
}
