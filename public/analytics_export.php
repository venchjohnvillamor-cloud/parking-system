<?php

declare(strict_types=1);

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'bootstrap.php';
require_role('admin');
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'analytics.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'analytics_exports.php';

$range = analytics_range($_GET);
if ($range['error'] !== null) {
    http_response_code(400);
    exit(h($range['error']));
}
$format = is_string($_GET['format'] ?? null) ? $_GET['format'] : '';
if (!in_array($format, ['pdf', 'xlsx'], true)) {
    http_response_code(400);
    exit('Choose PDF or Excel as the report format.');
}

$report = analytics_report_data($pdo, $range);
$dateLabel = $range['from']->format('Y-m-d') . '-to-' . $range['to']->format('Y-m-d');
$fileBase = 'parkwise-report-' . $dateLabel;
header('Cache-Control: no-store, private');

if ($format === 'pdf') {
    $document = render_analytics_pdf($report, $range);
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $fileBase . '.pdf"');
    echo $document;
    exit;
}

$records = analytics_export_records($pdo, $range);
$document = render_analytics_excel($report, $records, $range);
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="' . $fileBase . '.xlsx"');
echo $document;
