<?php
require_once "../includes/auth.php";
requireRole(['technician']);
require_once "../config/db.php";

$pageTitle = "Technician Dashboard";

$userId   = (int)($_SESSION['user_id'] ?? 0);
$userName = $_SESSION['full_name'] ?? 'Technician';

try {
    /*
    |--------------------------------------------------------------------------
    | My Devices in Stock
    |--------------------------------------------------------------------------
    | Device ambazo technician bado anazo kwa sasa:
    | - current holder ni technician huyu
    | - status ni assigned
    | - hazipo kwenye invoice pending/approved
    |--------------------------------------------------------------------------
    */
    $stmt = $pdo->prepare("
        SELECT COUNT(*) 
        FROM devices d
        WHERE d.current_holder_type = 'technician'
          AND d.current_holder_id = ?
          AND d.status = 'assigned'
          AND NOT EXISTS (
              SELECT 1
              FROM invoice_items ii
              INNER JOIN invoices i ON i.id = ii.invoice_id
              WHERE ii.device_id = d.id
                AND i.invoice_status IN ('pending_approval', 'approved')
          )
    ");
    $stmt->execute([$userId]);
    $myStock = (int)$stmt->fetchColumn();

    /*
    |--------------------------------------------------------------------------
    | Pending Approval Invoices
    |--------------------------------------------------------------------------
    */
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM invoices
        WHERE technician_id = ?
          AND invoice_status = 'pending_approval'
    ");
    $stmt->execute([$userId]);
    $pendingInvoices = (int)$stmt->fetchColumn();

    /*
    |--------------------------------------------------------------------------
    | Total Approved Invoices
    |--------------------------------------------------------------------------
    */
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM invoices
        WHERE technician_id = ?
          AND invoice_status = 'approved'
    ");
    $stmt->execute([$userId]);
    $approvedInvoices = (int)$stmt->fetchColumn();

    /*
    |--------------------------------------------------------------------------
    | Total Devices (Sold & Unsold)
    |--------------------------------------------------------------------------
    | Hii ni total ya unique devices ambazo technician huyu ame-handle:
    | - device alizo nazo sasa
    | - device zilizopo kwenye invoice pending
    | - device zilizouzwa kupitia invoice approved
    |--------------------------------------------------------------------------
    */
    $stmt = $pdo->prepare("
        SELECT COUNT(DISTINCT x.device_id) AS total_devices
        FROM (
            -- Devices technician currently holds
            SELECT d.id AS device_id
            FROM devices d
            WHERE d.current_holder_type = 'technician'
              AND d.current_holder_id = ?

            UNION

            -- Devices in technician pending invoices
            SELECT ii.device_id
            FROM invoices i
            INNER JOIN invoice_items ii ON ii.invoice_id = i.id
            WHERE i.technician_id = ?
              AND i.invoice_status = 'pending_approval'
              AND ii.device_id IS NOT NULL

            UNION

            -- Devices sold through technician approved invoices
            SELECT ii.device_id
            FROM invoices i
            INNER JOIN invoice_items ii ON ii.invoice_id = i.id
            WHERE i.technician_id = ?
              AND i.invoice_status = 'approved'
              AND ii.device_id IS NOT NULL
        ) x
    ");
    $stmt->execute([$userId, $userId, $userId]);
    $totalDevices = (int)$stmt->fetchColumn();

    /*
    |--------------------------------------------------------------------------
    | DAILY ITEMS SOLD (Last 30 Days)
    |--------------------------------------------------------------------------
    */
    $chartData = [];
    $stmt = $pdo->prepare("
        SELECT 
            DATE(i.created_at) AS sale_date,
            DATE_FORMAT(i.created_at, '%d %b') AS day_label,
            COALESCE(SUM(
                CASE 
                    WHEN ii.qty IS NULL OR ii.qty <= 0 THEN 1
                    ELSE ii.qty
                END
            ), 0) AS total_items
        FROM invoices i
        INNER JOIN invoice_items ii ON ii.invoice_id = i.id
        WHERE i.technician_id = ? 
          AND i.invoice_status = 'approved'
          AND i.created_at >= DATE_SUB(CURDATE(), INTERVAL 29 DAY)
        GROUP BY DATE(i.created_at)
        ORDER BY sale_date ASC
    ");
    $stmt->execute([$userId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $dailyData = [];
    foreach ($rows as $row) {
        $dailyData[$row['sale_date']] = (int)$row['total_items'];
    }

    for ($i = 29; $i >= 0; $i--) {
        $dateKey = date('Y-m-d', strtotime("-{$i} days"));
        $label   = date('d M', strtotime($dateKey));
        $chartData[] = [
            'y'     => $label,
            'items' => $dailyData[$dateKey] ?? 0
        ];
    }

    $hasData = array_sum(array_column($chartData, 'items')) > 0;

} catch (Exception $e) {
    $myStock = 0;
    $pendingInvoices = 0;
    $approvedInvoices = 0;
    $totalDevices = 0;
    $chartData = [];
    $hasData = false;
}

include "../includes/header.php";
include "../includes/sidebar.php";
?>

<link rel="stylesheet" href="../bower_components/morris.js/morris.css">

<div class="content-wrapper">
    <section class="content-header">
        <h1>
            Technician Dashboard
            <small>Welcome back, <strong><?= htmlspecialchars($userName) ?></strong></small>
        </h1>
    </section>

    <section class="content">

        <!-- Stats Cards -->
        <div class="row">
            <div class="col-lg-3 col-xs-6">
                <div class="small-box bg-aqua">
                    <div class="inner">
                        <h3><?= number_format($myStock) ?></h3>
                        <p>My Devices in Stock</p>
                    </div>
                    <div class="icon"><i class="fa fa-cubes"></i></div>
                    <a href="my_stock.php" class="small-box-footer">View Details <i class="fa fa-arrow-circle-right"></i></a>
                </div>
            </div>

            <div class="col-lg-3 col-xs-6">
                <div class="small-box bg-yellow">
                    <div class="inner">
                        <h3><?= number_format($pendingInvoices) ?></h3>
                        <p>Pending Approval</p>
                    </div>
                    <div class="icon"><i class="fa fa-clock-o"></i></div>
                    <a href="pending_invoices.php" class="small-box-footer">Review Now <i class="fa fa-arrow-circle-right"></i></a>
                </div>
            </div>

            <div class="col-lg-3 col-xs-6">
                <div class="small-box bg-green">
                    <div class="inner">
                        <h3><?= number_format($approvedInvoices) ?></h3>
                        <p>Total Approved Invoices</p>
                    </div>
                    <div class="icon"><i class="fa fa-check-square-o"></i></div>
                    <a href="aproved_invoices.php" class="small-box-footer">View Approved <i class="fa fa-arrow-circle-right"></i></a>
                </div>
            </div>

            <div class="col-lg-3 col-xs-6">
                <div class="small-box bg-red">
                    <div class="inner">
                        <h3><?= number_format($totalDevices) ?></h3>
                        <p>Total Devices (Sold & Unsold)</p>
                    </div>
                    <div class="icon"><i class="fa fa-tablet"></i></div>
                    <a href="my_stock.php" class="small-box-footer">View Devices <i class="fa fa-arrow-circle-right"></i></a>
                </div>
            </div>
        </div>

        <!-- Daily Items Sold Graph -->
        <div class="row">
            <div class="col-md-12">
                <div class="box box-success">
                    <div class="box-header with-border">
                        <h3 class="box-title"><i class="fa fa-line-chart"></i> Daily Number of Items Sold (Last 30 Days)</h3>
                    </div>
                    <div class="box-body chart-responsive">
                        <div id="daily-items-chart" style="height: 340px;"></div>
                    </div>
                </div>
            </div>
        </div>

    </section>
</div>

<?php include "../includes/footer.php"; ?>

<script src="../bower_components/raphael/raphael.min.js"></script>
<script src="../bower_components/morris.js/morris.min.js"></script>

<script>
$(function () {
    var chartData = <?= json_encode($chartData, JSON_NUMERIC_CHECK); ?>;

    if ($('#daily-items-chart').length) {
        if (chartData.length > 0 && <?= json_encode($hasData) ?>) {
            new Morris.Area({
                element: 'daily-items-chart',
                resize: true,
                data: chartData,
                xkey: 'y',
                ykeys: ['items'],
                labels: ['Items Sold'],
                lineColors: ['#00a65a'],
                pointFillColors: ['#00a65a'],
                pointStrokeColors: ['#3c8dbc'],
                hideHover: 'auto',
                behaveLikeLine: true,
                lineWidth: 2,
                pointSize: 4,
                fillOpacity: 0.35,
                parseTime: false
            });
        } else {
            $('#daily-items-chart').html('<div class="text-center text-muted" style="padding-top: 140px;">No items sold in the last 30 days.<br><small>Once approved invoices with items are available, the graph will appear.</small></div>');
        }
    }
});
</script>