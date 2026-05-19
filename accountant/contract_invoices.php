<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant', 'manager']);
require_once "../config/db.php";

$pageTitle = "Invoice Contracts";

function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function nf($v): string { return number_format((float)$v, 2); }

$success = $_SESSION['success'] ?? '';
$error   = $_SESSION['error'] ?? '';
unset($_SESSION['success'], $_SESSION['error']);

$date_from      = trim($_GET['date_from'] ?? '');
$date_to        = trim($_GET['date_to'] ?? '');
$business_unit  = trim($_GET['business_unit'] ?? '');
$invoice_status = trim($_GET['invoice_status'] ?? '');
$payment_status = trim($_GET['payment_status'] ?? '');
$search         = trim($_GET['search'] ?? '');
$rows = [];

try {
    $sql = "
        SELECT
            i.*,
            c.customer_name,
            c.company_name,
            c.phone,
            c.email,
            tech.full_name AS technician_name,
            sp.full_name AS sales_person_name,
            COUNT(ii.id) AS total_items
        FROM invoices i
        LEFT JOIN customers c ON c.id = i.customer_id
        LEFT JOIN users tech ON tech.id = i.technician_id
        LEFT JOIN users sp ON sp.id = i.sales_person_id
        LEFT JOIN invoice_items ii ON ii.invoice_id = i.id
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
    if ($search !== '') {
        $sql .= " AND (
            i.invoice_no LIKE ? OR
            i.reference LIKE ? OR
            c.customer_name LIKE ? OR
            c.company_name LIKE ? OR
            c.phone LIKE ? OR
            c.email LIKE ? OR
            ii.plate_no LIKE ? OR
            ii.simcard_no LIKE ? OR
            ii.imei_no LIKE ?
        ) ";
        $like = '%' . $search . '%';
        array_push($params, $like, $like, $like, $like, $like, $like, $like, $like, $like);
    }

    $sql .= " GROUP BY i.id ORDER BY i.id DESC ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $error = $e->getMessage();
}

function invoiceStatusBadge($status): string
{
    $status = strtolower(trim((string)$status));
    if ($status === 'approved') return '<span class="label label-success">Approved</span>';
    if ($status === 'pending_approval') return '<span class="label label-warning">Pending</span>';
    if ($status === 'rejected') return '<span class="label label-danger">Rejected</span>';
    if ($status === 'cancelled') return '<span class="label label-default">Cancelled</span>';
    if ($status === 'draft') return '<span class="label label-info">Draft</span>';
    return '<span class="label label-default">' . h($status ?: 'N/A') . '</span>';
}

function paymentStatusBadge($status): string
{
    $status = strtolower(trim((string)$status));
    if ($status === 'paid') return '<span class="label label-success">Paid</span>';
    if ($status === 'partial') return '<span class="label label-warning">Partial</span>';
    if ($status === 'unpaid') return '<span class="label label-danger">Unpaid</span>';
    return '<span class="label label-default">' . h($status ?: 'N/A') . '</span>';
}

include "../includes/header.php";
include "../includes/sidebar.php";
?>

<div class="content-wrapper">
    <section class="content-header">
        <h1>Invoice Contracts <small>Generate PDF contract from invoice</small></h1>
    </section>

    <section class="content">
        <?php if ($success): ?><div class="alert alert-success"><?= h($success) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert alert-danger"><?= h($error) ?></div><?php endif; ?>

        <div class="box box-primary">
            <div class="box-header with-border">
                <h3 class="box-title"><i class="fa fa-search"></i> Filter Invoices</h3>
            </div>
            <form method="get">
                <div class="box-body">
                    <div class="row">
                        <div class="col-md-3">
                            <label>Search</label>
                            <input type="text" name="search" class="form-control" value="<?= h($search) ?>" placeholder="Invoice, customer, phone, plate, IMEI">
                        </div>
                        <div class="col-md-2">
                            <label>Date From</label>
                            <input type="date" name="date_from" class="form-control" value="<?= h($date_from) ?>">
                        </div>
                        <div class="col-md-2">
                            <label>Date To</label>
                            <input type="date" name="date_to" class="form-control" value="<?= h($date_to) ?>">
                        </div>
                        <div class="col-md-2">
                            <label>Business Unit</label>
                            <select name="business_unit" class="form-control">
                                <option value="">All</option>
                                <?php foreach (['LESOTECH','PERSONAL'] as $bu): ?>
                                    <option value="<?= h($bu) ?>" <?= $business_unit === $bu ? 'selected' : '' ?>><?= h($bu) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label>&nbsp;</label><br>
                            <button class="btn btn-primary"><i class="fa fa-filter"></i> Filter</button>
                            <a href="contract_invoices.php" class="btn btn-default"><i class="fa fa-refresh"></i> Reset</a>
                        </div>
                    </div>
                </div>
            </form>
        </div>

        <div class="box box-success">
            <div class="box-header with-border">
                <h3 class="box-title"><i class="fa fa-file-pdf-o"></i> All Invoices</h3>
            </div>
            <div class="box-body table-responsive">
                <table id="contractsTable" class="table table-bordered table-striped">
                    <thead>
                    <tr>
                        <th>#</th>
                        <th>Invoice No</th>
                        <th>Date</th>
                        <th>Customer</th>
                        <th>Phone</th>
                        <th>Technician</th>
                        <th>Items</th>
                        <th>Total</th>
                        <th>Paid</th>
                        <th>Balance</th>
                        <th>Invoice Status</th>
                        <th>Payment</th>
                        <th>Action</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($rows as $row): ?>
                        <tr>
                            <td><?= (int)$row['id'] ?></td>
                            <td><?= h($row['invoice_no'] ?? '') ?></td>
                            <td><?= h($row['invoice_date'] ?? '') ?></td>
                            <td><?= h($row['customer_name'] ?: ($row['company_name'] ?? 'N/A')) ?></td>
                            <td><?= h($row['phone'] ?? '') ?></td>
                            <td><?= h($row['technician_name'] ?? '') ?></td>
                            <td><?= (int)($row['total_items'] ?? 0) ?></td>
                            <td><?= nf($row['total_amount'] ?? 0) ?></td>
                            <td><?= nf($row['paid_amount'] ?? 0) ?></td>
                            <td><?= nf($row['balance_amount'] ?? 0) ?></td>
                            <td><?= invoiceStatusBadge($row['invoice_status'] ?? '') ?></td>
                            <td><?= paymentStatusBadge($row['payment_status'] ?? '') ?></td>
                            <td>
                                <a href="generate_contract.php?invoice_id=<?= (int)$row['id'] ?>" target="_blank" class="btn btn-danger btn-sm">
                                    <i class="fa fa-file-pdf-o"></i> Contract
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$rows): ?>
                        <tr><td colspan="13" class="text-center text-muted">No invoices found.</td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>
</div>

<?php include "../includes/footer.php"; ?>
<script>
$(function () {
    if ($.fn.DataTable) {
        $('#contractsTable').DataTable({
            pageLength: 25,
            lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, "View All"]],
            ordering: true,
            responsive: false
        });
    }
});
</script>
