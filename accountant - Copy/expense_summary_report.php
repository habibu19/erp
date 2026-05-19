<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant', 'manager']);
require_once "../config/db.php";

$pageTitle = "Expense Summary Report";

$error = '';
$date_from = trim($_GET['date_from'] ?? '');
$date_to   = trim($_GET['date_to'] ?? '');
$account_id = isset($_GET['account_id']) ? (int)$_GET['account_id'] : 0;
$business_unit = trim($_GET['business_unit'] ?? '');

$accounts = [];
$rows = [];
$totalAmount = 0;

try {
    $stmt = $pdo->query("SELECT id, account_name FROM bank_accounts WHERE status='active' ORDER BY account_name ASC");
    $accounts = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $error = $e->getMessage();
}

try {
    $sql = "
        SELECT 
            e.*,
            ec.category_name,
            ba.account_name,
            u.full_name AS recorded_by_name
        FROM expenses e
        LEFT JOIN expense_categories ec ON ec.id = e.category_id
        LEFT JOIN bank_accounts ba ON ba.id = e.account_id
        LEFT JOIN users u ON u.id = e.recorded_by
        WHERE 1=1
    ";
    $params = [];

    if ($date_from !== '') {
        $sql .= " AND e.expense_date >= ? ";
        $params[] = $date_from;
    }
    if ($date_to !== '') {
        $sql .= " AND e.expense_date <= ? ";
        $params[] = $date_to;
    }
    if ($account_id > 0) {
        $sql .= " AND e.account_id = ? ";
        $params[] = $account_id;
    }
    if ($business_unit !== '') {
        $sql .= " AND e.business_unit = ? ";
        $params[] = $business_unit;
    }

    $sql .= " ORDER BY e.id DESC ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as $row) {
        $totalAmount += (float)$row['amount'];
    }
} catch (Exception $e) {
    $error = $e->getMessage();
}

function expenseStatusBadge($status)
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
        <h1>Expense Summary Report</h1>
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
                        <div class="col-md-3"><label>Account</label><select name="account_id" class="form-control"><option value="">All Accounts</option><?php foreach ($accounts as $acc): ?><option value="<?php echo (int)$acc['id']; ?>" <?php echo $account_id === (int)$acc['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($acc['account_name']); ?></option><?php endforeach; ?></select></div>
                        <div class="col-md-3"><label>Business Unit</label><select name="business_unit" class="form-control"><option value="">All</option><option value="Lesotech" <?php echo $business_unit === 'Lesotech' ? 'selected' : ''; ?>>Lesotech</option><option value="Personal" <?php echo $business_unit === 'Personal' ? 'selected' : ''; ?>>Personal</option></select></div>
                        <div class="col-md-12" style="margin-top:10px;"><button type="submit" class="btn btn-primary">Filter</button> <a href="expense_summary_report.php" class="btn btn-default">Reset</a></div>
                    </div>
                </div>
            </form>
        </div>

        <div class="box box-success">
            <div class="box-header with-border">
                <h3 class="box-title">Expenses</h3>
                <div class="box-tools pull-right"><strong>Total: <?php echo number_format($totalAmount, 2); ?></strong></div>
            </div>
            <div class="box-body">
                <table id="expensesReportTable" class="table table-bordered table-striped">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Date</th>
                            <th>Business Unit</th>
                            <th>Title</th>
                            <th>Category</th>
                            <th>Account</th>
                            <th>Amount</th>
                            <th>Status</th>
                            <th>Recorded By</th>
                            <th>Description</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rows as $row): ?>
                            <tr>
                                <td><?php echo (int)$row['id']; ?></td>
                                <td><?php echo htmlspecialchars($row['expense_date']); ?></td>
                                <td><?php echo htmlspecialchars($row['business_unit'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['title']); ?></td>
                                <td><?php echo htmlspecialchars($row['category_name'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['account_name'] ?? '-'); ?></td>
                                <td><?php echo number_format((float)$row['amount'], 2); ?></td>
                                <td><?php echo expenseStatusBadge($row['approval_status'] ?? 'pending'); ?></td>
                                <td><?php echo htmlspecialchars($row['recorded_by_name'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['description'] ?? '-'); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr>
                            <th>ID</th>
                            <th>Date</th>
                            <th>Business Unit</th>
                            <th>Title</th>
                            <th>Category</th>
                            <th>Account</th>
                            <th>Amount</th>
                            <th>Status</th>
                            <th>Recorded By</th>
                            <th>Description</th>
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
        $('#expensesReportTable').DataTable({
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