<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant', 'manager']);
require_once "../config/db.php";
require_once "../includes/bank_ledger.php";

$pageTitle = "Edit Cash Transfer";
$error = '';

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($id <= 0) {
    $_SESSION['error'] = "Transfer ID si sahihi.";
    header("Location: cash_transfers.php");
    exit;
}

$stmt = $pdo->prepare("
    SELECT *
    FROM cash_transfers
    WHERE id = ?
    LIMIT 1
");
$stmt->execute([$id]);
$transfer = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$transfer) {
    $_SESSION['error'] = "Cash transfer haikupatikana.";
    header("Location: cash_transfers.php");
    exit;
}

$accounts = [];
try {
    $stmt = $pdo->query("
        SELECT id, account_name, bank_name, account_number, current_balance, status
        FROM bank_accounts
        WHERE status = 'active'
        ORDER BY account_name ASC
    ");
    $accounts = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $accounts = [];
    $error = $e->getMessage();
}

$form = [
    'transfer_date'    => $_POST['transfer_date'] ?? $transfer['transfer_date'],
    'from_account_id'  => $_POST['from_account_id'] ?? $transfer['from_account_id'],
    'to_account_id'    => $_POST['to_account_id'] ?? $transfer['to_account_id'],
    'business_unit'    => $_POST['business_unit'] ?? $transfer['business_unit'],
    'amount'           => $_POST['amount'] ?? $transfer['amount'],
    'approval_status'  => $_POST['approval_status'] ?? $transfer['approval_status'],
    'notes'            => $_POST['notes'] ?? $transfer['notes']
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_transfer'])) {
    $transferDate   = trim($_POST['transfer_date'] ?? date('Y-m-d'));
    $fromAccountId  = (int)($_POST['from_account_id'] ?? 0);
    $toAccountId    = (int)($_POST['to_account_id'] ?? 0);
    $businessUnit   = trim($_POST['business_unit'] ?? '');
    $amount         = (float)($_POST['amount'] ?? 0);
    $approvalStatus = trim($_POST['approval_status'] ?? 'pending');
    $notes          = trim($_POST['notes'] ?? '');

    $form = [
        'transfer_date'    => $transferDate,
        'from_account_id'  => $fromAccountId,
        'to_account_id'    => $toAccountId,
        'business_unit'    => $businessUnit,
        'amount'           => $amount,
        'approval_status'  => $approvalStatus,
        'notes'            => $notes
    ];

    if (
        $transferDate === '' ||
        $fromAccountId <= 0 ||
        $toAccountId <= 0 ||
        $businessUnit === '' ||
        $amount <= 0 ||
        $approvalStatus === ''
    ) {
        $error = "All required fields must be filled correctly.";
    } elseif ($fromAccountId === $toAccountId) {
        $error = "From Account and To Account cannot be the same.";
    } elseif (!in_array($approvalStatus, ['pending', 'approved', 'rejected'], true)) {
        $error = "Invalid transfer status selected.";
    } else {
        try {
            $pdo->beginTransaction();

            $oldStatus       = strtolower(trim((string)$transfer['approval_status']));
            $oldFromAccount  = (int)$transfer['from_account_id'];
            $oldToAccount    = (int)$transfer['to_account_id'];
            $oldAmount       = (float)$transfer['amount'];
            $referenceNo     = trim((string)$transfer['reference_no']);

            $stmt = $pdo->prepare("
                SELECT id, account_name, current_balance, status
                FROM bank_accounts
                WHERE id = ?
                LIMIT 1
            ");
            $stmt->execute([$fromAccountId]);
            $fromAccount = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$fromAccount || $fromAccount['status'] !== 'active') {
                throw new Exception("Source account is invalid or inactive.");
            }

            $stmt = $pdo->prepare("
                SELECT id, account_name, current_balance, status
                FROM bank_accounts
                WHERE id = ?
                LIMIT 1
            ");
            $stmt->execute([$toAccountId]);
            $toAccount = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$toAccount || $toAccount['status'] !== 'active') {
                throw new Exception("Destination account is invalid or inactive.");
            }

            /*
            |--------------------------------------------------------------------------
            | STEP 1: Reverse old approved ledger entries
            |--------------------------------------------------------------------------
            */
            if ($oldStatus === 'approved') {
                ledger_reverse_entries($pdo, 'cash_transfers', $id, $_SESSION['user_id'] ?? null);
            }

            /*
            |--------------------------------------------------------------------------
            | STEP 2: If new status is approved, validate source balance AFTER reversal
            |--------------------------------------------------------------------------
            */
            if ($approvalStatus === 'approved') {
                $availableBalance = ledger_get_account_balance($pdo, $fromAccountId);
                if ($availableBalance < $amount) {
                    throw new Exception("Insufficient source account balance. Available balance is " . number_format($availableBalance, 2));
                }
            }

            /*
            |--------------------------------------------------------------------------
            | STEP 3: Update transfer record
            |--------------------------------------------------------------------------
            */
            $approvedBy = null;
            $approvedAt = null;

            if ($approvalStatus === 'approved') {
                $approvedBy = $_SESSION['user_id'] ?? null;
                $approvedAt = date('Y-m-d H:i:s');
            }

            $stmt = $pdo->prepare("
                UPDATE cash_transfers SET
                    from_account_id = ?,
                    to_account_id = ?,
                    business_unit = ?,
                    amount = ?,
                    transfer_date = ?,
                    approval_status = ?,
                    approved_by = ?,
                    approved_at = ?,
                    notes = ?,
                    updated_at = NOW()
                WHERE id = ?
            ");
            $stmt->execute([
                $fromAccountId,
                $toAccountId,
                $businessUnit,
                $amount,
                $transferDate,
                $approvalStatus,
                $approvedBy,
                $approvedAt,
                $notes !== '' ? $notes : null,
                $id
            ]);

            /*
            |--------------------------------------------------------------------------
            | STEP 4: Post new ledger only if new status is approved
            |--------------------------------------------------------------------------
            */
            if ($approvalStatus === 'approved') {
                ledger_add_entry($pdo, [
                    'account_id'   => $fromAccountId,
                    'entry_type'   => 'cash_transfer_out',
                    'direction'    => 'out',
                    'amount'       => $amount,
                    'reference_no' => $referenceNo,
                    'source_table' => 'cash_transfers',
                    'source_id'    => $id,
                    'description'  => "Cash transfer OUT: {$referenceNo}",
                    'created_by'   => $_SESSION['user_id'] ?? null
                ]);

                ledger_add_entry($pdo, [
                    'account_id'   => $toAccountId,
                    'entry_type'   => 'cash_transfer_in',
                    'direction'    => 'in',
                    'amount'       => $amount,
                    'reference_no' => $referenceNo,
                    'source_table' => 'cash_transfers',
                    'source_id'    => $id,
                    'description'  => "Cash transfer IN: {$referenceNo}",
                    'created_by'   => $_SESSION['user_id'] ?? null
                ]);
            }

            try {
                $stmt = $pdo->prepare("
                    INSERT INTO activity_logs (
                        module_name,
                        action_name,
                        record_type,
                        record_id,
                        user_id,
                        description,
                        created_at
                    ) VALUES (
                        'cash_transfer',
                        'update',
                        'cash_transfer',
                        ?,
                        ?,
                        ?,
                        NOW()
                    )
                ");
                $stmt->execute([
                    $id,
                    $_SESSION['user_id'] ?? null,
                    "Cash transfer {$referenceNo} updated. Old: {$oldFromAccount} -> {$oldToAccount}, " .
                    number_format($oldAmount, 2) . ", status {$oldStatus}. New: {$fromAccountId} -> {$toAccountId}, " .
                    number_format($amount, 2) . ", status {$approvalStatus}."
                ]);
            } catch (Exception $e) {
                // ignore log failure
            }

            $pdo->commit();
            $_SESSION['success'] = "Cash transfer updated successfully.";
            header("Location: cash_transfers.php");
            exit;

        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = $e->getMessage();
        }
    }
}

include "../includes/header.php";
include "../includes/sidebar.php";
?>

<div class="content-wrapper">
    <section class="content-header">
        <h1>Edit Cash Transfer</h1>
        <ol class="breadcrumb">
            <li><a href="index.php"><i class="fa fa-dashboard"></i> Home</a></li>
            <li><a href="cash_transfers.php">Cash Transfers</a></li>
            <li class="active">Edit</li>
        </ol>
    </section>

    <section class="content">
        <?php if ($error): ?>
            <div class="alert alert-danger alert-dismissible">
                <button type="button" class="close" data-dismiss="alert">&times;</button>
                <?php echo htmlspecialchars($error); ?>
            </div>
        <?php endif; ?>

        <div class="box box-primary">
            <div class="box-header with-border">
                <h3 class="box-title">Transfer Form</h3>
            </div>

            <form method="post">
                <div class="box-body">
                    <div class="row">

                        <div class="col-md-4">
                            <div class="form-group">
                                <label>Transfer Date</label>
                                <input type="date" name="transfer_date" class="form-control" value="<?php echo htmlspecialchars($form['transfer_date']); ?>" required>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="form-group">
                                <label>From Account</label>
                                <select name="from_account_id" class="form-control" required>
                                    <option value="">Select Source Account</option>
                                    <?php foreach ($accounts as $acc): ?>
                                        <option value="<?php echo (int)$acc['id']; ?>" <?php echo ((int)$form['from_account_id'] === (int)$acc['id']) ? 'selected' : ''; ?>>
                                            <?php
                                            echo htmlspecialchars(
                                                $acc['account_name'] . ' - ' .
                                                $acc['bank_name'] . ' - ' .
                                                $acc['account_number'] . ' | Balance: ' .
                                                number_format((float)$acc['current_balance'], 2)
                                            );
                                            ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="form-group">
                                <label>To Account</label>
                                <select name="to_account_id" class="form-control" required>
                                    <option value="">Select Destination Account</option>
                                    <?php foreach ($accounts as $acc): ?>
                                        <option value="<?php echo (int)$acc['id']; ?>" <?php echo ((int)$form['to_account_id'] === (int)$acc['id']) ? 'selected' : ''; ?>>
                                            <?php
                                            echo htmlspecialchars(
                                                $acc['account_name'] . ' - ' .
                                                $acc['bank_name'] . ' - ' .
                                                $acc['account_number'] . ' | Balance: ' .
                                                number_format((float)$acc['current_balance'], 2)
                                            );
                                            ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="form-group">
                                <label>Business Unit</label>
                                <select name="business_unit" class="form-control" required>
                                    <option value="">Select Business Unit</option>
                                    <option value="Lesotech" <?php echo ($form['business_unit'] === 'Lesotech') ? 'selected' : ''; ?>>Lesotech</option>
                                    <option value="Personal" <?php echo ($form['business_unit'] === 'Personal') ? 'selected' : ''; ?>>Personal</option>
                                </select>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="form-group">
                                <label>Amount</label>
                                <input type="number" step="0.01" min="0.01" name="amount" class="form-control" value="<?php echo htmlspecialchars((string)$form['amount']); ?>" required>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="form-group">
                                <label>Status</label>
                                <select name="approval_status" class="form-control" required>
                                    <option value="pending" <?php echo ($form['approval_status'] === 'pending') ? 'selected' : ''; ?>>Pending</option>
                                    <option value="approved" <?php echo ($form['approval_status'] === 'approved') ? 'selected' : ''; ?>>Approved</option>
                                    <option value="rejected" <?php echo ($form['approval_status'] === 'rejected') ? 'selected' : ''; ?>>Rejected</option>
                                </select>
                            </div>
                        </div>

                        <div class="col-md-12">
                            <div class="form-group">
                                <label>Notes</label>
                                <textarea name="notes" class="form-control" rows="4"><?php echo htmlspecialchars($form['notes']); ?></textarea>
                            </div>
                        </div>

                    </div>
                </div>

                <div class="box-footer">
                    <button type="submit" name="update_transfer" class="btn btn-primary">
                        <i class="fa fa-save"></i> Update Transfer
                    </button>
                    <a href="cash_transfers.php" class="btn btn-default">Back</a>
                </div>
            </form>
        </div>
    </section>
</div>

<?php include "../includes/footer.php"; ?>