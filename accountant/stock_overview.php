<?php
require_once "../includes/auth.php";
requireRole(['accountant', 'admin', 'manager']);
require_once "../config/db.php";

$pageTitle = "Stock Overview";

function h($v) {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

function tableHasColumn(PDO $pdo, string $table, string $column): bool {
    try {
        $stmt = $pdo->prepare("SHOW COLUMNS FROM `$table` LIKE ?");
        $stmt->execute([$column]);
        return (bool)$stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return false;
    }
}

function tableExists(PDO $pdo, string $table): bool {
    try {
        $stmt = $pdo->prepare("SHOW TABLES LIKE ?");
        $stmt->execute([$table]);
        return (bool)$stmt->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

function firstExistingColumn(PDO $pdo, string $table, array $cols): string {
    foreach ($cols as $col) {
        if (tableHasColumn($pdo, $table, $col)) {
            return $col;
        }
    }
    return '';
}

function buildDeviceMatchSql(array $deviceIdentifierColumns, array $invoiceDeviceColumns, string $deviceAlias = 'd', string $itemAlias = 'ii'): string {
    $parts = [];

    if (in_array('device_id', $invoiceDeviceColumns, true)) {
        $parts[] = "{$itemAlias}.device_id = {$deviceAlias}.id";
    }

    foreach ($deviceIdentifierColumns as $dCol) {
        foreach ($invoiceDeviceColumns as $iiCol) {
            if ($iiCol === 'device_id') continue;

            $parts[] = "
                (
                    {$itemAlias}.`$iiCol` IS NOT NULL
                    AND TRIM({$itemAlias}.`$iiCol`) <> ''
                    AND {$deviceAlias}.`$dCol` IS NOT NULL
                    AND TRIM({$deviceAlias}.`$dCol`) <> ''
                    AND TRIM({$itemAlias}.`$iiCol`) = TRIM({$deviceAlias}.`$dCol`)
                )
            ";
        }
    }

    return !empty($parts) ? '(' . implode(' OR ', $parts) . ')' : '(0)';
}

$hasDevices      = tableExists($pdo, 'devices');
$hasUsers        = tableExists($pdo, 'users');
$hasInvoices     = tableExists($pdo, 'invoices');
$hasInvoiceItems = tableExists($pdo, 'invoice_items');

$deviceIdentifierColumns = [];
if ($hasDevices) {
    foreach (['imei_no', 'imei', 'device_imei', 'serial_number', 'serial_no'] as $col) {
        if (tableHasColumn($pdo, 'devices', $col)) {
            $deviceIdentifierColumns[] = $col;
        }
    }
}

$invoiceDeviceColumns = [];
if ($hasInvoiceItems) {
    foreach (['device_id', 'imei_no', 'imei', 'device_imei', 'serial_number', 'serial_no'] as $col) {
        if (tableHasColumn($pdo, 'invoice_items', $col)) {
            $invoiceDeviceColumns[] = $col;
        }
    }
}

$invoiceImeiCol = $hasInvoiceItems
    ? firstExistingColumn($pdo, 'invoice_items', ['imei_no', 'imei', 'device_imei', 'serial_number', 'serial_no'])
    : '';

$canMatchDevices = $hasDevices && $hasInvoices && $hasInvoiceItems && !empty($invoiceDeviceColumns) && (
    in_array('device_id', $invoiceDeviceColumns, true) || !empty($deviceIdentifierColumns)
);

$deviceMatchSql = $canMatchDevices
    ? buildDeviceMatchSql($deviceIdentifierColumns, $invoiceDeviceColumns, 'd', 'ii')
    : '(0)';

$invoiceStatusCol = ($hasInvoices && tableHasColumn($pdo, 'invoices', 'invoice_status'))
    ? 'invoice_status'
    : (($hasInvoices && tableHasColumn($pdo, 'invoices', 'status')) ? 'status' : '');

$invoicePaymentCol = ($hasInvoices && tableHasColumn($pdo, 'invoices', 'payment_status'))
    ? 'payment_status'
    : '';

$validInvoiceSql = "1=1";

if ($invoiceStatusCol !== '') {
    $validInvoiceSql .= "
        AND (
            i.`$invoiceStatusCol` IS NULL
            OR TRIM(i.`$invoiceStatusCol`) = ''
            OR LOWER(TRIM(i.`$invoiceStatusCol`)) NOT IN ('cancelled','canceled','rejected','void')
        )
    ";
}

$soldInvoiceSql = "1=1";

if ($invoiceStatusCol !== '') {
    $soldInvoiceSql .= " AND LOWER(TRIM(i.`$invoiceStatusCol`)) IN ('approved','paid')";
}

if ($invoicePaymentCol !== '') {
    $soldInvoiceSql .= " AND LOWER(TRIM(i.`$invoicePaymentCol`)) IN ('paid','partial')";
}

$deviceNotInValidInvoiceCondition = "
    NOT EXISTS (
        SELECT 1
        FROM invoice_items ii
        INNER JOIN invoices i ON i.id = ii.invoice_id
        WHERE $deviceMatchSql
          AND $validInvoiceSql
    )
";

$totals = [
    'all'       => 0,
    'in_store'  => 0,
    'assigned'  => 0,
    'sold'      => 0,
    'installed' => 0,
    'exchange'  => 0,
];

if ($hasDevices) {
    $totals['all'] = (int)$pdo->query("SELECT COUNT(*) FROM devices")->fetchColumn();

    if ($canMatchDevices) {
        $totals['in_store'] = (int)$pdo->query("
            SELECT COUNT(DISTINCT d.id)
            FROM devices d
            WHERE d.status = 'in_store'
              AND $deviceNotInValidInvoiceCondition
        ")->fetchColumn();

        $totals['assigned'] = (int)$pdo->query("
            SELECT COUNT(DISTINCT d.id)
            FROM devices d
            WHERE d.status = 'assigned'
              AND d.current_holder_type = 'technician'
              AND $deviceNotInValidInvoiceCondition
        ")->fetchColumn();
    } else {
        $totals['in_store'] = (int)$pdo->query("
            SELECT COUNT(*) FROM devices WHERE status = 'in_store'
        ")->fetchColumn();

        $totals['assigned'] = (int)$pdo->query("
            SELECT COUNT(*) 
            FROM devices 
            WHERE status = 'assigned' 
            AND current_holder_type = 'technician'
        ")->fetchColumn();
    }

    $totals['installed'] = (int)$pdo->query("
        SELECT COUNT(*) FROM devices WHERE status = 'installed'
    ")->fetchColumn();

    $totals['exchange'] = (int)$pdo->query("
        SELECT COUNT(*) FROM devices WHERE status = 'exchange'
    ")->fetchColumn();
}

/*
|--------------------------------------------------------------------------
| Total Device Sold
|--------------------------------------------------------------------------
| Important:
| Hapa hatu-join na devices table.
| Tunahesabu invoice_items zenye IMEI na invoice halali.
| Hii italingana na Sales Monitoring.
|--------------------------------------------------------------------------
*/
if ($hasInvoiceItems && $hasInvoices && $invoiceImeiCol !== '') {
    $totals['sold'] = (int)$pdo->query("
        SELECT COUNT(*) 
        FROM invoice_items ii
        INNER JOIN invoices i ON i.id = ii.invoice_id
        WHERE ii.`$invoiceImeiCol` IS NOT NULL
          AND TRIM(ii.`$invoiceImeiCol`) <> ''
          AND $soldInvoiceSql
    ")->fetchColumn();
} elseif ($hasDevices) {
    $totals['sold'] = (int)$pdo->query("
        SELECT COUNT(*) FROM devices WHERE status = 'sold'
    ")->fetchColumn();
}

$techRows = [];

if ($hasDevices && $hasUsers) {
    if ($canMatchDevices) {
        $techRows = $pdo->query("
            SELECT
                u.id,
                u.full_name,
                COUNT(DISTINCT d.id) AS total_devices
            FROM users u
            INNER JOIN devices d
                ON d.current_holder_type = 'technician'
               AND d.current_holder_id = u.id
               AND d.status = 'assigned'
            WHERE $deviceNotInValidInvoiceCondition
            GROUP BY u.id, u.full_name
            ORDER BY u.full_name ASC
        ")->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $techRows = $pdo->query("
            SELECT
                u.id,
                u.full_name,
                COUNT(DISTINCT d.id) AS total_devices
            FROM users u
            INNER JOIN devices d
                ON d.current_holder_type = 'technician'
               AND d.current_holder_id = u.id
               AND d.status = 'assigned'
            GROUP BY u.id, u.full_name
            ORDER BY u.full_name ASC
        ")->fetchAll(PDO::FETCH_ASSOC);
    }
}

/*
|--------------------------------------------------------------------------
| Sold Summary by Technician
|--------------------------------------------------------------------------
| Hapa pia hatu-join na devices.
| Tunatumia invoices.technician_id ili kila fundi apate sold zake halisi.
|--------------------------------------------------------------------------
*/
$soldRows = [];

if ($hasInvoiceItems && $hasInvoices && $hasUsers && $invoiceImeiCol !== '' && tableHasColumn($pdo, 'invoices', 'technician_id')) {
    $soldRows = $pdo->query("
        SELECT
            COALESCE(u.full_name, 'Unknown / Not Assigned') AS technician_name,
            COUNT(*) AS sold_devices
        FROM invoice_items ii
        INNER JOIN invoices i ON i.id = ii.invoice_id
        LEFT JOIN users u ON u.id = i.technician_id
        WHERE ii.`$invoiceImeiCol` IS NOT NULL
          AND TRIM(ii.`$invoiceImeiCol`) <> ''
          AND $soldInvoiceSql
        GROUP BY i.technician_id, technician_name
        ORDER BY sold_devices DESC, technician_name ASC
    ")->fetchAll(PDO::FETCH_ASSOC);
}

include "../includes/header.php";
include "../includes/sidebar.php";
?>

<style>
.stock-page { background: #f4f6f9; }
.stock-card {
    border-radius: 10px;
    overflow: hidden;
    box-shadow: 0 4px 12px rgba(0,0,0,.08);
}
.stock-card .inner h3 { font-weight: 700; }
.info-note { border-left: 4px solid #3c8dbc; }
.table > thead > tr > th {
    background: #f8fafc;
    font-weight: 700;
}
.label-count {
    font-size: 13px;
    padding: 6px 10px;
    display: inline-block;
}
</style>

<div class="content-wrapper stock-page">
    <section class="content-header">
        <h1>
            Stock Overview
            <small>accurate device stock summary</small>
        </h1>
    </section>

    <section class="content">

        <div class="row">
            <div class="col-lg-2 col-xs-6">
                <div class="small-box bg-aqua stock-card">
                    <div class="inner">
                        <h3><?php echo number_format($totals['all']); ?></h3>
                        <p>All Devices</p>
                    </div>
                    <div class="icon"><i class="fa fa-cubes"></i></div>
                </div>
            </div>

            <div class="col-lg-2 col-xs-6">
                <div class="small-box bg-green stock-card">
                    <div class="inner">
                        <h3><?php echo number_format($totals['in_store']); ?></h3>
                        <p>In Store</p>
                    </div>
                    <div class="icon"><i class="fa fa-archive"></i></div>
                </div>
            </div>

            <div class="col-lg-2 col-xs-6">
                <div class="small-box bg-yellow stock-card">
                    <div class="inner">
                        <h3><?php echo number_format($totals['assigned']); ?></h3>
                        <p>Assigned Remaining</p>
                    </div>
                    <div class="icon"><i class="fa fa-user"></i></div>
                </div>
            </div>

            <div class="col-lg-2 col-xs-6">
                <div class="small-box bg-red stock-card">
                    <div class="inner">
                        <h3><?php echo number_format($totals['sold']); ?></h3>
                        <p>Total Device Sold</p>
                    </div>
                    <div class="icon"><i class="fa fa-shopping-cart"></i></div>
                </div>
            </div>

            <div class="col-lg-2 col-xs-6">
                <div class="small-box bg-purple stock-card">
                    <div class="inner">
                        <h3><?php echo number_format($totals['installed']); ?></h3>
                        <p>Installed</p>
                    </div>
                    <div class="icon"><i class="fa fa-check-circle"></i></div>
                </div>
            </div>

            <div class="col-lg-2 col-xs-6">
                <div class="small-box bg-maroon stock-card">
                    <div class="inner">
                        <h3><?php echo number_format($totals['exchange']); ?></h3>
                        <p>Exchange</p>
                    </div>
                    <div class="icon"><i class="fa fa-exchange"></i></div>
                </div>
            </div>
        </div>

        <?php if (!$canMatchDevices): ?>
            <div class="alert alert-warning info-note">
                Mfumo haujapata column sahihi ya kulinganisha device kwenye <b>invoice_items</b>.
                Hakikisha <b>invoice_items</b> ina column kama <b>device_id</b>, <b>imei_no</b>, <b>imei</b> au <b>serial_no</b>.
            </div>
        <?php endif; ?>

        <div class="alert alert-info info-note">
            <b>Note:</b> Total Device Sold inahesabu invoice_items zenye IMEI na invoice halali.
            Haihitaji IMEI iwepo kwenye devices table, ili ilingane na Sales Monitoring.
        </div>

        <div class="row">
            <div class="col-md-7">
                <div class="box box-primary">
                    <div class="box-header with-border">
                        <h3 class="box-title">Technician Remaining Stock</h3>
                    </div>

                    <div class="box-body table-responsive">
                        <table class="table table-bordered table-striped">
                            <thead>
                                <tr>
                                    <th style="width:60px;">#</th>
                                    <th>Technician</th>
                                    <th style="width:180px;">Remaining Devices</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (!empty($techRows)): ?>
                                    <?php $i = 1; ?>
                                    <?php foreach ($techRows as $row): ?>
                                        <tr>
                                            <td><?php echo $i++; ?></td>
                                            <td><?php echo h($row['full_name']); ?></td>
                                            <td>
                                                <span class="label label-success label-count">
                                                    <?php echo number_format((int)$row['total_devices']); ?>
                                                </span>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="3" class="text-center text-muted">
                                            No technician stock found
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>

                    <div class="box-footer">
                        <small class="text-muted">
                            Remaining Devices = assigned devices za technician ambazo hazipo kwenye invoice halali.
                        </small>
                    </div>
                </div>
            </div>

            <div class="col-md-5">
                <div class="box box-danger">
                    <div class="box-header with-border">
                        <h3 class="box-title">Total Device Sold Summary</h3>
                    </div>

                    <div class="box-body table-responsive">
                        <table class="table table-bordered table-striped">
                            <thead>
                                <tr>
                                    <th style="width:60px;">#</th>
                                    <th>Technician</th>
                                    <th style="width:150px;">Sold Devices</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (!empty($soldRows)): ?>
                                    <?php $i = 1; ?>
                                    <?php foreach ($soldRows as $row): ?>
                                        <tr>
                                            <td><?php echo $i++; ?></td>
                                            <td><?php echo h($row['technician_name']); ?></td>
                                            <td>
                                                <span class="label label-danger label-count">
                                                    <?php echo number_format((int)$row['sold_devices']); ?>
                                                </span>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="3" class="text-center text-muted">
                                            No sold devices found
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>

                    <div class="box-footer">
                        <small class="text-muted">
                            Sold Devices grouped by invoice technician, not current device holder.
                        </small>
                    </div>
                </div>
            </div>
        </div>

    </section>
</div>

<?php include "../includes/footer.php"; ?>