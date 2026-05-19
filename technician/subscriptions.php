<?php
require_once "../includes/auth.php";
requireRole(['technician']);
require_once "../config/db.php";

$pageTitle = "Subscriptions";
$userId = $_SESSION['user_id'];

$stmt = $pdo->prepare("SELECT s.*, c.customer_name, d.device_name, d.imei_no
                       FROM subscriptions s
                       LEFT JOIN customers c ON s.customer_id = c.id
                       LEFT JOIN devices d ON s.device_id = d.id
                       LEFT JOIN invoices i ON s.invoice_id = i.id
                       WHERE i.technician_id = ? OR s.created_by = ?
                       ORDER BY s.id DESC");
$stmt->execute([$userId, $userId]);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper">
<section class="content-header"><h1>Subscriptions</h1></section>
<section class="content">
<div class="box">
  <div class="box-header with-border"><h3 class="box-title">Customer Subscriptions</h3></div>
  <div class="box-body table-responsive">
    <table class="table table-bordered table-striped">
      <thead><tr><th>#</th><th>Customer</th><th>Device</th><th>IMEI</th><th>Start</th><th>End</th><th>Amount</th><th>Status</th></tr></thead>
      <tbody>
        <?php if ($rows): foreach ($rows as $row): ?>
        <tr>
          <td><?php echo $row['id']; ?></td>
          <td><?php echo htmlspecialchars($row['customer_name'] ?? '-'); ?></td>
          <td><?php echo htmlspecialchars($row['device_name'] ?? '-'); ?></td>
          <td><?php echo htmlspecialchars($row['imei_no'] ?? '-'); ?></td>
          <td><?php echo htmlspecialchars($row['start_date']); ?></td>
          <td><?php echo htmlspecialchars($row['end_date']); ?></td>
          <td><?php echo number_format((float)$row['amount'], 2); ?></td>
          <td><?php echo htmlspecialchars($row['status']); ?></td>
        </tr>
        <?php endforeach; else: ?>
        <tr><td colspan="8" class="text-center">No subscriptions found</td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
</section>
</div>
<?php include "../includes/footer.php"; ?>
