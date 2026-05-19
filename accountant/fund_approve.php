<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant']);
require_once "../config/db.php";

$pageTitle = "Fund Approval";
$error = '';
$success = '';

$id = isset($_GET['id']) ? (int)$_GET['id'] : (int)($_POST['id'] ?? 0);
if ($id <= 0) {
    $_SESSION['error'] = 'Invalid fund record selected.';
    header('Location: funds.php');
    exit;
}

function table_exists(PDO $pdo, string $table): bool {
    try {
        $stmt = $pdo->prepare("SHOW TABLES LIKE ?");
        $stmt->execute([$table]);
        return (bool) $stmt->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

function get_columns(PDO $pdo, string $table): array {
    static $cache = [];
    $key = strtolower($table);
    if (isset($cache[$key])) return $cache[$key];
    $cols = [];
    try {
        foreach ($pdo->query("SHOW COLUMNS FROM `{$table}`") as $col) {
            $cols[$col['Field']] = true;
        }
    } catch (Throwable $e) {
    }
    $cache[$key] = $cols;
    return $cols;
}

function has_col(PDO $pdo, string $table, string $column): bool {
    $cols = get_columns($pdo, $table);
    return isset($cols[$column]);
}

function first_existing_column(PDO $pdo, string $table, array $candidates): ?string {
    $cols = get_columns($pdo, $table);
    foreach ($candidates as $candidate) {
        if (isset($cols[$candidate])) return $candidate;
    }
    return null;
}

function account_table_name(PDO $pdo): ?string {
    if (table_exists($pdo, 'accounts')) return 'accounts';
    if (table_exists($pdo, 'bank_accounts')) return 'bank_accounts';
    return null;
}

function account_name_expression(PDO $pdo, string $alias, string $table): string {
    $nameCol = first_existing_column($pdo, $table, ['account_name', 'name', 'bank_name', 'title']);
    $numberCol = first_existing_column($pdo, $table, ['account_number', 'number', 'bank_account_number']);
    if ($nameCol && $numberCol) {
        return "CONCAT(COALESCE({$alias}.{$nameCol}, ''), ' - ', COALESCE({$alias}.{$numberCol}, ''))";
    }
    if ($nameCol) return "COALESCE({$alias}.{$nameCol}, 'N/A')";
    if ($numberCol) return "COALESCE({$alias}.{$numberCol}, 'N/A')";
    return "CAST({$alias}.id AS CHAR)";
}

function customer_name_expression(PDO $pdo, string $alias): string {
    $col = first_existing_column($pdo, 'customers', ['customer_name', 'name', 'full_name', 'company_name']);
    if ($col) return "COALESCE({$alias}.{$col}, 'Unknown Customer')";
    return "CONCAT('Customer #', {$alias}.id)";
}

function update_account_balance(PDO $pdo, string $accountTable, int $accountId, float $amount): void {
    $balanceCol = first_existing_column($pdo, $accountTable, ['current_balance', 'balance', 'account_balance', 'available_balance']);
    if (!$balanceCol) {
        throw new RuntimeException("Balance column not found in {$accountTable} table.");
    }
    $stmt = $pdo->prepare("UPDATE {$accountTable} SET {$balanceCol} = COALESCE({$balanceCol}, 0) + ? WHERE id = ?");
    $stmt->execute([$amount, $accountId]);
}

function insert_ledger_entry_if_possible(PDO $pdo, array $fund): void {
    if (!table_exists($pdo, 'bank_ledger')) {
        return;
    }

    $cols = get_columns($pdo, 'bank_ledger');
    $fields = [];
    $values = [];
    $params = [];

    $map = [
        'account_id' => $fund['account_id'] ?? null,
        'entry_date' => $fund['update_date'] ?? date('Y-m-d'),
        'transaction_date' => $fund['update_date'] ?? date('Y-m-d'),
        'type' => 'credit',
        'entry_type' => 'credit',
        'direction' => 'credit',
        'amount' => $fund['amount'] ?? 0,
        'credit' => $fund['amount'] ?? 0,
        'debit' => 0,
        'reference' => 'FUND-' . ($fund['id'] ?? ''),
        'reference_no' => 'FUND-' . ($fund['id'] ?? ''),
        'description' => 'Approved fund for technician/customer allocation',
        'narration' => 'Approved fund #' . ($fund['id'] ?? ''),
        'notes' => 'Approved from fund approval page',
        'source' => 'funds',
        'source_type' => 'fund',
        'source_id' => $fund['id'] ?? null,
        'created_at' => date('Y-m-d H:i:s'),
        'updated_at' => date('Y-m-d H:i:s'),
    ];

    foreach ($map as $col => $value) {
        if (isset($cols[$col])) {
            $fields[] = $col;
            $values[] = '?';
            $params[] = $value;
        }
    }

    if (!$fields) return;

    $sql = "INSERT INTO bank_ledger (" . implode(', ', $fields) . ") VALUES (" . implode(', ', $values) . ")";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
}

$accountTable = account_table_name($pdo);
if (!$accountTable) {
    $error = 'Accounts table not found. Expected accounts or bank_accounts.';
}

$fundTableCols = get_columns($pdo, 'funds');
$statusCol = isset($fundTableCols['status']) ? 'status' : null;
$approvedByCol = first_existing_column($pdo, 'funds', ['approved_by', 'approved_user_id']);
$approvedAtCol = first_existing_column($pdo, 'funds', ['approved_at', 'approval_date']);
$rejectionReasonCol = first_existing_column($pdo, 'funds', ['rejection_reason', 'reject_reason', 'reason']);
$postedFlagCol = first_existing_column($pdo, 'funds', ['ledger_posted', 'is_posted', 'posted_to_account']);

$accountNameExpr = $accountTable ? account_name_expression($pdo, 'fa', $accountTable) : "'N/A'";
$receiverAccountNameExpr = $accountTable ? account_name_expression($pdo, 'ra', $accountTable) : "'N/A'";
$customerJoinCol = first_existing_column($pdo, 'funds', ['receiver_customer_id', 'customer_id']);
$customerNameExpr = table_exists($pdo, 'customers') ? customer_name_expression($pdo, 'c') : "'N/A'";
$receiverNameCol = first_existing_column($pdo, 'funds', ['receiver_name', 'received_by', 'receiver']);
$entryModeCol = first_existing_column($pdo, 'funds', ['entry_mode', 'payment_channel', 'mode']);
$notesCol = first_existing_column($pdo, 'funds', ['notes', 'note', 'description']);
$dateCol = first_existing_column($pdo, 'funds', ['update_date', 'fund_date', 'date_created', 'created_at']) ?: 'id';

$selectParts = [
    'f.*',
    'u.username',
    'u.full_name AS technician_name',
    $accountTable ? "{$accountNameExpr} AS fund_account_name" : "'N/A' AS fund_account_name",
    $accountTable ? "{$receiverAccountNameExpr} AS receiver_account_name" : "'N/A' AS receiver_account_name",
    table_exists($pdo, 'customers') ? "{$customerNameExpr} AS customer_name" : "'N/A' AS customer_name",
];

$sql = "SELECT " . implode(",\n            ", $selectParts) . "
        FROM funds f
        LEFT JOIN users u ON u.id = f.user_id\n";
if ($accountTable) {
    $sql .= "        LEFT JOIN {$accountTable} fa ON fa.id = f.account_id\n";
    if (has_col($pdo, 'funds', 'receiver_account_id')) {
        $sql .= "        LEFT JOIN {$accountTable} ra ON ra.id = f.receiver_account_id\n";
    } else {
        $sql .= "        LEFT JOIN {$accountTable} ra ON 1=0\n";
    }
}
if (table_exists($pdo, 'customers') && $customerJoinCol) {
    $sql .= "        LEFT JOIN customers c ON c.id = f.{$customerJoinCol}\n";
}
$sql .= "        WHERE f.id = ? LIMIT 1";

$stmt = $pdo->prepare($sql);
$stmt->execute([$id]);
$fund = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$fund) {
    $_SESSION['error'] = 'Fund record not found.';
    header('Location: funds.php');
    exit;
}

$currentStatus = strtolower(trim((string)($fund['status'] ?? 'wait_for_approval')));
if ($currentStatus === '' || $currentStatus === 'active') {
    $currentStatus = 'wait_for_approval';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$error) {
    $action = trim((string)($_POST['action'] ?? ''));
    $reason = trim((string)($_POST['reason'] ?? ''));

    try {
        $pdo->beginTransaction();

        $fundId = (int)$fund['id'];
        $accountId = (int)($fund['account_id'] ?? 0);
        $amount = (float)($fund['amount'] ?? 0);

        if ($action === 'approve') {
            if ($currentStatus === 'approved' || $currentStatus === 'sent') {
                throw new RuntimeException('This fund has already been approved or sent.');
            }
            if ($accountId <= 0) {
                throw new RuntimeException('Fund account is missing on this record.');
            }
            if ($amount <= 0) {
                throw new RuntimeException('Invalid fund amount.');
            }

            update_account_balance($pdo, $accountTable, $accountId, $amount);
            insert_ledger_entry_if_possible($pdo, $fund);

            $sets = [];
            $params = [];
            if ($statusCol) {
                $sets[] = "{$statusCol} = ?";
                $params[] = 'approved';
            }
            if ($approvedByCol) {
                $sets[] = "{$approvedByCol} = ?";
                $params[] = $_SESSION['user_id'] ?? null;
            }
            if ($approvedAtCol) {
                $sets[] = "{$approvedAtCol} = ?";
                $params[] = date('Y-m-d H:i:s');
            }
            if ($postedFlagCol) {
                $sets[] = "{$postedFlagCol} = ?";
                $params[] = 1;
            }
            if ($rejectionReasonCol) {
                $sets[] = "{$rejectionReasonCol} = ?";
                $params[] = null;
            }

            if ($sets) {
                $params[] = $fundId;
                $updateSql = "UPDATE funds SET " . implode(', ', $sets) . " WHERE id = ?";
                $upd = $pdo->prepare($updateSql);
                $upd->execute($params);
            }

            $pdo->commit();
            $_SESSION['success'] = 'Fund approved successfully.';
            header('Location: funds.php');
            exit;
        }

        if ($action === 'reject') {
            if ($currentStatus === 'approved' || $currentStatus === 'sent') {
                throw new RuntimeException('Approved or sent fund cannot be rejected here.');
            }

            $sets = [];
            $params = [];
            if ($statusCol) {
                $sets[] = "{$statusCol} = ?";
                $params[] = 'rejected';
            }
            if ($approvedByCol) {
                $sets[] = "{$approvedByCol} = ?";
                $params[] = $_SESSION['user_id'] ?? null;
            }
            if ($approvedAtCol) {
                $sets[] = "{$approvedAtCol} = ?";
                $params[] = date('Y-m-d H:i:s');
            }
            if ($rejectionReasonCol) {
                $sets[] = "{$rejectionReasonCol} = ?";
                $params[] = $reason !== '' ? $reason : 'Rejected during approval';
            }

            if (!$sets) {
                throw new RuntimeException('Funds table does not have approval status columns to update.');
            }

            $params[] = $fundId;
            $updateSql = "UPDATE funds SET " . implode(', ', $sets) . " WHERE id = ?";
            $upd = $pdo->prepare($updateSql);
            $upd->execute($params);

            $pdo->commit();
            $_SESSION['success'] = 'Fund rejected successfully.';
            header('Location: funds.php');
            exit;
        }

        throw new RuntimeException('Invalid approval action.');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $error = $e->getMessage();
    }
}

function badge_html(string $status): string {
    $status = strtolower(trim($status));
    if ($status === '' || $status === 'active') $status = 'wait_for_approval';
    $map = [
        'wait_for_approval' => ['label' => 'Wait for Approval', 'class' => 'bg-yellow'],
        'approved' => ['label' => 'Approved', 'class' => 'bg-green'],
        'sent' => ['label' => 'Sent', 'class' => 'bg-blue'],
        'rejected' => ['label' => 'Rejected', 'class' => 'bg-red'],
    ];
    $cfg = $map[$status] ?? ['label' => ucwords(str_replace('_', ' ', $status)), 'class' => 'bg-gray'];
    return '<span class="label ' . $cfg['class'] . '">' . htmlspecialchars($cfg['label']) . '</span>';
}

$displayReceiver = $fund['customer_name'] ?? ($fund[$receiverNameCol] ?? 'N/A');
$displayMode = $entryModeCol ? strtoupper((string)($fund[$entryModeCol] ?? '')) : 'N/A';
$displayNotes = $notesCol ? (string)($fund[$notesCol] ?? '') : '';
$displayStatus = $currentStatus;
?>
<?php include "../includes/header.php"; ?>
<?php include "../includes/sidebar.php"; ?>

<div class="content-wrapper">
    <section class="content-header">
        <h1>Fund Approval</h1>
        <small>Review and approve fund record before posting to account</small>
    </section>

    <section class="content">
        <?php if ($error): ?>
            <div class="alert alert-danger alert-dismissible">
                <button type="button" class="close" data-dismiss="alert">&times;</button>
                <?= htmlspecialchars($error) ?>
            </div>
        <?php endif; ?>

        <div class="row">
            <div class="col-md-8">
                <div class="box box-primary">
                    <div class="box-header with-border">
                        <h3 class="box-title">Fund Details</h3>
                        <div class="box-tools pull-right">
                            <?= badge_html($displayStatus) ?>
                        </div>
                    </div>
                    <div class="box-body table-responsive">
                        <table class="table table-bordered">
                            <tr>
                                <th style="width: 220px;">Record ID</th>
                                <td>#<?= (int)$fund['id'] ?></td>
                            </tr>
                            <tr>
                                <th>Technician</th>
                                <td>
                                    <strong><?= htmlspecialchars($fund['technician_name'] ?? $fund['username'] ?? 'Unknown') ?></strong>
                                    <?php if (!empty($fund['username'])): ?>
                                        <br><small class="text-muted"><?= htmlspecialchars($fund['username']) ?></small>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <tr>
                                <th>Receiver Customer</th>
                                <td><?= htmlspecialchars((string)$displayReceiver) ?></td>
                            </tr>
                            <tr>
                                <th>Amount</th>
                                <td><strong><?= number_format((float)($fund['amount'] ?? 0), 2) ?> TZS</strong></td>
                            </tr>
                            <tr>
                                <th>Entry Mode</th>
                                <td><?= htmlspecialchars($displayMode !== '' ? $displayMode : 'N/A') ?></td>
                            </tr>
                            <tr>
                                <th>Fund Account</th>
                                <td><?= htmlspecialchars((string)($fund['fund_account_name'] ?? 'N/A')) ?></td>
                            </tr>
                            <tr>
                                <th>Receiver Account</th>
                                <td><?= htmlspecialchars((string)($fund['receiver_account_name'] ?? 'N/A')) ?></td>
                            </tr>
                            <tr>
                                <th>Date</th>
                                <td><?= htmlspecialchars((string)($fund['update_date'] ?? $fund['created_at'] ?? 'N/A')) ?></td>
                            </tr>
                            <tr>
                                <th>Notes</th>
                                <td><?= nl2br(htmlspecialchars($displayNotes !== '' ? $displayNotes : '-')) ?></td>
                            </tr>
                        </table>
                    </div>
                    <div class="box-footer">
                        <a href="funds.php" class="btn btn-default"><i class="fa fa-arrow-left"></i> Back</a>
                    </div>
                </div>
            </div>

            <div class="col-md-4">
                <div class="box box-success">
                    <div class="box-header with-border">
                        <h3 class="box-title">Approval Action</h3>
                    </div>
                    <div class="box-body">
                        <?php if (in_array($displayStatus, ['approved', 'sent'], true)): ?>
                            <div class="alert alert-info" style="margin-bottom:0;">
                                This fund is already <strong><?= htmlspecialchars(str_replace('_', ' ', $displayStatus)) ?></strong>.
                            </div>
                        <?php else: ?>
                            <p class="text-muted">
                                Approval will post this amount to the selected <strong>Fund Account</strong> only. Receiver account is for tracking only.
                            </p>
                            <form method="post">
                                <input type="hidden" name="id" value="<?= (int)$fund['id'] ?>">

                                <div class="form-group">
                                    <label for="reason">Reason / Note (optional for reject)</label>
                                    <textarea name="reason" id="reason" class="form-control" rows="4" placeholder="Write a short note for approval or rejection..."></textarea>
                                </div>

                                <button type="submit" name="action" value="approve" class="btn btn-success btn-block" onclick="return confirm('Approve this fund and post amount to fund account?');">
                                    <i class="fa fa-check"></i> Approve Fund
                                </button>

                                <button type="submit" name="action" value="reject" class="btn btn-danger btn-block" onclick="return confirm('Reject this fund record?');">
                                    <i class="fa fa-times"></i> Reject Fund
                                </button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="box box-warning">
                    <div class="box-header with-border">
                        <h3 class="box-title">Reminder</h3>
                    </div>
                    <div class="box-body">
                        <ul style="padding-left:18px; margin-bottom:0;">
                            <li>Receiver account does not get balance update.</li>
                            <li>Only fund account gets credited on approval.</li>
                            <li>Status changes after action is completed.</li>
                        </ul>
                    </div>
                </div>
            </div>
        </div>
    </section>
</div>

<?php include "../includes/footer.php"; ?>
