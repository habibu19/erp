<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";

$pageTitle = "Invoices";

function paymentBadge($status)
{
    $status = strtolower(trim($status ?? 'unpaid'));

    switch ($status) {
        case 'paid':
            return '<span class="label label-success">Paid</span>';
        case 'partial':
            return '<span class="label label-warning">Partial</span>';
        default:
            return '<span class="label label-danger">Unpaid</span>';
    }
}

function invoiceStatusBadge($status)
{
    $status = strtolower(trim($status ?? 'pending_approval'));

    switch ($status) {
        case 'approved':
            return '<span class="label label-success">Approved</span>';
        case 'rejected':
            return '<span class="label label-danger">Rejected</span>';
        default:
            return '<span class="label label-warning">Pending Approval</span>';
    }
}

$sql = "
    SELECT
        i.*,
        c.customer_name,
        tech.full_name AS technician_name,
        sales.full_name AS sales_person_name
    FROM invoices i
    LEFT JOIN customers c ON i.customer_id = c.id
    LEFT JOIN users tech ON i.technician_id = tech.id
    LEFT JOIN users sales ON i.sales_person_id = sales.id
    ORDER BY i.id DESC
";

$rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<link rel="stylesheet" href="../bower_components/datatables.net-bs/css/dataTables.bootstrap.min.css">

<div class="content-wrapper">
    <section class="content-header">
        <h1>Invoices</h1>
    </section>

    <section class="content">
        <div class="box">
            <div class="box-header with-border">
                <h3 class="box-title">Invoice List</h3>
            </div>

            <div class="box-body table-responsive">
                <table id="invoiceTable" class="table table-bordered table-striped">
                    <thead>
                        <tr>
                            <th>Invoice No</th>
                            <th>Date</th>
                            <th>Customer</th>
                            <th>Technician</th>
                            <th>Sales Person</th>
                            <th>Total</th>
                            <th>Paid</th>
                            <th>Balance</th>
                            <th>Payment Status</th>
                            <th>Invoice Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rows as $row): ?>
                            <tr>
                                <td><?php echo htmlspecialchars($row['invoice_no']); ?></td>
                                <td><?php echo htmlspecialchars($row['invoice_date']); ?></td>
                                <td><?php echo htmlspecialchars($row['customer_name'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['technician_name'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['sales_person_name'] ?? '-'); ?></td>
                                <td><?php echo number_format((float)$row['total_amount'], 2); ?></td>
                                <td><?php echo number_format((float)($row['paid_amount'] ?? 0), 2); ?></td>
                                <td><?php echo number_format((float)($row['balance_amount'] ?? $row['total_amount']), 2); ?></td>
                                <td><?php echo paymentBadge($row['payment_status'] ?? 'unpaid'); ?></td>
                                <td><?php echo invoiceStatusBadge($row['invoice_status'] ?? 'pending_approval'); ?></td>
                                <td>
                                    <a href="invoice_view.php?id=<?php echo $row['id']; ?>" class="btn btn-xs btn-info">View</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>
</div>

<script src="../bower_components/datatables.net/js/jquery.dataTables.min.js"></script>
<script src="../bower_components/datatables.net-bs/js/dataTables.bootstrap.min.js"></script>
<script>
$(function () {
    $('#invoiceTable').DataTable({
        responsive: true,
        autoWidth: false,
        pageLength: 10,
        order: [[1, 'desc']]
    });
});
</script>

<?php include "../includes/footer.php"; ?>