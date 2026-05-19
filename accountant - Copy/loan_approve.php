<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant', 'manager']);
require_once "../config/db.php";
require_once "../includes/bank_ledger.php";

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($id <= 0) { $_SESSION['error'] = 'Invalid loan ID.'; header('Location: loans.php'); exit; }

try {
    $pdo->beginTransaction();
    $stmt = $pdo->prepare("SELECT * FROM loans WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $loan = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$loan) throw new Exception('Loan not found.');
    if (($loan['approval_status'] ?? 'pending') === 'approved') throw new Exception('Loan already approved.');

    $accountId = (int)$loan['account_id'];
    $amount = (float)$loan['amount'];
    $borrower = trim((string)$loan['borrower_name']);
    $availableBalance = ledger_get_account_balance($pdo, $accountId);
    if ($availableBalance < $amount) throw new Exception('Insufficient account balance. Available balance is '.number_format($availableBalance,2));

    ledger_add_entry($pdo, [
        'account_id' => $accountId,
        'entry_type' => 'adjustment',
        'direction' => 'out',
        'amount' => $amount,
        'reference_no' => 'LN-' . $id,
        'source_table' => 'loans',
        'source_id' => $id,
        'description' => "Loan disbursement approved: {$borrower}",
        'created_by' => $_SESSION['user_id'] ?? null
    ]);

    $stmt = $pdo->prepare("UPDATE loans SET approval_status='approved', approved_by=?, approved_at=NOW(), status=CASE WHEN status='pending' OR status='' THEN 'active' ELSE status END, updated_at=NOW() WHERE id=?");
    $stmt->execute([$_SESSION['user_id'] ?? null, $id]);

    try {
        $stmt = $pdo->prepare("INSERT INTO activity_logs (module_name, action_name, record_type, record_id, user_id, description, created_at) VALUES ('loan', 'approve', 'loan', ?, ?, ?, NOW())");
        $stmt->execute([$id, $_SESSION['user_id'] ?? null, "Loan '{$borrower}' approved. Amount ".number_format($amount,2)." deducted from account ID {$accountId}."]);
    } catch (Exception $e) {}

    $pdo->commit();
    $_SESSION['success'] = 'Loan approved successfully.';
} catch (Exception $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $_SESSION['error'] = $e->getMessage();
}
header('Location: loans.php');
exit;
