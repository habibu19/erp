<?php
require_once "../includes/auth.php";
requireRole(['manager', 'admin']);
require_once "../config/db.php";

$pageTitle = "Invoice Approval";
$error = '';
$success = '';

$invoice_id = isset($_GET['id']) ? (int)($_GET['id'] ?? 0) : 0;

if ($invoice_id <= 0) {
    die("Invalid invoice ID.");
}

function paymentBadge($status)
{
    $status = strtolower(trim($status ?? 'unpaid'));

    switch ($status) {
        case 'paid':
            return '<span class="label label-success">Paid</span>';
        case 'partial':
            return '<span class="label label-warning">Partial</span>';
        default:
            return '<span class="label label-danger">Unpaid</span>';
    }
}

function invoiceStatusBadge($status)
{
    $status = strtolower(trim($status ?? 'pending_approval'));

    switch ($status) {
        case 'approved':
            return '<span class="label label-success">Approved</span>';
        case 'rejected':
            return '<span class="label label-danger">Rejected</span>';
        default:
            return '<span class="label label-warning">Pending Approval</span>';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['approve_invoice'])) {
    $bank_account_id   = (int)($_POST['bank_account_id'] ?? 0);
    $business_unit     = trim($_POST['business_unit'] ?? '');
    $income_account_id = (int)($_POST['income_account_id'] ?? 0);
    $received_amount   = (float)($_POST['received_amount'] ?? 0);

    if ($bank_account_id <= 0 || $business_unit === '' || $income_account_id <= 0) {
        $error = "Bank account, business unit and income account are required.";
    } elseif ($received_amount < 0) {
        $error = "Received amount cannot be negative.";
    } elseif (empty($_SESSION['user_id'])) {
        $error = "Session expired. Please login again.";
    } else {
        try {
            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                SELECT *
                FROM invoices
                WHERE id = ?
                LIMIT 1
            ");
            $stmt->execute([$invoice_id]);
            $invoice = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$invoice) {
                throw new Exception("Invoice not found.");
            }

            if (($invoice['invoice_status'] ?? '') === 'rejected') {
                throw new Exception("Rejected invoice cannot be processed.");
            }

            $stmt = $pdo->prepare("
                SELECT id, account_name, current_balance
                FROM bank_accounts
                WHERE id = ? AND status = 'active'
                LIMIT 1
            ");
            $stmt->execute([$bank_account_id]);
            $bank = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$bank) {
                throw new Exception("Selected bank account is invalid.");
            }

            $stmt = $pdo->prepare("
                SELECT id, account_name
                FROM chart_of_accounts
                WHERE id = ?
                LIMIT 1
            ");
            $stmt->execute([$income_account_id]);
            $incomeAcc = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$incomeAcc) {
                throw new Exception("Selected income account is invalid.");
            }

            $totalAmount   = (float)($invoice['total_amount'] ?? 0);
            $oldPaidAmount = (float)($invoice['paid_amount'] ?? 0);
            $newPaidAmount = $oldPaidAmount + $received_amount;

            if ($newPaidAmount > $totalAmount) {
                throw new Exception("Total received amount cannot be greater than invoice total.");
            }

            $balanceAmount = $totalAmount - $newPaidAmount;

            if ($newPaidAmount <= 0) {
                $paymentStatus = 'unpaid';
            } elseif ($newPaidAmount < $totalAmount) {
                $paymentStatus = 'partial';
            } else {
                $paymentStatus = 'paid';
                $balanceAmount = 0;
            }

            // Only fully paid invoices become approved
            $invoiceStatus = ($paymentStatus === 'paid') ? 'approved' : 'pending_approval';

            $stmt = $pdo->prepare("
                UPDATE invoices
                SET invoice_status = ?,
                    paid_amount = ?,
                    balance_amount = ?,
                    payment_status = ?,
                    bank_account_id = ?,
                    business_unit = ?,
                    approved_by = CASE WHEN ? = 'approved' THEN ? ELSE approved_by END,
                    approved_at = CASE WHEN ? = 'approved' THEN NOW() ELSE approved_at END
                WHERE id = ?
            ");
            $stmt->execute([
                $invoiceStatus,
                $newPaidAmount,
                $balanceAmount,
                $paymentStatus,
                $bank_account_id,
                $business_unit,
                $invoiceStatus,
                $_SESSION['user_id'],
                $invoiceStatus,
                $invoice_id
            ]);

            // Record received money every time amount > 0
            if ($received_amount > 0) {
                try {
                    $stmt = $pdo->prepare("
                        INSERT INTO daily_collections (
                            collection_date,
                            invoice_id,
                            amount,
                            account_id,
                            income_account_id,
                            business_unit,
                            notes,
                            received_by,
                            created_by,
                            created_at,
                            updated_at
                        ) VALUES (
                            CURDATE(), ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW()
                        )
                    ");
                    $stmt->execute([
                        $invoice_id,
                        $received_amount,
                        $bank_account_id,
                        $income_account_id,
                        $business_unit,
                        'Invoice payment received',
                        $_SESSION['user_id'],
                        $_SESSION['user_id']
                    ]);
                } catch (Exception $e) {
                    // ignore if table structure differs
                }

                // Increase bank balance by newly received amount only
                $stmt = $pdo->prepare("
                    UPDATE bank_accounts
                    SET current_balance = COALESCE(current_balance, 0) + ?
                    WHERE id = ?
                ");
                $stmt->execute([
                    $received_amount,
                    $bank_account_id
                ]);
            }

            // Only when fully paid do final stock/device/subscription actions
            if ($invoiceStatus === 'approved') {
                $stmt = $pdo->prepare("
                    SELECT *
                    FROM invoice_items
                    WHERE invoice_id = ?
                ");
                $stmt->execute([$invoice_id]);
                $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

                foreach ($items as $item) {
                    if (!empty($item['device_id'])) {
                        $stmtDevice = $pdo->prepare("
                            UPDATE devices
                            SET status = 'sold',
                                current_holder_type = 'customer',
                                current_holder_id = ?
                            WHERE id = ?
                        ");
                        $stmtDevice->execute([
                            $invoice['customer_id'],
                            $item['device_id']
                        ]);

                        $stmtAlloc = $pdo->prepare("
                            UPDATE device_allocations
                            SET allocation_status = 'closed',
                                closed_at = NOW(),
                                invoice_id = ?
                            WHERE device_id = ?
                              AND allocation_status = 'allocated'
                        ");
                        $stmtAlloc->execute([
                            $invoice_id,
                            $item['device_id']
                        ]);

                        $stmtMove = $pdo->prepare("
                            INSERT INTO stock_movements (
                                device_id,
                                movement_type,
                                from_location,
                                to_location,
                                from_status,
                                to_status,
                                customer_id,
                                invoice_id,
                                movement_date,
                                done_by,
                                notes
                            ) VALUES (
                                ?, 'sale_approval', 'technician', 'customer',
                                'assigned', 'sold', ?, ?, NOW(), ?, ?
                            )
                        ");
                        $stmtMove->execute([
                            $item['device_id'],
                            $invoice['customer_id'],
                            $invoice_id,
                            $_SESSION['user_id'],
                            'Device sold after full invoice payment and approval'
                        ]);

                        try {
                            $stmtSubCheck = $pdo->prepare("
                                SELECT id
                                FROM subscriptions
                                WHERE device_id = ?
                                LIMIT 1
                            ");
                            $stmtSubCheck->execute([$item['device_id']]);
                            $subExists = $stmtSubCheck->fetch(PDO::FETCH_ASSOC);

                            if (!$subExists) {
                                $stmtSub = $pdo->prepare("
                                    INSERT INTO subscriptions (
                                        customer_id,
                                        device_id,
                                        invoice_id,
                                        start_date,
                                        end_date,
                                        amount,
                                        status,
                                        is_first_year_free,
                                        created_by,
                                        created_at,
                                        updated_at
                                    ) VALUES (
                                        ?, ?, ?, CURDATE(),
                                        DATE_ADD(CURDATE(), INTERVAL 1 YEAR),
                                        0, 'active', 1, ?, NOW(), NOW()
                                    )
                                ");
                                $stmtSub->execute([
                                    $invoice['customer_id'],
                                    $item['device_id'],
                                    $invoice_id,
                                    $_SESSION['user_id']
                                ]);
                            }
                        } catch (Exception $e) {
                            // ignore if subscription structure differs
                        }
                    }
                }

                $stmt = $pdo->prepare("
                    INSERT INTO invoice_approvals (
                        invoice_id,
                        action,
                        action_by,
                        business_unit,
                        comments,
                        action_date
                    ) VALUES (
                        ?, 'approved', ?, ?, ?, NOW()
                    )
                ");
                $stmt->execute([
                    $invoice_id,
                    $_SESSION['user_id'],
                    $business_unit,
                    'Invoice fully paid and approved'
                ]);

                $success = "Invoice fully paid and approved successfully.";
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO invoice_approvals (
                        invoice_id,
                        action,
                        action_by,
                        business_unit,
                        comments,
                        action_date
                    ) VALUES (
                        ?, 'payment_received', ?, ?, ?, NOW()
                    )
                ");
                $stmt->execute([
                    $invoice_id,
                    $_SESSION['user_id'],
                    $business_unit,
                    'Partial payment received: ' . number_format($received_amount, 2)
                ]);

                $success = "Payment received successfully. Invoice remains pending until full payment is completed.";
            }

            $pdo->commit();

        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = $e->getMessage();
        }
    }
}

$stmt = $pdo->prepare("
    SELECT
        i.*,
        c.customer_name,
        c.phone,
        c.address,
        tech.full_name AS technician_name,
        sales.full_name AS sales_person_name
    FROM invoices i
    LEFT JOIN customers c ON i.customer_id = c.id
    LEFT JOIN users tech ON i.technician_id = tech.id
    LEFT JOIN users sales ON i.sales_person_id = sales.id
    WHERE i.id = ?
    LIMIT 1
");
$stmt->execute([$invoice_id]);
$invoice = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$invoice) {
    die("Invoice not found.");
}

$stmt = $pdo->prepare("
    SELECT *
    FROM invoice_items
    WHERE invoice_id = ?
");
$stmt->execute([$invoice_id]);
$items = $stmt->fetchAll(PDO::FETCH_ASSOC);

$bankAccounts = $pdo->query("
    SELECT id, account_name, account_number, bank_name, current_balance
    FROM bank_accounts
    WHERE status = 'active'
    ORDER BY account_name ASC
")->fetchAll(PDO::FETCH_ASSOC);

$incomeAccounts = $pdo->query("
    SELECT id, account_name
    FROM chart_of_accounts
    ORDER BY account_name ASC
")->fetchAll(PDO::FETCH_ASSOC);

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<link rel="stylesheet" href="../bower_components/datatables.net-bs/css/dataTables.bootstrap.min.css">

<div class="content-wrapper">
    <section class="content-header">
        <h1>Invoice Approval</h1>
    </section>

    <section class="content">
        <?php if ($error): ?>
            <div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>

        <?php if ($success): ?>
            <div class="alert alert-success"><?php echo htmlspecialchars($success); ?></div>
        <?php endif; ?>

        <div class="row">
            <div class="col-md-6">
                <div class="box">
                    <div class="box-header with-border">
                        <h3 class="box-title">Customer Details</h3>
                    </div>
                    <div class="box-body">
                        <p><strong>Customer:</strong> <?php echo htmlspecialchars($invoice['customer_name'] ?? '-'); ?></p>
                        <p><strong>Phone:</strong> <?php echo htmlspecialchars($invoice['phone'] ?? '-'); ?></p>
                        <p><strong>Address:</strong> <?php echo htmlspecialchars($invoice['address'] ?? '-'); ?></p>
                    </div>
                </div>
            </div>

            <div class="col-md-6">
                <div class="box">
                    <div class="box-header with-border">
                        <h3 class="box-title">Invoice Details</h3>
                    </div>
                    <div class="box-body">
                        <p><strong>Invoice No:</strong> <?php echo htmlspecialchars($invoice['invoice_no']); ?></p>
                        <p><strong>Date:</strong> <?php echo htmlspecialchars($invoice['invoice_date']); ?></p>
                        <p><strong>Technician:</strong> <?php echo htmlspecialchars($invoice['technician_name'] ?? '-'); ?></p>
                        <p><strong>Sales Person:</strong> <?php echo htmlspecialchars($invoice['sales_person_name'] ?? '-'); ?></p>
                        <p><strong>Total:</strong> <?php echo number_format((float)$invoice['total_amount'], 2); ?></p>
                        <p><strong>Paid:</strong> <?php echo number_format((float)($invoice['paid_amount'] ?? 0), 2); ?></p>
                        <p><strong>Balance:</strong> <?php echo number_format((float)($invoice['balance_amount'] ?? $invoice['total_amount']), 2); ?></p>
                        <p><strong>Payment Status:</strong> <?php echo paymentBadge($invoice['payment_status'] ?? 'unpaid'); ?></p>
                        <p><strong>Invoice Status:</strong> <?php echo invoiceStatusBadge($invoice['invoice_status'] ?? 'pending_approval'); ?></p>
                    </div>
                </div>
            </div>
        </div>

        <div class="box">
            <div class="box-header with-border">
                <h3 class="box-title">Invoice Items</h3>
            </div>
            <div class="box-body table-responsive">
                <table id="invoiceItemsTable" class="table table-bordered table-striped">
                    <thead>
                        <tr>
                            <th>Description</th>
                            <th>Plate No</th>
                            <th>SIM Card</th>
                            <th>IMEI</th>
                            <th>Amount</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($items as $row): ?>
                            <tr>
                                <td><?php echo htmlspecialchars($row['description']); ?></td>
                                <td><?php echo htmlspecialchars($row['plate_no'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['simcard_no'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['imei_no'] ?? '-'); ?></td>
                                <td><?php echo number_format((float)$row['line_total'], 2); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <?php if (($invoice['invoice_status'] ?? '') !== 'approved'): ?>
            <div class="box box-primary">
                <div class="box-header with-border">
                    <h3 class="box-title">Receive Payment / Final Approve</h3>
                </div>

                <form method="post">
                    <div class="box-body">
                        <div class="row">
                            <div class="col-md-3">
                                <div class="form-group">
                                    <label>Bank Account</label>
                                    <select name="bank_account_id" class="form-control" required>
                                        <option value="">Select Bank Account</option>
                                        <?php foreach ($bankAccounts as $acc): ?>
                                            <option value="<?php echo $acc['id']; ?>">
                                                <?php
                                                echo htmlspecialchars(
                                                    ($acc['account_name'] ?? '') . ' - ' .
                                                    ($acc['bank_name'] ?? '') . ' - ' .
                                                    ($acc['account_number'] ?? '') .
                                                    ' | Balance: ' . number_format((float)($acc['current_balance'] ?? 0), 2)
                                                );
                                                ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>

                            <div class="col-md-3">
                                <div class="form-group">
                                    <label>Business Unit</label>
                                    <select name="business_unit" class="form-control" required>
                                        <option value="">Select Business Unit</option>
                                        <option value="Lesotech">Lesotech</option>
                                        <option value="Personal">Personal</option>
                                    </select>
                                </div>
                            </div>

                            <div class="col-md-3">
                                <div class="form-group">
                                    <label>Income Account</label>
                                    <select name="income_account_id" class="form-control" required>
                                        <option value="">Select Income Account</option>
                                        <?php foreach ($incomeAccounts as $acc): ?>
                                            <option value="<?php echo $acc['id']; ?>">
                                                <?php echo htmlspecialchars($acc['account_name']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>

                            <div class="col-md-3">
                                <div class="form-group">
                                    <label>Amount Received Now</label>
                                    <input
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        max="<?php echo number_format((float)($invoice['balance_amount'] ?? $invoice['total_amount']), 2, '.', ''); ?>"
                                        name="received_amount"
                                        class="form-control"
                                        value="<?php echo number_format((float)($invoice['balance_amount'] ?? $invoice['total_amount']), 2, '.', ''); ?>"
                                        required
                                    >
                                    <p class="help-block">
                                        Default is remaining balance.
                                    </p>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="box-footer">
                        <button type="submit" name="approve_invoice" class="btn btn-success">
                            <i class="fa fa-check"></i> Save Payment / Approve
                        </button>
                        <a href="invoice_approvals.php" class="btn btn-default">Back</a>
                    </div>
                </form>
            </div>
        <?php else: ?>
            <div class="alert alert-success">
                This invoice is fully paid and approved.
            </div>
        <?php endif; ?>
    </section>
</div>

<script src="../bower_components/datatables.net/js/jquery.dataTables.min.js"></script>
<script src="../bower_components/datatables.net-bs/js/dataTables.bootstrap.min.js"></script>
<script>
$(function () {
    $('#invoiceItemsTable').DataTable({
        responsive: true,
        autoWidth: false,
        paging: true,
        searching: false,
        info: false,
        ordering: false
    });
});
</script>

<?php include "../includes/footer.php"; ?>