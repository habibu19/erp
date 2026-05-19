<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant', 'manager']);
require_once "../config/db.php";
require_once "../includes/bank_ledger.php";

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($id <= 0) { $_SESSION['error'] = 'Invalid loan ID.'; header('Location: loans.php'); exit; }

try {
    $pdo->beginTransaction();
    $stmt = $pdo->prepare("SELECT * FROM loans WHERE id=? LIMIT 1");
    $stmt->execute([$id]);
    $loan = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$loan) throw new Exception('Loan not found.');
    if (((float)$loan['paid_amount']) > 0) throw new Exception('Cannot delete a loan with recorded payments.');
    if (($loan['approval_status'] ?? 'pending') === 'approved') {
        ledger_reverse_entries($pdo, 'loans', $id, $_SESSION['user_id'] ?? null);
    }
    $stmt = $pdo->prepare("DELETE FROM loans WHERE id=?");
    $stmt->execute([$id]);
    try {
        $stmt = $pdo->prepare("INSERT INTO activity_logs (module_name, action_name, record_type, record_id, user_id, description, created_at) VALUES ('loan', 'delete', 'loan', ?, ?, ?, NOW())");
        $stmt->execute([$id, $_SESSION['user_id'] ?? null, "Loan '{$loan['borrower_name']}' deleted. Previous approval status: ".($loan['approval_status'] ?? 'pending')]);
    } catch (Exception $e) {}
    $pdo->commit();
    $_SESSION['success'] = 'Loan deleted successfully.';
} catch (Exception $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $_SESSION['error'] = $e->getMessage();
}
header('Location: loans.php');
exit;
