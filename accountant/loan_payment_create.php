<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant', 'manager']);
require_once "../config/db.php";
require_once "../includes/bank_ledger.php";

$pageTitle = "Loan Payment";
$error = '';
$loanId = isset($_GET['loan_id']) ? (int)$_GET['loan_id'] : (int)($_POST['loan_id'] ?? 0);
if ($loanId <= 0) { $_SESSION['error'] = 'Invalid loan ID.'; header('Location: loans.php'); exit; }
$stmt = $pdo->prepare("SELECT * FROM loans WHERE id = ? LIMIT 1");
$stmt->execute([$loanId]);
$loan = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$loan) { $_SESSION['error']='Loan not found.'; header('Location: loans.php'); exit; }

$form = [
    'payment_date' => $_POST['payment_date'] ?? date('Y-m-d'),
    'amount' => $_POST['amount'] ?? '',
    'account_id' => $_POST['account_id'] ?? $loan['account_id'],
    'reference_no' => $_POST['reference_no'] ?? '',
    'notes' => $_POST['notes'] ?? ''
];
$accounts = $pdo->query("SELECT id, account_name, bank_name, account_number, current_balance FROM bank_accounts WHERE status='active' ORDER BY account_name ASC")->fetchAll(PDO::FETCH_ASSOC);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_payment'])) {
    $paymentDate = trim($_POST['payment_date'] ?? date('Y-m-d'));
    $amount = (float)($_POST['amount'] ?? 0);
    $accountId = (int)($_POST['account_id'] ?? 0);
    $referenceNo = trim($_POST['reference_no'] ?? '');
    $notes = trim($_POST['notes'] ?? '');
    $form = $_POST;

    $remaining = (float)$loan['amount'] - (float)$loan['paid_amount'];
    if ($paymentDate === '' || $amount <= 0 || $accountId <= 0) {
        $error = 'All required fields must be filled correctly.';
    } elseif (($loan['approval_status'] ?? 'pending') !== 'approved') {
        $error = 'Only approved loans can receive payments.';
    } elseif ($remaining <= 0) {
        $error = 'This loan is already fully paid.';
    } elseif ($amount > $remaining) {
        $error = 'Payment amount cannot exceed remaining balance of '.number_format($remaining,2);
    } else {
        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("INSERT INTO loan_payments (loan_id, payment_date, amount, account_id, reference_no, notes, received_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), NOW())");
            $stmt->execute([$loanId, $paymentDate, $amount, $accountId, $referenceNo !== '' ? $referenceNo : null, $notes !== '' ? $notes : null, $_SESSION['user_id'] ?? null]);
            $paymentId = (int)$pdo->lastInsertId();

            ledger_add_entry($pdo, [
                'account_id' => $accountId,
                'entry_type' => 'collection',
                'direction' => 'in',
                'amount' => $amount,
                'reference_no' => $referenceNo !== '' ? $referenceNo : ('LNP-' . $paymentId),
                'source_table' => 'loan_payments',
                'source_id' => $paymentId,
                'description' => 'Loan repayment: ' . $loan['borrower_name'],
                'created_by' => $_SESSION['user_id'] ?? null
            ]);

            $newPaid = (float)$loan['paid_amount'] + $amount;
            $newStatus = $newPaid >= (float)$loan['amount'] ? 'paid' : ($loan['status'] === 'pending' ? 'active' : $loan['status']);
            $stmt = $pdo->prepare("UPDATE loans SET paid_amount = ?, status = ?, updated_at = NOW() WHERE id = ?");
            $stmt->execute([$newPaid, $newStatus, $loanId]);

            try {
                $stmt = $pdo->prepare("INSERT INTO activity_logs (module_name, action_name, record_type, record_id, user_id, description, created_at) VALUES ('loan_payment', 'create', 'loan_payment', ?, ?, ?, NOW())");
                $stmt->execute([$paymentId, $_SESSION['user_id'] ?? null, "Loan payment recorded for '{$loan['borrower_name']}'. Amount: ".number_format($amount,2)]);
            } catch (Exception $e) {}

            $pdo->commit();
            $_SESSION['success'] = 'Loan payment recorded successfully.';
            header('Location: loans.php');
            exit;
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error = $e->getMessage();
        }
    }
}

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper"><section class="content-header"><h1>Loan Payment</h1></section><section class="content"><?php if ($error): ?><div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div><?php endif; ?><div class="box box-primary"><div class="box-header with-border"><h3 class="box-title">Payment for <?php echo htmlspecialchars($loan['borrower_name']); ?></h3></div><form method="post"><input type="hidden" name="loan_id" value="<?php echo (int)$loanId; ?>"><div class="box-body"><div class="row">
<div class="col-md-4"><div class="form-group"><label>Payment Date</label><input type="date" name="payment_date" class="form-control" value="<?php echo htmlspecialchars($form['payment_date']); ?>" required></div></div>
<div class="col-md-4"><div class="form-group"><label>Amount</label><input type="number" step="0.01" min="0.01" name="amount" class="form-control" value="<?php echo htmlspecialchars((string)$form['amount']); ?>" required></div></div>
<div class="col-md-4"><div class="form-group"><label>Receive Account</label><select name="account_id" class="form-control" required><option value="">Select Account</option><?php foreach($accounts as $acc): ?><option value="<?php echo (int)$acc['id']; ?>" <?php echo ((int)$form['account_id']===(int)$acc['id'])?'selected':''; ?>><?php echo htmlspecialchars($acc['account_name'].' - '.$acc['bank_name'].' - '.$acc['account_number'].' | Balance: '.number_format((float)$acc['current_balance'],2)); ?></option><?php endforeach; ?></select></div></div>
<div class="col-md-4"><div class="form-group"><label>Reference No</label><input type="text" name="reference_no" class="form-control" value="<?php echo htmlspecialchars($form['reference_no']); ?>"></div></div>
<div class="col-md-12"><div class="form-group"><label>Notes</label><textarea name="notes" class="form-control" rows="4"><?php echo htmlspecialchars($form['notes']); ?></textarea></div></div>
</div></div><div class="box-footer"><button type="submit" name="save_payment" class="btn btn-primary"><i class="fa fa-save"></i> Save Payment</button><a href="loans.php" class="btn btn-default">Back</a></div></form></div></section></div>
<?php include "../includes/footer.php"; ?>
