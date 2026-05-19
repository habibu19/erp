<?php
require_once "../includes/auth.php";
requireRole(['technician']);
require_once "../config/db.php";

$pageTitle = "My Invoices";
$userId = (int)($_SESSION['user_id'] ?? 0);

$sql = "SELECT i.*, c.customer_name, u.full_name AS sales_person_name
        FROM invoices i
        LEFT JOIN customers c ON i.customer_id = c.id
        LEFT JOIN users u ON i.sales_person_id = u.id
        WHERE i.technician_id = ?
          AND i.payment_status = 'unpaid'
          AND i.invoice_status = 'pending_approval'
        ORDER BY i.id DESC";
$stmt = $pdo->prepare($sql);
$stmt->execute([$userId]);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

$success = flash('success');

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper">
    <section class="content-header">
        <h1>My Invoices</h1>
    </section>

    <section class="content">
        <?php if ($success): ?>
            <div class="alert alert-success">
                <?php echo htmlspecialchars($success); ?>
            </div>
        <?php endif; ?>

        <p>
            <a href="invoice_create.php" class="btn btn-primary">
                <i class="fa fa-plus"></i> Create Invoice
            </a>
        </p>

        <div class="box">
            <div class="box-header with-border">
                <h3 class="box-title">Invoice List</h3>
            </div>

            <div class="box-body table-responsive">
                <table class="table table-bordered table-striped">
                    <thead>
                        <tr>
                            <th>Invoice No</th>
                            <th>Date</th>
                            <th>Customer</th>
                            <th>Sales Person</th>
                            <th>Total</th>
                            <th>Payment</th>
                            <th>Status</th>
                            <th style="width: 140px;">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($rows): ?>
                            <?php foreach ($rows as $row): ?>
                                <tr>
                                    <td><?php echo htmlspecialchars($row['invoice_no']); ?></td>
                                    <td><?php echo htmlspecialchars($row['invoice_date']); ?></td>
                                    <td><?php echo htmlspecialchars($row['customer_name'] ?? '-'); ?></td>
                                    <td><?php echo htmlspecialchars($row['sales_person_name'] ?? '-'); ?></td>
                                    <td><?php echo number_format((float)$row['total_amount'], 2); ?></td>
                                    <td><?php echo htmlspecialchars($row['payment_status'] ?? '-'); ?></td>
                                    <td><?php echo htmlspecialchars($row['invoice_status'] ?? '-'); ?></td>
                                    <td>
                                        <a href="invoice_view.php?id=<?php echo (int)$row['id']; ?>" class="btn btn-xs btn-info">
                                            <i class="fa fa-eye"></i> View
                                        </a>

                                        <?php if (!in_array(strtolower((string)($row['invoice_status'] ?? '')), ['approved', 'paid'], true)): ?>
                                            <a href="invoice_edit.php?id=<?php echo (int)$row['id']; ?>" class="btn btn-xs btn-primary">
                                                <i class="fa fa-pencil"></i> Edit
                                            </a>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="8" class="text-center">No invoices found</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>
</div>
<?php include "../includes/footer.php"; ?>