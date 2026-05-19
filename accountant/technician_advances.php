<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant', 'manager']);
require_once "../config/db.php";

$pageTitle = "Technician Advances";

$success = $_SESSION['success'] ?? '';
$error   = $_SESSION['error'] ?? '';
unset($_SESSION['success'], $_SESSION['error']);

$date_from = trim($_GET['date_from'] ?? '');
$date_to = trim($_GET['date_to'] ?? '');
$business_unit = trim($_GET['business_unit'] ?? '');
$approval_status = trim($_GET['approval_status'] ?? '');
$technician_id = isset($_GET['technician_id']) ? (int)$_GET['technician_id'] : 0;

$technicians = [];
$rows = [];

try {
    $stmt = $pdo->query("SELECT id, full_name FROM users ORDER BY full_name ASC");
    $technicians = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $error = $e->getMessage();
}

try {
    $sql = "
        SELECT
            ta.*,
            u.full_name AS technician_name,
            ba.account_name,
            ba.bank_name,
            cu.full_name AS created_by_name,
            au.full_name AS approved_by_name
        FROM technician_advances ta
        LEFT JOIN users u ON u.id = ta.technician_id
        LEFT JOIN bank_accounts ba ON ba.id = ta.account_id
        LEFT JOIN users cu ON cu.id = ta.created_by
        LEFT JOIN users au ON au.id = ta.approved_by
        WHERE 1=1
    ";
    $params = [];

    if ($date_from !== '') {
        $sql .= " AND ta.collection_date >= ? ";
        $params[] = $date_from;
    }
    if ($date_to !== '') {
        $sql .= " AND ta.collection_date <= ? ";
        $params[] = $date_to;
    }
    if ($business_unit !== '') {
        $sql .= " AND ta.business_unit = ? ";
        $params[] = $business_unit;
    }
    if ($approval_status !== '') {
        $sql .= " AND ta.approval_status = ? ";
        $params[] = $approval_status;
    }
    if ($technician_id > 0) {
        $sql .= " AND ta.technician_id = ? ";
        $params[] = $technician_id;
    }

    $sql .= " ORDER BY ta.id DESC ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $error = $e->getMessage();
}

function approvalBadge($status) {
    $status = strtolower(trim((string)$status));
    if ($status === 'approved') return '<span class="label label-success">Approved</span>';
    if ($status === 'pending') return '<span class="label label-warning">Pending</span>';
    if ($status === 'rejected') return '<span class="label label-danger">Rejected</span>';
    return '<span class="label label-default">' . htmlspecialchars($status) . '</span>';
}

function allocationBadge($status) {
    $status = strtolower(trim((string)$status));
    if ($status === 'fully_allocated') return '<span class="label label-success">Fully Allocated</span>';
    if ($status === 'partial') return '<span class="label label-info">Partial</span>';
    if ($status === 'unallocated') return '<span class="label label-warning">Unallocated</span>';
    return '<span class="label label-default">' . htmlspecialchars($status) . '</span>';
}

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<link rel="stylesheet" href="../bower_components/datatables.net-bs/css/dataTables.bootstrap.min.css">
<div class="content-wrapper">
    <section class="content-header">
        <h1>Technician Advances</h1>
    </section>

    <section class="content">
        <?php if ($success): ?><div class="alert alert-success alert-dismissible"><button type="button" class="close" data-dismiss="alert">&times;</button><?php echo htmlspecialchars($success); ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-danger alert-dismissible"><button type="button" class="close" data-dismiss="alert">&times;</button><?php echo htmlspecialchars($error); ?></div><?php endif; ?>

        <div class="box box-primary">
            <div class="box-header with-border">
                <h3 class="box-title">Filters</h3>
                <div class="box-tools pull-right">
                    <a href="technician_advance_create.php" class="btn btn-primary btn-sm"><i class="fa fa-plus"></i> Add Advance</a>
                </div>
            </div>

            <form method="get">
                <div class="box-body">
                    <div class="row">
                        <div class="col-md-2"><label>Date From</label><input type="date" name="date_from" class="form-control" value="<?php echo htmlspecialchars($date_from); ?>"></div>
                        <div class="col-md-2"><label>Date To</label><input type="date" name="date_to" class="form-control" value="<?php echo htmlspecialchars($date_to); ?>"></div>
                        <div class="col-md-2"><label>Business Unit</label><select name="business_unit" class="form-control"><option value="">All</option><option value="Lesotech" <?php echo $business_unit === 'Lesotech' ? 'selected' : ''; ?>>Lesotech</option><option value="Personal" <?php echo $business_unit === 'Personal' ? 'selected' : ''; ?>>Personal</option></select></div>
                        <div class="col-md-2"><label>Approval</label><select name="approval_status" class="form-control"><option value="">All</option><option value="pending" <?php echo $approval_status === 'pending' ? 'selected' : ''; ?>>Pending</option><option value="approved" <?php echo $approval_status === 'approved' ? 'selected' : ''; ?>>Approved</option><option value="rejected" <?php echo $approval_status === 'rejected' ? 'selected' : ''; ?>>Rejected</option></select></div>
                        <div class="col-md-2"><label>Technician</label><select name="technician_id" class="form-control"><option value="">All</option><?php foreach ($technicians as $t): ?><option value="<?php echo (int)$t['id']; ?>" <?php echo $technician_id === (int)$t['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($t['full_name']); ?></option><?php endforeach; ?></select></div>
                        <div class="col-md-2" style="margin-top:25px;"><button type="submit" class="btn btn-primary">Filter</button> <a href="technician_advances.php" class="btn btn-default">Reset</a></div>
                    </div>
                </div>
            </form>
        </div>

        <div class="box box-success">
            <div class="box-header with-border"><h3 class="box-title">Advance Records</h3></div>
            <div class="box-body">
                <table id="advancesTable" class="table table-bordered table-striped">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Date</th>
                            <th>Technician</th>
                            <th>Amount</th>
                            <th>Allocated</th>
                            <th>Balance</th>
                            <th>Account</th>
                            <th>Business Unit</th>
                            <th>Approval</th>
                            <th>Ledger</th>
                            <th>Allocation</th>
                            <th style="width:240px;">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rows as $row): ?>
                            <tr>
                                <td><?php echo (int)$row['id']; ?></td>
                                <td><?php echo htmlspecialchars($row['collection_date']); ?></td>
                                <td><?php echo htmlspecialchars($row['technician_name'] ?? '-'); ?></td>
                                <td><?php echo number_format((float)$row['amount'], 2); ?></td>
                                <td><?php echo number_format((float)$row['allocated_amount'], 2); ?></td>
                                <td><?php echo number_format((float)$row['balance_amount'], 2); ?></td>
                                <td><?php echo htmlspecialchars(($row['account_name'] ?? '-') . ' - ' . ($row['bank_name'] ?? '')); ?></td>
                                <td><?php echo htmlspecialchars($row['business_unit'] ?? '-'); ?></td>
                                <td><?php echo approvalBadge($row['approval_status'] ?? 'pending'); ?></td>
                                <td><?php echo ((int)($row['ledger_posted'] ?? 0) === 1) ? '<span class="label label-success">Posted</span>' : '<span class="label label-default">Not Posted</span>'; ?></td>
                                <td><?php echo allocationBadge($row['allocation_status'] ?? 'unallocated'); ?></td>
                                <td>
                                    <?php if (($row['approval_status'] ?? 'pending') === 'pending'): ?>
                                        <a href="technician_advance_approve.php?id=<?php echo (int)$row['id']; ?>&action=approve" class="btn btn-success btn-xs" onclick="return confirm('Approve this advance?');"><i class="fa fa-check"></i> Approve</a>
                                        <a href="technician_advance_approve.php?id=<?php echo (int)$row['id']; ?>&action=reject" class="btn btn-warning btn-xs" onclick="return confirm('Reject this advance?');"><i class="fa fa-times"></i> Reject</a>
                                    <?php endif; ?>
                                    <a href="technician_advance_edit.php?id=<?php echo (int)$row['id']; ?>" class="btn btn-primary btn-xs"><i class="fa fa-pencil"></i> Edit</a>
                                    <a href="technician_advance_delete.php?id=<?php echo (int)$row['id']; ?>" class="btn btn-danger btn-xs" onclick="return confirm('Delete this advance?');"><i class="fa fa-trash"></i> Delete</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr>
                            <th>ID</th><th>Date</th><th>Technician</th><th>Amount</th><th>Allocated</th><th>Balance</th><th>Account</th><th>Business Unit</th><th>Approval</th><th>Ledger</th><th>Allocation</th><th>Action</th>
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
        $('#advancesTable').DataTable({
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
