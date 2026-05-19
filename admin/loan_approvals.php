<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";
require_once "../includes/functions.php";

$pageTitle = "Loan Approvals";
$message = flash('success');
$error = flash('error');

function loan_log_bank_transaction(PDO $pdo, int $accountId, string $type, float $amount, string $referenceNo, string $source, string $notes, int $userId): void
{
    try {
        $stmt = $pdo->prepare("INSERT INTO bank_transactions (account_id, transaction_date, transaction_type, amount, reference_no, source, notes, created_by, created_at) VALUES (?, NOW(), ?, ?, ?, ?, ?, ?, NOW())");
        $stmt->execute([$accountId, $type, $amount, $referenceNo, $source, $notes, $userId]);
    } catch (Throwable $e) {}
}
function loan_log_journal(PDO $pdo, string $entryDate, string $referenceType, int $referenceId, string $businessUnit, string $narration, int $userId): void
{
    try {
        $stmt = $pdo->prepare("INSERT INTO journal_entries (entry_date, reference_type, reference_id, business_unit, narration, posted_by) VALUES (?, ?, ?, ?, ?, ?)");
        $stmt->execute([$entryDate, $referenceType, $referenceId, $businessUnit, $narration, $userId]);
    } catch (Throwable $e) {}
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $loanId = (int)($_POST['loan_id'] ?? 0);
    $action = $_POST['action'] ?? '';
    $reason = trim($_POST['rejection_reason'] ?? '');
    if ($loanId > 0 && in_array($action, ['approved', 'rejected'], true)) {
        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("SELECT l.*, b.account_name, b.bank_name, b.current_balance FROM loans l LEFT JOIN bank_accounts b ON b.id = l.account_id WHERE l.id = ? LIMIT 1");
            $stmt->execute([$loanId]);
            $loan = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$loan) throw new Exception('Loan record not found.');
            if (($loan['approval_status'] ?? '') !== 'pending') throw new Exception('This loan has already been reviewed.');
            if ($action === 'approved') {
                $accountId = (int)($loan['account_id'] ?? 0);
                $amount = (float)($loan['amount'] ?? 0);
                $currentBalance = (float)($loan['current_balance'] ?? 0);
                if ($accountId <= 0) throw new Exception('Loan source account is missing.');
                if ($amount <= 0) throw new Exception('Loan amount is invalid.');
                if ($currentBalance < $amount) throw new Exception('Insufficient balance in selected account. Available: ' . number_format($currentBalance, 2));
                $pdo->prepare("UPDATE bank_accounts SET current_balance = COALESCE(current_balance,0) - ? WHERE id = ?")->execute([$amount, $accountId]);
                $pdo->prepare("UPDATE loans SET approval_status='approved', approved_by=?, approved_at=NOW(), rejection_reason=NULL, status='active' WHERE id=?")->execute([$_SESSION['user_id'], $loanId]);
                $referenceNo = 'LOAN-' . $loanId;
                $accountLabel = trim(($loan['account_name'] ?? 'Account') . ' ' . ($loan['bank_name'] ?? ''));
                loan_log_bank_transaction($pdo, $accountId, 'debit', $amount, $referenceNo, 'loan_disbursement', 'Loan disbursed to ' . ($loan['borrower_name'] ?? 'borrower') . ' from ' . $accountLabel, (int)$_SESSION['user_id']);
                loan_log_journal($pdo, $loan['issue_date'] ?? date('Y-m-d'), 'loan', $loanId, $loan['business_unit'] ?? '', 'Loan disbursement approved for ' . ($loan['borrower_name'] ?? 'borrower') . ' amount ' . number_format($amount, 2), (int)$_SESSION['user_id']);
                $pdo->commit();
                flash('success', 'Loan approved and amount deducted from source account successfully.');
            } else {
                $pdo->prepare("UPDATE loans SET approval_status='rejected', approved_by=?, approved_at=NOW(), rejection_reason=?, status='cancelled' WHERE id=?")->execute([$_SESSION['user_id'], $reason ?: null, $loanId]);
                $pdo->commit();
                flash('success', 'Loan rejected successfully.');
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            flash('error', $e->getMessage());
        }
        header('Location: loan_approvals.php'); exit;
    }
}
$rows = $pdo->query("SELECT l.*, b.account_name, b.bank_name, b.current_balance, u.full_name AS issued_by_name, a.full_name AS approved_by_name FROM loans l LEFT JOIN bank_accounts b ON b.id = l.account_id LEFT JOIN users u ON u.id = l.issued_by LEFT JOIN users a ON a.id = l.approved_by ORDER BY FIELD(l.approval_status,'pending','rejected','approved'), l.id DESC")->fetchAll(PDO::FETCH_ASSOC);
include "../includes/header.php"; include "../includes/sidebar.php"; ?>
<div class="content-wrapper"><section class="content-header"><h1>Loan Approvals</h1></section><section class="content">
<?php if ($message): ?><div class="alert alert-success"><?php echo htmlspecialchars($message); ?></div><?php endif; ?>
<?php if ($error): ?><div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div><?php endif; ?>
<div class="box"><div class="box-header with-border"><h3 class="box-title">Loan Approval Queue</h3></div><div class="box-body table-responsive">
<table class="table table-bordered table-striped"><thead><tr><th>ID</th><th>Borrower</th><th>Issued By</th><th>Account</th><th>Available</th><th>Amount</th><th>Issue Date</th><th>Due Date</th><th>Approval</th><th>Action</th></tr></thead><tbody>
<?php if ($rows): foreach ($rows as $row): ?><tr>
<td><?php echo (int)$row['id']; ?></td>
<td><?php echo htmlspecialchars($row['borrower_name']); ?><br><small><?php echo htmlspecialchars($row['borrower_phone'] ?: '-'); ?></small></td>
<td><?php echo htmlspecialchars($row['issued_by_name'] ?: '-'); ?></td>
<td><?php echo htmlspecialchars(($row['account_name'] ?: '-') . (!empty($row['bank_name']) ? ' - ' . $row['bank_name'] : '')); ?></td>
<td><?php echo number_format((float)($row['current_balance'] ?? 0), 2); ?></td>
<td><?php echo number_format((float)$row['amount'], 2); ?></td>
<td><?php echo htmlspecialchars($row['issue_date']); ?></td>
<td><?php echo htmlspecialchars($row['due_date'] ?: '-'); ?></td>
<td><span class="label label-<?php echo $row['approval_status']==='approved' ? 'success' : ($row['approval_status']==='rejected' ? 'danger':'warning'); ?>"><?php echo htmlspecialchars($row['approval_status']); ?></span></td>
<td><?php if ($row['approval_status'] === 'pending'): ?><form method="post" style="display:inline-block; margin-bottom:4px;"><input type="hidden" name="loan_id" value="<?php echo (int)$row['id']; ?>"><input type="hidden" name="action" value="approved"><button type="submit" class="btn btn-success btn-xs">Approve & Deduct</button></form><form method="post"><input type="hidden" name="loan_id" value="<?php echo (int)$row['id']; ?>"><input type="hidden" name="action" value="rejected"><input type="text" name="rejection_reason" class="form-control input-sm" placeholder="Reason (optional)" style="margin-bottom:4px; min-width:160px;"><button type="submit" class="btn btn-danger btn-xs">Reject</button></form><?php else: ?><small><?php echo htmlspecialchars($row['approved_by_name'] ?: 'Reviewed'); ?></small><?php endif; ?></td>
</tr><?php endforeach; else: ?><tr><td colspan="10" class="text-center">No loan records found.</td></tr><?php endif; ?></tbody></table></div></div></section></div>
<?php include "../includes/footer.php"; ?>