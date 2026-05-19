<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant', 'manager']);
require_once "../config/db.php";
require_once "../includes/bank_ledger.php";

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($id <= 0) {
    $_SESSION['error'] = 'Invalid transfer ID.';
    header('Location: cash_transfers.php');
    exit;
}

try {
    $pdo->beginTransaction();

    $stmt = $pdo->prepare("SELECT * FROM cash_transfers WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $transfer = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$transfer) {
        throw new Exception('Transfer not found.');
    }

    if (strtolower((string)$transfer['approval_status']) === 'approved') {
        ledger_reverse_entries($pdo, 'cash_transfers', $id, $_SESSION['user_id'] ?? null);
    }

    $stmt = $pdo->prepare("DELETE FROM cash_transfers WHERE id = ?");
    $stmt->execute([$id]);

    $stmt = $pdo->prepare("INSERT INTO activity_logs (module_name, action_name, record_type, record_id, user_id, description, created_at) VALUES ('cash_transfer','delete','cash_transfer',?,?,?,NOW())");
    $stmt->execute([$id, $_SESSION['user_id'] ?? null, 'Cash transfer deleted.']);

    $pdo->commit();
    $_SESSION['success'] = 'Cash transfer deleted successfully.';
} catch (Exception $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $_SESSION['error'] = $e->getMessage();
}

header('Location: cash_transfers.php');
exit;
