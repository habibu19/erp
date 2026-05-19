<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";

$pageTitle = "Admin Dashboard";

function countValue($pdo, $sql) {
    try {
        return $pdo->query($sql)->fetchColumn();
    } catch (Exception $e) {
        return 0;
    }
}

$totalUsers = countValue($pdo, "SELECT COUNT(*) FROM users");
$totalCustomers = countValue($pdo, "SELECT COUNT(*) FROM customers");
$totalDevices = countValue($pdo, "SELECT COUNT(*) FROM devices");
$totalInvoices = countValue($pdo, "SELECT COUNT(*) FROM invoices");
$pendingInvoices = countValue($pdo, "SELECT COUNT(*) FROM invoices WHERE invoice_status='pending_approval'");
$approvedSales = countValue($pdo, "SELECT COALESCE(SUM(total_amount),0) FROM invoices WHERE invoice_status='approved'");
$activeSubscriptions = countValue($pdo, "SELECT COUNT(*) FROM subscriptions WHERE status='active'");

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper">
<section class="content-header">
  <h1>Admin Dashboard <small>System overview</small></h1>
</section>
<section class="content">
  <div class="row">
    <div class="col-lg-3 col-xs-6"><div class="small-box bg-aqua"><div class="inner"><h3><?php echo $totalUsers; ?></h3><p>Users</p></div><div class="icon"><i class="fa fa-users"></i></div><a href="users.php" class="small-box-footer">More info</a></div></div>
    <div class="col-lg-3 col-xs-6"><div class="small-box bg-green"><div class="inner"><h3><?php echo $totalCustomers; ?></h3><p>Customers</p></div><div class="icon"><i class="fa fa-address-book"></i></div><a href="customers.php" class="small-box-footer">More info</a></div></div>
    <div class="col-lg-3 col-xs-6"><div class="small-box bg-yellow"><div class="inner"><h3><?php echo $totalDevices; ?></h3><p>Devices</p></div><div class="icon"><i class="fa fa-cubes"></i></div><a href="devices.php" class="small-box-footer">More info</a></div></div>
    <div class="col-lg-3 col-xs-6"><div class="small-box bg-red"><div class="inner"><h3><?php echo $pendingInvoices; ?></h3><p>Pending Invoices</p></div><div class="icon"><i class="fa fa-file-text"></i></div><a href="invoices.php" class="small-box-footer">More info</a></div></div>
  </div>

  <div class="row">
    <div class="col-md-6">
      <div class="box box-primary">
        <div class="box-header with-border"><h3 class="box-title">Quick Summary</h3></div>
        <div class="box-body">
          <p><strong>Total Invoices:</strong> <?php echo number_format($totalInvoices); ?></p>
          <p><strong>Approved Sales:</strong> <?php echo number_format((float)$approvedSales, 2); ?></p>
          <p><strong>Active Subscriptions:</strong> <?php echo number_format($activeSubscriptions); ?></p>
        </div>
      </div>
    </div>
    <div class="col-md-6">
      <div class="box box-success">
        <div class="box-header with-border"><h3 class="box-title">Quick Links</h3></div>
        <div class="box-body">
          <a href="user_create.php" class="btn btn-app"><i class="fa fa-user-plus"></i> Add User</a>
          <a href="customer_create.php" class="btn btn-app"><i class="fa fa-user"></i> Add Customer</a>
          <a href="device_create.php" class="btn btn-app"><i class="fa fa-plus-square"></i> Add Device</a>
          <a href="reports.php" class="btn btn-app"><i class="fa fa-bar-chart"></i> Reports</a>
        </div>
      </div>
    </div>
  </div>
</section>
</div>
<?php include "../includes/footer.php"; ?>
