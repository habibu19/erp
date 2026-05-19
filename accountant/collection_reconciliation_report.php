<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant', 'manager']);
require_once "../config/db.php";

$pageTitle = "Collection Reconciliation Report";

$error = '';
$date_from = trim($_GET['date_from'] ?? '');
$date_to   = trim($_GET['date_to'] ?? '');
$source_type = trim($_GET['source_type'] ?? '');
$account_id = isset($_GET['account_id']) ? (int)$_GET['account_id'] : 0;
$business_unit = trim($_GET['business_unit'] ?? '');

$accounts = [];
$rows = [];
$totalAmount = 0;

try {
    $stmt = $pdo->query("
        SELECT id, account_name
        FROM bank_accounts
        WHERE status='active'
        ORDER BY account_name ASC
    ");
    $accounts = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $error = $e->getMessage();
}

try {
    $sql = "
        SELECT 
            dc.*,
            ba.account_name,
            coa.account_name AS income_account_name,
            c.customer_name,
            u.full_name AS received_by_name
        FROM daily_collections dc
        LEFT JOIN bank_accounts ba ON ba.id = dc.account_id
        LEFT JOIN chart_of_accounts coa ON coa.id = dc.income_account_id
        LEFT JOIN customers c ON c.id = dc.customer_id
        LEFT JOIN users u ON u.id = dc.received_by
        WHERE 1=1
    ";
    $params = [];

    if ($date_from !== '') {
        $sql .= " AND dc.collection_date >= ? ";
        $params[] = $date_from;
    }
    if ($date_to !== '') {
        $sql .= " AND dc.collection_date <= ? ";
        $params[] = $date_to;
    }
    if ($source_type !== '') {
        $sql .= " AND dc.source_type = ? ";
        $params[] = $source_type;
    }
    if ($account_id > 0) {
        $sql .= " AND dc.account_id = ? ";
        $params[] = $account_id;
    }
    if ($business_unit !== '') {
        $sql .= " AND dc.business_unit = ? ";
        $params[] = $business_unit;
    }

    $sql .= " ORDER BY dc.id DESC ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as $row) {
        $totalAmount += (float)$row['amount'];
    }
} catch (Exception $e) {
    $error = $e->getMessage();
}

include "../includes/header.php";
include "../includes/sidebar.php";
?>

<link rel="stylesheet" href="../bower_components/datatables.net-bs/css/dataTables.bootstrap.min.css">

<div class="content-wrapper">
    <section class="content-header">
        <h1>Collection Reconciliation Report</h1>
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
                        <div class="col-md-2"><label>Date From</label><input type="date" name="date_from" class="form-control" value="<?php echo htmlspecialchars($date_from); ?>"></div>
                        <div class="col-md-2"><label>Date To</label><input type="date" name="date_to" class="form-control" value="<?php echo htmlspecialchars($date_to); ?>"></div>
                        <div class="col-md-2"><label>Source Type</label><select name="source_type" class="form-control"><option value="">All</option><option value="invoice" <?php echo $source_type === 'invoice' ? 'selected' : ''; ?>>Invoice</option><option value="subscription" <?php echo $source_type === 'subscription' ? 'selected' : ''; ?>>Subscription</option><option value="other" <?php echo $source_type === 'other' ? 'selected' : ''; ?>>Other</option></select></div>
                        <div class="col-md-2"><label>Account</label><select name="account_id" class="form-control"><option value="">All Accounts</option><?php foreach ($accounts as $acc): ?><option value="<?php echo (int)$acc['id']; ?>" <?php echo $account_id === (int)$acc['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($acc['account_name']); ?></option><?php endforeach; ?></select></div>
                        <div class="col-md-2"><label>Business Unit</label><select name="business_unit" class="form-control"><option value="">All</option><option value="Lesotech" <?php echo $business_unit === 'Lesotech' ? 'selected' : ''; ?>>Lesotech</option><option value="Personal" <?php echo $business_unit === 'Personal' ? 'selected' : ''; ?>>Personal</option></select></div>
                        <div class="col-md-2" style="margin-top:25px;"><button type="submit" class="btn btn-primary">Filter</button> <a href="collection_reconciliation_report.php" class="btn btn-default">Reset</a></div>
                    </div>
                </div>
            </form>
        </div>

        <div class="box box-success">
            <div class="box-header with-border">
                <h3 class="box-title">Collections</h3>
                <div class="box-tools pull-right"><strong>Total: <?php echo number_format($totalAmount, 2); ?></strong></div>
            </div>
            <div class="box-body">
                <table id="collectionsTable" class="table table-bordered table-striped">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Date</th>
                            <th>Business Unit</th>
                            <th>Source Type</th>
                            <th>Reference ID</th>
                            <th>Customer</th>
                            <th>Account</th>
                            <th>Income Account</th>
                            <th>Amount</th>
                            <th>Received By</th>
                            <th>Notes</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rows as $row): ?>
                            <tr>
                                <td><?php echo (int)$row['id']; ?></td>
                                <td><?php echo htmlspecialchars($row['collection_date']); ?></td>
                                <td><?php echo htmlspecialchars($row['business_unit'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['source_type']); ?></td>
                                <td><?php echo htmlspecialchars((string)($row['reference_id'] ?? $row['invoice_id'] ?? '-')); ?></td>
                                <td><?php echo htmlspecialchars($row['customer_name'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['account_name'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['income_account_name'] ?? '-'); ?></td>
                                <td><?php echo number_format((float)$row['amount'], 2); ?></td>
                                <td><?php echo htmlspecialchars($row['received_by_name'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['notes'] ?? '-'); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr>
                            <th>ID</th>
                            <th>Date</th>
                            <th>Business Unit</th>
                            <th>Source Type</th>
                            <th>Reference ID</th>
                            <th>Customer</th>
                            <th>Account</th>
                            <th>Income Account</th>
                            <th>Amount</th>
                            <th>Received By</th>
                            <th>Notes</th>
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
        $('#collectionsTable').DataTable({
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