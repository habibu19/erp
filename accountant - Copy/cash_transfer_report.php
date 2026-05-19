<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant', 'manager']);
require_once "../config/db.php";

$pageTitle = "Cash Transfer Report";

$error = '';
$date_from = trim($_GET['date_from'] ?? '');
$date_to   = trim($_GET['date_to'] ?? '');
$status    = trim($_GET['status'] ?? '');
$business_unit = trim($_GET['business_unit'] ?? '');

$rows = [];
$totalAmount = 0;

try {
    $sql = "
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
        WHERE 1=1
    ";
    $params = [];

    if ($date_from !== '') {
        $sql .= " AND ct.transfer_date >= ? ";
        $params[] = $date_from;
    }
    if ($date_to !== '') {
        $sql .= " AND ct.transfer_date <= ? ";
        $params[] = $date_to;
    }
    if ($status !== '') {
        $sql .= " AND ct.approval_status = ? ";
        $params[] = $status;
    }
    if ($business_unit !== '') {
        $sql .= " AND ct.business_unit = ? ";
        $params[] = $business_unit;
    }

    $sql .= " ORDER BY ct.id DESC ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as $row) {
        $totalAmount += (float)$row['amount'];
    }
} catch (Exception $e) {
    $error = $e->getMessage();
}

function transferStatusBadge($status)
{
    $status = strtolower(trim((string)$status));
    if ($status === 'approved') return '<span class="label label-success">Approved</span>';
    if ($status === 'pending') return '<span class="label label-warning">Pending</span>';
    if ($status === 'rejected') return '<span class="label label-danger">Rejected</span>';
    return '<span class="label label-default">' . htmlspecialchars($status) . '</span>';
}

include "../includes/header.php";
include "../includes/sidebar.php";
?>

<link rel="stylesheet" href="../bower_components/datatables.net-bs/css/dataTables.bootstrap.min.css">

<div class="content-wrapper">
    <section class="content-header">
        <h1>Cash Transfer Report</h1>
    </section>

    <section class="content">
        <?php if ($error): ?>
            <div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>

        <div class="box box-primary">
            <div class="box-header with-border"><h3 class="box-title">Filters</h3></div>
            <form method="get">
                <div class="box-body">
                    <div class="row">
                        <div class="col-md-3"><label>Date From</label><input type="date" name="date_from" class="form-control" value="<?php echo htmlspecialchars($date_from); ?>"></div>
                        <div class="col-md-3"><label>Date To</label><input type="date" name="date_to" class="form-control" value="<?php echo htmlspecialchars($date_to); ?>"></div>
                        <div class="col-md-2"><label>Status</label><select name="status" class="form-control"><option value="">All</option><option value="pending" <?php echo $status === 'pending' ? 'selected' : ''; ?>>Pending</option><option value="approved" <?php echo $status === 'approved' ? 'selected' : ''; ?>>Approved</option><option value="rejected" <?php echo $status === 'rejected' ? 'selected' : ''; ?>>Rejected</option></select></div>
                        <div class="col-md-2"><label>Business Unit</label><select name="business_unit" class="form-control"><option value="">All</option><option value="Lesotech" <?php echo $business_unit === 'Lesotech' ? 'selected' : ''; ?>>Lesotech</option><option value="Personal" <?php echo $business_unit === 'Personal' ? 'selected' : ''; ?>>Personal</option></select></div>
                        <div class="col-md-2" style="margin-top:25px;"><button type="submit" class="btn btn-primary">Filter</button> <a href="cash_transfer_report.php" class="btn btn-default">Reset</a></div>
                    </div>
                </div>
            </form>
        </div>

        <div class="box box-success">
            <div class="box-header with-border">
                <h3 class="box-title">Transfers</h3>
                <div class="box-tools pull-right"><strong>Total: <?php echo number_format($totalAmount, 2); ?></strong></div>
            </div>
            <div class="box-body">
                <table id="cashTransferReportTable" class="table table-bordered table-striped">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Date</th>
                            <th>Business Unit</th>
                            <th>Reference</th>
                            <th>From Account</th>
                            <th>To Account</th>
                            <th>Amount</th>
                            <th>Status</th>
                            <th>Done By</th>
                            <th>Approved By</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rows as $row): ?>
                            <tr>
                                <td><?php echo (int)$row['id']; ?></td>
                                <td><?php echo htmlspecialchars($row['transfer_date']); ?></td>
                                <td><?php echo htmlspecialchars($row['business_unit'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['reference_no'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['from_account_name'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['to_account_name'] ?? '-'); ?></td>
                                <td><?php echo number_format((float)$row['amount'], 2); ?></td>
                                <td><?php echo transferStatusBadge($row['approval_status'] ?? 'pending'); ?></td>
                                <td><?php echo htmlspecialchars($row['done_by_name'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['approved_by_name'] ?? '-'); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr>
                            <th>ID</th>
                            <th>Date</th>
                            <th>Business Unit</th>
                            <th>Reference</th>
                            <th>From Account</th>
                            <th>To Account</th>
                            <th>Amount</th>
                            <th>Status</th>
                            <th>Done By</th>
                            <th>Approved By</th>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>
    </section>
</div>

<?php include "../includes/footer.php"; ?>

<script src="../bower_components/datatables.net/js/jquery.dataTables.min.js"></script>
<script src="../bower_components/datatables.net-bs/js/dataTables.bootstrap.min.js"></script>
<script>
jQuery(function ($) {
    if ($.fn.DataTable) {
        $('#cashTransferReportTable').DataTable({
            paging: true,
            lengthChange: true,
            searching: true,
            ordering: true,
            info: true,
            autoWidth: false,
            pageLength: 10,
            order: [[0, 'desc']]
        });
    }
});
</script>