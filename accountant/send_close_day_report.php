<?php
require_once __DIR__ . "/../config/db.php";

$autoload = __DIR__ . "/../vendor/autoload.php";
if (!file_exists($autoload)) {
    die("<pre>Run:
cd C:\\xampp\\htdocs\\erp
composer require dompdf/dompdf phpmailer/phpmailer</pre>");
}
require_once $autoload;

use Dompdf\Dompdf;
use Dompdf\Options;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

$fromDate = $_GET['from_date'] ?? date('Y-m-d');
$toDate   = $_GET['to_date'] ?? $fromDate;

$defaultEmails = [
    "frankdennis90@gmail.com",
    "habiutwalib@gmail.com"
];

$sendTo = $defaultEmails;

$possibleReportFiles = [
    __DIR__ . "/closeday_report.php",
    __DIR__ . "/close_day_report.php",
    __DIR__ . "/close_day.php",
    __DIR__ . "/close-day-report.php",
    __DIR__ . "/close_day_reports.php",
    __DIR__ . "/reports/closeday_report.php",
    __DIR__ . "/../closeday_report.php",
];

$reportFile = null;
foreach ($possibleReportFiles as $file) {
    if (file_exists($file)) {
        $reportFile = $file;
        break;
    }
}

if (!$reportFile) {
    die("Close Day Report file haijapatikana. File linatakiwa kuwa closeday_report.php");
}

$_GET['from_date'] = $fromDate;
$_GET['to_date']   = $toDate;

ob_start();
include $reportFile;
$fullHtml = ob_get_clean();

$fullHtml = preg_replace('/<script\b[^>]*>.*?<\/script>/is', '', $fullHtml);
$fullHtml = preg_replace('/<header\b[^>]*>.*?<\/header>/is', '', $fullHtml);
$fullHtml = preg_replace('/<aside\b[^>]*>.*?<\/aside>/is', '', $fullHtml);
$fullHtml = preg_replace('/<footer\b[^>]*>.*?<\/footer>/is', '', $fullHtml);
$fullHtml = preg_replace('/<form\b[^>]*>.*?<\/form>/is', '', $fullHtml);
$fullHtml = preg_replace('/<button\b[^>]*>.*?<\/button>/is', '', $fullHtml);
$fullHtml = preg_replace('/<div[^>]*class="[^"]*main-header[^"]*"[^>]*>.*?<\/div>/is', '', $fullHtml);
$fullHtml = preg_replace('/<div[^>]*class="[^"]*main-sidebar[^"]*"[^>]*>.*?<\/div>/is', '', $fullHtml);
$fullHtml = preg_replace('/<div[^>]*class="[^"]*main-footer[^"]*"[^>]*>.*?<\/div>/is', '', $fullHtml);
$fullHtml = preg_replace('/<div[^>]*class="[^"]*report-toolbar[^"]*"[^>]*>.*?<\/div>\s*<\/div>/is', '', $fullHtml);

if (preg_match('/<div[^>]*class="[^"]*excel-wrap[^"]*"[^>]*>(.*)<\/div>\s*<\/div>\s*<\/section>\s*<\/div>/is', $fullHtml, $m)) {
    $reportOnly = $m[1];
} elseif (preg_match('/<div[^>]*class="[^"]*excel-wrap[^"]*"[^>]*>(.*)/is', $fullHtml, $m)) {
    $reportOnly = $m[1];
} else {
    $reportOnly = $fullHtml;
}

$periodText = date('d/m/Y', strtotime($fromDate));
if ($fromDate !== $toDate) {
    $periodText .= " - " . date('d/m/Y', strtotime($toDate));
}

$pdfHtml = '
<!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">
<style>
@page { margin: 10px; }

body {
    font-family: Arial, Helvetica, sans-serif;
    font-size: 8px;
    color: #111827;
    margin: 0;
    padding: 0;
}

.main-header,
.main-sidebar,
.main-footer,
.content-header,
.report-toolbar,
.no-print,
.sidebar,
.navbar,
.user-panel,
.logo,
form,
button {
    display: none !important;
}

.excel-wrap,
.report-shell,
.content,
.content-wrapper {
    margin: 0 !important;
    padding: 0 !important;
    width: 100% !important;
    background: #fff !important;
    box-shadow: none !important;
    border: none !important;
}

.excel-table {
    width: 100%;
    border-collapse: collapse;
    table-layout: fixed;
    font-size: 7.5px;
}

.excel-table th,
.excel-table td {
    border: 1px solid #000;
    padding: 3px;
    line-height: 1.2;
    vertical-align: middle;
    word-wrap: break-word;
}

.excel-table th {
    background: #ffffff;
    color: #000;
    text-align: center;
    font-weight: bold;
}

.date-head {
    font-weight: bold;
    text-align: center;
}

.details {
    width: 210px;
    font-weight: bold;
}

.money {
    text-align: right !important;
}

.center {
    text-align: center !important;
}

.blue { background: #00b0f0 !important; }
.orange { background: #ed7d31 !important; }
.green { background: #00b050 !important; font-weight: bold; }
.lightgreen { background: #e2f0d9 !important; font-weight: bold; }
.gray { background: #e7e6e6 !important; font-weight: bold; }
.yellow { background: #ffff00 !important; }
.note-green { background: #70ad47 !important; }

.bottom-grid {
    width: 100%;
    margin-top: 0;
    display: table;
    table-layout: fixed;
}

.bottom-grid > div {
    display: table-cell;
    vertical-align: top;
}

.section-title {
    border: 1px solid #000;
    border-bottom: none;
    text-align: center;
    font-weight: bold;
    height: 20px;
    line-height: 20px;
    background: #fff;
}

.mini {
    width: 100%;
    border-collapse: collapse;
    font-size: 7.5px;
}

.mini td,
.mini th {
    border: 1px solid #000;
    padding: 3px;
}
</style>
</head>
<body>

<h2 style="margin:0 0 3px 0;color:#000;font-size:14px;">CLOSE DAY REPORT</h2>
<div style="font-size:9px;font-weight:bold;margin-bottom:6px;">Period: ' . htmlspecialchars($periodText) . '</div>

' . $reportOnly . '

</body>
</html>';

$options = new Options();
$options->set("isRemoteEnabled", true);
$options->set("isHtml5ParserEnabled", true);
$options->set("defaultFont", "Arial");

$dompdf = new Dompdf($options);
$dompdf->loadHtml($pdfHtml);
$dompdf->setPaper("A3", "landscape");
$dompdf->render();

$pdfDir = __DIR__ . "/reports";
if (!is_dir($pdfDir)) {
    mkdir($pdfDir, 0777, true);
}

$pdfName = "close_day_report_" . $fromDate . "_to_" . $toDate . ".pdf";
$pdfFile = $pdfDir . "/" . $pdfName;

file_put_contents($pdfFile, $dompdf->output());

$mail = new PHPMailer(true);

try {
    $mail->isSMTP();

    $mail->Host       = "mail.lesotech.co.tz";
    $mail->SMTPAuth   = true;
    $mail->Username   = "info@lesotech.co.tz";
    $mail->Password   = "info@lesotech";
    $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
    $mail->Port       = 465;

    $mail->setFrom("info@lesotech.co.tz", "ERP Close Day Report");

    foreach ($sendTo as $email) {
        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $mail->addAddress($email);
        }
    }

    if (count($mail->getToAddresses()) === 0) {
        throw new Exception("Hakuna email sahihi ya kutuma report.");
    }

    $mail->Subject = "Close Day Report - {$fromDate} to {$toDate}";
    $mail->Body = "Hello,\n\nAttached is the Close Day Report PDF.\n\nPeriod: {$fromDate} to {$toDate}\n\nRegards,\nERP System";

    $mail->addAttachment($pdfFile, $pdfName);
    $mail->send();

    echo "<h3 style='color:green'>Report sent successfully</h3>";
    echo "<p>Sent to:</p><ul>";
    foreach ($sendTo as $email) {
        echo "<li>" . htmlspecialchars($email) . "</li>";
    }
    echo "</ul>";
    echo "<p><a href='reports/" . htmlspecialchars($pdfName) . "' target='_blank'>Open PDF</a></p>";

} catch (Exception $e) {
    echo "<h3 style='color:red'>PDF imetengenezwa, lakini email haijatumwa</h3>";
    echo "<pre>" . htmlspecialchars($mail->ErrorInfo ?: $e->getMessage()) . "</pre>";
    echo "<p><a href='reports/" . htmlspecialchars($pdfName) . "' target='_blank'>Open PDF</a></p>";
}