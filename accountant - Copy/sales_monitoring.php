<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant', 'manager']);
require_once "../config/db.php";

$pageTitle = "Sales Monitoring";

$success = $_SESSION['success'] ?? '';
$error   = $_SESSION['error'] ?? '';
unset($_SESSION['success'], $_SESSION['error']);

$date_from       = trim($_GET['date_from'] ?? '');
$date_to         = trim($_GET['date_to'] ?? '');
$business_unit   = trim($_GET['business_unit'] ?? '');
$payment_status  = trim($_GET['payment_status'] ?? '');
$technician_id   = isset($_GET['technician_id']) ? (int)$_GET['technician_id'] : 0;

$technicians = [];
$rows = [];

try {
    $stmt = $pdo->query("
        SELECT id, full_name
        FROM users
        ORDER BY full_name ASC
    ");
    $technicians = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $error = $e->getMessage();
}

try {
    $where = " WHERE 1=1 ";
    $params = [];

    if ($date_from !== '') {
        $where .= " AND i.invoice_date >= ? ";
        $params[] = $date_from;
    }
    if ($date_to !== '') {
        $where .= " AND i.invoice_date <= ? ";
        $params[] = $date_to;
    }
    if ($business_unit !== '') {
        $where .= " AND i.business_unit = ? ";
        $params[] = $business_unit;
    }
    if ($payment_status !== '') {
        $where .= " AND i.payment_status = ? ";
        $params[] = $payment_status;
    }
    if ($technician_id > 0) {
        $where .= " AND i.technician_id = ? ";
        $params[] = $technician_id;
    }

    $sqlRows = "
        SELECT
            i.*,
            c.customer_name,
            tech.full_name AS technician_name,
            sp.full_name AS sales_person_name,
            ap.full_name AS approved_by_name
        FROM invoices i
        LEFT JOIN customers c ON c.id = i.customer_id
        LEFT JOIN users tech ON tech.id = i.technician_id
        LEFT JOIN users sp ON sp.id = i.sales_person_id
        LEFT JOIN users ap ON ap.id = i.approved_by
        {$where}
        ORDER BY i.id DESC
    ";

    $stmt = $pdo->prepare($sqlRows);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Exception $e) {
    $error = $e->getMessage();
}

function invoiceStatusBadge($status)
{
    $status = strtolower(trim((string)$status));

    if ($status === 'approved') {
        return '<span class="label label-success">Approved</span>';
    }
    if ($status === 'pending_approval') {
        return '<span class="label label-warning">Pending Approval</span>';
    }
    if ($status === 'draft') {
        return '<span class="label label-default">Draft</span>';
    }
    if ($status === 'rejected') {
        return '<span class="label label-danger">Rejected</span>';
    }
    if ($status === 'cancelled') {
        return '<span class="label label-danger">Cancelled</span>';
    }

    return '<span class="label label-default">' . htmlspecialchars($status) . '</span>';
}

function paymentStatusBadge($status)
{
    $status = strtolower(trim((string)$status));

    if ($status === 'paid') {
        return '<span class="label label-success">Paid</span>';
    }
    if ($status === 'partial') {
        return '<span class="label label-warning">Partial</span>';
    }
    if ($status === 'unpaid') {
        return '<span class="label label-danger">Unpaid</span>';
    }

    return '<span class="label label-default">' . htmlspecialchars($status) . '</span>';
}

include "../includes/header.php";
include "../includes/sidebar.php";
?>

<link rel="stylesheet" href="../bower_components/datatables.net-bs/css/dataTables.bootstrap.min.css">

<div class="content-wrapper">
    <section class="content-header">
        <h1>Sales Monitoring</h1>
        <ol class="breadcrumb">
            <li><a href="index.php"><i class="fa fa-dashboard"></i> Home</a></li>
            <li class="active">Sales Monitoring</li>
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
            </div>

            <form method="get">
                <div class="box-body">
                    <div class="row">
                        <div class="col-md-3">
                            <div class="form-group">
                                <label>Date From</label>
                                <input type="date" name="date_from" class="form-control" value="<?php echo htmlspecialchars($date_from); ?>">
                            </div>
                        </div>

                        <div class="col-md-3">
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
                                <label>Payment Status</label>
                                <select name="payment_status" class="form-control">
                                    <option value="">All</option>
                                    <option value="unpaid" <?php echo $payment_status === 'unpaid' ? 'selected' : ''; ?>>Unpaid</option>
                                    <option value="partial" <?php echo $payment_status === 'partial' ? 'selected' : ''; ?>>Partial</option>
                                    <option value="paid" <?php echo $payment_status === 'paid' ? 'selected' : ''; ?>>Paid</option>
                                </select>
                            </div>
                        </div>

                        <div class="col-md-2">
                            <div class="form-group">
                                <label>Technician</label>
                                <select name="technician_id" class="form-control">
                                    <option value="">All</option>
                                    <?php foreach ($technicians as $t): ?>
                                        <option value="<?php echo (int)$t['id']; ?>" <?php echo $technician_id === (int)$t['id'] ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($t['full_name']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="col-md-12">
                            <button type="submit" class="btn btn-primary">
                                <i class="fa fa-search"></i> Filter
                            </button>
                            <a href="sales_monitoring.php" class="btn btn-default">Reset</a>
                        </div>
                    </div>
                </div>
            </form>
        </div>

        <div class="box box-success">
            <div class="box-header with-border">
                <h3 class="box-title">Invoices</h3>
            </div>

            <div class="box-body">
                <table id="salesMonitoringTable" class="table table-bordered table-striped">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Invoice No</th>
                            <th>Customer</th>
                            <th>Sales Person</th>
                            <th>Technician</th>
                            <th>Business Unit</th>
                            <th>Invoice Date</th>
                            <th>Due Date</th>
                            <th>Total</th>
                            <th>Paid</th>
                            <th>Balance</th>
                            <th>Payment</th>
                            <th>Status</th>
                            <th>Approved By</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rows as $row): ?>
                            <tr>
                                <td><?php echo (int)$row['id']; ?></td>
                                <td><?php echo htmlspecialchars($row['invoice_no']); ?></td>
                                <td><?php echo htmlspecialchars($row['customer_name'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['sales_person_name'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['technician_name'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['business_unit'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['invoice_date']); ?></td>
                                <td><?php echo htmlspecialchars($row['due_date'] ?? '-'); ?></td>
                                <td><?php echo number_format((float)$row['total_amount'], 2); ?></td>
                                <td><?php echo number_format((float)$row['paid_amount'], 2); ?></td>
                                <td><?php echo number_format((float)$row['balance_amount'], 2); ?></td>
                                <td><?php echo paymentStatusBadge($row['payment_status'] ?? 'unpaid'); ?></td>
                                <td><?php echo invoiceStatusBadge($row['invoice_status'] ?? 'draft'); ?></td>
                                <td><?php echo htmlspecialchars($row['approved_by_name'] ?? '-'); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr>
                            <th>ID</th>
                            <th>Invoice No</th>
                            <th>Customer</th>
                            <th>Sales Person</th>
                            <th>Technician</th>
                            <th>Business Unit</th>
                            <th>Invoice Date</th>
                            <th>Due Date</th>
                            <th>Total</th>
                            <th>Paid</th>
                            <th>Balance</th>
                            <th>Payment</th>
                            <th>Status</th>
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
        $('#salesMonitoringTable').DataTable({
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