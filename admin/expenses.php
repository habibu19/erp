<?php
require_once "../includes/auth.php";
requireRole(['accountant', 'admin', 'manager']);
require_once "../config/db.php";

$pageTitle = "Expenses";

$stmt = $pdo->query("
    SELECT 
        e.*,
        ec.category_name,
        ba.account_name
    FROM expenses e
    LEFT JOIN expense_categories ec ON e.category_id = ec.id
    LEFT JOIN bank_accounts ba ON e.account_id = ba.id
    ORDER BY e.id DESC
");
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

include "../includes/header.php";
include "../includes/sidebar.php";

$success = $_SESSION['success'] ?? '';
$error   = $_SESSION['error'] ?? '';
unset($_SESSION['success'], $_SESSION['error']);

function statusBadge($status)
{
    $status = strtolower(trim((string)$status));
    if ($status === 'approved') return '<span class="label label-success">Approved</span>';
    if ($status === 'pending') return '<span class="label label-warning">Pending</span>';
    if ($status === 'rejected') return '<span class="label label-danger">Rejected</span>';
    return '<span class="label label-default">' . htmlspecialchars($status) . '</span>';
}
?>

<link rel="stylesheet" href="../bower_components/datatables.net-bs/css/dataTables.bootstrap.min.css">
<link rel="stylesheet" href="../bower_components/datatables.net-buttons-bs/css/buttons.bootstrap.min.css">

<div class="content-wrapper">
    <section class="content-header">
        <h1>Expenses <small>Manage expense records</small></h1>
        <ol class="breadcrumb">
            <li><a href="index.php"><i class="fa fa-dashboard"></i> Home</a></li>
            <li class="active">Expenses</li>
        </ol>
    </section>

    <section class="content">
        <?php if ($success): ?>
            <div class="alert alert-success alert-dismissible">
                <button type="button" class="close" data-dismiss="alert">&times;</button>
                <?php echo htmlspecialchars($success); ?>
            </div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="alert alert-danger alert-dismissible">
                <button type="button" class="close" data-dismiss="alert">&times;</button>
                <?php echo htmlspecialchars($error); ?>
            </div>
        <?php endif; ?>

        <div class="row">
            <div class="col-xs-12">
                <div class="box box-primary">
                    <div class="box-header with-border">
                        <h3 class="box-title">Expense Records</h3>
                        <div class="box-tools pull-right">
                            <a href="expense_create.php" class="btn btn-primary btn-sm">
                                <i class="fa fa-plus"></i> Add New Expense
                            </a>
                        </div>
                    </div>

                    <div class="box-body">
                        <table id="expensesTable" class="table table-bordered table-striped">
                            <thead>
                                <tr>
                                    <th>ID</th>
                                    <th>Date</th>
                                    <th>Title</th>
                                    <th>Category</th>
                                    <th>Description</th>
                                    <th>Account</th>
                                    <th>Business Unit</th>
                                    <th>Amount</th>
                                    <th>Payment Method</th>
                                    <th>Status</th>
                                    <th style="width:170px;">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($rows as $row): ?>
                                    <tr>
                                        <td><?php echo (int)$row['id']; ?></td>
                                        <td><?php echo htmlspecialchars($row['expense_date']); ?></td>
                                        <td><?php echo htmlspecialchars($row['title']); ?></td>
                                        <td><?php echo htmlspecialchars($row['category_name'] ?? '-'); ?></td>
                                        <td><?php echo htmlspecialchars($row['description']); ?></td>
                                        <td><?php echo htmlspecialchars($row['account_name'] ?? '-'); ?></td>
                                        <td><?php echo htmlspecialchars($row['business_unit']); ?></td>
                                        <td><?php echo number_format((float)$row['amount'], 2); ?></td>
                                        <td><?php echo htmlspecialchars($row['payment_method'] ?? '-'); ?></td>
                                        <td><?php echo statusBadge($row['approval_status']); ?></td>
                                        <td>
                                            <a href="expense_edit.php?id=<?php echo (int)$row['id']; ?>" class="btn btn-primary btn-xs">
                                                <i class="fa fa-pencil"></i> Edit
                                            </a>
                                            <a href="expense_delete.php?id=<?php echo (int)$row['id']; ?>"
                                               class="btn btn-danger btn-xs"
                                               onclick="return confirm('Una uhakika unataka kufuta expense hii? Kama ilikuwa approved, kiasi kitarudi kwenye account kilipotoka.');">
                                                <i class="fa fa-trash"></i> Delete
                                            </a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                            <tfoot>
                                <tr>
                                    <th>ID</th>
                                    <th>Date</th>
                                    <th>Title</th>
                                    <th>Category</th>
                                    <th>Description</th>
                                    <th>Account</th>
                                    <th>Business Unit</th>
                                    <th>Amount</th>
                                    <th>Payment Method</th>
                                    <th>Status</th>
                                    <th>Action</th>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </section>
</div>

<script src="../bower_components/datatables.net/js/jquery.dataTables.min.js"></script>
<script src="../bower_components/datatables.net-bs/js/dataTables.bootstrap.min.js"></script>
<script src="../bower_components/datatables.net-buttons/js/dataTables.buttons.min.js"></script>
<script src="../bower_components/datatables.net-buttons-bs/js/buttons.bootstrap.min.js"></script>
<script src="../bower_components/jszip/dist/jszip.min.js"></script>
<script src="../bower_components/datatables.net-buttons/js/buttons.html5.min.js"></script>
<script src="../bower_components/datatables.net-buttons/js/buttons.print.min.js"></script>

<script>
$(function () {
    $('#expensesTable').DataTable({
        paging: true,
        lengthChange: true,
        searching: true,
        ordering: true,
        info: true,
        autoWidth: false,
        pageLength: 10,
        order: [[0, 'desc']],
        dom: 'Bfrtip',
        buttons: [
            { extend: 'copy',  className: 'btn btn-default btn-sm' },
            { extend: 'csv',   className: 'btn btn-success btn-sm', title: 'Expenses_Report' },
            { extend: 'excel', className: 'btn btn-primary btn-sm', title: 'Expenses_Report' },
            { extend: 'print', className: 'btn btn-warning btn-sm', title: 'Expenses Report' }
        ]
    });
});
</script>

<?php include "../includes/footer.php"; ?>