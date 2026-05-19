<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant', 'manager', 'technician']);
require_once "../config/db.php";

function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function nf($v): string { return number_format((float)$v, 2); }
function pick(array $row, array $keys, string $default = ''): string {
    foreach ($keys as $key) {
        if (array_key_exists($key, $row) && $row[$key] !== null && $row[$key] !== '') return (string)$row[$key];
    }
    return $default;
}
function tableHasColumn(PDO $pdo, string $table, string $column): bool {
    static $cache = [];
    $key = $table . '.' . $column;
    if (isset($cache[$key])) return $cache[$key];
    try {
        $s = $pdo->prepare("SHOW COLUMNS FROM `$table` LIKE ?");
        $s->execute([$column]);
        return $cache[$key] = (bool)$s->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return $cache[$key] = false; }
}

$invoiceId = (int)($_GET["invoice_id"] ?? $_GET["id"] ?? 0);
$invoiceNoParam = trim((string)($_GET["invoice_no"] ?? $_GET["no"] ?? $_GET["tid"] ?? ""));
if ($invoiceId <= 0 && $invoiceNoParam === "") {
    header("Location: contract_invoices.php");
    exit;
}
$whereSql = $invoiceId > 0 ? "i.id = ?" : "i.invoice_no = ?";
$whereVal = $invoiceId > 0 ? $invoiceId : $invoiceNoParam;

$stmt = $pdo->prepare("
    SELECT
        i.*,
        c.customer_name,
        c.company_name,
        c.phone,
        c.alt_phone,
        c.email,
        c.address,
        c.city,
        c.region,
        c.tin_number,
        c.vrn_number,
        tech.full_name AS technician_name,
        sales.full_name AS sales_person_name,
        creator.full_name AS created_by_name
    FROM invoices i
    LEFT JOIN customers c ON c.id = i.customer_id
    LEFT JOIN users tech ON tech.id = i.technician_id
    LEFT JOIN users sales ON sales.id = i.sales_person_id
    LEFT JOIN users creator ON creator.id = i.created_by
    WHERE {$whereSql}
    LIMIT 1
");
$stmt->execute([$whereVal]);
$invoice = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$invoice) die("Invoice not found.");
$invoiceId = (int)$invoice["id"];

$itemSelect = "ii.*";
$itemJoin = "";
if (tableHasColumn($pdo, 'invoice_items', 'device_id')) {
    $itemSelect .= ", d.device_name, d.model, d.imei_no AS device_imei_no, d.serial_no AS device_serial_no, d.simcard_no AS device_simcard_no, d.plate_no AS device_plate_no";
    $itemJoin = "LEFT JOIN devices d ON d.id = ii.device_id";
}
$itemStmt = $pdo->prepare("
    SELECT $itemSelect
    FROM invoice_items ii
    $itemJoin
    WHERE ii.invoice_id = ?
    ORDER BY ii.id ASC
");
$itemStmt->execute([$invoiceId]);
$items = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

$invoiceNo = pick($invoice, ['invoice_no', 'reference'], (string)$invoiceId);
$invoiceDateRaw = pick($invoice, ['invoice_date', 'created_at'], date('Y-m-d'));
$invoiceDate = date('d/m/Y', strtotime($invoiceDateRaw));
$totalAmount = (float)pick($invoice, ['total_amount', 'subtotal'], '0');
$paidAmount = (float)pick($invoice, ['paid_amount'], '0');
$balanceAmount = (float)pick($invoice, ['balance_amount'], (string)max($totalAmount - $paidAmount, 0));
$customerName = pick($invoice, ['customer_name', 'company_name'], 'N/A');
$customerPhone = pick($invoice, ['phone', 'alt_phone'], 'N/A');
$customerAddress = trim(pick($invoice, ['address'], '') . ' ' . pick($invoice, ['city'], '') . ' ' . pick($invoice, ['region'], ''));
$vehiclePlate = '';
foreach ($items as $it) {
    $vehiclePlate = pick($it, ['plate_no', 'device_plate_no'], '');
    if ($vehiclePlate !== '') break;
}

ob_start();
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">
<title>Mkataba - <?= h($invoiceNo) ?></title>
<style>
@page { margin: 28px 38px; }
body { font-family: DejaVu Sans, Arial, sans-serif; font-size: 11.5px; color:#111; line-height:1.45; }
.header { border-bottom:3px solid #0b6b3a; padding-bottom:8px; margin-bottom:12px; }
.company { font-size:18px; font-weight:bold; color:#0b6b3a; text-align:center; }
.sub { font-size:10.5px; text-align:center; }
.title { text-align:center; font-size:15px; font-weight:bold; text-decoration:underline; margin:14px 0; }
.grid { width:100%; border-collapse:collapse; margin:8px 0 12px; }
.grid td, .grid th { border:1px solid #444; padding:6px; vertical-align:top; }
.grid th { background:#eaf5ef; text-align:left; }
.section-title { font-weight:bold; background:#eaf5ef; padding:6px; border-left:4px solid #0b6b3a; margin-top:10px; }
ol { margin-top:6px; padding-left:20px; }
.sign td { border:none; padding-top:34px; text-align:center; }
.line { border-bottom:1px solid #000; display:inline-block; min-width:170px; padding:0 4px; }
.watermark { position:fixed; top:40%; left:9%; opacity:0.045; font-size:42px; transform:rotate(-25deg); color:#0b6b3a; }
.footer { position:fixed; bottom:-10px; left:0; right:0; font-size:9px; text-align:center; color:#555; }
.printbar { text-align:right; margin-bottom:10px; }
.printbar button { background:#d9534f; color:#fff; border:0; padding:8px 14px; cursor:pointer; }
@media print { .printbar { display:none; } }
</style>
</head>
<body>
<div class="printbar"><button onclick="window.print()">Print / Save PDF</button></div>
<div class="watermark">LESOTECH COMPANY LIMITED</div>
<div class="footer">Generated by Lesotech ERP | Contract Ref: <?= h($invoiceNo) ?></div>

<div class="header">
    <div class="company">LESOTECH COMPANY LIMITED</div>
    <div class="sub">P.O.BOX 75644, Ubungo, Dar es Salaam | 0655 109323 / 0677 061 736</div>
    <div class="sub">GPS Tracking, Fleet Management & Vehicle Security Solutions</div>
</div>

<div class="title">MKATABA WA MAUZIANO NA UFUNGAJI WA KIFAA CHA GPS</div>

<p>
Mkataba huu umefanyika kati ya <strong>Lesotech Company Limited</strong> na mteja aliyeainishwa hapa chini kwa ajili ya
mauziano, ufungaji na matumizi ya kifaa/vifaa vya GPS kulingana na invoice husika.
</p>

<div class="section-title">A. TAARIFA ZA MTEJA NA INVOICE</div>
<table class="grid">
    <tr><th>Jina la Mteja</th><td><?= h($customerName) ?></td><th>Simu</th><td><?= h($customerPhone) ?></td></tr>
    <tr><th>Email</th><td><?= h($invoice['email'] ?? 'N/A') ?></td><th>Anuani</th><td><?= h($customerAddress ?: 'N/A') ?></td></tr>
    <tr><th>TIN</th><td><?= h($invoice['tin_number'] ?? '-') ?></td><th>VRN</th><td><?= h($invoice['vrn_number'] ?? '-') ?></td></tr>
    <tr><th>Invoice No</th><td><?= h($invoiceNo) ?></td><th>Tarehe</th><td><?= h($invoiceDate) ?></td></tr>
    <tr><th>Fundi</th><td><?= h($invoice['technician_name'] ?? '-') ?></td><th>Sales Person</th><td><?= h($invoice['sales_person_name'] ?? '-') ?></td></tr>
</table>

<div class="section-title">B. VIFAA / GARI / HUDUMA ZILIZOPO KWENYE INVOICE</div>
<table class="grid">
    <thead>
    <tr>
        <th>#</th><th>Maelezo</th><th>Plate No</th><th>SIM Card</th><th>IMEI / Serial</th><th>Qty</th><th>Bei</th><th>Jumla</th>
    </tr>
    </thead>
    <tbody>
    <?php if ($items): foreach ($items as $k => $item): ?>
        <?php
            $desc = pick($item, ['description', 'device_name'], '-');
            $plate = pick($item, ['plate_no', 'device_plate_no'], '-');
            $sim = pick($item, ['simcard_no', 'device_simcard_no'], '-');
            $imei = pick($item, ['imei_no', 'device_imei_no', 'serial_no', 'device_serial_no'], '-');
            $qty = pick($item, ['qty'], '1');
            $price = (float)pick($item, ['unit_price'], '0');
            $line = (float)pick($item, ['line_total'], (string)($price * (float)$qty));
        ?>
        <tr>
            <td><?= $k + 1 ?></td><td><?= h($desc) ?></td><td><?= h($plate) ?></td><td><?= h($sim) ?></td>
            <td><?= h($imei) ?></td><td><?= h($qty) ?></td><td><?= nf($price) ?></td><td><?= nf($line) ?></td>
        </tr>
    <?php endforeach; else: ?>
        <tr><td colspan="8" style="text-align:center;">Hakuna items zilizopatikana kwenye invoice hii.</td></tr>
    <?php endif; ?>
    </tbody>
</table>

<div class="section-title">C. MUHTASARI WA MALIPO</div>
<table class="grid">
    <tr><th>Jumla ya Invoice</th><th>Kiasi Kilicholipwa</th><th>Balance</th><th>Payment Status</th><th>Invoice Status</th></tr>
    <tr>
        <td><?= nf($totalAmount) ?></td><td><?= nf($paidAmount) ?></td><td><?= nf($balanceAmount) ?></td>
        <td><?= h($invoice['payment_status'] ?? 'N/A') ?></td><td><?= h($invoice['invoice_status'] ?? 'N/A') ?></td>
    </tr>
</table>

<div class="section-title">D. MASHARTI YA MKATABA</div>
<ol>
    <li>Mteja anakubali kununua na kufungiwa kifaa/vifaa vya GPS vilivyoainishwa kwenye invoice hii.</li>
    <li>Mteja atahakikisha gari/kifaa kinapatikana kwa ajili ya ufungaji na kutoa taarifa sahihi za gari, namba ya simu na mawasiliano.</li>
    <li>Lesotech itatoa huduma ya ufungaji na msaada wa kiufundi kulingana na sera za kampuni.</li>
    <li>Mteja hataruhusiwa kuharibu, kuhamisha au kutoa kifaa bila taarifa kwa Lesotech; kufanya hivyo kunaweza kuathiri warranty na huduma.</li>
    <li>Malipo na salio yatatekelezwa kulingana na invoice husika. Huduma za subscription/renewal zitafuata makubaliano na sera za kampuni.</li>
</ol>

<table class="grid sign">
    <tr>
        <td><span class="line"></span><br>Saini ya Mteja<br>Tarehe: __________________</td>
        <td><span class="line"></span><br>Kwa Niaba ya Lesotech<br>Tarehe: __________________</td>
    </tr>
</table>
</body>
</html>
<?php
$html = ob_get_clean();

$autoloadPaths = [
    __DIR__ . '/../vendor/autoload.php',
    __DIR__ . '/vendor/autoload.php',
    __DIR__ . '/../../vendor/autoload.php',
];
$autoloadFound = false;
foreach ($autoloadPaths as $path) {
    if (file_exists($path)) {
        require_once $path;
        $autoloadFound = true;
        break;
    }
}

if ($autoloadFound && class_exists('Dompdf\\Dompdf')) {
    $options = new \Dompdf\Options();
    $options->set('isRemoteEnabled', true);
    $options->set('defaultFont', 'DejaVu Sans');
    $dompdf = new \Dompdf\Dompdf($options);
    $dompdf->loadHtml($html);
    $dompdf->setPaper('A4', 'portrait');
    $dompdf->render();
    $filename = 'contract_' . preg_replace('/[^A-Za-z0-9_-]/', '_', $invoiceNo) . '.pdf';
    $dompdf->stream($filename, ['Attachment' => false]);
    exit;
}

echo $html;
exit;
