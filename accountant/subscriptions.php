<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant', 'manager']);
require_once "../config/db.php";

$pageTitle = "Subscriptions";

$success = $_SESSION['success'] ?? '';
$error   = $_SESSION['error'] ?? '';
unset($_SESSION['success'], $_SESSION['error']);

$date_from     = trim($_GET['date_from'] ?? '');
$date_to       = trim($_GET['date_to'] ?? '');
$business_unit = trim($_GET['business_unit'] ?? '');
$status        = trim($_GET['status'] ?? '');
$plate_no      = trim($_GET['plate_no'] ?? '');

$rows = [];

try {
    $sql = "
        SELECT
            s.*,
            sp.plan_name,
            u.full_name AS created_by_name
        FROM subscriptions s
        LEFT JOIN subscription_plans sp ON sp.id = s.plan_id
        LEFT JOIN users u ON u.id = s.created_by
        WHERE 1=1
    ";
    $params = [];

    if ($date_from !== '') {
        $sql .= " AND s.start_date >= ? ";
        $params[] = $date_from;
    }

    if ($date_to !== '') {
        $sql .= " AND s.start_date <= ? ";
        $params[] = $date_to;
    }

    if ($business_unit !== '') {
        $sql .= " AND s.business_unit = ? ";
        $params[] = $business_unit;
    }

    if ($status !== '') {
        $sql .= " AND s.status = ? ";
        $params[] = $status;
    }

    if ($plate_no !== '') {
        $sql .= " AND s.plate_no LIKE ? ";
        $params[] = '%' . $plate_no . '%';
    }

    $sql .= " ORDER BY s.id DESC ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $error = $e->getMessage();
}

function subscriptionStatusBadge($status)
{
    $status = strtolower(trim((string)$status));

    if ($status === 'active') {
        return '<span class="label label-success">Active</span>';
    }

    if ($status === 'pending') {
        return '<span class="label label-warning">Pending</span>';
    }

    if ($status === 'expired') {
        return '<span class="label label-danger">Expired</span>';
    }

    if ($status === 'renewed') {
        return '<span class="label label-primary">Renewed</span>';
    }

    if ($status === 'cancelled') {
        return '<span class="label label-default">Cancelled</span>';
    }

    return '<span class="label label-default">' . htmlspecialchars($status) . '</span>';
}

include "../includes/header.php";
include "../includes/sidebar.php";
?>

<link rel="stylesheet" href="../bower_components/datatables.net-bs/css/dataTables.bootstrap.min.css">

<div class="content-wrapper">
    <section class="content-header">
        <h1>Subscriptions</h1>
        <ol class="breadcrumb">
            <li><a href="index.php"><i class="fa fa-dashboard"></i> Home</a></li>
            <li class="active">Subscriptions</li>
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
                <h3 class="box-title">Filters</h3>
                <div class="box-tools pull-right">
                    <a href="subscription_create.php" class="btn btn-primary btn-sm">
                        <i class="fa fa-plus"></i> Add Subscription
                    </a>
                </div>
            </div>

            <form method="get">
                <div class="box-body">
                    <div class="row">
                        <div class="col-md-2">
                            <div class="form-group">
                                <label>Date From</label>
                                <input type="date" name="date_from" class="form-control" value="<?php echo htmlspecialchars($date_from); ?>">
                            </div>
                        </div>

                        <div class="col-md-2">
                            <div class="form-group">
                                <label>Date To</label>
                                <input type="date" name="date_to" class="form-control" value="<?php echo htmlspecialchars($date_to); ?>">
                            </div>
                        </div>

                        <div class="col-md-2">
                            <div class="form-group">
                                <label>Business Unit</label>
                                <select name="business_unit" class="form-control">
                                    <option value="">All</option>
                                    <option value="Lesotech" <?php echo $business_unit === 'Lesotech' ? 'selected' : ''; ?>>Lesotech</option>
                                    <option value="Personal" <?php echo $business_unit === 'Personal' ? 'selected' : ''; ?>>Personal</option>
                                </select>
                            </div>
                        </div>

                        <div class="col-md-2">
                            <div class="form-group">
                                <label>Status</label>
                                <select name="status" class="form-control">
                                    <option value="">All</option>
                                    <option value="active" <?php echo $status === 'active' ? 'selected' : ''; ?>>Active</option>
                                    <option value="pending" <?php echo $status === 'pending' ? 'selected' : ''; ?>>Pending</option>
                                    <option value="expired" <?php echo $status === 'expired' ? 'selected' : ''; ?>>Expired</option>
                                    <option value="renewed" <?php echo $status === 'renewed' ? 'selected' : ''; ?>>Renewed</option>
                                    <option value="cancelled" <?php echo $status === 'cancelled' ? 'selected' : ''; ?>>Cancelled</option>
                                </select>
                            </div>
                        </div>

                        <div class="col-md-2">
                            <div class="form-group">
                                <label>Plate No</label>
                                <input type="text" name="plate_no" class="form-control" value="<?php echo htmlspecialchars($plate_no); ?>">
                            </div>
                        </div>

                        <div class="col-md-2" style="margin-top: 25px;">
                            <button type="submit" class="btn btn-primary">Filter</button>
                            <a href="subscriptions.php" class="btn btn-default">Reset</a>
                        </div>
                    </div>
                </div>
            </form>
        </div>

        <div class="box box-success">
            <div class="box-header with-border">
                <h3 class="box-title">Subscription Records</h3>
            </div>

            <div class="box-body">
                <table id="subscriptionsTable" class="table table-bordered table-striped">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Plate No</th>
                            <th>Customer</th>
                            <th>Phone</th>
                            <th>Plan</th>
                            <th>Amount</th>
                            <th>Business Unit</th>
                            <th>Start Date</th>
                            <th>End Date</th>
                            <th>Status</th>
                            <th>Created By</th>
                            <th style="width: 240px;">Action</th>
                        </tr>
                    </thead>

                    <tbody>
                        <?php foreach ($rows as $row): ?>
                            <tr>
                                <td><?php echo (int)$row['id']; ?></td>
                                <td><?php echo htmlspecialchars($row['plate_no'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['customer_name'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['phone'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['plan_name'] ?? '-'); ?></td>
                                <td><?php echo number_format((float)($row['amount'] ?? 0), 2); ?></td>
                                <td><?php echo htmlspecialchars($row['business_unit'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['start_date'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['end_date'] ?? '-'); ?></td>
                                <td><?php echo subscriptionStatusBadge($row['status'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['created_by_name'] ?? '-'); ?></td>
                                <td>
                                    <a href="subscription_payment_create.php?id=<?php echo (int)$row['id']; ?>" class="btn btn-success btn-xs">
                                        <i class="fa fa-money"></i> Payment
                                    </a>

                                    <a href="subscription_edit.php?id=<?php echo (int)$row['id']; ?>" class="btn btn-primary btn-xs">
                                        <i class="fa fa-pencil"></i> Edit
                                    </a>

                                    <a href="subscription_delete.php?id=<?php echo (int)$row['id']; ?>" class="btn btn-danger btn-xs" onclick="return confirm('Delete this subscription?');">
                                        <i class="fa fa-trash"></i> Delete
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>

                    <tfoot>
                        <tr>
                            <th>ID</th>
                            <th>Plate No</th>
                            <th>Customer</th>
                            <th>Phone</th>
                            <th>Plan</th>
                            <th>Amount</th>
                            <th>Business Unit</th>
                            <th>Start Date</th>
                            <th>End Date</th>
                            <th>Status</th>
                            <th>Created By</th>
                            <th>Action</th>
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
        $('#subscriptionsTable').DataTable({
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