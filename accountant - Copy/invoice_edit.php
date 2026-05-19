<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant', 'manager']);
require_once "../config/db.php";

$pageTitle = "Edit Invoice";
$error = '';

function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

function hasTable(PDO $pdo, string $table): bool {
    static $cache = [];
    if (isset($cache[$table])) return $cache[$table];
    $stmt = $pdo->prepare("SHOW TABLES LIKE ?");
    $stmt->execute([$table]);
    return $cache[$table] = (bool)$stmt->fetchColumn();
}

function getColumns(PDO $pdo, string $table): array {
    static $cache = [];
    if (isset($cache[$table])) return $cache[$table];
    $cols = [];
    try {
        foreach ($pdo->query("SHOW COLUMNS FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $cols[$c['Field']] = true;
        }
    } catch (Throwable $e) {
    }
    return $cache[$table] = $cols;
}

function hasColumn(PDO $pdo, string $table, string $column): bool {
    $cols = getColumns($pdo, $table);
    return isset($cols[$column]);
}

function addActivityLog(PDO $pdo, int $invoiceId, string $message): void {
    if (!hasTable($pdo, 'activity_logs')) return;
    try {
        $stmt = $pdo->prepare("INSERT INTO activity_logs (module_name, action_name, record_type, record_id, user_id, description, created_at)
                               VALUES ('invoice', 'update', 'invoice', ?, ?, ?, NOW())");
        $stmt->execute([$invoiceId, $_SESSION['user_id'] ?? null, $message]);
    } catch (Throwable $e) {
    }
}

function getInvoiceFundCollectionAmount(PDO $pdo, int $invoiceId): float {
    if (!hasTable($pdo, 'daily_collections')) return 0.0;
    $total = 0.0;

    // 1) Prefer rows explicitly marked as non-bank invoice fund usage.
    $queries = [
        "SELECT COALESCE(SUM(amount),0) FROM daily_collections WHERE invoice_id = ? AND source_type = 'fund'",
        "SELECT COALESCE(SUM(amount),0) FROM daily_collections WHERE invoice_id = ? AND source_type = 'other' AND (notes LIKE '%fund%' OR notes LIKE '%technician fund%')",
        "SELECT COALESCE(SUM(amount),0) FROM daily_collections WHERE invoice_id = ? AND notes LIKE '%technician fund%'"
    ];

    foreach ($queries as $sql) {
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$invoiceId]);
            $value = round((float)($stmt->fetchColumn() ?? 0), 2);
            if ($value > 0) {
                $total = max($total, $value);
            }
        } catch (Throwable $e) {
        }
    }

    return round($total, 2);
}

function getInvoiceCollections(PDO $pdo, int $invoiceId): array {
    if (!hasTable($pdo, 'daily_collections')) return [];
    $stmt = $pdo->prepare("SELECT * FROM daily_collections WHERE invoice_id = ? ORDER BY id DESC");
    $stmt->execute([$invoiceId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function reverseBankForInvoice(PDO $pdo, int $invoiceId): float {
    if (!hasTable($pdo, 'daily_collections') || !hasTable($pdo, 'bank_accounts')) return 0.0;

    $stmt = $pdo->prepare("
        SELECT account_id, SUM(amount) AS total_amount
        FROM daily_collections
        WHERE invoice_id = ?
          AND account_id IS NOT NULL
          AND amount > 0
        GROUP BY account_id
    ");
    $stmt->execute([$invoiceId]);
    $groups = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

    $reversedTotal = 0.0;

    foreach ($groups as $group) {
        $accountId = (int)($group['account_id'] ?? 0);
        $amount = round((float)($group['total_amount'] ?? 0), 2);
        if ($accountId <= 0 || $amount <= 0) continue;

        $up = $pdo->prepare("UPDATE bank_accounts SET current_balance = COALESCE(current_balance, 0) - ? WHERE id = ?");
        $up->execute([$amount, $accountId]);

        if ($up->rowCount() > 0) {
            $reversedTotal += $amount;
        }

        if (hasTable($pdo, 'bank_ledger')) {
            $ref = 'INV-EDIT-REV-' . $invoiceId . '-' . $accountId;
            $stmt = $pdo->prepare("
                INSERT INTO bank_ledger
                (account_id, entry_date, entry_type, direction, amount, reference_no, source_table, source_id, description, created_by, created_at)
                VALUES (?, NOW(), 'reversal', 'out', ?, ?, 'invoices', ?, ?, ?, NOW())
            ");
            $stmt->execute([
                $accountId,
                $amount,
                $ref,
                $invoiceId,
                'Invoice edit reversal for invoice #' . $invoiceId,
                $_SESSION['user_id'] ?? null
            ]);
        }
    }

    return round($reversedTotal, 2);
}

function restoreFundsForInvoice(PDO $pdo, int $invoiceId, int $technicianId, int $customerId, float $restoreAmount): float {
    if ($restoreAmount <= 0 || !hasTable($pdo, 'funds')) return 0.0;

    $fundCols = getColumns($pdo, 'funds');
    $where = ["user_id = ?"];
    $params = [$technicianId];

    if ($customerId > 0 && isset($fundCols['receiver_customer_id'])) {
        $where[] = "receiver_customer_id = ?";
        $params[] = $customerId;
    }

    if (isset($fundCols['status'])) {
        $where[] = "status IN ('sent','approved','active')";
    }

    $orderParts = [];
    if (isset($fundCols['update_date'])) $orderParts[] = "CASE WHEN status='sent' THEN 0 ELSE 1 END";
    if (isset($fundCols['update_date'])) $orderParts[] = "update_date DESC";
    $orderParts[] = "id DESC";

    $sql = "SELECT * FROM funds WHERE " . implode(' AND ', $where) . " ORDER BY " . implode(', ', $orderParts);
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

    $remaining = round($restoreAmount, 2);
    $restored = 0.0;

    foreach ($rows as $row) {
        if ($remaining <= 0) break;
        $fundId = (int)($row['id'] ?? 0);
        if ($fundId <= 0) continue;

        
        $putBack = $remaining;

        $newStatus = 'approved';
        $sqlUp = "UPDATE funds SET amount = amount + ?, update_date = ?";
        if (isset($fundCols['status'])) {
            $sqlUp .= ", status = ?";
        }
        if (isset($fundCols['notes'])) {
            $sqlUp .= ", notes = ?";
        }
        $sqlUp .= " WHERE id = ?";

        $paramsUp = [$putBack, date('Y-m-d')];
        if (isset($fundCols['status'])) {
            $paramsUp[] = $newStatus;
        }
        if (isset($fundCols['notes'])) {
            $oldNotes = trim((string)($row['notes'] ?? ''));
            $append = 'Reversed from invoice #' . $invoiceId . ' on ' . date('Y-m-d H:i:s');
            $paramsUp[] = $oldNotes === '' ? $append : $oldNotes . "\n" . $append;
        }
        $paramsUp[] = $fundId;

        $up = $pdo->prepare($sqlUp);
        $up->execute($paramsUp);

        $restored += $putBack;
        $remaining = round($remaining - $putBack, 2);
    }

    return round($restored, 2);
}

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($id <= 0) {
    $_SESSION['error'] = "Invalid invoice ID.";
    header("Location: invoice_approvals.php");
    exit;
}

$stmt = $pdo->prepare("SELECT * FROM invoices WHERE id = ? LIMIT 1");
$stmt->execute([$id]);
$invoice = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$invoice) {
    $_SESSION['error'] = "Invoice not found.";
    header("Location: invoice_approvals.php");
    exit;
}

$customers = [];
$users = [];
try {
    $stmt = $pdo->query("SELECT id, customer_name FROM customers ORDER BY customer_name ASC");
    $customers = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {}
try {
    $stmt = $pdo->query("SELECT id, full_name FROM users ORDER BY full_name ASC");
    $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {}

$form = $_POST ?: $invoice;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_invoice'])) {
    $customer_id      = (int)($_POST['customer_id'] ?? 0);
    $technician_id    = (int)($_POST['technician_id'] ?? 0);
    $sales_person_id  = (int)($_POST['sales_person_id'] ?? 0);
    $invoice_date     = trim($_POST['invoice_date'] ?? date('Y-m-d'));
    $due_date         = trim($_POST['due_date'] ?? '');
    $business_unit    = trim($_POST['business_unit'] ?? '');
    $total_amount     = round((float)($_POST['total_amount'] ?? 0), 2);
    $paid_amount      = round((float)($_POST['paid_amount'] ?? 0), 2);
    $notes            = trim($_POST['notes'] ?? '');

    $form = $_POST;

    if ($customer_id <= 0 || $invoice_date === '' || $total_amount <= 0 || $business_unit === '') {
        $error = "Jaza taarifa zote muhimu vizuri.";
    } else {
        if ($paid_amount < 0) $paid_amount = 0;
        if ($paid_amount > $total_amount) $paid_amount = $total_amount;

        $oldPaid = round((float)($invoice['paid_amount'] ?? 0), 2);
        $oldTotal = round((float)($invoice['total_amount'] ?? 0), 2);
        $fundUsedOld = getInvoiceFundCollectionAmount($pdo, $id);
        $bankUsedOld = max(round($oldPaid - $fundUsedOld, 2), 0);

        $allowMetadataOnly = abs($paid_amount - $oldPaid) < 0.009;
        $allowFullReversal = ($paid_amount <= 0.009);

        if (!$allowMetadataOnly && !$allowFullReversal) {
            $error = "Kwa invoice iliyokwisha lipiwa, badili Paid Amount iwe 0 kwanza ili system ireverse bank na funds vizuri, kisha rudi approval page kuweka malipo mapya.";
        } else {
            $balance_amount = round($total_amount - $paid_amount, 2);
            if ($paid_amount <= 0) {
                $payment_status = 'unpaid';
                $invoice_status = 'unapproved';
            } elseif ($paid_amount < $total_amount) {
                $payment_status = 'partial';
                $invoice_status = 'unapproved';
            } else {
                $payment_status = 'paid';
                $invoice_status = 'unapproved';
            }

            try {
                $pdo->beginTransaction();

                if ((int)($invoice['ledger_posted'] ?? 0) === 1) {
                    throw new Exception("This invoice has already been posted to ledger. Reject it first before editing.");
                }

                if ($allowFullReversal && $oldPaid > 0) {
                    $bankReversed = reverseBankForInvoice($pdo, $id);
                    $fundRestored = restoreFundsForInvoice(
                        $pdo,
                        $id,
                        (int)($invoice['technician_id'] ?? 0),
                        (int)($invoice['customer_id'] ?? 0),
                        $fundUsedOld
                    );

                    // remove daily collections after reversals are done
                    if (hasTable($pdo, 'daily_collections')) {
                        $stmt = $pdo->prepare("DELETE FROM daily_collections WHERE invoice_id = ?");
                        $stmt->execute([$id]);
                    }

                    addActivityLog(
                        $pdo,
                        $id,
                        "Invoice payment reversed on edit. Old paid: " . number_format($oldPaid, 2) .
                        ", bank reversed: " . number_format($bankReversed, 2) .
                        ", funds restored: " . number_format($fundRestored, 2)
                    );
                }

                $stmt = $pdo->prepare("UPDATE invoices
                    SET customer_id = ?,
                        technician_id = ?,
                        sales_person_id = ?,
                        invoice_date = ?,
                        due_date = ?,
                        business_unit = ?,
                        total_amount = ?,
                        paid_amount = ?,
                        balance_amount = ?,
                        payment_status = ?,
                        invoice_status = ?,
                        notes = ?,
                        bank_account_id = CASE WHEN ? <= 0 THEN NULL ELSE bank_account_id END,
                        approved_by = CASE WHEN ? <= 0 THEN NULL ELSE approved_by END,
                        approved_at = CASE WHEN ? <= 0 THEN NULL ELSE approved_at END,
                        updated_at = NOW()
                    WHERE id = ?");
                $stmt->execute([
                    $customer_id,
                    $technician_id > 0 ? $technician_id : null,
                    $sales_person_id > 0 ? $sales_person_id : null,
                    $invoice_date,
                    $due_date !== '' ? $due_date : null,
                    $business_unit,
                    $total_amount,
                    $paid_amount,
                    $balance_amount,
                    $payment_status,
                    $invoice_status,
                    $notes !== '' ? $notes : null,
                    $paid_amount,
                    $paid_amount,
                    $paid_amount,
                    $id
                ]);

                addActivityLog($pdo, $id, "Invoice updated. Total: " . number_format($total_amount, 2) . ", Paid: " . number_format($paid_amount, 2));

                $pdo->commit();
                $_SESSION['success'] = "Invoice updated successfully.";
                header("Location: invoice_view.php?id=" . $id);
                exit;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $error = $e->getMessage();
            }
        }
    }
}

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper">
    <section class="content-header">
        <h1>Edit Invoice</h1>
    </section>

    <section class="content">
        <?php if ($error): ?>
            <div class="alert alert-danger"><?php echo h($error); ?></div>
        <?php endif; ?>

        <div class="box box-primary">
            <div class="box-header with-border">
                <h3 class="box-title">Invoice Form</h3>
            </div>

            <form method="post" autocomplete="off">
                <div class="box-body">
                    <div class="row">
                        <div class="col-md-4">
                            <label>Invoice No</label>
                            <input type="text" class="form-control" value="<?php echo h($invoice['invoice_no'] ?? '-'); ?>" readonly>
                        </div>

                        <div class="col-md-4">
                            <label>Customer</label>
                            <select name="customer_id" class="form-control" required>
                                <option value="">Select Customer</option>
                                <?php foreach ($customers as $customer): ?>
                                    <option value="<?php echo (int)$customer['id']; ?>" <?php echo ((int)($form['customer_id'] ?? 0) === (int)$customer['id']) ? 'selected' : ''; ?>>
                                        <?php echo h($customer['customer_name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-md-4">
                            <label>Business Unit</label>
                            <select name="business_unit" class="form-control" required>
                                <option value="">Select</option>
                                <option value="Lesotech" <?php echo (($form['business_unit'] ?? '') === 'Lesotech') ? 'selected' : ''; ?>>Lesotech</option>
                                <option value="Personal" <?php echo (($form['business_unit'] ?? '') === 'Personal') ? 'selected' : ''; ?>>Personal</option>
                            </select>
                        </div>

                        <div class="col-md-4">
                            <label>Technician</label>
                            <select name="technician_id" class="form-control">
                                <option value="">Select Technician</option>
                                <?php foreach ($users as $user): ?>
                                    <option value="<?php echo (int)$user['id']; ?>" <?php echo ((int)($form['technician_id'] ?? 0) === (int)$user['id']) ? 'selected' : ''; ?>>
                                        <?php echo h($user['full_name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-md-4">
                            <label>Sales Person</label>
                            <select name="sales_person_id" class="form-control">
                                <option value="">Select Sales Person</option>
                                <?php foreach ($users as $user): ?>
                                    <option value="<?php echo (int)$user['id']; ?>" <?php echo ((int)($form['sales_person_id'] ?? 0) === (int)$user['id']) ? 'selected' : ''; ?>>
                                        <?php echo h($user['full_name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-md-4">
                            <label>Invoice Date</label>
                            <input type="date" name="invoice_date" class="form-control" value="<?php echo h($form['invoice_date'] ?? date('Y-m-d')); ?>" required>
                        </div>

                        <div class="col-md-4">
                            <label>Due Date</label>
                            <input type="date" name="due_date" class="form-control" value="<?php echo h($form['due_date'] ?? ''); ?>">
                        </div>

                        <div class="col-md-4">
                            <label>Total Amount</label>
                            <input type="number" step="0.01" min="0.01" name="total_amount" id="total_amount" class="form-control" value="<?php echo h((string)($form['total_amount'] ?? 0)); ?>" required>
                        </div>

                        <div class="col-md-4">
                            <label>Paid Amount</label>
                            <input type="number" step="0.01" min="0" name="paid_amount" id="paid_amount" class="form-control" value="<?php echo h((string)($form['paid_amount'] ?? 0)); ?>" required>
                            <p class="help-block">Kwa invoice iliyokwisha lipiwa, ukiweka 0 mfumo utareverse bank na funds zote zilizohusiana na invoice hii.</p>
                        </div>

                        <div class="col-md-4">
                            <label>Expected Balance</label>
                            <input type="text" id="expected_balance" class="form-control" readonly>
                        </div>

                        <div class="col-md-4">
                            <label>Expected Payment Status</label>
                            <input type="text" id="expected_payment_status" class="form-control" readonly>
                        </div>

                        <div class="col-md-4">
                            <label>Invoice Approval Status</label>
                            <input type="text" class="form-control" value="Will remain unapproved until office approves" readonly>
                        </div>

                        <div class="col-md-12">
                            <label>Notes</label>
                            <textarea name="notes" class="form-control" rows="4"><?php echo h($form['notes'] ?? ''); ?></textarea>
                        </div>
                    </div>
                </div>

                <div class="box-footer">
                    <button type="submit" name="update_invoice" class="btn btn-primary">
                        <i class="fa fa-save"></i> Update Invoice
                    </button>
                    <a href="invoice_view.php?id=<?php echo (int)$id; ?>" class="btn btn-default">Back</a>
                </div>
            </form>
        </div>
    </section>
</div>
<?php include "../includes/footer.php"; ?>
<script>
jQuery(function ($) {
    function updateInvoiceSummary() {
        var total = parseFloat($('#total_amount').val() || 0);
        var paid = parseFloat($('#paid_amount').val() || 0);
        if (paid < 0) paid = 0;
        if (paid > total) paid = total;
        var balance = total - paid;
        $('#expected_balance').val(balance.toFixed(2));
        var status = 'Unpaid';
        if (paid <= 0) status = 'Unpaid';
        else if (paid < total) status = 'Partial';
        else status = 'Paid';
        $('#expected_payment_status').val(status);
    }
    $('#total_amount, #paid_amount').on('input change', updateInvoiceSummary);
    updateInvoiceSummary();
});
</script>
