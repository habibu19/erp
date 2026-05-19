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
        throw new Exception('Transfer already approved.');
    }

    $fromAccountId = (int)$transfer['from_account_id'];
    $toAccountId = (int)$transfer['to_account_id'];
    $amount = (float)$transfer['amount'];
    $referenceNo = trim((string)($transfer['reference_no'] ?? ''));

    $available = ledger_get_account_balance($pdo, $fromAccountId);
    if ($available < $amount) {
        throw new Exception('Insufficient balance on source account.');
    }

    $ref = $referenceNo !== '' ? $referenceNo : ('TRF-' . $id);

    ledger_add_entry($pdo, [
        'account_id' => $fromAccountId,
        'entry_type' => 'cash_transfer_out',
        'direction' => 'out',
        'amount' => $amount,
        'reference_no' => $ref,
        'source_table' => 'cash_transfers',
        'source_id' => $id,
        'description' => 'Transfer out',
        'created_by' => $_SESSION['user_id'] ?? null
    ]);

    ledger_add_entry($pdo, [
        'account_id' => $toAccountId,
        'entry_type' => 'cash_transfer_in',
        'direction' => 'in',
        'amount' => $amount,
        'reference_no' => $ref,
        'source_table' => 'cash_transfers',
        'source_id' => $id,
        'description' => 'Transfer in',
        'created_by' => $_SESSION['user_id'] ?? null
    ]);

    $stmt = $pdo->prepare("UPDATE cash_transfers SET approval_status='approved', approved_by=?, approved_at=NOW(), updated_at=NOW() WHERE id=?");
    $stmt->execute([$_SESSION['user_id'] ?? null, $id]);

    $stmt = $pdo->prepare("INSERT INTO activity_logs (module_name, action_name, record_type, record_id, user_id, description, created_at) VALUES ('cash_transfer','approve','cash_transfer',?,?,?,NOW())");
    $stmt->execute([$id, $_SESSION['user_id'] ?? null, 'Cash transfer approved via ledger.']);

    $pdo->commit();
    $_SESSION['success'] = 'Cash transfer approved successfully.';
} catch (Exception $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $_SESSION['error'] = $e->getMessage();
}

header('Location: cash_transfers.php');
exit;
