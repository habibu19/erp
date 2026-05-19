<?php
require_once "../includes/auth.php";
requireRole(['accountant']);
require_once "../config/db.php";

$pageTitle = "Devices";
$success = flash('success');

$sql = "SELECT d.*, dc.category_name, b.brand_name FROM devices d
        LEFT JOIN device_categories dc ON d.category_id = dc.id
        LEFT JOIN brands b ON d.brand_id = b.id
        ORDER BY d.id DESC";
$rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper">
  <section class="content-header"><h1>Devices</h1></section>
  <section class="content">
    <?php if ($success): ?><div class="alert alert-success"><?php echo htmlspecialchars($success); ?></div><?php endif; ?>
    <p>
      <a href="device_create.php" class="btn btn-primary"><i class="fa fa-plus"></i> Add Device</a>
      <a href="stock_overview.php" class="btn btn-success"><i class="fa fa-bar-chart"></i> Stock Overview</a>
      <a href="device_movements.php" class="btn btn-info"><i class="fa fa-random"></i> Device Movements</a>
    </p>
    <div class="box">
      <div class="box-header with-border"><h3 class="box-title">Device List</h3></div>
      <div class="box-body table-responsive">
        <table class="table table-bordered table-striped">
          <thead><tr><th>#</th><th>Device</th><th>Category</th><th>Brand</th><th>IMEI</th><th>SIM</th><th>Plate</th><th>Status</th></tr></thead>
          <tbody>
            <?php if ($rows): foreach ($rows as $row): ?>
              <tr>
                <td><?php echo $row['id']; ?></td>
                <td><?php echo htmlspecialchars($row['device_name']); ?></td>
                <td><?php echo htmlspecialchars($row['category_name'] ?? '-'); ?></td>
                <td><?php echo htmlspecialchars($row['brand_name'] ?? '-'); ?></td>
                <td><?php echo htmlspecialchars($row['imei_no'] ?? '-'); ?></td>
                <td><?php echo htmlspecialchars($row['simcard_no'] ?? '-'); ?></td>
                <td><?php echo htmlspecialchars($row['plate_no'] ?? '-'); ?></td>
                <td><?php echo htmlspecialchars($row['status']); ?></td>
              </tr>
            <?php endforeach; else: ?>
              <tr><td colspan="8" class="text-center">No devices found</td></tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </section>
</div>
<?php include "../includes/footer.php"; ?>
