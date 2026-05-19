<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";

$pageTitle = "Subscription Report";

$active = $pdo->query("SELECT COUNT(*) FROM subscriptions WHERE status='active'")->fetchColumn();
$expired = $pdo->query("SELECT COUNT(*) FROM subscriptions WHERE status='expired'")->fetchColumn();
$renewed = $pdo->query("SELECT COUNT(*) FROM subscriptions WHERE status='renewed'")->fetchColumn();
$rows = $pdo->query("SELECT s.*, c.customer_name, d.imei_no FROM subscriptions s LEFT JOIN customers c ON s.customer_id = c.id LEFT JOIN devices d ON s.device_id = d.id ORDER BY s.id DESC")->fetchAll(PDO::FETCH_ASSOC);

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper">
<section class="content-header"><h1>Subscription Report</h1></section>
<section class="content">
<div class="row">
  <div class="col-md-4"><div class="small-box bg-green"><div class="inner"><h3><?php echo $active; ?></h3><p>Active</p></div></div></div>
  <div class="col-md-4"><div class="small-box bg-yellow"><div class="inner"><h3><?php echo $expired; ?></h3><p>Expired</p></div></div></div>
  <div class="col-md-4"><div class="small-box bg-aqua"><div class="inner"><h3><?php echo $renewed; ?></h3><p>Renewed</p></div></div></div>
</div>

<div class="box">
  <div class="box-header with-border"><h3 class="box-title">Subscription Details</h3></div>
  <div class="box-body table-responsive">
    <table class="table table-bordered table-striped">
      <thead><tr><th>#</th><th>Customer</th><th>IMEI</th><th>Start</th><th>End</th><th>Amount</th><th>Status</th></tr></thead>
      <tbody>
        <?php foreach ($rows as $row): ?>
        <tr>
          <td><?php echo $row['id']; ?></td>
          <td><?php echo htmlspecialchars($row['customer_name'] ?? '-'); ?></td>
          <td><?php echo htmlspecialchars($row['imei_no'] ?? '-'); ?></td>
          <td><?php echo htmlspecialchars($row['start_date']); ?></td>
          <td><?php echo htmlspecialchars($row['end_date']); ?></td>
          <td><?php echo number_format((float)$row['amount'], 2); ?></td>
          <td><?php echo htmlspecialchars($row['status']); ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
</section>
</div>
<?php include "../includes/footer.php"; ?>
