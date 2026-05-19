<?php
require_once "../includes/auth.php";
requireRole(['accountant']);
require_once "../config/db.php";

$pageTitle = "Stock Transfer";
$stmt = $pdo->query('SELECT da.*, d.device_name, d.imei_no, u1.full_name AS technician_name, u2.full_name AS assigned_by_name FROM device_allocations da LEFT JOIN devices d ON da.device_id = d.id LEFT JOIN users u1 ON da.technician_id = u1.id LEFT JOIN users u2 ON da.assigned_by = u2.id ORDER BY da.id DESC');
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

include "../includes/header.php";
include "../includes/sidebar.php";
$success = flash('success');
?>

<div class="content-wrapper">
  <section class="content-header">
    <h1>Stock Transfer</h1>
  </section>

  <section class="content">
    <?php if ($success): ?>
      <div class="alert alert-success"><?php echo htmlspecialchars($success); ?></div>
    <?php endif; ?>

    <div class="box">
      <div class="box-header with-border">
        <h3 class="box-title">Transferred Devices</h3>
        <div class="box-tools pull-right">
          <a href="stock_transfer_create.php" class="btn btn-primary btn-sm"><i class="fa fa-plus"></i> Add New</a>
        </div>
      </div>
      <div class="box-body table-responsive">
        <table class="table table-bordered table-striped">
          <thead>
            <tr>
              <th>#</th><th>Device</th><th>IMEI</th><th>Technician</th><th>Assigned By</th><th>Assigned At</th><th>Status</th>
            </tr>
          </thead>
          <tbody>
            <?php if ($rows): ?>
              <?php foreach ($rows as $row): ?>
                <tr>
                  <td><?php echo $row['id']; ?></td>
                  <td><?php echo htmlspecialchars($row['device_name'] ?? '-'); ?></td>
                  <td><?php echo htmlspecialchars($row['imei_no'] ?? '-'); ?></td>
                  <td><?php echo htmlspecialchars($row['technician_name'] ?? '-'); ?></td>
                  <td><?php echo htmlspecialchars($row['assigned_by_name'] ?? '-'); ?></td>
                  <td><?php echo htmlspecialchars($row['assigned_at']); ?></td>
                  <td><?php echo htmlspecialchars($row['allocation_status']); ?></td>
                </tr>
              <?php endforeach; ?>
            <?php else: ?>
              <tr><td colspan="20" class="text-center">No records found</td></tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </section>
</div>

<?php include "../includes/footer.php"; ?>
