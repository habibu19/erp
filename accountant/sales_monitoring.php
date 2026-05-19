<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant', 'manager']);
require_once "../config/db.php";

$pageTitle = "Sales Monitoring";

$success = $_SESSION['success'] ?? '';
$error   = $_SESSION['error'] ?? '';
unset($_SESSION['success'], $_SESSION['error']);

$date_from       = trim($_GET['date_from'] ?? '');
$date_to         = trim($_GET['date_to'] ?? '');
$business_unit   = trim($_GET['business_unit'] ?? '');
$payment_status  = trim($_GET['payment_status'] ?? '');
$technician_id   = isset($_GET['technician_id']) ? (int)$_GET['technician_id'] : 0;
$export          = trim($_GET['export'] ?? '');
$view_all        = isset($_GET['view_all']) && $_GET['view_all'] == '1';

$isFiltered = (
    $view_all ||
    $date_from !== '' ||
    $date_to !== '' ||
    $business_unit !== '' ||
    $payment_status !== '' ||
    $technician_id > 0
);

$technicians = [];
$rows = [];

function h($v) {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

function money($v) {
    return number_format((float)$v, 2);
}

function tableExists(PDO $pdo, $table) {
    try {
        $stmt = $pdo->prepare("SHOW TABLES LIKE ?");
        $stmt->execute([$table]);
        return (bool)$stmt->fetchColumn();
    } catch (Exception $e) {
        return false;
    }
}

function getTableColumns(PDO $pdo, $table) {
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM `$table`");
        return array_map(function ($r) {
            return $r['Field'];
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    } catch (Exception $e) {
        return [];
    }
}

function firstExistingColumn($columns, $possible) {
    foreach ($possible as $col) {
        if (in_array($col, $columns, true)) {
            return $col;
        }
    }
    return null;
}

function buildInvoiceItemsJoin(PDO $pdo) {
    if (!tableExists($pdo, 'invoice_items')) {
        return "LEFT JOIN (SELECT 0 AS invoice_id, 0 AS items_count, 0 AS items_value) it ON it.invoice_id = i.id";
    }

    $cols = getTableColumns($pdo, 'invoice_items');

    $invoiceCol = firstExistingColumn($cols, ['invoice_id', 'invoiceId', 'tid', 'invoice']);
    if (!$invoiceCol) {
        return "LEFT JOIN (SELECT 0 AS invoice_id, 0 AS items_count, 0 AS items_value) it ON it.invoice_id = i.id";
    }

    $imeiCol  = firstExistingColumn($cols, ['imei_no', 'imei', 'device_imei', 'serial_number', 'serial_no']);
    $qtyCol   = firstExistingColumn($cols, ['quantity', 'qty', 'item_qty', 'qnty']);
    $totalCol = firstExistingColumn($cols, ['total', 'line_total', 'subtotal', 'amount', 'total_amount', 'item_total']);
    $priceCol = firstExistingColumn($cols, ['unit_price', 'price', 'rate', 'selling_price']);

    /*
     * GPS device logic:
     * kila IMEI = device moja.
     * Hivyo device sold / total items ihesabiwe kwa COUNT ya rows zenye IMEI.
     */
    if ($imeiCol) {
        $itemsCountSql = "COUNT(CASE WHEN `$imeiCol` IS NOT NULL AND TRIM(`$imeiCol`) <> '' THEN 1 END)";
    } else {
        $itemsCountSql = $qtyCol ? "SUM(COALESCE(`$qtyCol`,0))" : "COUNT(*)";
    }

    if ($totalCol) {
        $itemsValueSql = "SUM(COALESCE(`$totalCol`,0))";
    } elseif ($qtyCol && $priceCol) {
        $itemsValueSql = "SUM(COALESCE(`$qtyCol`,0) * COALESCE(`$priceCol`,0))";
    } elseif ($priceCol) {
        $itemsValueSql = "SUM(COALESCE(`$priceCol`,0))";
    } else {
        $itemsValueSql = "0";
    }

    return "
        LEFT JOIN (
            SELECT
                `$invoiceCol` AS invoice_id,
                {$itemsCountSql} AS items_count,
                {$itemsValueSql} AS items_value
            FROM invoice_items
            GROUP BY `$invoiceCol`
        ) it ON it.invoice_id = i.id
    ";
}

try {
    $stmt = $pdo->query("
        SELECT id, full_name
        FROM users
        ORDER BY full_name ASC
    ");
    $technicians = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $error = $e->getMessage();
}

if ($isFiltered) {
    try {
        $where = " WHERE 1=1 ";
        $params = [];

        if (!$view_all) {
            if ($date_from !== '') {
                $where .= " AND i.invoice_date >= ? ";
                $params[] = $date_from;
            }

            if ($date_to !== '') {
                $where .= " AND i.invoice_date <= ? ";
                $params[] = $date_to;
            }

            if ($business_unit !== '') {
                $where .= " AND i.business_unit = ? ";
                $params[] = $business_unit;
            }

            if ($payment_status !== '') {
                $where .= " AND i.payment_status = ? ";
                $params[] = $payment_status;
            }

            if ($technician_id > 0) {
                $where .= " AND i.technician_id = ? ";
                $params[] = $technician_id;
            }
        }

        $itemsJoin = buildInvoiceItemsJoin($pdo);

        $sqlRows = "
            SELECT
                i.*,
                c.customer_name,
                tech.full_name AS technician_name,
                sp.full_name AS sales_person_name,
                ap.full_name AS approved_by_name,
                COALESCE(it.items_count, 0) AS items_count,
                COALESCE(it.items_value, 0) AS items_value
            FROM invoices i
            LEFT JOIN customers c ON c.id = i.customer_id
            LEFT JOIN users tech ON tech.id = i.technician_id
            LEFT JOIN users sp ON sp.id = i.sales_person_id
            LEFT JOIN users ap ON ap.id = i.approved_by
            {$itemsJoin}
            {$where}
            ORDER BY i.id DESC
        ";

        $stmt = $pdo->prepare($sqlRows);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    } catch (Exception $e) {
        $error = $e->getMessage();
    }
}

$totalInvoices = count($rows);
$totalItems = 0;
$totalItemsValue = 0;
$totalInvoiceAmount = 0;
$totalPaidAmount = 0;
$totalBalanceAmount = 0;

foreach ($rows as $r) {
    $totalItems += (float)($r['items_count'] ?? 0);
    $totalItemsValue += (float)($r['items_value'] ?? 0);
    $totalInvoiceAmount += (float)($r['total_amount'] ?? 0);
    $totalPaidAmount += (float)($r['paid_amount'] ?? 0);
    $totalBalanceAmount += (float)($r['balance_amount'] ?? 0);
}

if ($export === 'excel' && $isFiltered) {
    $filename = "sales_monitoring_" . date('Ymd_His') . ".xls";

    header("Content-Type: application/vnd.ms-excel; charset=utf-8");
    header("Content-Disposition: attachment; filename=\"$filename\"");
    header("Pragma: no-cache");
    header("Expires: 0");

    echo "<table border='1'>";
    echo "<tr><th colspan='17'>Sales Monitoring Report</th></tr>";
    echo "<tr>
            <th>Total Invoices</th><td>{$totalInvoices}</td>
            <th>Total Devices Sold</th><td>{$totalItems}</td>
            <th>Items Value</th><td>" . money($totalItemsValue) . "</td>
          </tr>";
    echo "<tr><td colspan='17'></td></tr>";

    echo "<tr>
        <th>ID</th>
        <th>Invoice No</th>
        <th>Customer</th>
        <th>Sales Person</th>
        <th>Technician</th>
        <th>Business Unit</th>
        <th>Invoice Date</th>
        <th>Due Date</th>
        <th>Devices Sold</th>
        <th>Items Value</th>
        <th>Total</th>
        <th>Paid</th>
        <th>Balance</th>
        <th>Payment Status</th>
        <th>Invoice Status</th>
        <th>Approved By</th>
        <th>Created At</th>
    </tr>";

    foreach ($rows as $row) {
        echo "<tr>";
        echo "<td>" . h($row['id'] ?? '') . "</td>";
        echo "<td>" . h($row['invoice_no'] ?? '') . "</td>";
        echo "<td>" . h($row['customer_name'] ?? '-') . "</td>";
        echo "<td>" . h($row['sales_person_name'] ?? '-') . "</td>";
        echo "<td>" . h($row['technician_name'] ?? '-') . "</td>";
        echo "<td>" . h($row['business_unit'] ?? '-') . "</td>";
        echo "<td>" . h($row['invoice_date'] ?? '') . "</td>";
        echo "<td>" . h($row['due_date'] ?? '-') . "</td>";
        echo "<td>" . money($row['items_count'] ?? 0) . "</td>";
        echo "<td>" . money($row['items_value'] ?? 0) . "</td>";
        echo "<td>" . money($row['total_amount'] ?? 0) . "</td>";
        echo "<td>" . money($row['paid_amount'] ?? 0) . "</td>";
        echo "<td>" . money($row['balance_amount'] ?? 0) . "</td>";
        echo "<td>" . h($row['payment_status'] ?? 'unpaid') . "</td>";
        echo "<td>" . h($row['invoice_status'] ?? 'draft') . "</td>";
        echo "<td>" . h($row['approved_by_name'] ?? '-') . "</td>";
        echo "<td>" . h($row['created_at'] ?? '-') . "</td>";
        echo "</tr>";
    }

    echo "</table>";
    exit;
}

function invoiceStatusBadge($status)
{
    $status = strtolower(trim((string)$status));

    if ($status === 'approved') return '<span class="label label-success">Approved</span>';
    if ($status === 'pending_approval') return '<span class="label label-warning">Pending Approval</span>';
    if ($status === 'draft') return '<span class="label label-default">Draft</span>';
    if ($status === 'rejected') return '<span class="label label-danger">Rejected</span>';
    if ($status === 'cancelled') return '<span class="label label-danger">Cancelled</span>';
    if ($status === 'canceled') return '<span class="label label-danger">Canceled</span>';

    return '<span class="label label-default">' . h($status) . '</span>';
}

function paymentStatusBadge($status)
{
    $status = strtolower(trim((string)$status));

    if ($status === 'paid') return '<span class="label label-success">Paid</span>';
    if ($status === 'partial') return '<span class="label label-warning">Partial</span>';
    if ($status === 'unpaid') return '<span class="label label-danger">Unpaid</span>';

    return '<span class="label label-default">' . h($status) . '</span>';
}

$currentQuery = $_GET;
$currentQuery['export'] = 'excel';
unset($currentQuery['view_all']);

$exportUrl = 'sales_monitoring.php?' . http_build_query($currentQuery);

$viewAllExportQuery = ['view_all' => 1, 'export' => 'excel'];
$viewAllExportUrl = 'sales_monitoring.php?' . http_build_query($viewAllExportQuery);

include "../includes/header.php";
include "../includes/sidebar.php";
?>

<link rel="stylesheet" href="../bower_components/datatables.net-bs/css/dataTables.bootstrap.min.css">

<div class="content-wrapper">
    <section class="content-header">
        <h1>Sales Monitoring</h1>
        <ol class="breadcrumb">
            <li><a href="index.php"><i class="fa fa-dashboard"></i> Home</a></li>
            <li class="active">Sales Monitoring</li>
        </ol>
    </section>

    <section class="content">
        <?php if ($success): ?>
            <div class="alert alert-success alert-dismissible">
                <button type="button" class="close" data-dismiss="alert">&times;</button>
                <?php echo h($success); ?>
            </div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="alert alert-danger alert-dismissible">
                <button type="button" class="close" data-dismiss="alert">&times;</button>
                <?php echo h($error); ?>
            </div>
        <?php endif; ?>

        <?php if ($isFiltered): ?>
            <div class="row">
                <div class="col-lg-4 col-xs-6">
                    <div class="small-box bg-aqua">
                        <div class="inner">
                            <h3><?php echo number_format($totalInvoices); ?></h3>
                            <p>Total Invoices</p>
                        </div>
                        <div class="icon"><i class="fa fa-file-text-o"></i></div>
                    </div>
                </div>

                <div class="col-lg-4 col-xs-6">
                    <div class="small-box bg-green">
                        <div class="inner">
                            <h3><?php echo number_format($totalItems); ?></h3>
                            <p>Total Devices Sold</p>
                        </div>
                        <div class="icon"><i class="fa fa-cubes"></i></div>
                    </div>
                </div>

                <div class="col-lg-4 col-xs-12">
                    <div class="small-box bg-teal">
                        <div class="inner">
                            <h3><?php echo money($totalItemsValue); ?></h3>
                            <p>Items Value</p>
                        </div>
                        <div class="icon"><i class="fa fa-money"></i></div>
                    </div>
                </div>
            </div>
        <?php endif; ?>

        <div class="box box-primary">
            <div class="box-header with-border">
                <h3 class="box-title">Filters</h3>
            </div>

            <form method="get" action="sales_monitoring.php">
                <div class="box-body">
                    <div class="row">
                        <div class="col-md-3">
                            <div class="form-group">
                                <label>Date From</label>
                                <input type="date" name="date_from" class="form-control" value="<?php echo h($date_from); ?>">
                            </div>
                        </div>

                        <div class="col-md-3">
                            <div class="form-group">
                                <label>Date To</label>
                                <input type="date" name="date_to" class="form-control" value="<?php echo h($date_to); ?>">
                            </div>
                        </div>

                        <div class="col-md-2">
                            <div class="form-group">
                                <label>Business Unit</label>
                                <select name="business_unit" class="form-control">
                                    <option value="">All</option>
                                    <option value="Lesotech" <?php echo $business_unit === 'Lesotech' ? 'selected' : ''; ?>>Lesotech</option>
                                    <option value="Personal" <?php echo $business_unit === 'Personal' ? 'selected' : ''; ?>>Personal</option>
                                </select>
                            </div>
                        </div>

                        <div class="col-md-2">
                            <div class="form-group">
                                <label>Payment Status</label>
                                <select name="payment_status" class="form-control">
                                    <option value="">All</option>
                                    <option value="unpaid" <?php echo $payment_status === 'unpaid' ? 'selected' : ''; ?>>Unpaid</option>
                                    <option value="partial" <?php echo $payment_status === 'partial' ? 'selected' : ''; ?>>Partial</option>
                                    <option value="paid" <?php echo $payment_status === 'paid' ? 'selected' : ''; ?>>Paid</option>
                                </select>
                            </div>
                        </div>

                        <div class="col-md-2">
                            <div class="form-group">
                                <label>Technician</label>
                                <select name="technician_id" class="form-control">
                                    <option value="">All</option>
                                    <?php foreach ($technicians as $t): ?>
                                        <option value="<?php echo (int)$t['id']; ?>" <?php echo $technician_id === (int)$t['id'] ? 'selected' : ''; ?>>
                                            <?php echo h($t['full_name']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="col-md-12">
                            <button type="submit" class="btn btn-primary">
                                <i class="fa fa-search"></i> Filter
                            </button>

                            <a href="sales_monitoring.php?view_all=1" class="btn btn-default">
                                <i class="fa fa-list"></i> View All
                            </a>

                            <?php if ($isFiltered): ?>
                                <?php if ($view_all): ?>
                                    <a href="<?php echo h($viewAllExportUrl); ?>" class="btn btn-success">
                                        <i class="fa fa-file-excel-o"></i> Export Excel
                                    </a>
                                <?php else: ?>
                                    <a href="<?php echo h($exportUrl); ?>" class="btn btn-success">
                                        <i class="fa fa-file-excel-o"></i> Export Excel
                                    </a>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </form>
        </div>

        <?php if ($isFiltered): ?>
            <div class="box box-success">
                <div class="box-header with-border">
                    <h3 class="box-title">
                        Invoices
                        <?php if ($view_all): ?>
                            <small>View All</small>
                        <?php endif; ?>
                    </h3>
                </div>

                <div class="box-body">
                    <table id="salesMonitoringTable" class="table table-bordered table-striped">
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>Invoice No</th>
                                <th>Customer</th>
                                <th>Sales Person</th>
                                <th>Technician</th>
                                <th>Business Unit</th>
                                <th>Invoice Date</th>
                                <th>Due Date</th>
                                <th>Devices Sold</th>
                                <th>Items Value</th>
                                <th>Total</th>
                                <th>Paid</th>
                                <th>Balance</th>
                                <th>Payment</th>
                                <th>Status</th>
                                <th>Approved By</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($rows as $row): ?>
                                <tr>
                                    <td><?php echo (int)$row['id']; ?></td>
                                    <td><?php echo h($row['invoice_no'] ?? ''); ?></td>
                                    <td><?php echo h($row['customer_name'] ?? '-'); ?></td>
                                    <td><?php echo h($row['sales_person_name'] ?? '-'); ?></td>
                                    <td><?php echo h($row['technician_name'] ?? '-'); ?></td>
                                    <td><?php echo h($row['business_unit'] ?? '-'); ?></td>
                                    <td><?php echo h($row['invoice_date'] ?? ''); ?></td>
                                    <td><?php echo h($row['due_date'] ?? '-'); ?></td>
                                    <td><?php echo money($row['items_count'] ?? 0); ?></td>
                                    <td><?php echo money($row['items_value'] ?? 0); ?></td>
                                    <td><?php echo money($row['total_amount'] ?? 0); ?></td>
                                    <td><?php echo money($row['paid_amount'] ?? 0); ?></td>
                                    <td><?php echo money($row['balance_amount'] ?? 0); ?></td>
                                    <td><?php echo paymentStatusBadge($row['payment_status'] ?? 'unpaid'); ?></td>
                                    <td><?php echo invoiceStatusBadge($row['invoice_status'] ?? 'draft'); ?></td>
                                    <td><?php echo h($row['approved_by_name'] ?? '-'); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                        <tfoot>
                            <tr>
                                <th colspan="8" style="text-align:right;">TOTAL</th>
                                <th><?php echo money($totalItems); ?></th>
                                <th><?php echo money($totalItemsValue); ?></th>
                                <th><?php echo money($totalInvoiceAmount); ?></th>
                                <th><?php echo money($totalPaidAmount); ?></th>
                                <th><?php echo money($totalBalanceAmount); ?></th>
                                <th colspan="3"></th>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        <?php else: ?>
            <div class="alert alert-info">
                <i class="fa fa-info-circle"></i>
                Chagua filter kisha bonyeza <strong>Filter</strong> kuona results, totals na export button, au bonyeza <strong>View All</strong> kuona invoice zote.
            </div>
        <?php endif; ?>
    </section>
</div>

<?php include "../includes/footer.php"; ?>

<script src="../bower_components/datatables.net/js/jquery.dataTables.min.js"></script>
<script src="../bower_components/datatables.net-bs/js/dataTables.bootstrap.min.js"></script>

<script>
jQuery(function ($) {
    if ($.fn.DataTable && $('#salesMonitoringTable').length) {
        $('#salesMonitoringTable').DataTable({
            paging: true,
            lengthChange: true,
            searching: true,
            ordering: true,
            info: true,
            autoWidth: false,
            pageLength: 10,
            lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, "All"]],
            order: [[0, 'desc']]
        });
    }
});
</script>