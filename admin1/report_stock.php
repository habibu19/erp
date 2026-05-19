<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";

$pageTitle = "Stock Report";

$stats = [
    'in_store' => $pdo->query("SELECT COUNT(*) FROM devices WHERE status='in_store'")->fetchColumn(),
    'assigned' => $pdo->query("SELECT COUNT(*) FROM devices WHERE status='assigned'")->fetchColumn(),
    'sold' => $pdo->query("SELECT COUNT(*) FROM devices WHERE status='sold'")->fetchColumn(),
    'exchange' => $pdo->query("SELECT COUNT(*) FROM devices WHERE status='exchange'")->fetchColumn()
];
$rows = $pdo->query("SELECT device_name, imei_no, simcard_no, plate_no, status FROM devices ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper">
<section class="content-header"><h1>Stock Report</h1></section>
<section class="content">
<div class="row">
  <div class="col-md-3"><div class="small-box bg-green"><div class="inner"><h3><?php echo $stats['in_store']; ?></h3><p>In Store</p></div></div></div>
  <div class="col-md-3"><div class="small-box bg-yellow"><div class="inner"><h3><?php echo $stats['assigned']; ?></h3><p>Assigned</p></div></div></div>
  <div class="col-md-3"><div class="small-box bg-red"><div class="inner"><h3><?php echo $stats['sold']; ?></h3><p>Sold</p></div></div></div>
  <div class="col-md-3"><div class="small-box bg-aqua"><div class="inner"><h3><?php echo $stats['exchange']; ?></h3><p>Exchange</p></div></div></div>
</div>
<div class="box">
  <div class="box-header with-border"><h3 class="box-title">Device Stock Details</h3></div>
  <div class="box-body table-responsive">
    <table class="table table-bordered table-striped">
      <thead><tr><th>Device</th><th>IMEI</th><th>SIM</th><th>Plate</th><th>Status</th></tr></thead>
      <tbody>
        <?php foreach ($rows as $row): ?>
        <tr>
          <td><?php echo htmlspecialchars($row['device_name']); ?></td>
          <td><?php echo htmlspecialchars($row['imei_no'] ?? '-'); ?></td>
          <td><?php echo htmlspecialchars($row['simcard_no'] ?? '-'); ?></td>
          <td><?php echo htmlspecialchars($row['plate_no'] ?? '-'); ?></td>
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
