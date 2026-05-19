<?php
require_once "../includes/auth.php";
requireRole(['accountant']);
require_once "../config/db.php";
$pageTitle = "Invoice Approval";
$rows = $pdo->query("SELECT i.*, c.customer_name, tech.full_name AS technician_name, sales.full_name AS sales_person_name
FROM invoices i
LEFT JOIN customers c ON c.id = i.customer_id
LEFT JOIN users tech ON tech.id = i.technician_id
LEFT JOIN users sales ON sales.id = i.sales_person_id
ORDER BY FIELD(i.invoice_status,'pending_approval','draft','approved','rejected','cancelled'), i.id DESC")->fetchAll(PDO::FETCH_ASSOC);
$success = flash('success');
$error = flash('error');
include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper">
<section class="content-header"><h1>Invoice Approval</h1></section>
<section class="content">
<?php if ($success): ?><div class="alert alert-success"><?php echo htmlspecialchars($success); ?></div><?php endif; ?>
<?php if ($error): ?><div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div><?php endif; ?>
<div class="box">
  <div class="box-header with-border"><h3 class="box-title">Invoice Queue</h3></div>
  <div class="box-body table-responsive">
    <table class="table table-bordered table-striped">
      <thead><tr><th>#</th><th>Invoice No</th><th>Customer</th><th>Technician</th><th>Sales Person</th><th>Date</th><th>Total</th><th>Paid</th><th>Balance</th><th>Payment</th><th>Status</th><th>Action</th></tr></thead>
      <tbody>
      <?php if ($rows): foreach ($rows as $row): ?>
        <tr>
          <td><?php echo (int)$row['id']; ?></td>
          <td><?php echo htmlspecialchars($row['invoice_no']); ?></td>
          <td><?php echo htmlspecialchars($row['customer_name'] ?? '-'); ?></td>
          <td><?php echo htmlspecialchars($row['technician_name'] ?? '-'); ?></td>
          <td><?php echo htmlspecialchars($row['sales_person_name'] ?? '-'); ?></td>
          <td><?php echo htmlspecialchars($row['invoice_date']); ?></td>
          <td><?php echo number_format((float)$row['total_amount'],2); ?></td>
          <td><?php echo number_format((float)$row['paid_amount'],2); ?></td>
          <td><?php echo number_format((float)$row['balance_amount'],2); ?></td>
          <td><?php echo htmlspecialchars($row['payment_status'] ?? 'unpaid'); ?></td>
          <td><?php echo htmlspecialchars($row['invoice_status'] ?? 'draft'); ?></td>
          <td><a href="invoice_approval_view.php?id=<?php echo (int)$row['id']; ?>" class="btn btn-xs btn-primary">Open</a></td>
        </tr>
      <?php endforeach; else: ?>
        <tr><td colspan="12" class="text-center">No invoices found.</td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
</section>
</div>
<?php include "../includes/footer.php"; ?>
