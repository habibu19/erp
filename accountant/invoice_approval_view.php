<?php
require_once "../includes/auth.php";
requireRole(['accountant', 'admin', 'manager']);
require_once "../config/db.php";
require_once "../includes/functions.php";
require_once "../includes/bank_ledger.php";

$pageTitle = "Invoice Approval";
$error = '';
$success = flash('success');
$invoice_id = (int)($_GET['id'] ?? 0);
if ($invoice_id <= 0) die('Invalid invoice ID.');

function paymentBadge($status) {
    $map = ['paid'=>'success','partial'=>'warning','unpaid'=>'danger'];
    $cls = $map[strtolower($status ?? 'unpaid')] ?? 'default';
    return '<span class="label label-'.$cls.'">'.htmlspecialchars(ucfirst($status ?: 'unpaid')).'</span>';
}

function invoiceStatusBadge($status) {
    $map = [
        'approved' => 'success',
        'rejected' => 'danger',
        'pending_approval' => 'warning',
        'unapproved' => 'warning',
        'draft' => 'default'
    ];
    $label = str_replace('_', ' ', $status ?: 'draft');
    $cls = $map[strtolower($status ?? 'draft')] ?? 'default';
    return '<span class="label label-'.$cls.'">'.htmlspecialchars(ucwords($label)).'</span>';
}

function generateInvoiceLedgerRef(): string
{
    return 'INV-' . date('Ymd') . '-' . rand(1000, 9999);
}

function ensureInvoiceApprovalStockTables(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS simcard_stock (
        id INT AUTO_INCREMENT PRIMARY KEY,
        total INT NOT NULL DEFAULT 0
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS business_unit_stock (
        id INT AUTO_INCREMENT PRIMARY KEY,
        business_unit VARCHAR(50) NOT NULL,
        total INT NOT NULL DEFAULT 0,
        UNIQUE KEY uniq_business_unit (business_unit)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS stock_activity (
        id INT AUTO_INCREMENT PRIMARY KEY,
        stock_type VARCHAR(50) NOT NULL,
        stock_id INT NULL,
        business_unit VARCHAR(50) NULL,
        quantity_added INT NOT NULL DEFAULT 0,
        old_total INT NOT NULL DEFAULT 0,
        new_total INT NOT NULL DEFAULT 0,
        activity_date DATETIME NOT NULL,
        created_by INT NULL,
        note VARCHAR(255) NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $count = (int)$pdo->query("SELECT COUNT(*) FROM simcard_stock")->fetchColumn();
    if ($count === 0) {
        $pdo->exec("INSERT INTO simcard_stock (total) VALUES (0)");
    }

    $check = $pdo->prepare("SELECT COUNT(*) FROM business_unit_stock WHERE business_unit = ?");
    $insert = $pdo->prepare("INSERT INTO business_unit_stock (business_unit, total) VALUES (?, 0)");
    foreach (['Lesotech', 'Personal'] as $unit) {
        $check->execute([$unit]);
        if ((int)$check->fetchColumn() === 0) {
            $insert->execute([$unit]);
        }
    }
}

function approvalTableHasColumn(PDO $pdo, string $table, string $column): bool {
    try {
        $stmt = $pdo->prepare("SHOW COLUMNS FROM `$table` LIKE ?");
        $stmt->execute([$column]);
        return (bool)$stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return false;
    }
}

function approvalNormalizeBusinessUnit(string $businessUnit): string {
    return (strpos(strtoupper(trim($businessUnit)), 'PERSONAL') !== false) ? 'Personal' : 'Lesotech';
}

function approvalInvoiceItemsQty(PDO $pdo, int $invoiceId): int {
    $stmt = $pdo->prepare("SELECT COALESCE(SUM(CASE WHEN qty IS NULL OR qty <= 0 THEN 1 ELSE qty END),0) FROM invoice_items WHERE invoice_id=?");
    $stmt->execute([$invoiceId]);
    return (int)$stmt->fetchColumn();
}

function deductApprovalStocks(PDO $pdo, array $invoice, string $businessUnit, int $qty, int $userId): void {
    if ($qty <= 0) return;

    ensureInvoiceApprovalStockTables($pdo);

    $invoiceId = (int)($invoice['id'] ?? 0);
    $invoiceNo = (string)($invoice['invoice_no'] ?? $invoiceId);
    $activityDate = !empty($invoice['invoice_date']) ? date('Y-m-d H:i:s', strtotime($invoice['invoice_date'] . ' 00:00:00')) : date('Y-m-d H:i:s');
    $unitName = approvalNormalizeBusinessUnit($businessUnit ?: (string)($invoice['business_unit'] ?? 'Lesotech'));

    $simStmt = $pdo->query("SELECT * FROM simcard_stock ORDER BY id ASC LIMIT 1 FOR UPDATE");
    $sim = $simStmt->fetch(PDO::FETCH_ASSOC);
    if (!$sim) throw new Exception('Simcard stock record haijapatikana.');

    $simOld = (int)($sim['total'] ?? 0);
    $simNew = $simOld - $qty; // allow negative
    $pdo->prepare("UPDATE simcard_stock SET total=? WHERE id=?")->execute([$simNew, (int)$sim['id']]);

    $insertActivity = $pdo->prepare("INSERT INTO stock_activity (stock_type, stock_id, business_unit, quantity_added, old_total, new_total, activity_date, created_by, note) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $insertActivity->execute(['simcard', (int)$sim['id'], 'HALOTEL LINE', -$qty, $simOld, $simNew, $activityDate, $userId ?: null, 'Invoice ' . $invoiceNo . ' approved - simcard deducted']);

    $unitStmt = $pdo->prepare("SELECT * FROM business_unit_stock WHERE business_unit=? LIMIT 1 FOR UPDATE");
    $unitStmt->execute([$unitName]);
    $unit = $unitStmt->fetch(PDO::FETCH_ASSOC);
    if (!$unit) throw new Exception('Business unit stock haijapatikana kwa ' . $unitName . '.');

    $unitOld = (int)($unit['total'] ?? 0);
    $unitNew = $unitOld - $qty; // allow negative
    $pdo->prepare("UPDATE business_unit_stock SET total=? WHERE id=?")->execute([$unitNew, (int)$unit['id']]);
    $insertActivity->execute(['business_unit', (int)$unit['id'], $unitName, -$qty, $unitOld, $unitNew, $activityDate, $userId ?: null, 'Invoice ' . $invoiceNo . ' approved - ' . $unitName . ' stock deducted']);

    if ($invoiceId > 0 && approvalTableHasColumn($pdo, 'invoices', 'simcard_stock_deducted')) {
        $pdo->prepare("UPDATE invoices SET simcard_stock_deducted=1 WHERE id=?")->execute([$invoiceId]);
    }
}


if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_invoice_payment'])) {
    $bank_account_id   = (int)($_POST['bank_account_id'] ?? 0);
    $business_unit     = trim($_POST['business_unit'] ?? '');
    $income_account_id = (int)($_POST['income_account_id'] ?? 0);
    $received_amount   = round((float)($_POST['received_amount'] ?? 0), 2);
    $contract_note     = trim($_POST['contract_note'] ?? '');

    try {
        if ($bank_account_id <= 0 || $business_unit === '' || $income_account_id <= 0) {
            throw new Exception('Bank account, business unit and income account are required.');
        }
        if ($received_amount < 0) {
            throw new Exception('Received amount cannot be negative.');
        }

        $pdo->beginTransaction();

        $stmt = $pdo->prepare("
            SELECT 
                i.*,
                c.customer_name,
                c.phone,
                c.address,
                tech.full_name AS technician_name,
                sales.full_name AS sales_person_name
            FROM invoices i
            LEFT JOIN customers c ON c.id = i.customer_id
            LEFT JOIN users tech ON tech.id = i.technician_id
            LEFT JOIN users sales ON sales.id = i.sales_person_id
            WHERE i.id = ?
            LIMIT 1
            FOR UPDATE
        ");
        $stmt->execute([$invoice_id]);
        $invoice = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$invoice) {
            throw new Exception('Invoice not found.');
        }

        if (($invoice['invoice_status'] ?? '') === 'rejected') {
            throw new Exception('Rejected invoice cannot be processed.');
        }

        $total     = round((float)($invoice['total_amount'] ?? 0), 2);
        $oldPaid   = round((float)($invoice['paid_amount'] ?? 0), 2);
        $remaining = max(round($total - $oldPaid, 2), 0);

        if ($received_amount > $remaining + 0.009) {
            throw new Exception('Amount received now cannot be greater than remaining balance of ' . number_format($remaining, 2));
        }

        $newPaid = round($oldPaid + $received_amount, 2);
        if ($newPaid > $total && abs($newPaid - $total) < 0.02) {
            $newPaid = $total;
        }

        $balance = max(round($total - $newPaid, 2), 0);

        if ($newPaid <= 0) {
            $paymentStatus = 'unpaid';
            $invoiceStatus = 'unapproved';
        } elseif ($balance > 0) {
            $paymentStatus = 'partial';
            $invoiceStatus = 'pending_approval';
        } else {
            $paymentStatus = 'paid';
            $invoiceStatus = 'approved';
        }
        if ($invoiceStatus === 'approved' && (int)($invoice['simcard_stock_deducted'] ?? 0) !== 1) {
            $requiredStockQty = approvalInvoiceItemsQty($pdo, $invoice_id);
            if ($requiredStockQty <= 0) {
                throw new Exception('Invoice hii haina items za kupunguza stock.');
            }
            deductApprovalStocks($pdo, $invoice, $business_unit, $requiredStockQty, (int)($_SESSION['user_id'] ?? 0));
        }


        $pdo->prepare("
            UPDATE invoices
            SET invoice_status = ?,
                paid_amount = ?,
                balance_amount = ?,
                payment_status = ?,
                bank_account_id = ?,
                revenue_account_id = ?,
                business_unit = ?,
                approved_by = CASE WHEN ? = 'approved' THEN ? ELSE approved_by END,
                approved_at = CASE WHEN ? = 'approved' THEN NOW() ELSE approved_at END,
                ledger_posted = CASE WHEN ? = 'approved' AND ? > 0 THEN 1 ELSE ledger_posted END,
                updated_at = NOW()
            WHERE id = ?
        ")->execute([
            $invoiceStatus,
            $newPaid,
            $balance,
            $paymentStatus,
            $bank_account_id,
            $income_account_id,
            $business_unit,
            $invoiceStatus,
            $_SESSION['user_id'],
            $invoiceStatus,
            $invoiceStatus,
            $newPaid,
            $invoice_id
        ]);

        if ($received_amount > 0) {
            $stmt = $pdo->prepare("
                INSERT INTO daily_collections (
                    collection_date,
                    invoice_id,
                    customer_id,
                    source_type,
                    reference_id,
                    account_id,
                    business_unit,
                    income_account_id,
                    amount,
                    received_by,
                    created_by,
                    notes,
                    created_at,
                    updated_at
                ) VALUES (
                    CURDATE(), ?, ?, 'invoice', ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW()
                )
            ");
            $stmt->execute([
                $invoice_id,
                $invoice['customer_id'],
                $invoice_id,
                $bank_account_id,
                $business_unit,
                $income_account_id,
                $received_amount,
                $_SESSION['user_id'],
                $_SESSION['user_id'],
                'Invoice payment received'
            ]);

            $collectionId = (int)$pdo->lastInsertId();

            ledger_add_entry($pdo, [
                'account_id'   => $bank_account_id,
                'entry_type'   => 'invoice',
                'direction'    => 'in',
                'amount'       => $received_amount,
                'reference_no' => generateInvoiceLedgerRef(),
                'source_table' => 'daily_collections',
                'source_id'    => $collectionId,
                'description'  => 'Invoice payment received for invoice ' . ($invoice['invoice_no'] ?? $invoice_id),
                'created_by'   => $_SESSION['user_id'] ?? null
            ]);
        }

        $itemsStmt = $pdo->prepare("
            SELECT ii.*, d.device_name, d.model
            FROM invoice_items ii
            LEFT JOIN devices d ON d.id = ii.device_id
            WHERE ii.invoice_id = ?
        ");
        $itemsStmt->execute([$invoice_id]);
        $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

        if ($invoiceStatus === 'approved') {
            foreach ($items as $item) {
                if (!empty($item['device_id'])) {
                    $pdo->prepare("
                        UPDATE devices
                        SET status = 'sold',
                            current_holder_type = 'customer',
                            current_holder_id = ?,
                            assigned_customer_id = ?,
                            plate_no = COALESCE(?, plate_no),
                            simcard_no = COALESCE(?, simcard_no)
                        WHERE id = ?
                    ")->execute([
                        $invoice['customer_id'],
                        $invoice['customer_id'],
                        $item['plate_no'] ?: null,
                        $item['simcard_no'] ?: null,
                        $item['device_id']
                    ]);

                    try {
                        $pdo->prepare("
                            UPDATE device_allocations
                            SET allocation_status = 'used',
                                closed_at = NOW(),
                                invoice_id = ?
                            WHERE device_id = ?
                              AND allocation_status = 'allocated'
                        ")->execute([$invoice_id, $item['device_id']]);
                    } catch (Throwable $e) {}

                    try {
                        $pdo->prepare("
                            INSERT INTO stock_movements (
                                device_id, movement_type, from_location, to_location,
                                from_status, to_status, technician_id, customer_id,
                                invoice_id, reference_type, reference_id, movement_date,
                                done_by, notes
                            ) VALUES (
                                ?, 'sale', 'technician', 'customer', 'assigned', 'sold',
                                ?, ?, ?, 'invoice', ?, NOW(), ?, ?
                            )
                        ")->execute([
                            $item['device_id'],
                            $invoice['technician_id'],
                            $invoice['customer_id'],
                            $invoice_id,
                            $invoice_id,
                            $_SESSION['user_id'],
                            'Device sold after invoice approval'
                        ]);
                    } catch (Throwable $e) {}

                    $contractNo = 'SUB-' . $invoice_id . '-' . $item['device_id'];
                    $details = 'Invoice ' . ($invoice['invoice_no'] ?? '') .
                        ' | Device: ' . ($item['device_name'] ?: $item['description']) .
                        ' | Plate: ' . ($item['plate_no'] ?: '-') .
                        ' | SIM: ' . ($item['simcard_no'] ?: '-') .
                        ' | IMEI: ' . ($item['imei_no'] ?: '-') .
                        ($contract_note ? ' | Note: ' . $contract_note : '');

                    $check = $pdo->prepare("
                        SELECT id
                        FROM subscriptions
                        WHERE invoice_id = ?
                          AND device_id = ?
                        LIMIT 1
                    ");
                    $check->execute([$invoice_id, $item['device_id']]);
                    $existing = $check->fetch(PDO::FETCH_ASSOC);

                    if ($existing) {
                        $pdo->prepare("
                            UPDATE subscriptions
                            SET customer_id = ?,
                                customer_name = ?,
                                phone = ?,
                                device_id = ?,
                                plate_no = ?,
                                simcard_no = ?,
                                imei_no = ?,
                                device_name = ?,
                                device_model = ?,
                                sales_person_id = ?,
                                technician_id = ?,
                                bank_account_id = ?,
                                business_unit = ?,
                                income_account_id = ?,
                                amount = 0,
                                start_date = CURDATE(),
                                end_date = DATE_ADD(CURDATE(), INTERVAL 1 YEAR),
                                status = 'active',
                                contract_no = ?,
                                contract_details = ?,
                                is_first_year_free = 1,
                                notes = ?
                            WHERE id = ?
                        ")->execute([
                            $invoice['customer_id'],
                            $invoice['customer_name'],
                            $invoice['phone'],
                            $item['device_id'],
                            $item['plate_no'],
                            $item['simcard_no'],
                            $item['imei_no'],
                            $item['device_name'] ?: $item['description'],
                            $item['model'],
                            $invoice['sales_person_id'],
                            $invoice['technician_id'],
                            $bank_account_id,
                            $business_unit,
                            $income_account_id,
                            $contractNo,
                            $details,
                            $invoice['address'],
                            $existing['id']
                        ]);
                    } else {
                        $pdo->prepare("
                            INSERT INTO subscriptions (
                                customer_id, customer_name, phone, device_id, plate_no,
                                simcard_no, imei_no, device_name, device_model, plan_id,
                                invoice_id, sales_person_id, technician_id, start_date,
                                end_date, amount, business_unit, income_account_id,
                                bank_account_id, status, contract_no, contract_details,
                                is_first_year_free, created_by, notes
                            ) VALUES (
                                ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, CURDATE(),
                                DATE_ADD(CURDATE(), INTERVAL 1 YEAR), 0, ?, ?, ?, 'active',
                                ?, ?, 1, ?, ?
                            )
                        ")->execute([
                            $invoice['customer_id'],
                            $invoice['customer_name'],
                            $invoice['phone'],
                            $item['device_id'],
                            $item['plate_no'],
                            $item['simcard_no'],
                            $item['imei_no'],
                            $item['device_name'] ?: $item['description'],
                            $item['model'],
                            $invoice_id,
                            $invoice['sales_person_id'],
                            $invoice['technician_id'],
                            $business_unit,
                            $income_account_id,
                            $bank_account_id,
                            $contractNo,
                            $details,
                            $_SESSION['user_id'],
                            $invoice['address']
                        ]);
                    }
                }
            }

            try {
                $pdo->prepare("
                    INSERT INTO invoice_approvals (
                        invoice_id, action, action_by, business_unit, comments, action_date
                    ) VALUES (?, 'approved', ?, ?, ?, NOW())
                ")->execute([
                    $invoice_id,
                    $_SESSION['user_id'],
                    $business_unit,
                    'Invoice fully settled and approved'
                ]);
            } catch (Throwable $e) {}

            flash('success', 'Invoice approved successfully. Payment posted to ledger and invoice marked full paid.');
        } else {
            try {
                $pdo->prepare("
                    INSERT INTO invoice_approvals (
                        invoice_id, action, action_by, business_unit, comments, action_date
                    ) VALUES (?, 'payment_received', ?, ?, ?, NOW())
                ")->execute([
                    $invoice_id,
                    $_SESSION['user_id'],
                    $business_unit,
                    'Partial payment received: ' . number_format($received_amount, 2)
                ]);
            } catch (Throwable $e) {}

            flash('success', 'Payment saved successfully. Invoice marked partial and remains pending until fully paid.');
        }

        $pdo->commit();
        header('Location: invoice_approval_view.php?id=' . $invoice_id);
        exit;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $e->getMessage();
    }
}

$stmt = $pdo->prepare("
    SELECT i.*, c.customer_name, c.phone, c.address,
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
if (!$invoice) die('Invoice not found.');

$stmt = $pdo->prepare("
    SELECT ii.*, d.device_name, d.model
    FROM invoice_items ii
    LEFT JOIN devices d ON d.id = ii.device_id
    WHERE ii.invoice_id = ?
");
$stmt->execute([$invoice_id]);
$items = $stmt->fetchAll(PDO::FETCH_ASSOC);

$bankAccounts = $pdo->query("
    SELECT id, account_name, account_number, bank_name, current_balance
    FROM bank_accounts
    WHERE status='active'
    ORDER BY account_name ASC
")->fetchAll(PDO::FETCH_ASSOC);

$incomeAccounts = $pdo->query("
    SELECT id, account_code, account_name
    FROM chart_of_accounts
    WHERE statement_section='income' OR account_type_id=6
    ORDER BY account_code ASC
")->fetchAll(PDO::FETCH_ASSOC);

$remaining = max(round((float)$invoice['total_amount'] - (float)$invoice['paid_amount'], 2), 0);

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper">
    <section class="content-header"><h1>Invoice Approval</h1></section>
    <section class="content">
        <?php if ($error): ?><div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div><?php endif; ?>
        <?php if ($success): ?><div class="alert alert-success"><?php echo htmlspecialchars($success); ?></div><?php endif; ?>

        <div class="row">
            <div class="col-md-6">
                <div class="box box-primary">
                    <div class="box-header with-border"><h3 class="box-title">Invoice Details</h3></div>
                    <div class="box-body">
                        <p><strong>Invoice No:</strong> <?php echo htmlspecialchars($invoice['invoice_no']); ?></p>
                        <p><strong>Customer:</strong> <?php echo htmlspecialchars($invoice['customer_name'] ?? '-'); ?></p>
                        <p><strong>Phone:</strong> <?php echo htmlspecialchars($invoice['phone'] ?? '-'); ?></p>
                        <p><strong>Technician:</strong> <?php echo htmlspecialchars($invoice['technician_name'] ?? '-'); ?></p>
                        <p><strong>Sales Person:</strong> <?php echo htmlspecialchars($invoice['sales_person_name'] ?? '-'); ?></p>
                        <p><strong>Invoice Date:</strong> <?php echo htmlspecialchars($invoice['invoice_date']); ?></p>
                        <p><strong>Total:</strong> <?php echo number_format((float)$invoice['total_amount'], 2); ?></p>
                        <p><strong>Paid:</strong> <?php echo number_format((float)$invoice['paid_amount'], 2); ?> <?php echo paymentBadge($invoice['payment_status']); ?></p>
                        <p><strong>Balance:</strong> <?php echo number_format((float)$invoice['balance_amount'], 2); ?></p>
                        <p><strong>Status:</strong> <?php echo invoiceStatusBadge($invoice['invoice_status']); ?></p>
                    </div>
                </div>
            </div>

            <div class="col-md-6">
                <div class="box box-success">
                    <div class="box-header with-border"><h3 class="box-title">Receive Payment / Approve</h3></div>
                    <form method="post">
                        <div class="box-body">
                            <div class="form-group">
                                <label>Bank Account</label>
                                <select name="bank_account_id" class="form-control" required>
                                    <option value="">Select</option>
                                    <?php foreach ($bankAccounts as $acc): ?>
                                        <option value="<?php echo (int)$acc['id']; ?>" <?php echo ((int)$invoice['bank_account_id'] === (int)$acc['id']) ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($acc['account_name'].' - '.$acc['bank_name'].' | Bal: '.number_format((float)$acc['current_balance'],2)); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="form-group">
                                <label>Business Unit</label>
                                <select name="business_unit" class="form-control" required>
                                    <option value="Lesotech" <?php echo ($invoice['business_unit'] === 'Lesotech') ? 'selected' : ''; ?>>Lesotech</option>
                                    <option value="Personal" <?php echo ($invoice['business_unit'] === 'Personal') ? 'selected' : ''; ?>>Personal</option>
                                </select>
                            </div>

                            <div class="form-group">
                                <label>Income Account</label>
                                <select name="income_account_id" class="form-control" required>
                                    <option value="">Select</option>
                                    <?php foreach ($incomeAccounts as $acc): ?>
                                        <option value="<?php echo (int)$acc['id']; ?>" <?php echo ((int)$invoice['revenue_account_id'] === (int)$acc['id']) ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars(($acc['account_code'] ? $acc['account_code'].' - ' : '').$acc['account_name']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="form-group">
                                <label>Amount Received Now</label>
                                <input type="number" step="0.01" min="0" max="<?php echo htmlspecialchars(number_format($remaining,2,'.','')); ?>" name="received_amount" class="form-control" value="<?php echo htmlspecialchars(number_format($remaining,2,'.','')); ?>" required>
                                <p class="help-block">
                                    Remaining balance: <?php echo number_format($remaining, 2); ?><br>
                                    If amount matches remaining balance, invoice becomes <strong>Full Paid</strong> and <strong>Approved</strong>.<br>
                                    If amount is less than remaining balance, invoice becomes <strong>Partial</strong> and stays <strong>Pending</strong>.
                                </p>
                            </div>

                            <div class="form-group">
                                <label>Contract Note</label>
                                <textarea name="contract_note" class="form-control" rows="3" placeholder="Extra details to keep in subscription contract"></textarea>
                            </div>
                        </div>

                        <div class="box-footer">
                            <button type="submit" name="save_invoice_payment" class="btn btn-success">Save Payment / Approve</button>
                            <a href="invoice_edit.php?id=<?php echo (int)$invoice_id; ?>" class="btn btn-primary">Edit</a>
                            <a href="invoice_delete.php?id=<?php echo (int)$invoice_id; ?>" class="btn btn-danger" onclick="return confirm('Delete this invoice?');">Delete</a>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <div class="box">
            <div class="box-header with-border"><h3 class="box-title">Invoice Items</h3></div>
            <div class="box-body table-responsive">
                <table class="table table-bordered table-striped">
                    <thead>
                        <tr>
                            <th>Type</th>
                            <th>Description</th>
                            <th>Device</th>
                            <th>Plate</th>
                            <th>SIM</th>
                            <th>IMEI</th>
                            <th>Qty</th>
                            <th>Unit Price</th>
                            <th>Total</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($items as $item): ?>
                            <tr>
                                <td><?php echo htmlspecialchars($item['item_type']); ?></td>
                                <td><?php echo htmlspecialchars($item['description']); ?></td>
                                <td><?php echo htmlspecialchars($item['device_name'] ?: '-'); ?></td>
                                <td><?php echo htmlspecialchars($item['plate_no'] ?: '-'); ?></td>
                                <td><?php echo htmlspecialchars($item['simcard_no'] ?: '-'); ?></td>
                                <td><?php echo htmlspecialchars($item['imei_no'] ?: '-'); ?></td>
                                <td><?php echo (int)$item['qty']; ?></td>
                                <td><?php echo number_format((float)$item['unit_price'], 2); ?></td>
                                <td><?php echo number_format((float)($item['line_total'] ?? $item['total_amount'] ?? 0), 2); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>
</div>
<?php include "../includes/footer.php"; ?>
