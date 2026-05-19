<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";

$pageTitle = "Sales Report";

$summary = $pdo->query("SELECT COUNT(*) AS total_invoices, COALESCE(SUM(total_amount),0) AS total_sales FROM invoices WHERE invoice_status='approved'")->fetch(PDO::FETCH_ASSOC);
$rows = $pdo->query("SELECT i.invoice_no, i.invoice_date, c.customer_name, i.total_amount, i.payment_status, i.invoice_status FROM invoices i LEFT JOIN customers c ON i.customer_id = c.id ORDER BY i.id DESC")->fetchAll(PDO::FETCH_ASSOC);

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper">
<section class="content-header"><h1>Sales Report</h1></section>
<section class="content">
<div class="box">
  <div class="box-body">
    <p><strong>Total Approved Invoices:</strong> <?php echo number_format($summary['total_invoices'] ?? 0); ?></p>
    <p><strong>Total Sales:</strong> <?php echo number_format((float)($summary['total_sales'] ?? 0), 2); ?></p>
  </div>
</div>
<div class="box">
  <div class="box-header with-border"><h3 class="box-title">Sales Details</h3></div>
  <div class="box-body table-responsive">
    <table class="table table-bordered table-striped">
      <thead><tr><th>Invoice No</th><th>Date</th><th>Customer</th><th>Amount</th><th>Payment</th><th>Status</th></tr></thead>
      <tbody>
        <?php foreach ($rows as $row): ?>
        <tr>
          <td><?php echo htmlspecialchars($row['invoice_no']); ?></td>
          <td><?php echo htmlspecialchars($row['invoice_date']); ?></td>
          <td><?php echo htmlspecialchars($row['customer_name'] ?? '-'); ?></td>
          <td><?php echo number_format((float)$row['total_amount'], 2); ?></td>
          <td><?php echo htmlspecialchars($row['payment_status']); ?></td>
          <td><?php echo htmlspecialchars($row['invoice_status']); ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
</section>
</div>
<?php include "../includes/footer.php"; ?>
