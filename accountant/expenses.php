<?php
require_once "../includes/auth.php";
requireRole(['accountant', 'admin', 'manager']);
require_once "../config/db.php";

$pageTitle = "Expenses";

$stmt = $pdo->query("\n    SELECT \n        e.*,\n        ec.category_name,\n        ba.account_name\n    FROM expenses e\n    LEFT JOIN expense_categories ec ON e.category_id = ec.id\n    LEFT JOIN bank_accounts ba ON e.account_id = ba.id\n    ORDER BY e.id DESC\n");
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

<div class="content-wrapper">
    <section class="content-header">
        <h1>Expenses</h1>
    </section>

    <section class="content">
        <?php if ($success): ?>
            <div class="alert alert-success"><?php echo htmlspecialchars($success); ?></div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>

        <div class="box box-primary">
            <div class="box-header with-border">
                <h3 class="box-title">Expense Records</h3>
                <div class="box-tools pull-right">
                    <a href="expense_create.php" class="btn btn-primary btn-sm"><i class="fa fa-plus"></i> Add New</a>
                </div>
            </div>

            <div class="box-body table-responsive">
                <table id="expensesTable" class="table table-bordered table-striped">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Date</th>
                            <th>Title</th>
                            <th>Category</th>
                            <th>Description</th>
                            <th>Account</th>
                            <th>Business Unit</th>
                            <th>Amount</th>
                            <th>Payment Method</th>
                            <th>Status</th>
                            <th width="170">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($rows): ?>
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
                                        <a href="expense_edit.php?id=<?php echo (int)$row['id']; ?>" class="btn btn-primary btn-xs"><i class="fa fa-pencil"></i> Edit</a>
                                        <a href="expense_delete.php?id=<?php echo (int)$row['id']; ?>" class="btn btn-danger btn-xs" onclick="return confirm('Una uhakika unataka kufuta expense hii? Salio litarudishwa kupitia ledger reversal.');"><i class="fa fa-trash"></i> Delete</a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr><td colspan="11" class="text-center">No records found</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>
</div>

<?php include "../includes/footer.php"; ?>
