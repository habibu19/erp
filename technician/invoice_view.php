<?php
require_once "../includes/auth.php";
requireRole(['technician']);
require_once "../config/db.php";

$pageTitle = "View Invoice";
$userId = $_SESSION['user_id'];
$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

$stmt = $pdo->prepare("SELECT i.*, c.customer_name, c.phone, c.address, u.full_name AS sales_person_name
                       FROM invoices i
                       LEFT JOIN customers c ON i.customer_id = c.id
                       LEFT JOIN users u ON i.sales_person_id = u.id
                       WHERE i.id = ? AND i.technician_id = ?");
$stmt->execute([$id, $userId]);
$invoice = $stmt->fetch(PDO::FETCH_ASSOC);

$stmt = $pdo->prepare("SELECT * FROM invoice_items WHERE invoice_id = ?");
$stmt->execute([$id]);
$items = $stmt->fetchAll(PDO::FETCH_ASSOC);

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper">
<section class="content-header"><h1>Invoice Details</h1></section>
<section class="content">
<?php if (!$invoice): ?>
  <div class="alert alert-danger">Invoice not found.</div>
<?php else: ?>
<div class="row">
  <div class="col-md-6">
    <div class="box">
      <div class="box-header with-border"><h3 class="box-title">Bill To</h3></div>
      <div class="box-body">
        <p><strong>Customer:</strong> <?php echo htmlspecialchars($invoice['customer_name'] ?? '-'); ?></p>
        <p><strong>Phone:</strong> <?php echo htmlspecialchars($invoice['phone'] ?? '-'); ?></p>
        <p><strong>Address:</strong> <?php echo htmlspecialchars($invoice['address'] ?? '-'); ?></p>
      </div>
    </div>
  </div>
  <div class="col-md-6">
    <div class="box">
      <div class="box-header with-border"><h3 class="box-title">Invoice Properties</h3></div>
      <div class="box-body">
        <p><strong>Invoice No:</strong> <?php echo htmlspecialchars($invoice['invoice_no']); ?></p>
        <p><strong>Invoice Date:</strong> <?php echo htmlspecialchars($invoice['invoice_date']); ?></p>
        <p><strong>Sales Person:</strong> <?php echo htmlspecialchars($invoice['sales_person_name'] ?? '-'); ?></p>
        <p><strong>Status:</strong> <?php echo htmlspecialchars($invoice['invoice_status']); ?></p>
        <p><strong>Total:</strong> <?php echo number_format((float)$invoice['total_amount'], 2); ?></p>
      </div>
    </div>
  </div>
</div>

<div class="box">
  <div class="box-header with-border"><h3 class="box-title">Items</h3></div>
  <div class="box-body table-responsive">
    <table class="table table-bordered">
      <thead><tr><th>Description</th><th>Plate</th><th>SIM</th><th>IMEI</th><th>Qty</th><th>Rate</th><th>Amount</th></tr></thead>
      <tbody>
        <?php foreach ($items as $row): ?>
        <tr>
          <td><?php echo htmlspecialchars($row['description']); ?></td>
          <td><?php echo htmlspecialchars($row['plate_no'] ?? '-'); ?></td>
          <td><?php echo htmlspecialchars($row['simcard_no'] ?? '-'); ?></td>
          <td><?php echo htmlspecialchars($row['imei_no'] ?? '-'); ?></td>
          <td><?php echo (int)$row['qty']; ?></td>
          <td><?php echo number_format((float)$row['unit_price'], 2); ?></td>
          <td><?php echo number_format((float)$row['line_total'], 2); ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php endif; ?>
<a href="invoices.php" class="btn btn-default">Back</a>
</section>
</div>
<?php include "../includes/footer.php"; ?>
