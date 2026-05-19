<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant', 'manager']);
require_once "../config/db.php";

$pageTitle = "Cash Transfers";

$success = $_SESSION['success'] ?? '';
$error   = $_SESSION['error'] ?? '';
unset($_SESSION['success'], $_SESSION['error']);

$rows = [];

try {
    $stmt = $pdo->query("
        SELECT 
            ct.*,
            fa.account_name AS from_account_name,
            ta.account_name AS to_account_name,
            u1.full_name AS done_by_name,
            u2.full_name AS approved_by_name
        FROM cash_transfers ct
        LEFT JOIN bank_accounts fa ON fa.id = ct.from_account_id
        LEFT JOIN bank_accounts ta ON ta.id = ct.to_account_id
        LEFT JOIN users u1 ON u1.id = ct.done_by
        LEFT JOIN users u2 ON u2.id = ct.approved_by
        ORDER BY ct.id DESC
    ");
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $error = $e->getMessage();
}

function transferStatusBadge($status)
{
    $status = strtolower(trim((string)$status));

    if ($status === 'approved') {
        return '<span class="label label-success">Approved</span>';
    }

    if ($status === 'pending') {
        return '<span class="label label-warning">Pending</span>';
    }

    if ($status === 'rejected') {
        return '<span class="label label-danger">Rejected</span>';
    }

    return '<span class="label label-default">' . htmlspecialchars($status) . '</span>';
}

include "../includes/header.php";
include "../includes/sidebar.php";
?>

<link rel="stylesheet" href="../bower_components/datatables.net-bs/css/dataTables.bootstrap.min.css">

<div class="content-wrapper">
    <section class="content-header">
        <h1>Cash Transfers</h1>
        <ol class="breadcrumb">
            <li><a href="index.php"><i class="fa fa-dashboard"></i> Home</a></li>
            <li class="active">Cash Transfers</li>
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

        <div class="box box-primary">
            <div class="box-header with-border">
                <h3 class="box-title">Transfer Records</h3>
                <div class="box-tools pull-right">
                    <a href="cash_transfer_create.php" class="btn btn-primary btn-sm">
                        <i class="fa fa-plus"></i> Add Transfer
                    </a>
                </div>
            </div>

            <div class="box-body">
                <table id="cashTransfersTable" class="table table-bordered table-striped">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Date</th>
                            <th>From Account</th>
                            <th>To Account</th>
                            <th>Amount</th>
                            <th>Reference No</th>
                            <th>Business Unit</th>
                            <th>Done By</th>
                            <th>Approved By</th>
                            <th>Status</th>
                            <th style="width:220px;">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!empty($rows)): ?>
                            <?php foreach ($rows as $row): ?>
                                <tr>
                                    <td><?php echo (int)$row['id']; ?></td>
                                    <td><?php echo htmlspecialchars($row['transfer_date'] ?? '-'); ?></td>
                                    <td><?php echo htmlspecialchars($row['from_account_name'] ?? 'N/A'); ?></td>
                                    <td><?php echo htmlspecialchars($row['to_account_name'] ?? 'N/A'); ?></td>
                                    <td><?php echo number_format((float)($row['amount'] ?? 0), 2); ?></td>
                                    <td><?php echo htmlspecialchars($row['reference_no'] ?? '-'); ?></td>
                                    <td><?php echo htmlspecialchars($row['business_unit'] ?? '-'); ?></td>
                                    <td><?php echo htmlspecialchars($row['done_by_name'] ?? '-'); ?></td>
                                    <td><?php echo htmlspecialchars($row['approved_by_name'] ?? '-'); ?></td>
                                    <td><?php echo transferStatusBadge($row['approval_status'] ?? 'pending'); ?></td>
                                    <td>
                                        <?php if (($row['approval_status'] ?? '') !== 'approved'): ?>
                                            <a href="cash_transfer_approve.php?id=<?php echo (int)$row['id']; ?>"
                                               class="btn btn-success btn-xs"
                                               onclick="return confirm('Approve this transfer?');">
                                                <i class="fa fa-check"></i> Approve
                                            </a>
                                        <?php endif; ?>

                                        <a href="cash_transfer_edit.php?id=<?php echo (int)$row['id']; ?>" class="btn btn-primary btn-xs">
                                            <i class="fa fa-pencil"></i> Edit
                                        </a>

                                        <a href="cash_transfer_delete.php?id=<?php echo (int)$row['id']; ?>"
                                           class="btn btn-danger btn-xs"
                                           onclick="return confirm('Delete this transfer?');">
                                            <i class="fa fa-trash"></i> Delete
                                        </a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="11" class="text-center">No transfer records found.</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                    <tfoot>
                        <tr>
                            <th>ID</th>
                            <th>Date</th>
                            <th>From Account</th>
                            <th>To Account</th>
                            <th>Amount</th>
                            <th>Reference No</th>
                            <th>Business Unit</th>
                            <th>Done By</th>
                            <th>Approved By</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>
    </section>
</div>

<script src="../bower_components/datatables.net/js/jquery.dataTables.min.js"></script>
<script src="../bower_components/datatables.net-bs/js/dataTables.bootstrap.min.js"></script>

<script>
$(function () {
    $('#cashTransfersTable').DataTable({
        paging: true,
        lengthChange: true,
        searching: true,
        ordering: true,
        info: true,
        autoWidth: false,
        pageLength: 10,
        order: [[0, 'desc']]
    });
});
</script>

<?php include "../includes/footer.php"; ?>