<?php
require_once "../includes/auth.php";
requireRole(['accountant']);
require_once "../config/db.php";

$pageTitle = "Device Movements";

$sql = "SELECT sm.*, d.device_name, d.imei_no, u.full_name AS done_by_name
        FROM stock_movements sm
        LEFT JOIN devices d ON sm.device_id = d.id
        LEFT JOIN users u ON sm.done_by = u.id
        ORDER BY sm.id DESC";
$rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper">
  <section class="content-header"><h1>Device Movements</h1></section>
  <section class="content">
    <div class="box">
      <div class="box-header with-border"><h3 class="box-title">Movement History</h3></div>
      <div class="box-body table-responsive">
        <table class="table table-bordered table-striped">
          <thead><tr><th>#</th><th>Device</th><th>IMEI</th><th>Type</th><th>From</th><th>To</th><th>Date</th><th>Done By</th></tr></thead>
          <tbody>
            <?php if ($rows): foreach ($rows as $row): ?>
              <tr>
                <td><?php echo $row['id']; ?></td>
                <td><?php echo htmlspecialchars($row['device_name'] ?? '-'); ?></td>
                <td><?php echo htmlspecialchars($row['imei_no'] ?? '-'); ?></td>
                <td><?php echo htmlspecialchars($row['movement_type']); ?></td>
                <td><?php echo htmlspecialchars($row['from_location'] ?? '-'); ?></td>
                <td><?php echo htmlspecialchars($row['to_location'] ?? '-'); ?></td>
                <td><?php echo htmlspecialchars($row['movement_date']); ?></td>
                <td><?php echo htmlspecialchars($row['done_by_name'] ?? '-'); ?></td>
              </tr>
            <?php endforeach; else: ?>
              <tr><td colspan="8" class="text-center">No movements found</td></tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </section>
</div>
<?php include "../includes/footer.php"; ?>
