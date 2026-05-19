<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant', 'manager']);
require_once "../config/db.php";

$pageTitle = "Assets";
$success = $_SESSION['success'] ?? '';
$error = $_SESSION['error'] ?? '';
unset($_SESSION['success'], $_SESSION['error']);

$rows = [];
$assetCols = [];

try {
    $stmt = $pdo->query("SHOW COLUMNS FROM assets");
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $col) {
        $assetCols[$col['Field']] = true;
    }

    $selectParts = [
        "a.*",
        "ac.category_name",
        "coa.account_name AS asset_account_name",
        "eca.account_name AS expense_account_name",
        "ba.account_name AS payment_account_name",
        "u1.full_name AS created_by_name"
    ];

    if (isset($assetCols['approved_by'])) {
        $selectParts[] = "u2.full_name AS approved_by_name";
    } else {
        $selectParts[] = "NULL AS approved_by_name";
    }

    if (!isset($assetCols['approval_status'])) {
        $selectParts[] = "'pending' AS approval_status";
    }

    if (!isset($assetCols['business_unit'])) {
        $selectParts[] = "'' AS business_unit";
    }

    $sql = "
        SELECT
            " . implode(",\n            ", $selectParts) . "
        FROM assets a
        LEFT JOIN asset_categories ac ON ac.id = a.asset_category_id
        LEFT JOIN chart_of_accounts coa ON coa.id = a.asset_account_id
        LEFT JOIN chart_of_accounts eca ON eca.id = a.expense_account_id
        LEFT JOIN bank_accounts ba ON ba.id = a.payment_account_id
        LEFT JOIN users u1 ON u1.id = a.created_by
    ";

    if (isset($assetCols['approved_by'])) {
        $sql .= "\nLEFT JOIN users u2 ON u2.id = a.approved_by";
    }

    $sql .= "\nORDER BY a.id DESC";

    $stmt = $pdo->query($sql);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $error = $e->getMessage();
}

function approvalBadge($status)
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
        <h1>Assets</h1>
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
                <h3 class="box-title">Asset Records</h3>
                <div class="box-tools pull-right">
                    <a href="asset_create.php" class="btn btn-primary btn-sm"><i class="fa fa-plus"></i> Add Asset</a>
                </div>
            </div>

            <div class="box-body">
                <table id="assetsTable" class="table table-bordered table-striped">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Code</th>
                            <th>Name</th>
                            <th>Category</th>
                            <th>Purchase Price</th>
                            <th>Payment Account</th>
                            <th>Business Unit</th>
                            <th>Purchase Date</th>
                            <th>Approval</th>
                            <th>Approved By</th>
                            <th style="width:230px;">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rows as $row): ?>
                            <tr>
                                <td><?php echo (int)$row['id']; ?></td>
                                <td><?php echo htmlspecialchars($row['asset_code'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['asset_name'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['category_name'] ?? '-'); ?></td>
                                <td><?php echo number_format((float)($row['purchase_price'] ?? 0), 2); ?></td>
                                <td><?php echo htmlspecialchars($row['payment_account_name'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['business_unit'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['purchase_date'] ?? '-'); ?></td>
                                <td><?php echo approvalBadge($row['approval_status'] ?? 'pending'); ?></td>
                                <td><?php echo htmlspecialchars($row['approved_by_name'] ?? '-'); ?></td>
                                <td>
                                    <?php if (($row['approval_status'] ?? 'pending') !== 'approved'): ?>
                                        <a href="asset_approve.php?id=<?php echo (int)$row['id']; ?>" class="btn btn-success btn-xs" onclick="return confirm('Approve this asset purchase?');">
                                            <i class="fa fa-check"></i> Approve
                                        </a>
                                    <?php endif; ?>

                                    <a href="asset_edit.php?id=<?php echo (int)$row['id']; ?>" class="btn btn-primary btn-xs">
                                        <i class="fa fa-pencil"></i> Edit
                                    </a>

                                    <a href="asset_delete.php?id=<?php echo (int)$row['id']; ?>" class="btn btn-danger btn-xs" onclick="return confirm('Delete this asset?');">
                                        <i class="fa fa-trash"></i> Delete
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr>
                            <th>ID</th>
                            <th>Code</th>
                            <th>Name</th>
                            <th>Category</th>
                            <th>Purchase Price</th>
                            <th>Payment Account</th>
                            <th>Business Unit</th>
                            <th>Purchase Date</th>
                            <th>Approval</th>
                            <th>Approved By</th>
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
    $('#assetsTable').DataTable({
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