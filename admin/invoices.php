<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";

$pageTitle = "Invoices";
$success = flash('success');
$error = flash('error');

function badgeClass($status)
{
    $status = strtolower(trim((string)$status));

    if (in_array($status, ['paid', 'approved', 'active', 'completed', 'success'])) {
        return 'label label-success';
    }

    if (in_array($status, ['partial', 'pending', 'pending_approval', 'warning'])) {
        return 'label label-warning';
    }

    if (in_array($status, ['unpaid', 'rejected', 'cancelled', 'failed', 'defaulted'])) {
        return 'label label-danger';
    }

    return 'label label-default';
}

$invoices = [];

try {
    $stmt = $pdo->query("
        SELECT
            i.id,
            i.invoice_no,
            i.invoice_date,
            i.due_date,
            i.total_amount,
            i.paid_amount,
            i.balance_amount,
            i.payment_status,
            i.invoice_status,
            i.reference,
            i.notes,
            c.customer_name,
            tech.full_name AS technician_name,
            sales.full_name AS sales_person_name
        FROM invoices i
        LEFT JOIN customers c ON c.id = i.customer_id
        LEFT JOIN users tech ON tech.id = i.technician_id
        LEFT JOIN users sales ON sales.id = i.sales_person_id
        ORDER BY i.id DESC
    ");
    $invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $error = "Failed to load invoices: " . $e->getMessage();
}

include "../includes/header.php";
include "../includes/sidebar.php";
?>

<link rel="stylesheet" href="../bower_components/datatables.net-bs/css/dataTables.bootstrap.min.css">

<style>
.small-box-tools .btn {
    margin-left: 5px;
}
.invoice-actions .btn {
    margin-right: 4px;
    margin-bottom: 4px;
}
.invoice-actions .btn:last-child {
    margin-right: 0;
}
.table > thead > tr > th,
.table > tbody > tr > td {
    vertical-align: middle !important;
}
.label {
    font-size: 12px;
    padding: 6px 8px;
    display: inline-block;
}
.box-header .box-title {
    font-weight: 600;
}
.content-header h1 {
    font-size: 24px;
    font-weight: 600;
}
</style>

<div class="content-wrapper">
    <section class="content-header">
        <h1>Invoices</h1>
        <ol class="breadcrumb">
            <li><a href="../admin/index.php"><i class="fa fa-dashboard"></i> Home</a></li>
            <li class="active">Invoices</li>
        </ol>
    </section>

    <section class="content">

        <?php if (!empty($success)): ?>
            <div class="alert alert-success alert-dismissible">
                <button type="button" class="close" data-dismiss="alert" aria-hidden="true">&times;</button>
                <?php echo htmlspecialchars($success); ?>
            </div>
        <?php endif; ?>

        <?php if (!empty($error)): ?>
            <div class="alert alert-danger alert-dismissible">
                <button type="button" class="close" data-dismiss="alert" aria-hidden="true">&times;</button>
                <?php echo htmlspecialchars($error); ?>
            </div>
        <?php endif; ?>

        <div class="box box-primary">
            <div class="box-header with-border">
                <h3 class="box-title">All Invoices</h3>

                <div class="box-tools pull-right small-box-tools">
                    <a href="../admin/invoice_create.php" class="btn btn-primary btn-sm">
                        <i class="fa fa-plus"></i> Create Invoice
                    </a>
                    <a href="../admin/invoice_create_for_technician.php" class="btn btn-info btn-sm">
                        <i class="fa fa-user"></i> Create For Technician
                    </a>
                </div>
            </div>

            <div class="box-body">
                <div class="table-responsive">
                    <table id="invoiceTable" class="table table-bordered table-striped table-hover">
                        <thead>
                            <tr>
                                <th>#</th>
                                <th>Invoice No</th>
                                <th>Customer</th>
                                <th>Technician</th>
                                <th>Sales Person</th>
                                <th>Invoice Date</th>
                                <th>Due Date</th>
                                <th>Total</th>
                                <th>Paid</th>
                                <th>Balance</th>
                                <th>Payment Status</th>
                                <th>Invoice Status</th>
                                <th>Reference</th>
                                <th style="min-width:170px;">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($invoices as $row): ?>
                                <tr>
                                    <td><?php echo (int)$row['id']; ?></td>
                                    <td><strong><?php echo htmlspecialchars($row['invoice_no'] ?? '-'); ?></strong></td>
                                    <td><?php echo htmlspecialchars($row['customer_name'] ?? '-'); ?></td>
                                    <td><?php echo htmlspecialchars($row['technician_name'] ?? '-'); ?></td>
                                    <td><?php echo htmlspecialchars($row['sales_person_name'] ?? '-'); ?></td>
                                    <td><?php echo htmlspecialchars($row['invoice_date'] ?? '-'); ?></td>
                                    <td><?php echo htmlspecialchars($row['due_date'] ?? '-'); ?></td>
                                    <td><?php echo number_format((float)($row['total_amount'] ?? 0), 2); ?></td>
                                    <td><?php echo number_format((float)($row['paid_amount'] ?? 0), 2); ?></td>
                                    <td><?php echo number_format((float)($row['balance_amount'] ?? 0), 2); ?></td>
                                    <td>
                                        <span class="<?php echo badgeClass($row['payment_status'] ?? ''); ?>">
                                            <?php echo htmlspecialchars(ucwords(str_replace('_', ' ', $row['payment_status'] ?? '-'))); ?>
                                        </span>
                                    </td>
                                    <td>
                                        <span class="<?php echo badgeClass($row['invoice_status'] ?? ''); ?>">
                                            <?php echo htmlspecialchars(ucwords(str_replace('_', ' ', $row['invoice_status'] ?? '-'))); ?>
                                        </span>
                                    </td>
                                    <td><?php echo htmlspecialchars($row['reference'] ?? '-'); ?></td>
                                    <td class="invoice-actions">
                                        <a href="../admin/invoice_view.php?id=<?php echo (int)$row['id']; ?>" class="btn btn-info btn-xs" title="View">
                                            <i class="fa fa-eye"></i>
                                        </a>

                                        <a href="../admin/invoice_edit.php?id=<?php echo (int)$row['id']; ?>" class="btn btn-primary btn-xs" title="Edit">
                                            <i class="fa fa-edit"></i>
                                        </a>

                                        <?php if (($row['invoice_status'] ?? '') === 'pending_approval'): ?>
                                            <a href="../admin/invoice_approvals.php?id=<?php echo (int)$row['id']; ?>" class="btn btn-success btn-xs" title="Approve">
                                                <i class="fa fa-check"></i>
                                            </a>
                                        <?php endif; ?>

                                        <?php if (file_exists(__DIR__ . '/invoice_print.php')): ?>
                                            <a href="../admin/invoice_print.php?id=<?php echo (int)$row['id']; ?>" class="btn btn-default btn-xs" title="Print" target="_blank">
                                                <i class="fa fa-print"></i>
                                            </a>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

    </section>
</div>

<script src="../bower_components/jquery/dist/jquery.min.js"></script>
<script src="../bower_components/datatables.net/js/jquery.dataTables.min.js"></script>
<script src="../bower_components/datatables.net-bs/js/dataTables.bootstrap.min.js"></script>

<script>
$(function () {
    $('#invoiceTable').DataTable({
        responsive: false,
        autoWidth: false,
        pageLength: 25,
        order: [[0, 'desc']]
    });
});
</script>

<?php include "../includes/footer.php"; ?>