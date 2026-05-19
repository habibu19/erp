<?php
require_once "../includes/auth.php";
requireRole(['accountant', 'admin', 'manager']);
require_once "../config/db.php";

$pageTitle = "Daily Collections";

$sql = "
    SELECT 
        dc.*,
        c.customer_name,
        ba.account_name,
        coa.account_name AS income_account_name,
        u.full_name AS received_by_name,
        i.invoice_no,
        s.id AS subscription_exists
    FROM daily_collections dc
    LEFT JOIN customers c ON c.id = dc.customer_id
    LEFT JOIN bank_accounts ba ON ba.id = dc.account_id
    LEFT JOIN chart_of_accounts coa ON coa.id = dc.income_account_id
    LEFT JOIN users u ON u.id = dc.received_by
    LEFT JOIN invoices i ON i.id = dc.invoice_id
    LEFT JOIN subscriptions s ON s.id = dc.reference_id AND dc.source_type = 'subscription'
    ORDER BY dc.id DESC
";

$stmt = $pdo->query($sql);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

include "../includes/header.php";
include "../includes/sidebar.php";

$success = $_SESSION['success'] ?? '';
$error   = $_SESSION['error'] ?? '';
unset($_SESSION['success'], $_SESSION['error']);

function sourceBadge($source)
{
    $source = strtolower(trim((string)$source));
    if ($source === 'invoice') return '<span class="label label-primary">Invoice</span>';
    if ($source === 'subscription') return '<span class="label label-success">Subscription</span>';
    if ($source === 'other') return '<span class="label label-warning">Other</span>';
    return '<span class="label label-default">' . htmlspecialchars($source ?: '-') . '</span>';
}
?>

<link rel="stylesheet" href="../bower_components/datatables.net-bs/css/dataTables.bootstrap.min.css">

<div class="content-wrapper">
    <section class="content-header">
        <h1>Daily Collections <small>Manage collection records</small></h1>
        <ol class="breadcrumb">
            <li><a href="index.php"><i class="fa fa-dashboard"></i> Home</a></li>
            <li class="active">Daily Collections</li>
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
                <h3 class="box-title">Collection Records</h3>
                <div class="box-tools pull-right">
                    <a href="daily_collection_create.php" class="btn btn-primary btn-sm">
                        <i class="fa fa-plus"></i> Add New Collection
                    </a>
                </div>
            </div>

            <div class="box-body table-responsive">
                <table id="collectionsTable" class="table table-bordered table-striped">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Date</th>
                            <th>Source</th>
                            <th>Invoice</th>
                            <th>Customer</th>
                            <th>Account</th>
                            <th>Income A/C</th>
                            <th>Business Unit</th>
                            <th>Amount</th>
                            <th>Received By</th>
                            <th>Notes</th>
                            <th style="width:170px;">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rows as $row): ?>
                            <tr>
                                <td><?php echo (int)$row['id']; ?></td>
                                <td><?php echo htmlspecialchars($row['collection_date']); ?></td>
                                <td><?php echo sourceBadge($row['source_type']); ?></td>
                                <td><?php echo htmlspecialchars($row['invoice_no'] ?? ($row['invoice_id'] ?: '-')); ?></td>
                                <td><?php echo htmlspecialchars($row['customer_name'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['account_name'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['income_account_name'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['business_unit']); ?></td>
                                <td><?php echo number_format((float)$row['amount'], 2); ?></td>
                                <td><?php echo htmlspecialchars($row['received_by_name'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['notes'] ?? '-'); ?></td>
                                <td>
                                    <a href="daily_collection_edit.php?id=<?php echo (int)$row['id']; ?>" class="btn btn-primary btn-xs">
                                        <i class="fa fa-pencil"></i> Edit
                                    </a>
                                    <a href="daily_collection_delete.php?id=<?php echo (int)$row['id']; ?>" class="btn btn-danger btn-xs" onclick="return confirm('Una uhakika unataka kufuta collection hii? Ledger itareverse amount kwenye account husika.');">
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
                            <th>Source</th>
                            <th>Invoice</th>
                            <th>Customer</th>
                            <th>Account</th>
                            <th>Income A/C</th>
                            <th>Business Unit</th>
                            <th>Amount</th>
                            <th>Received By</th>
                            <th>Notes</th>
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
});
</script>

<?php include "../includes/footer.php"; ?>
