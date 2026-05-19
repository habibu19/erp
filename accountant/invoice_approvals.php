<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant', 'manager']);
require_once "../config/db.php";

$pageTitle = "Invoice Approvals";

$success = $_SESSION['success'] ?? '';
$error   = $_SESSION['error'] ?? '';
unset($_SESSION['success'], $_SESSION['error']);

$date_from      = trim($_GET['date_from'] ?? '');
$date_to        = trim($_GET['date_to'] ?? '');
$business_unit  = trim($_GET['business_unit'] ?? '');
$invoice_status = trim($_GET['invoice_status'] ?? '');
$payment_status = trim($_GET['payment_status'] ?? '');
$rows = [];

try {
    $sql = "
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
        WHERE 1=1
    ";
    $params = [];

    if ($date_from !== '') {
        $sql .= " AND i.invoice_date >= ? ";
        $params[] = $date_from;
    }

    if ($date_to !== '') {
        $sql .= " AND i.invoice_date <= ? ";
        $params[] = $date_to;
    }

    if ($business_unit !== '') {
        $sql .= " AND i.business_unit = ? ";
        $params[] = $business_unit;
    }

    if ($invoice_status !== '') {
        $sql .= " AND i.invoice_status = ? ";
        $params[] = $invoice_status;
    }

    if ($payment_status !== '') {
        $sql .= " AND i.payment_status = ? ";
        $params[] = $payment_status;
    }

    $sql .= "
        ORDER BY
            CASE
                WHEN LOWER(TRIM(COALESCE(i.invoice_status,''))) = 'approved' THEN 1
                ELSE 0
            END ASC,
            i.id DESC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $error = $e->getMessage();
}

function invoiceStatusBadge($status)
{
    $raw = trim((string)$status);
    $status = strtolower($raw);

    if ($status === 'approved') {
        return '<span class="label label-success">Approved</span>';
    }

    if ($status === 'pending_approval' || $status === 'pending' || $status === 'unapproved' || $status === '') {
        return '<span class="label label-warning">Pending Approval</span>';
    }

    if ($status === 'rejected') {
        return '<span class="label label-danger">Rejected</span>';
    }

    if ($status === 'draft') {
        return '<span class="label label-default">Draft</span>';
    }

    return '<span class="label label-default">' . htmlspecialchars($raw ?: 'Pending Approval') . '</span>';
}

function paymentStatusBadge($status)
{
    $status = strtolower(trim((string)$status));

    if ($status === 'paid') {
        return '<span class="label label-success">Paid</span>';
    }

    if ($status === 'partial') {
        return '<span class="label label-info">Partial</span>';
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
<style>
.hidden-sort{display:none;}
#invoiceApprovalsTable td:nth-child(2),
#invoiceApprovalsTable th:nth-child(2),
#invoiceApprovalsTable td:nth-child(3),
#invoiceApprovalsTable th:nth-child(3){display:none;}
</style>

<div class="content-wrapper">
    <section class="content-header">
        <h1>Invoice Approvals</h1>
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
                        <div class="col-md-2">
                            <label>Date From</label>
                            <input type="date" name="date_from" class="form-control" value="<?php echo htmlspecialchars($date_from); ?>">
                        </div>

                        <div class="col-md-2">
                            <label>Date To</label>
                            <input type="date" name="date_to" class="form-control" value="<?php echo htmlspecialchars($date_to); ?>">
                        </div>

                        <div class="col-md-2">
                            <label>Business Unit</label>
                            <select name="business_unit" class="form-control">
                                <option value="">All</option>
                                <option value="Lesotech" <?php echo $business_unit === 'Lesotech' ? 'selected' : ''; ?>>Lesotech</option>
                                <option value="Personal" <?php echo $business_unit === 'Personal' ? 'selected' : ''; ?>>Personal</option>
                            </select>
                        </div>

                        <div class="col-md-2">
                            <label>Invoice Status</label>
                            <select name="invoice_status" class="form-control">
                                <option value="">All</option>
                                <option value="pending_approval" <?php echo $invoice_status === 'pending_approval' ? 'selected' : ''; ?>>Pending Approval</option>
                                <option value="unapproved" <?php echo $invoice_status === 'unapproved' ? 'selected' : ''; ?>>Unapproved</option>
                                <option value="approved" <?php echo $invoice_status === 'approved' ? 'selected' : ''; ?>>Approved</option>
                                <option value="rejected" <?php echo $invoice_status === 'rejected' ? 'selected' : ''; ?>>Rejected</option>
                                <option value="draft" <?php echo $invoice_status === 'draft' ? 'selected' : ''; ?>>Draft</option>
                            </select>
                        </div>

                        <div class="col-md-2">
                            <label>Payment Status</label>
                            <select name="payment_status" class="form-control">
                                <option value="">All</option>
                                <option value="unpaid" <?php echo $payment_status === 'unpaid' ? 'selected' : ''; ?>>Unpaid</option>
                                <option value="partial" <?php echo $payment_status === 'partial' ? 'selected' : ''; ?>>Partial</option>
                                <option value="paid" <?php echo $payment_status === 'paid' ? 'selected' : ''; ?>>Paid</option>
                            </select>
                        </div>

                        <div class="col-md-2" style="margin-top:25px;">
                            <button type="submit" class="btn btn-primary">Filter</button>
                            <a href="invoice_approvals.php" class="btn btn-default">Reset</a>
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
                <table id="invoiceApprovalsTable" class="table table-bordered table-striped">
                    <thead>
                        <tr>
                            <th style="width:60px;">#</th>
                            <th class="hidden-sort">Sort</th>
                            <th class="hidden-sort">ID</th>
                            <th>Invoice No</th>
                            <th>Customer</th>
                            <th>Technician</th>
                            <th>Sales Person</th>
                            <th>Business Unit</th>
                            <th>Invoice Date</th>
                            <th>Total</th>
                            <th>Paid</th>
                            <th>Balance</th>
                            <th>Payment</th>
                            <th>Invoice Status</th>
                            <th>Approved By</th>
                            <th style="width:220px;">Action</th>
                        </tr>
                    </thead>

                    <tbody>
                        <?php $sn = 1; ?>
                        <?php foreach ($rows as $row): ?>
                            <tr>
                                <?php
                                    $rowStatus = strtolower(trim((string)($row['invoice_status'] ?? '')));
                                    $sortPriority = ($rowStatus === 'approved') ? 1 : 0;
                                ?>
                                <td><?php echo $sn++; ?></td>
                                <td><?php echo $sortPriority; ?></td>
                                <td><?php echo (int)$row['id']; ?></td>
                                <td><?php echo htmlspecialchars($row['invoice_no'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['customer_name'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['technician_name'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['sales_person_name'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['business_unit'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['invoice_date'] ?? '-'); ?></td>
                                <td><?php echo number_format((float)($row['total_amount'] ?? 0), 2); ?></td>
                                <td><?php echo number_format((float)($row['paid_amount'] ?? 0), 2); ?></td>
                                <td><?php echo number_format((float)($row['balance_amount'] ?? 0), 2); ?></td>
                                <td><?php echo paymentStatusBadge($row['payment_status'] ?? 'unpaid'); ?></td>
                                <td><?php echo invoiceStatusBadge($row['invoice_status'] ?? 'unapproved'); ?></td>
                                <td><?php echo htmlspecialchars($row['approved_by_name'] ?? '-'); ?></td>
                                <td>
                                    <a href="invoice_view.php?id=<?php echo (int)$row['id']; ?>" class="btn btn-info btn-xs">
                                        <i class="fa fa-eye"></i> View
                                    </a>

                                    <a href="invoice_edit.php?id=<?php echo (int)$row['id']; ?>" class="btn btn-primary btn-xs">
                                        <i class="fa fa-pencil"></i> Edit
                                    </a>
                                    <a href="print_invoice_pdf.php?id=<?php echo (int)$row['id']; ?>" target="_blank" class="btn btn-default btn-xs">
    <i class="fa fa-print"></i> Print
</a>
                                    <a href="invoice_delete.php?id=<?php echo (int)$row['id']; ?>" class="btn btn-danger btn-xs" onclick="return confirm('Delete this invoice?');">
                                        <i class="fa fa-trash"></i> Delete
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>

                    <tfoot>
                        <tr>
                            <th style="width:60px;">#</th>
                            <th class="hidden-sort">Sort</th>
                            <th class="hidden-sort">ID</th>
                            <th>Invoice No</th>
                            <th>Customer</th>
                            <th>Technician</th>
                            <th>Sales Person</th>
                            <th>Business Unit</th>
                            <th>Invoice Date</th>
                            <th>Total</th>
                            <th>Paid</th>
                            <th>Balance</th>
                            <th>Payment</th>
                            <th>Invoice Status</th>
                            <th>Approved By</th>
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
        $('#invoiceApprovalsTable').DataTable({
            paging: true,
            lengthChange: true,
            searching: true,
            ordering: true,
            info: true,
            autoWidth: false,
            pageLength: 10,
            columnDefs: [
                { targets: [1, 2], visible: false, searchable: false },
                { targets: [0, 15], orderable: false }
            ],
            order: [[1, 'asc'], [2, 'desc']]
        });
    }
});
</script>