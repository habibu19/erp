<?php
require_once "../includes/auth.php";
requireRole(['accountant']);
require_once "../config/db.php";

$pageTitle = "Sales Monitoring";
$stmt = $pdo->query("SELECT i.*, c.customer_name, u1.full_name AS technician_name, u2.full_name AS sales_person_name FROM invoices i LEFT JOIN customers c ON i.customer_id = c.id LEFT JOIN users u1 ON i.technician_id = u1.id LEFT JOIN users u2 ON i.sales_person_id = u2.id WHERE i.invoice_status = 'approved' ORDER BY i.id DESC");
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

include "../includes/header.php";
include "../includes/sidebar.php";
$success = flash('success');
?>

<div class="content-wrapper">
  <section class="content-header">
    <h1>Sales Monitoring</h1>
  </section>

  <section class="content">
    <?php if ($success): ?>
      <div class="alert alert-success"><?php echo htmlspecialchars($success); ?></div>
    <?php endif; ?>

    <div class="box">
      <div class="box-header with-border">
        <h3 class="box-title">Approved Invoices</h3>
        <div class="box-tools pull-right">
          
        </div>
      </div>
      <div class="box-body table-responsive">
        <table class="table table-bordered table-striped">
          <thead>
            <tr>
              <th>Invoice No</th><th>Date</th><th>Customer</th><th>Technician</th><th>Sales Person</th><th>Business Unit</th><th>Total</th><th>Payment Status</th>
            </tr>
          </thead>
          <tbody>
            <?php if ($rows): ?>
              <?php foreach ($rows as $row): ?>
                <tr>
                  <td><?php echo htmlspecialchars($row['invoice_no']); ?></td>
                  <td><?php echo htmlspecialchars($row['invoice_date']); ?></td>
                  <td><?php echo htmlspecialchars($row['customer_name'] ?? '-'); ?></td>
                  <td><?php echo htmlspecialchars($row['technician_name'] ?? '-'); ?></td>
                  <td><?php echo htmlspecialchars($row['sales_person_name'] ?? '-'); ?></td>
                  <td><?php echo htmlspecialchars($row['business_unit'] ?? '-'); ?></td>
                  <td><?php echo number_format($row['total_amount'], 2); ?></td>
                  <td><?php echo htmlspecialchars($row['payment_status']); ?></td>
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
