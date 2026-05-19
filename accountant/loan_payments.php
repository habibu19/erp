<?php
require_once "../includes/auth.php";
requireRole(['admin','accountant']);
require_once "../config/db.php";

$pageTitle = "Loan Payments";
$message = flash('success');
$error = '';

function loan_payment_log_bank_transaction(PDO $pdo, int $accountId, float $amount, string $referenceNo, string $notes, int $userId): void
{
    try {
        $stmt = $pdo->prepare("
            INSERT INTO bank_transactions (
                account_id, transaction_date, transaction_type, amount, reference_no, source, notes, created_by, created_at
            ) VALUES (?, NOW(), 'credit', ?, ?, 'loan_payment', ?, ?, NOW())
        ");
        $stmt->execute([$accountId, $amount, $referenceNo, $notes, $userId]);
    } catch (Throwable $e) {
        // optional table
    }
}

function loan_payment_log_journal(PDO $pdo, string $entryDate, int $referenceId, string $businessUnit, string $narration, int $userId): void
{
    try {
        $stmt = $pdo->prepare("INSERT INTO journal_entries (entry_date, reference_type, reference_id, business_unit, narration, posted_by) VALUES (?, 'loan_payment', ?, ?, ?, ?)");
        $stmt->execute([$entryDate, $referenceId, $businessUnit, $narration, $userId]);
    } catch (Throwable $e) {
        // optional table
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $loanId = (int)($_POST['loan_id'] ?? 0);
    $paymentDate = $_POST['payment_date'] ?? date('Y-m-d');
    $amount = (float)($_POST['amount'] ?? 0);
    $referenceNo = trim($_POST['reference_no'] ?? '');
    $notes = trim($_POST['notes'] ?? '');

    if ($loanId <= 0 || $amount <= 0) {
        $error = 'Loan and valid amount are required.';
    } else {
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("
                SELECT l.*, b.account_name, b.bank_name
                FROM loans l
                LEFT JOIN bank_accounts b ON b.id = l.account_id
                WHERE l.id = ?
                LIMIT 1
            ");
            $stmt->execute([$loanId]);
            $loan = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$loan) {
                throw new Exception('Loan not found.');
            }
            if (($loan['approval_status'] ?? '') !== 'approved') {
                throw new Exception('Only approved loans can receive payments.');
            }
            if (($loan['status'] ?? '') === 'paid') {
                throw new Exception('This loan is already fully paid.');
            }

            $loanAmount = (float)($loan['amount'] ?? 0);
            $alreadyPaid = (float)($loan['paid_amount'] ?? 0);
            $balance = $loanAmount - $alreadyPaid;
            if ($balance <= 0) {
                throw new Exception('This loan is already fully paid.');
            }
            if ($amount > $balance) {
                throw new Exception('Payment amount cannot exceed remaining balance of ' . number_format($balance, 2));
            }

            $returnAccountId = (int)($loan['account_id'] ?? 0);
            if ($returnAccountId <= 0) {
                throw new Exception('Original loan account not found.');
            }

            $stmt = $pdo->prepare("INSERT INTO loan_payments (loan_id, payment_date, amount, account_id, reference_no, notes, received_by) VALUES (?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([$loanId, $paymentDate, $amount, $returnAccountId, $referenceNo ?: null, $notes ?: null, $_SESSION['user_id']]);
            $paymentId = (int)$pdo->lastInsertId();

            $stmt = $pdo->prepare("UPDATE loans SET paid_amount = paid_amount + ?, status = CASE WHEN (paid_amount + ?) >= amount THEN 'paid' ELSE 'active' END WHERE id = ?");
            $stmt->execute([$amount, $amount, $loanId]);

            $stmt = $pdo->prepare("UPDATE bank_accounts SET current_balance = COALESCE(current_balance,0) + ? WHERE id = ?");
            $stmt->execute([$amount, $returnAccountId]);

            $ref = $referenceNo ?: ('LNP-' . $paymentId);
            $accountLabel = trim(($loan['account_name'] ?? 'Account') . ' ' . ($loan['bank_name'] ?? ''));
            loan_payment_log_bank_transaction($pdo, $returnAccountId, $amount, $ref, 'Loan repayment from ' . ($loan['borrower_name'] ?? 'borrower') . ' returned to ' . $accountLabel, (int)$_SESSION['user_id']);
            loan_payment_log_journal($pdo, $paymentDate, $paymentId, $loan['business_unit'] ?? '', 'Loan repayment received from ' . ($loan['borrower_name'] ?? 'borrower') . ' amount ' . number_format($amount, 2), (int)$_SESSION['user_id']);

            $pdo->commit();
            flash('success', 'Loan payment recorded and money returned to the original account successfully.');
            header('Location: loan_payments.php');
            exit;
        } catch (Throwable $e) {
            $pdo->rollBack();
            $error = 'Failed to save payment: ' . $e->getMessage();
        }
    }
}

$loans = $pdo->query("SELECT l.id, l.borrower_name, l.amount, l.paid_amount, l.approval_status, l.status, b.account_name, b.bank_name
FROM loans l
LEFT JOIN bank_accounts b ON b.id = l.account_id
WHERE l.approval_status='approved' AND COALESCE(l.paid_amount,0) < COALESCE(l.amount,0)
ORDER BY l.id DESC")->fetchAll(PDO::FETCH_ASSOC);
$payments = $pdo->query("SELECT p.*, l.borrower_name, b.account_name, b.bank_name, u.full_name AS received_by_name
FROM loan_payments p
LEFT JOIN loans l ON l.id = p.loan_id
LEFT JOIN bank_accounts b ON b.id = p.account_id
LEFT JOIN users u ON u.id = p.received_by
ORDER BY p.id DESC")->fetchAll(PDO::FETCH_ASSOC);

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper">
  <section class="content-header"><h1>Loan Payments</h1></section>
  <section class="content">
    <?php if ($message): ?><div class="alert alert-success"><?php echo htmlspecialchars($message); ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div><?php endif; ?>

    <div class="row">
      <div class="col-md-5">
        <div class="box box-primary">
          <div class="box-header with-border"><h3 class="box-title">Record Payment</h3></div>
          <form method="post">
            <div class="box-body">
              <div class="form-group"><label>Loan</label><select name="loan_id" class="form-control" required><option value="">Select approved loan</option><?php foreach ($loans as $loan): ?><option value="<?php echo (int)$loan['id']; ?>"><?php echo htmlspecialchars('#'.$loan['id'].' - '.$loan['borrower_name'].' | Balance: '.number_format((float)$loan['amount'] - (float)$loan['paid_amount'], 2).' | Return to: '.($loan['account_name'] ?? '-').((!empty($loan['bank_name'])) ? ' - '.$loan['bank_name'] : '')); ?></option><?php endforeach; ?></select></div>
              <div class="form-group"><label>Payment Date</label><input type="date" name="payment_date" class="form-control" value="<?php echo date('Y-m-d'); ?>" required></div>
              <div class="form-group"><label>Amount</label><input type="number" step="0.01" name="amount" class="form-control" required></div>
              <div class="alert alert-info" style="margin-bottom:10px;">Payment itaongezwa moja kwa moja kwenye account ile ile iliyotumika kutoa loan.</div>
              <div class="form-group"><label>Reference No</label><input type="text" name="reference_no" class="form-control"></div>
              <div class="form-group"><label>Notes</label><textarea name="notes" class="form-control" rows="3"></textarea></div>
            </div>
            <div class="box-footer"><button type="submit" class="btn btn-primary">Save Payment</button></div>
          </form>
        </div>
      </div>
      <div class="col-md-7">
        <div class="box">
          <div class="box-header with-border"><h3 class="box-title">Payment History</h3></div>
          <div class="box-body table-responsive">
            <table class="table table-bordered table-striped">
              <thead><tr><th>ID</th><th>Loan</th><th>Date</th><th>Amount</th><th>Returned Account</th><th>Reference</th><th>Received By</th></tr></thead>
              <tbody>
                <?php if ($payments): foreach ($payments as $row): ?>
                  <tr>
                    <td><?php echo (int)$row['id']; ?></td>
                    <td><?php echo htmlspecialchars($row['borrower_name'] ?? 'N/A'); ?></td>
                    <td><?php echo htmlspecialchars($row['payment_date']); ?></td>
                    <td><?php echo number_format((float)$row['amount'], 2); ?></td>
                    <td><?php echo htmlspecialchars(($row['account_name'] ?? '-') . ((!empty($row['bank_name'])) ? ' - ' . $row['bank_name'] : '')); ?></td>
                    <td><?php echo htmlspecialchars($row['reference_no'] ?? '-'); ?></td>
                    <td><?php echo htmlspecialchars($row['received_by_name'] ?? '-'); ?></td>
                  </tr>
                <?php endforeach; else: ?>
                  <tr><td colspan="7" class="text-center">No payments recorded yet.</td></tr>
                <?php endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </div>
  </section>
</div>
<?php include "../includes/footer.php"; ?>
