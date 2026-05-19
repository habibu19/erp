<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant', 'manager']);
require_once "../config/db.php";

$pageTitle = "Loans";
$success = $_SESSION['success'] ?? '';
$error = $_SESSION['error'] ?? '';
unset($_SESSION['success'], $_SESSION['error']);

$rows = [];
try {
    $stmt = $pdo->query("
        SELECT
            l.*,
            ba.account_name,
            coa.account_name AS loan_account_name,
            u1.full_name AS issued_by_name,
            u2.full_name AS approved_by_name
        FROM loans l
        LEFT JOIN bank_accounts ba ON ba.id = l.account_id
        LEFT JOIN chart_of_accounts coa ON coa.id = l.loan_account_id
        LEFT JOIN users u1 ON u1.id = l.issued_by
        LEFT JOIN users u2 ON u2.id = l.approved_by
        ORDER BY l.id DESC
    ");
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $error = $e->getMessage();
}

function approvalBadge($status) {
    $status = strtolower(trim((string)$status));
    if ($status === 'approved') return '<span class="label label-success">Approved</span>';
    if ($status === 'pending') return '<span class="label label-warning">Pending</span>';
    if ($status === 'rejected') return '<span class="label label-danger">Rejected</span>';
    return '<span class="label label-default">'.htmlspecialchars($status).'</span>';
}

function loanStatusBadge($status) {
    $status = strtolower(trim((string)$status));
    if ($status === 'active') return '<span class="label label-success">Active</span>';
    if ($status === 'paid') return '<span class="label label-primary">Paid</span>';
    if ($status === 'defaulted') return '<span class="label label-danger">Defaulted</span>';
    if ($status === 'cancelled') return '<span class="label label-default">Cancelled</span>';
    if ($status === 'pending') return '<span class="label label-warning">Pending</span>';
    return '<span class="label label-default">'.htmlspecialchars($status).'</span>';
}

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<link rel="stylesheet" href="../bower_components/datatables.net-bs/css/dataTables.bootstrap.min.css">
<div class="content-wrapper">
    <section class="content-header">
        <h1>Loans</h1>
    </section>
    <section class="content">
        <?php if ($success): ?><div class="alert alert-success alert-dismissible"><button type="button" class="close" data-dismiss="alert">&times;</button><?php echo htmlspecialchars($success); ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-danger alert-dismissible"><button type="button" class="close" data-dismiss="alert">&times;</button><?php echo htmlspecialchars($error); ?></div><?php endif; ?>

        <div class="box box-primary">
            <div class="box-header with-border">
                <h3 class="box-title">Loan Records</h3>
                <div class="box-tools pull-right">
                    <a href="loan_create.php" class="btn btn-primary btn-sm"><i class="fa fa-plus"></i> Add Loan</a>
                </div>
            </div>
            <div class="box-body">
                <table id="loansTable" class="table table-bordered table-striped">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Borrower</th>
                            <th>Phone</th>
                            <th>Type</th>
                            <th>Account</th>
                            <th>Amount</th>
                            <th>Paid</th>
                            <th>Issue Date</th>
                            <th>Due Date</th>
                            <th>Loan Status</th>
                            <th>Approval</th>
                            <th style="width:260px;">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($rows as $row): ?>
                        <tr>
                            <td><?php echo (int)$row['id']; ?></td>
                            <td><?php echo htmlspecialchars($row['borrower_name']); ?></td>
                            <td><?php echo htmlspecialchars($row['borrower_phone'] ?? '-'); ?></td>
                            <td><?php echo htmlspecialchars($row['borrower_type'] ?? '-'); ?></td>
                            <td><?php echo htmlspecialchars($row['account_name'] ?? '-'); ?></td>
                            <td><?php echo number_format((float)$row['amount'], 2); ?></td>
                            <td><?php echo number_format((float)$row['paid_amount'], 2); ?></td>
                            <td><?php echo htmlspecialchars($row['issue_date']); ?></td>
                            <td><?php echo htmlspecialchars($row['due_date'] ?? '-'); ?></td>
                            <td><?php echo loanStatusBadge($row['status'] ?? 'pending'); ?></td>
                            <td><?php echo approvalBadge($row['approval_status'] ?? 'pending'); ?></td>
                            <td>
                                <?php if (($row['approval_status'] ?? 'pending') !== 'approved'): ?>
                                    <a href="loan_approve.php?id=<?php echo (int)$row['id']; ?>" class="btn btn-success btn-xs" onclick="return confirm('Approve this loan?');"><i class="fa fa-check"></i> Approve</a>
                                <?php endif; ?>
                                <a href="loan_edit.php?id=<?php echo (int)$row['id']; ?>" class="btn btn-primary btn-xs"><i class="fa fa-pencil"></i> Edit</a>
                                <a href="loan_payment_create.php?loan_id=<?php echo (int)$row['id']; ?>" class="btn btn-info btn-xs"><i class="fa fa-money"></i> Payment</a>
                                <a href="loan_delete.php?id=<?php echo (int)$row['id']; ?>" class="btn btn-danger btn-xs" onclick="return confirm('Delete this loan?');"><i class="fa fa-trash"></i> Delete</a>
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
$(function(){ $('#loansTable').DataTable({paging:true,lengthChange:true,searching:true,ordering:true,info:true,autoWidth:false,pageLength:10,order:[[0,'desc']]}); });
</script>
<?php include "../includes/footer.php"; ?>
