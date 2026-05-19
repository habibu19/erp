<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant', 'manager']);
require_once "../config/db.php";

$pageTitle = "Dashboard";

/*
|--------------------------------------------------------------------------
| Top cards
|--------------------------------------------------------------------------
*/
$totalAccounts = 0;
$todayCollections = 0;
$todayExpenses = 0;
$approvedSalesToday = 0;

/*
|--------------------------------------------------------------------------
| Side cards
|--------------------------------------------------------------------------
*/
$notApprovedCount = 0;
$notApprovedBalance = 0;
$activeSubscriptions = 0;
$activeLoans = 0;

/*
|--------------------------------------------------------------------------
| Sales graph data
|--------------------------------------------------------------------------
*/
$chartData = [];

try {
    $stmt = $pdo->query("SELECT COUNT(*) FROM bank_accounts WHERE status = 'active'");
    $totalAccounts = (int)$stmt->fetchColumn();

    $stmt = $pdo->query("SELECT COALESCE(SUM(amount),0) FROM daily_collections WHERE collection_date = CURDATE()");
    $todayCollections = (float)$stmt->fetchColumn();

    $stmt = $pdo->query("SELECT COALESCE(SUM(amount),0) FROM expenses WHERE expense_date = CURDATE()");
    $todayExpenses = (float)$stmt->fetchColumn();

    $stmt = $pdo->query("SELECT COUNT(*) FROM invoices WHERE invoice_status = 'approved' AND DATE(approved_at) = CURDATE()");
    $approvedSalesToday = (int)$stmt->fetchColumn();

    $stmt = $pdo->query("SELECT COUNT(*) FROM invoices WHERE invoice_status IN ('pending_approval','draft','rejected')");
    $notApprovedCount = (int)$stmt->fetchColumn();

    $stmt = $pdo->query("SELECT COALESCE(SUM(balance_amount),0) FROM invoices WHERE invoice_status IN ('pending_approval','draft','rejected')");
    $notApprovedBalance = (float)$stmt->fetchColumn();

    $stmt = $pdo->query("SELECT COUNT(*) FROM subscriptions WHERE status = 'active'");
    $activeSubscriptions = (int)$stmt->fetchColumn();

    $stmt = $pdo->query("SELECT COUNT(*) FROM loans WHERE status = 'active'");
    $activeLoans = (int)$stmt->fetchColumn();

    /*
    |--------------------------------------------------------------------------
    | Sales performance graph - last 12 months
    |--------------------------------------------------------------------------
    */
    $monthlySales = [];

    $stmt = $pdo->query("
        SELECT 
            DATE_FORMAT(invoice_date, '%Y-%m') AS month_key,
            COALESCE(SUM(total_amount), 0) AS sales_total,
            COALESCE(SUM(paid_amount), 0) AS collections_total
        FROM invoices
        WHERE invoice_date IS NOT NULL
          AND invoice_date >= DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 11 MONTH), '%Y-%m-01')
        GROUP BY DATE_FORMAT(invoice_date, '%Y-%m')
        ORDER BY month_key ASC
    ");
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as $row) {
        $monthlySales[$row['month_key']] = [
            'sales' => (float)$row['sales_total'],
            'collections' => (float)$row['collections_total']
        ];
    }

    for ($i = 11; $i >= 0; $i--) {
        $monthKey = date('Y-m', strtotime("-{$i} months"));
        $monthLabel = date('M Y', strtotime($monthKey . '-01'));

        $chartData[] = [
            'y' => $monthLabel,
            'sales' => isset($monthlySales[$monthKey]) ? (float)$monthlySales[$monthKey]['sales'] : 0,
            'collections' => isset($monthlySales[$monthKey]) ? (float)$monthlySales[$monthKey]['collections'] : 0
        ];
    }

} catch (Exception $e) {
    $chartData = [];
}

include "../includes/header.php";
include "../includes/sidebar.php";
?>

<link rel="stylesheet" href="../bower_components/morris.js/morris.css">

<div class="content-wrapper">
    <section class="content-header">
        <h1>
            Dashboard
            <small>Control panel</small>
        </h1>
        <ol class="breadcrumb">
            <li><a href="index.php"><i class="fa fa-dashboard"></i> Home</a></li>
            <li class="active">Dashboard</li>
        </ol>
    </section>

    <section class="content">

        <div class="row">
            <div class="col-lg-3 col-xs-6">
                <div class="small-box bg-aqua">
                    <div class="inner">
                        <h3><?php echo number_format($totalAccounts); ?></h3>
                        <p>Bank Accounts</p>
                    </div>
                    <div class="icon">
                        <i class="fa fa-bank"></i>
                    </div>
                    <a href="accounts.php" class="small-box-footer">
                        More info <i class="fa fa-arrow-circle-right"></i>
                    </a>
                </div>
            </div>

            <div class="col-lg-3 col-xs-6">
                <div class="small-box bg-green">
                    <div class="inner">
                        <h3><?php echo number_format($todayCollections, 2); ?></h3>
                        <p>Daily Collection</p>
                    </div>
                    <div class="icon">
                        <i class="fa fa-money"></i>
                    </div>
                    <a href="daily_collection.php" class="small-box-footer">
                        More info <i class="fa fa-arrow-circle-right"></i>
                    </a>
                </div>
            </div>

            <div class="col-lg-3 col-xs-6">
                <div class="small-box bg-yellow">
                    <div class="inner">
                        <h3><?php echo number_format($todayExpenses, 2); ?></h3>
                        <p>Today's Expenses</p>
                    </div>
                    <div class="icon">
                        <i class="fa fa-credit-card"></i>
                    </div>
                    <a href="expenses.php" class="small-box-footer">
                        More info <i class="fa fa-arrow-circle-right"></i>
                    </a>
                </div>
            </div>

            <!-- swapped here -->
            <div class="col-lg-3 col-xs-6">
                <div class="small-box bg-red">
                    <div class="inner">
                        <h3><?php echo number_format($notApprovedCount); ?></h3>
                        <p>Pending / Not Approved</p>
                    </div>
                    <div class="icon">
                        <i class="fa fa-clock-o"></i>
                    </div>
                    <a href="invoice_approvals.php" class="small-box-footer">
                        More info <i class="fa fa-arrow-circle-right"></i>
                    </a>
                </div>
            </div>
        </div>

        <div class="row">
            <section class="col-lg-8 connectedSortable">
                <div class="box box-success">
                    <div class="box-header with-border">
                        <h3 class="box-title"><i class="fa fa-line-chart"></i> Sales Performance</h3>
                    </div>
                    <div class="box-body chart-responsive">
                        <div id="sales-chart" style="height: 300px;"></div>
                    </div>
                </div>
            </section>

            <section class="col-lg-4 connectedSortable">
                <!-- swapped here -->
                <div class="info-box bg-yellow">
                    <span class="info-box-icon"><i class="fa fa-file-text"></i></span>
                    <div class="info-box-content">
                        <span class="info-box-text">Approved Sales Today</span>
                        <span class="info-box-number"><?php echo number_format($approvedSalesToday); ?></span>
                        <div class="progress">
                            <div class="progress-bar" style="width: 55%"></div>
                        </div>
                        <span class="progress-description">Approved invoices today</span>
                    </div>
                </div>

                <div class="info-box bg-red">
                    <span class="info-box-icon"><i class="fa fa-money"></i></span>
                    <div class="info-box-content">
                        <span class="info-box-text">Pending Balance</span>
                        <span class="info-box-number"><?php echo number_format($notApprovedBalance, 2); ?></span>
                        <div class="progress">
                            <div class="progress-bar" style="width: 60%"></div>
                        </div>
                        <span class="progress-description">Outstanding pending invoice balance</span>
                    </div>
                </div>

                <div class="info-box bg-green">
                    <span class="info-box-icon"><i class="fa fa-refresh"></i></span>
                    <div class="info-box-content">
                        <span class="info-box-text">Active Subscriptions</span>
                        <span class="info-box-number"><?php echo number_format($activeSubscriptions); ?></span>
                        <div class="progress">
                            <div class="progress-bar" style="width: 70%"></div>
                        </div>
                        <span class="progress-description">Current active subscription records</span>
                    </div>
                </div>

                <div class="info-box bg-aqua">
                    <span class="info-box-icon"><i class="fa fa-handshake-o"></i></span>
                    <div class="info-box-content">
                        <span class="info-box-text">Active Loans</span>
                        <span class="info-box-number"><?php echo number_format($activeLoans); ?></span>
                        <div class="progress">
                            <div class="progress-bar" style="width: 45%"></div>
                        </div>
                        <span class="progress-description">Open active loan accounts</span>
                    </div>
                </div>
            </section>
        </div>
    </section>
</div>

<?php include "../includes/footer.php"; ?>

<script src="../bower_components/raphael/raphael.min.js"></script>
<script src="../bower_components/morris.js/morris.min.js"></script>

<script>
$(function () {
    var salesChartData = <?php echo json_encode($chartData, JSON_NUMERIC_CHECK); ?>;

    if ($('#sales-chart').length) {
        if (salesChartData.length > 0) {
            new Morris.Area({
                element: 'sales-chart',
                resize: true,
                data: salesChartData,
                xkey: 'y',
                ykeys: ['sales', 'collections'],
                labels: ['Sales', 'Collections'],
                lineColors: ['#00a65a', '#00c0ef'],
                pointFillColors: ['#00a65a', '#00c0ef'],
                pointStrokeColors: ['#3c8dbc'],
                hideHover: 'auto',
                behaveLikeLine: true,
                lineWidth: 2,
                pointSize: 4,
                fillOpacity: 0.35,
                parseTime: false
            });
        } else {
            $('#sales-chart').html('<div class="text-center text-muted" style="padding-top:120px;">Hakuna data ya sales ya kuonyesha.</div>');
        }
    }
});
</script>