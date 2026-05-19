<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";

$pageTitle = "Customers";
$success = function_exists('flash') ? flash('success') : null;
$error = function_exists('flash') ? flash('error') : null;

$stmt = $pdo->query("SELECT * FROM customers ORDER BY id DESC");
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper">
    <section class="content-header">
        <h1>
            Customers
            <small>Manage customers</small>
        </h1>
        <ol class="breadcrumb">
            <li><a href="../dashboard.php"><i class="fa fa-dashboard"></i> Home</a></li>
            <li class="active">Customers</li>
        </ol>
    </section>

    <section class="content">
        <?php if ($success): ?>
            <div class="alert alert-success alert-dismissible">
                <button type="button" class="close" data-dismiss="alert" aria-hidden="true">&times;</button>
                <?php echo htmlspecialchars($success); ?>
            </div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="alert alert-danger alert-dismissible">
                <button type="button" class="close" data-dismiss="alert" aria-hidden="true">&times;</button>
                <?php echo htmlspecialchars($error); ?>
            </div>
        <?php endif; ?>

        <div class="box box-primary">
            <div class="box-header with-border">
                <h3 class="box-title">Customer List</h3>
                <div class="box-tools pull-right">
                    <a href="customer_create.php" class="btn btn-primary btn-sm">
                        <i class="fa fa-plus"></i> Add Customer
                    </a>
                </div>
            </div>

            <div class="box-body table-responsive">
                <table id="customersTable" class="table table-bordered table-striped">
                    <thead>
                        <tr>
                            <th width="60">#</th>
                            <th>Name</th>
                            <th>Phone</th>
                            <th>Email</th>
                            <th>Address</th>
                            <th width="100">Status</th>
                            <th width="190">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($rows): ?>
                            <?php foreach ($rows as $row): ?>
                                <?php
                                $status = strtolower(trim($row['status'] ?? 'inactive'));
                                $labelClass = ($status === 'active') ? 'success' : 'danger';
                                ?>
                                <tr>
                                    <td><?php echo (int)($row['id'] ?? 0); ?></td>
                                    <td><?php echo htmlspecialchars($row['customer_name'] ?? '-'); ?></td>
                                    <td><?php echo htmlspecialchars($row['phone'] ?? '-'); ?></td>
                                    <td><?php echo htmlspecialchars($row['email'] ?? '-'); ?></td>
                                    <td><?php echo htmlspecialchars($row['address'] ?? '-'); ?></td>
                                    <td>
                                        <span class="label label-<?php echo $labelClass; ?>">
                                            <?php echo htmlspecialchars(ucfirst($row['status'] ?? 'inactive')); ?>
                                        </span>
                                    </td>
                                    <td>
                                        <a href="customer_view.php?id=<?php echo (int)$row['id']; ?>" class="btn btn-info btn-xs" title="View">
                                            <i class="fa fa-eye"></i>
                                        </a>
                                        <a href="customer_edit.php?id=<?php echo (int)$row['id']; ?>" class="btn btn-warning btn-xs" title="Edit">
                                            <i class="fa fa-edit"></i>
                                        </a>
                                        <form action="customer_delete.php" method="POST" style="display:inline-block; margin:0;">
                                            <input type="hidden" name="id" value="<?php echo (int)$row['id']; ?>">
                                            <button type="submit" class="btn btn-danger btn-xs" title="Delete" onclick="return confirm('Una uhakika unataka kufuta customer huyu?');">
                                                <i class="fa fa-trash"></i>
                                            </button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="7" class="text-center">No customers found</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>
</div>

<script>
$(function () {
    if ($.fn.DataTable) {
        $('#customersTable').DataTable({
            responsive: true,
            autoWidth: false
        });
    }
});
</script>
<?php include "../includes/footer.php"; ?>
