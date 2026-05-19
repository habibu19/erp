<?php
require_once "../includes/auth.php";
requireRole(['accountant']);
require_once "../config/db.php";

$pageTitle = "Stock Overview";
$statuses = ['all','in_store','assigned','sold','installed','exchange'];
$totals = [];

foreach ($statuses as $status) {
    if ($status === 'all') {
        $totals[$status] = $pdo->query("SELECT COUNT(*) FROM devices")->fetchColumn();
    } else {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM devices WHERE status = ?");
        $stmt->execute([$status]);
        $totals[$status] = $stmt->fetchColumn();
    }
}

$techRows = $pdo->query("SELECT u.full_name, COUNT(da.id) AS total_devices
                         FROM device_allocations da
                         JOIN users u ON da.technician_id = u.id
                         WHERE da.allocation_status = 'allocated'
                         GROUP BY da.technician_id
                         ORDER BY u.full_name")->fetchAll(PDO::FETCH_ASSOC);

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper">
  <section class="content-header"><h1>Stock Overview</h1></section>
  <section class="content">
    <div class="row">
      <div class="col-lg-2 col-xs-6"><div class="small-box bg-aqua"><div class="inner"><h3><?php echo $totals['all']; ?></h3><p>All</p></div></div></div>
      <div class="col-lg-2 col-xs-6"><div class="small-box bg-green"><div class="inner"><h3><?php echo $totals['in_store']; ?></h3><p>In Store</p></div></div></div>
      <div class="col-lg-2 col-xs-6"><div class="small-box bg-yellow"><div class="inner"><h3><?php echo $totals['assigned']; ?></h3><p>Assigned</p></div></div></div>
      <div class="col-lg-2 col-xs-6"><div class="small-box bg-red"><div class="inner"><h3><?php echo $totals['sold']; ?></h3><p>Sold</p></div></div></div>
      <div class="col-lg-2 col-xs-6"><div class="small-box bg-purple"><div class="inner"><h3><?php echo $totals['installed']; ?></h3><p>Installed</p></div></div></div>
      <div class="col-lg-2 col-xs-6"><div class="small-box bg-maroon"><div class="inner"><h3><?php echo $totals['exchange']; ?></h3><p>Exchange</p></div></div></div>
    </div>

    <div class="box">
      <div class="box-header with-border"><h3 class="box-title">Technician Stock</h3></div>
      <div class="box-body table-responsive">
        <table class="table table-bordered table-striped">
          <thead><tr><th>#</th><th>Technician</th><th>Devices</th></tr></thead>
          <tbody>
            <?php if ($techRows): $i = 1; foreach ($techRows as $row): ?>
              <tr><td><?php echo $i++; ?></td><td><?php echo htmlspecialchars($row['full_name']); ?></td><td><?php echo (int)$row['total_devices']; ?></td></tr>
            <?php endforeach; else: ?>
              <tr><td colspan="3" class="text-center">No technician stock found</td></tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </section>
</div>
<?php include "../includes/footer.php"; ?>
