<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($id <= 0) {
    if (function_exists('flash')) {
        flash('error', 'Invalid customer selected.');
    }
    header('Location: customers.php');
    exit;
}

$stmt = $pdo->prepare("SELECT * FROM customers WHERE id = ? LIMIT 1");
$stmt->execute([$id]);
$customer = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$customer) {
    if (function_exists('flash')) {
        flash('error', 'Customer not found.');
    }
    header('Location: customers.php');
    exit;
}

$pageTitle = "View Customer";
include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper">
    <section class="content-header">
        <h1>
            View Customer
            <small>Customer details</small>
        </h1>
        <ol class="breadcrumb">
            <li><a href="../dashboard.php"><i class="fa fa-dashboard"></i> Home</a></li>
            <li><a href="customers.php">Customers</a></li>
            <li class="active">View</li>
        </ol>
    </section>

    <section class="content">
        <div class="row">
            <div class="col-md-8 col-md-offset-2">
                <div class="box box-primary">
                    <div class="box-header with-border">
                        <h3 class="box-title">Customer Information</h3>
                        <div class="box-tools pull-right">
                            <a href="customer_edit.php?id=<?php echo (int)$customer['id']; ?>" class="btn btn-warning btn-sm">
                                <i class="fa fa-edit"></i> Edit
                            </a>
                            <a href="customers.php" class="btn btn-default btn-sm">
                                <i class="fa fa-arrow-left"></i> Back
                            </a>
                        </div>
                    </div>
                    <div class="box-body">
                        <table class="table table-bordered table-striped">
                            <tr>
                                <th width="30%">Customer ID</th>
                                <td><?php echo (int)$customer['id']; ?></td>
                            </tr>
                            <tr>
                                <th>Customer Name</th>
                                <td><?php echo htmlspecialchars($customer['customer_name'] ?? '-'); ?></td>
                            </tr>
                            <tr>
                                <th>Phone</th>
                                <td><?php echo htmlspecialchars($customer['phone'] ?? '-'); ?></td>
                            </tr>
                            <tr>
                                <th>Email</th>
                                <td><?php echo htmlspecialchars($customer['email'] ?? '-'); ?></td>
                            </tr>
                            <tr>
                                <th>Address</th>
                                <td><?php echo nl2br(htmlspecialchars($customer['address'] ?? '-')); ?></td>
                            </tr>
                            <tr>
                                <th>Status</th>
                                <td>
                                    <?php $status = strtolower(trim($customer['status'] ?? 'inactive')); ?>
                                    <span class="label label-<?php echo $status === 'active' ? 'success' : 'danger'; ?>">
                                        <?php echo htmlspecialchars(ucfirst($customer['status'] ?? 'inactive')); ?>
                                    </span>
                                </td>
                            </tr>
                            <?php if (isset($customer['created_at'])): ?>
                            <tr>
                                <th>Created At</th>
                                <td><?php echo htmlspecialchars($customer['created_at'] ?? '-'); ?></td>
                            </tr>
                            <?php endif; ?>
                            <?php if (isset($customer['updated_at'])): ?>
                            <tr>
                                <th>Updated At</th>
                                <td><?php echo htmlspecialchars($customer['updated_at'] ?? '-'); ?></td>
                            </tr>
                            <?php endif; ?>
                        </table>
                    </div>
                    <div class="box-footer">
                        <form action="customer_delete.php" method="POST" onsubmit="return confirm('Una uhakika unataka kufuta customer huyu?');" style="display:inline-block;">
                            <input type="hidden" name="id" value="<?php echo (int)$customer['id']; ?>">
                            <button type="submit" class="btn btn-danger">
                                <i class="fa fa-trash"></i> Delete Customer
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </section>
</div>
<?php include "../includes/footer.php"; ?>
