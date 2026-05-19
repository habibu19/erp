<?php
require_once "../includes/auth.php";
requireRole(['admin', 'manager', 'accountant']);
require_once "../config/db.php";

$pageTitle = "Cash Transfer";
$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_transfer'])) {
    $transfer_date   = trim($_POST['transfer_date'] ?? date('Y-m-d'));
    $from_account_id = (int)($_POST['from_account_id'] ?? 0);
    $to_account_id   = (int)($_POST['to_account_id'] ?? 0);
    $amount          = (float)($_POST['amount'] ?? 0);
    $business_unit   = trim($_POST['business_unit'] ?? '');
    $reference_no    = trim($_POST['reference_no'] ?? '');
    $notes           = trim($_POST['notes'] ?? '');

    if (
        $transfer_date === '' ||
        $from_account_id <= 0 ||
        $to_account_id <= 0 ||
        $amount <= 0 ||
        $business_unit === ''
    ) {
        $error = "Transfer date, from account, to account, amount and business unit are required.";
    } elseif ($from_account_id === $to_account_id) {
        $error = "From account and To account cannot be the same.";
    } elseif (empty($_SESSION['user_id'])) {
        $error = "User session not found. Please login again.";
    } else {
        try {
            $pdo->beginTransaction();

            // get from account
            $stmt = $pdo->prepare("
                SELECT id, account_name, account_number, bank_name, current_balance
                FROM bank_accounts
                WHERE id = ? AND status = 'active'
                LIMIT 1
            ");
            $stmt->execute([$from_account_id]);
            $fromAccount = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$fromAccount) {
                throw new Exception("Source account is invalid or inactive.");
            }

            // get to account
            $stmt = $pdo->prepare("
                SELECT id, account_name, account_number, bank_name, current_balance
                FROM bank_accounts
                WHERE id = ? AND status = 'active'
                LIMIT 1
            ");
            $stmt->execute([$to_account_id]);
            $toAccount = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$toAccount) {
                throw new Exception("Destination account is invalid or inactive.");
            }

            $fromBalance = (float)($fromAccount['current_balance'] ?? 0);
            if ($fromBalance < $amount) {
                throw new Exception("Insufficient balance in source account. Available: " . number_format($fromBalance, 2));
            }

            // insert transfer record
            $stmt = $pdo->prepare("
                INSERT INTO cash_transfers (
                    transfer_date,
                    from_account_id,
                    to_account_id,
                    amount,
                    business_unit,
                    reference_no,
                    notes,
                    created_by,
                    created_at,
                    updated_at
                ) VALUES (
                    ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW()
                )
            ");
            $stmt->execute([
                $transfer_date,
                $from_account_id,
                $to_account_id,
                $amount,
                $business_unit,
                $reference_no ?: null,
                $notes ?: null,
                $_SESSION['user_id']
            ]);

            $transfer_id = $pdo->lastInsertId();

            // deduct from source account
            $stmt = $pdo->prepare("
                UPDATE bank_accounts
                SET current_balance = COALESCE(current_balance, 0) - ?
                WHERE id = ?
            ");
            $stmt->execute([
                $amount,
                $from_account_id
            ]);

            // add to destination account
            $stmt = $pdo->prepare("
                UPDATE bank_accounts
                SET current_balance = COALESCE(current_balance, 0) + ?
                WHERE id = ?
            ");
            $stmt->execute([
                $amount,
                $to_account_id
            ]);

            // optional transaction log - debit
            try {
                $stmt = $pdo->prepare("
                    INSERT INTO bank_transactions (
                        account_id,
                        transaction_date,
                        transaction_type,
                        amount,
                        reference_no,
                        source,
                        notes,
                        created_by,
                        created_at
                    ) VALUES (
                        ?, NOW(), 'debit', ?, ?, 'cash_transfer', ?, ?, NOW()
                    )
                ");
                $stmt->execute([
                    $from_account_id,
                    $amount,
                    $reference_no ?: ('CTR-' . $transfer_id),
                    'Cash transfer to account #' . $to_account_id,
                    $_SESSION['user_id']
                ]);

                // credit
                $stmt = $pdo->prepare("
                    INSERT INTO bank_transactions (
                        account_id,
                        transaction_date,
                        transaction_type,
                        amount,
                        reference_no,
                        source,
                        notes,
                        created_by,
                        created_at
                    ) VALUES (
                        ?, NOW(), 'credit', ?, ?, 'cash_transfer', ?, ?, NOW()
                    )
                ");
                $stmt->execute([
                    $to_account_id,
                    $amount,
                    $reference_no ?: ('CTR-' . $transfer_id),
                    'Cash transfer from account #' . $from_account_id,
                    $_SESSION['user_id']
                ]);
            } catch (Exception $e) {
                // ignore if bank_transactions table does not exist
            }

            $pdo->commit();
            $success = "Cash transfer completed successfully.";

        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = $e->getMessage();
        }
    }
}

$accounts = [];
try {
    $stmt = $pdo->query("
        SELECT id, account_name, account_number, bank_name, current_balance
        FROM bank_accounts
        WHERE status = 'active'
        ORDER BY account_name ASC
    ");
    $accounts = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $accounts = [];
}

include "../includes/header.php";
include "../includes/sidebar.php";
?>

<div class="content-wrapper">
    <section class="content-header">
        <h1>Cash Transfer</h1>
    </section>

    <section class="content">
        <?php if ($error): ?>
            <div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>

        <?php if ($success): ?>
            <div class="alert alert-success"><?php echo htmlspecialchars($success); ?></div>
        <?php endif; ?>

        <div class="box box-primary">
            <div class="box-header with-border">
                <h3 class="box-title">Transfer Form</h3>
            </div>

            <form method="post">
                <div class="box-body">
                    <div class="row">
                        <div class="col-md-3">
                            <div class="form-group">
                                <label>Transfer Date</label>
                                <input type="date" name="transfer_date" class="form-control" value="<?php echo date('Y-m-d'); ?>" required>
                            </div>
                        </div>

                        <div class="col-md-3">
                            <div class="form-group">
                                <label>From Account</label>
                                <select name="from_account_id" class="form-control" required>
                                    <option value="">Select Source Account</option>
                                    <?php foreach ($accounts as $acc): ?>
                                        <option value="<?php echo $acc['id']; ?>">
                                            <?php
                                            echo htmlspecialchars(
                                                ($acc['account_name'] ?? '') . ' - ' .
                                                ($acc['bank_name'] ?? '') . ' - ' .
                                                ($acc['account_number'] ?? '') . ' | Balance: ' .
                                                number_format((float)($acc['current_balance'] ?? 0), 2)
                                            );
                                            ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="col-md-3">
                            <div class="form-group">
                                <label>To Account</label>
                                <select name="to_account_id" class="form-control" required>
                                    <option value="">Select Destination Account</option>
                                    <?php foreach ($accounts as $acc): ?>
                                        <option value="<?php echo $acc['id']; ?>">
                                            <?php
                                            echo htmlspecialchars(
                                                ($acc['account_name'] ?? '') . ' - ' .
                                                ($acc['bank_name'] ?? '') . ' - ' .
                                                ($acc['account_number'] ?? '') . ' | Balance: ' .
                                                number_format((float)($acc['current_balance'] ?? 0), 2)
                                            );
                                            ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="col-md-3">
                            <div class="form-group">
                                <label>Amount</label>
                                <input type="number" step="0.01" min="0.01" name="amount" class="form-control" placeholder="0.00" required>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="form-group">
                                <label>Business Unit</label>
                                <select name="business_unit" class="form-control" required>
                                    <option value="">Select Business Unit</option>
                                    <option value="Lesotech">Lesotech</option>
                                    <option value="Personal">Personal</option>
                                </select>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="form-group">
                                <label>Reference No</label>
                                <input type="text" name="reference_no" class="form-control" placeholder="Reference No">
                            </div>
                        </div>

                        <div class="col-md-12">
                            <div class="form-group">
                                <label>Notes</label>
                                <textarea name="notes" class="form-control" rows="4" placeholder="Optional notes"></textarea>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="box-footer">
                    <button type="submit" name="save_transfer" class="btn btn-primary">
                        <i class="fa fa-exchange"></i> Save Transfer
                    </button>
                    <a href="cash_transfers.php" class="btn btn-default">Back</a>
                </div>
            </form>
        </div>
    </section>
</div>

<?php include "../includes/footer.php"; ?>