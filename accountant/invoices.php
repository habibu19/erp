<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant', 'manager']);
require_once "../config/db.php";

$pageTitle = "Invoice Approvals";

$success = $_SESSION['success'] ?? '';
$error   = $_SESSION['error'] ?? '';
unset($_SESSION['success'], $_SESSION['error']);

function h($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function money($v){ return number_format((float)$v, 2); }

function tableHasColumn(PDO $pdo, string $table, string $column): bool {
    try {
        $s = $pdo->prepare("SHOW COLUMNS FROM `$table` LIKE ?");
        $s->execute([$column]);
        return (bool)$s->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

function tableExists(PDO $pdo, string $table): bool {
    try {
        $s = $pdo->prepare("SHOW TABLES LIKE ?");
        $s->execute([$table]);
        return (bool)$s->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

function invoiceStatusBadge($status) {
    $raw = trim((string)$status);
    $status = strtolower($raw);

    if ($status === 'approved') return '<span class="label label-success">Approved</span>';
    if ($status === 'rejected') return '<span class="label label-danger">Rejected</span>';
    if ($status === 'draft') return '<span class="label label-default">Draft</span>';

    return '<span class="label label-warning">Pending Approval</span>';
}

function paymentStatusBadge($status) {
    $status = strtolower(trim((string)$status));

    if ($status === 'paid') return '<span class="label label-success">Paid</span>';
    if ($status === 'partial') return '<span class="label label-info">Partial</span>';
    if ($status === 'unpaid' || $status === '') return '<span class="label label-danger">Unpaid</span>';

    return '<span class="label label-default">' . h($status) . '</span>';
}

function findAccountId(PDO $pdo, array $keywords): ?int {
    if (!tableExists($pdo, 'bank_accounts')) return null;

    foreach ($keywords as $keyword) {
        $stmt = $pdo->prepare("
            SELECT id 
            FROM bank_accounts
            WHERE LOWER(account_name) LIKE LOWER(?)
               OR LOWER(bank_name) LIKE LOWER(?)
            ORDER BY id ASC
            LIMIT 1
        ");
        $like = '%' . $keyword . '%';
        $stmt->execute([$like, $like]);
        $id = $stmt->fetchColumn();

        if ($id) return (int)$id;
    }

    return null;
}

function createAccountIfMissing(PDO $pdo, string $accountName): ?int {
    $existing = findAccountId($pdo, [$accountName]);
    if ($existing) return $existing;

    if (!tableExists($pdo, 'bank_accounts')) return null;

    $cols = [];
    $vals = [];
    $params = [];

    if (tableHasColumn($pdo, 'bank_accounts', 'account_name')) {
        $cols[] = 'account_name';
        $vals[] = '?';
        $params[] = $accountName;
    }

    if (tableHasColumn($pdo, 'bank_accounts', 'bank_name')) {
        $cols[] = 'bank_name';
        $vals[] = '?';
        $params[] = 'Income Account';
    }

    if (tableHasColumn($pdo, 'bank_accounts', 'opening_balance')) {
        $cols[] = 'opening_balance';
        $vals[] = '?';
        $params[] = 0;
    }

    if (tableHasColumn($pdo, 'bank_accounts', 'current_balance')) {
        $cols[] = 'current_balance';
        $vals[] = '?';
        $params[] = 0;
    }

    if (tableHasColumn($pdo, 'bank_accounts', 'status')) {
        $cols[] = 'status';
        $vals[] = '?';
        $params[] = 'active';
    }

    if (!$cols) return null;

    $sql = "INSERT INTO bank_accounts (" . implode(',', $cols) . ") VALUES (" . implode(',', $vals) . ")";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    return (int)$pdo->lastInsertId();
}

function adjustAccount(PDO $pdo, int $accountId, float $amount, string $direction): void {
    if (!tableExists($pdo, 'bank_accounts')) return;
    if (!tableHasColumn($pdo, 'bank_accounts', 'current_balance')) return;

    if ($direction === 'in') {
        $stmt = $pdo->prepare("UPDATE bank_accounts SET current_balance = COALESCE(current_balance,0) + ? WHERE id = ?");
    } else {
        $stmt = $pdo->prepare("UPDATE bank_accounts SET current_balance = COALESCE(current_balance,0) - ? WHERE id = ?");
    }

    $stmt->execute([$amount, $accountId]);
}

function ledgerAlreadyExists(PDO $pdo, int $invoiceId, string $entryType): bool {
    if (!tableExists($pdo, 'bank_ledger')) return false;

    $stmt = $pdo->prepare("
        SELECT id 
        FROM bank_ledger
        WHERE source_table = 'invoices'
          AND source_id = ?
          AND entry_type = ?
        LIMIT 1
    ");
    $stmt->execute([$invoiceId, $entryType]);

    return (bool)$stmt->fetchColumn();
}

function insertLedger(PDO $pdo, int $accountId, string $entryType, string $direction, float $amount, int $invoiceId, string $note = ''): void {
    if (!tableExists($pdo, 'bank_ledger')) return;

    $cols = [];
    $vals = [];
    $params = [];

    $map = [
        'account_id'    => $accountId,
        'entry_type'    => $entryType,
        'direction'     => $direction,
        'entry_date'    => date('Y-m-d'),
        'amount'        => $amount,
        'source_table'  => 'invoices',
        'source_id'     => $invoiceId,
        'description'   => $note,
        'note'          => $note,
        'created_by'    => $_SESSION['user_id'] ?? null,
        'created_at'    => date('Y-m-d H:i:s'),
    ];

    foreach ($map as $col => $val) {
        if (tableHasColumn($pdo, 'bank_ledger', $col)) {
            $cols[] = $col;
            $vals[] = '?';
            $params[] = $val;
        }
    }

    if (!$cols) return;

    $sql = "INSERT INTO bank_ledger (" . implode(',', $cols) . ") VALUES (" . implode(',', $vals) . ")";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    try {
        $pdo->beginTransaction();

        if ($action === 'approve_invoice') {
            $invoiceId = (int)($_POST['invoice_id'] ?? 0);

            $stmt = $pdo->prepare("SELECT * FROM invoices WHERE id = ? FOR UPDATE");
            $stmt->execute([$invoiceId]);
            $invoice = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$invoice) {
                throw new Exception("Invoice haijapatikana.");
            }

            $currentStatus = strtolower(trim((string)($invoice['invoice_status'] ?? '')));

            if ($currentStatus === 'approved') {
                throw new Exception("Invoice hii tayari imekuwa approved.");
            }

            $amount = (float)($invoice['total_amount'] ?? 0);

            $cashAccountId = findAccountId($pdo, ['cash']);
            $incomeAccountId = createAccountIfMissing($pdo, 'Installation Income');

            if (!$cashAccountId) {
                throw new Exception("Cash account haijapatikana kwenye bank_accounts.");
            }

            if (!$incomeAccountId) {
                throw new Exception("Installation Income account haijapatikana/haikuweza kutengenezwa.");
            }

            $updates = [
                "invoice_status = 'approved'"
            ];
            $params = [];

            if (tableHasColumn($pdo, 'invoices', 'approved_by')) {
                $updates[] = "approved_by = ?";
                $params[] = $_SESSION['user_id'] ?? null;
            }

            if (tableHasColumn($pdo, 'invoices', 'approved_at')) {
                $updates[] = "approved_at = ?";
                $params[] = date('Y-m-d H:i:s');
            }

            if (tableHasColumn($pdo, 'invoices', 'approval_date')) {
                $updates[] = "approval_date = ?";
                $params[] = date('Y-m-d');
            }

            $params[] = $invoiceId;

            $sql = "UPDATE invoices SET " . implode(", ", $updates) . " WHERE id = ?";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);

            if ($amount > 0 && !ledgerAlreadyExists($pdo, $invoiceId, 'invoice_approval_cash_deduction')) {
                adjustAccount($pdo, $cashAccountId, $amount, 'out');
                insertLedger(
                    $pdo,
                    $cashAccountId,
                    'invoice_approval_cash_deduction',
                    'out',
                    $amount,
                    $invoiceId,
                    'Invoice approved - deducted from Cash Account'
                );
            }

            if ($amount > 0 && !ledgerAlreadyExists($pdo, $invoiceId, 'installation_income')) {
                adjustAccount($pdo, $incomeAccountId, $amount, 'in');
                insertLedger(
                    $pdo,
                    $incomeAccountId,
                    'installation_income',
                    'in',
                    $amount,
                    $invoiceId,
                    'Invoice approved - Installation Income'
                );
            }

            $_SESSION['success'] = "Invoice imekuwa approved, cash imededuct, na Installation Income imeongezwa.";
        }

        if ($action === 'pay_invoice') {
            $invoiceId = (int)($_POST['invoice_id'] ?? 0);
            $accountId = (int)($_POST['account_id'] ?? 0);
            $payAmount = (float)($_POST['pay_amount'] ?? 0);

            if ($invoiceId <= 0) {
                throw new Exception("Invoice ID si sahihi.");
            }

            if ($accountId <= 0) {
                throw new Exception("Chagua account ya kupokea malipo.");
            }

            if ($payAmount <= 0) {
                throw new Exception("Weka kiasi sahihi cha malipo.");
            }

            $stmt = $pdo->prepare("SELECT * FROM invoices WHERE id = ? FOR UPDATE");
            $stmt->execute([$invoiceId]);
            $invoice = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$invoice) {
                throw new Exception("Invoice haijapatikana.");
            }

            $total = (float)($invoice['total_amount'] ?? 0);
            $paidOld = (float)($invoice['paid_amount'] ?? 0);
            $balanceOld = $total - $paidOld;

            if ($payAmount > $balanceOld) {
                throw new Exception("Kiasi cha malipo kimezidi balance iliyobaki.");
            }

            $paidNew = $paidOld + $payAmount;
            $balanceNew = max(0, $total - $paidNew);

            if ($balanceNew <= 0) {
                $paymentStatus = 'paid';
            } elseif ($paidNew > 0) {
                $paymentStatus = 'partial';
            } else {
                $paymentStatus = 'unpaid';
            }

            $updates = [
                "paid_amount = ?",
                "balance_amount = ?",
                "payment_status = ?"
            ];
            $params = [$paidNew, $balanceNew, $paymentStatus];

            if (tableHasColumn($pdo, 'invoices', 'bank_account_id')) {
                $updates[] = "bank_account_id = ?";
                $params[] = $accountId;
            }

            if (tableHasColumn($pdo, 'invoices', 'updated_at')) {
                $updates[] = "updated_at = ?";
                $params[] = date('Y-m-d H:i:s');
            }

            $params[] = $invoiceId;

            $sql = "UPDATE invoices SET " . implode(", ", $updates) . " WHERE id = ?";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);

            adjustAccount($pdo, $accountId, $payAmount, 'in');

            insertLedger(
                $pdo,
                $accountId,
                'invoice_payment',
                'in',
                $payAmount,
                $invoiceId,
                'Invoice payment received'
            );

            $_SESSION['success'] = "Malipo yamehifadhiwa vizuri.";
        }

        $pdo->commit();
        header("Location: invoice_approvals.php");
        exit;

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $_SESSION['error'] = $e->getMessage();
        header("Location: invoice_approvals.php");
        exit;
    }
}

$date_from      = trim($_GET['date_from'] ?? '');
$date_to        = trim($_GET['date_to'] ?? '');
$invoice_status = trim($_GET['invoice_status'] ?? '');
$payment_status = trim($_GET['payment_status'] ?? '');

$rows = [];
$accounts = [];

try {
    if (tableExists($pdo, 'bank_accounts')) {
        $accounts = $pdo->query("
            SELECT id, account_name, bank_name, current_balance
            FROM bank_accounts
            ORDER BY account_name ASC
        ")->fetchAll(PDO::FETCH_ASSOC);
    }

    $sql = "
        SELECT
            i.*,
            tech.full_name AS technician_name,
            ap.full_name AS approved_by_name,
            COALESCE(SUM(ii.qty), 0) AS total_invoice_items
        FROM invoices i
        LEFT JOIN users tech ON tech.id = i.technician_id
        LEFT JOIN users ap ON ap.id = i.approved_by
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

    if ($invoice_status !== '') {
        $sql .= " AND i.invoice_status = ? ";
        $params[] = $invoice_status;
    }

    if ($payment_status !== '') {
        $sql .= " AND i.payment_status = ? ";
        $params[] = $payment_status;
    }

    $sql .= "
        GROUP BY i.id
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

} catch (Throwable $e) {
    $error = $e->getMessage();
}

include "../includes/header.php";
include "../includes/sidebar.php";
?>

<link rel="stylesheet" href="../bower_components/datatables.net-bs/css/dataTables.bootstrap.min.css">

<style>
    .hidden-sort{display:none;}
    .action-btns .btn{margin-bottom:4px;}
</style>

<div class="content-wrapper">
    <section class="content-header">
        <h1>Invoice Approvals</h1>
    </section>

    <section class="content">

        <?php if ($success): ?>
            <div class="alert alert-success alert-dismissible">
                <button type="button" class="close" data-dismiss="alert">&times;</button>
                <?= h($success); ?>
            </div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="alert alert-danger alert-dismissible">
                <button type="button" class="close" data-dismiss="alert">&times;</button>
                <?= h($error); ?>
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
                            <label>Date From</label>
                            <input type="date" name="date_from" class="form-control" value="<?= h($date_from); ?>">
                        </div>

                        <div class="col-md-3">
                            <label>Date To</label>
                            <input type="date" name="date_to" class="form-control" value="<?= h($date_to); ?>">
                        </div>

                        <div class="col-md-2">
                            <label>Invoice Status</label>
                            <select name="invoice_status" class="form-control">
                                <option value="">All</option>
                                <option value="pending_approval" <?= $invoice_status === 'pending_approval' ? 'selected' : ''; ?>>Pending Approval</option>
                                <option value="approved" <?= $invoice_status === 'approved' ? 'selected' : ''; ?>>Approved</option>
                                <option value="rejected" <?= $invoice_status === 'rejected' ? 'selected' : ''; ?>>Rejected</option>
                            </select>
                        </div>

                        <div class="col-md-2">
                            <label>Payment Status</label>
                            <select name="payment_status" class="form-control">
                                <option value="">All</option>
                                <option value="unpaid" <?= $payment_status === 'unpaid' ? 'selected' : ''; ?>>Unpaid</option>
                                <option value="partial" <?= $payment_status === 'partial' ? 'selected' : ''; ?>>Partial</option>
                                <option value="paid" <?= $payment_status === 'paid' ? 'selected' : ''; ?>>Paid</option>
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

            <div class="box-body table-responsive">
                <table id="invoiceApprovalsTable" class="table table-bordered table-striped">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th class="hidden-sort">Sort</th>
                            <th class="hidden-sort">ID</th>
                            <th>Date</th>
                            <th>Invoice No</th>
                            <th>Technician</th>
                            <th>Total Invoice Item</th>
                            <th>Total Amount</th>
                            <th>Balance</th>
                            <th>Payment Status</th>
                            <th>Invoice Status</th>
                            <th style="width:260px;">Action</th>
                        </tr>
                    </thead>

                    <tbody>
                    <?php $sn = 1; ?>
                    <?php foreach ($rows as $row): ?>
                        <?php
                            $invoiceId = (int)$row['id'];
                            $rowStatus = strtolower(trim((string)($row['invoice_status'] ?? '')));
                            $sortPriority = ($rowStatus === 'approved') ? 1 : 0;
                            $balance = (float)($row['balance_amount'] ?? 0);
                        ?>
                        <tr>
                            <td><?= $sn++; ?></td>
                            <td><?= $sortPriority; ?></td>
                            <td><?= $invoiceId; ?></td>
                            <td><?= h($row['invoice_date'] ?? '-'); ?></td>
                            <td><?= h($row['invoice_no'] ?? '-'); ?></td>
                            <td><?= h($row['technician_name'] ?? '-'); ?></td>
                            <td><?= money($row['total_invoice_items'] ?? 0); ?></td>
                            <td><?= money($row['total_amount'] ?? 0); ?></td>
                            <td><?= money($balance); ?></td>
                            <td><?= paymentStatusBadge($row['payment_status'] ?? 'unpaid'); ?></td>
                            <td><?= invoiceStatusBadge($row['invoice_status'] ?? 'pending_approval'); ?></td>
                            <td class="action-btns">
                                <?php if ($rowStatus !== 'approved'): ?>
                                    <form method="post" style="display:inline;" onsubmit="return confirm('Approve invoice hii?');">
                                        <input type="hidden" name="action" value="approve_invoice">
                                        <input type="hidden" name="invoice_id" value="<?= $invoiceId; ?>">
                                        <button type="submit" class="btn btn-success btn-xs">
                                            <i class="fa fa-check"></i> Approve Invoice
                                        </button>
                                    </form>
                                <?php endif; ?>

                                <?php if ($balance > 0): ?>
                                    <button type="button" class="btn btn-warning btn-xs" data-toggle="modal" data-target="#payModal<?= $invoiceId; ?>">
                                        <i class="fa fa-money"></i> Pay
                                    </button>
                                <?php endif; ?>

                                <a href="invoice_view.php?id=<?= $invoiceId; ?>" class="btn btn-info btn-xs">
                                    <i class="fa fa-eye"></i> View
                                </a>

                                <a href="invoice_edit.php?id=<?= $invoiceId; ?>" class="btn btn-primary btn-xs">
                                    <i class="fa fa-pencil"></i> Edit
                                </a>

                                <a href="print_invoice_pdf.php?id=<?= $invoiceId; ?>" target="_blank" class="btn btn-default btn-xs">
                                    <i class="fa fa-print"></i> Print
                                </a>

                                <a href="invoice_delete.php?id=<?= $invoiceId; ?>" class="btn btn-danger btn-xs" onclick="return confirm('Delete this invoice?');">
                                    <i class="fa fa-trash"></i> Delete
                                </a>
                            </td>
                        </tr>

                        <div class="modal fade" id="payModal<?= $invoiceId; ?>" tabindex="-1">
                            <div class="modal-dialog">
                                <form method="post">
                                    <div class="modal-content">
                                        <div class="modal-header bg-yellow">
                                            <button type="button" class="close" data-dismiss="modal">&times;</button>
                                            <h4 class="modal-title">Pay Invoice: <?= h($row['invoice_no'] ?? '-'); ?></h4>
                                        </div>

                                        <div class="modal-body">
                                            <input type="hidden" name="action" value="pay_invoice">
                                            <input type="hidden" name="invoice_id" value="<?= $invoiceId; ?>">

                                            <div class="form-group">
                                                <label>Account</label>
                                                <select name="account_id" class="form-control" required>
                                                    <option value="">-- Chagua Account --</option>
                                                    <?php foreach ($accounts as $acc): ?>
                                                        <option value="<?= (int)$acc['id']; ?>">
                                                            <?= h(($acc['account_name'] ?? '-') . ' - ' . ($acc['bank_name'] ?? '-') . ' | Balance: ' . money($acc['current_balance'] ?? 0)); ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </div>

                                            <div class="form-group">
                                                <label>Kiasi Anacholipa</label>
                                                <input type="number" step="0.01" min="1" max="<?= h($balance); ?>" name="pay_amount" class="form-control" required>
                                                <small>Balance iliyobaki: <?= money($balance); ?></small>
                                            </div>
                                        </div>

                                        <div class="modal-footer">
                                            <button type="button" class="btn btn-default" data-dismiss="modal">Cancel</button>
                                            <button type="submit" class="btn btn-success">Save Payment</button>
                                        </div>
                                    </div>
                                </form>
                            </div>
                        </div>

                    <?php endforeach; ?>
                    </tbody>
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
                { targets: [0, 11], orderable: false }
            ],
            order: [[1, 'asc'], [2, 'desc']]
        });
    }
});
</script>