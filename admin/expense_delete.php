<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant']);
require_once "../config/db.php";

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($id <= 0) {
    $_SESSION['error'] = "Expense ID si sahihi.";
    header("Location: expenses.php");
    exit;
}

try {
    $pdo->beginTransaction();

    $stmt = $pdo->prepare("
        SELECT id, title, account_id, amount, approval_status
        FROM expenses
        WHERE id = ?
        LIMIT 1
    ");
    $stmt->execute([$id]);
    $expense = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$expense) {
        throw new Exception("Expense haikupatikana.");
    }

    $approvalStatus = strtolower(trim((string)$expense['approval_status']));
    $accountId = (int)$expense['account_id'];
    $amount = (float)$expense['amount'];
    $title = $expense['title'];

    if ($approvalStatus === 'approved') {
        $stmt = $pdo->prepare("
            UPDATE bank_accounts
            SET current_balance = COALESCE(current_balance, 0) + ?
            WHERE id = ?
        ");
        $stmt->execute([$amount, $accountId]);

        if ($stmt->rowCount() < 1) {
            throw new Exception("Account ya kurudishia kiasi haikupatikana.");
        }
    }

    $stmt = $pdo->prepare("DELETE FROM expenses WHERE id = ?");
    $stmt->execute([$id]);

    if ($stmt->rowCount() < 1) {
        throw new Exception("Expense haijafutwa.");
    }

    $stmt = $pdo->prepare("
        INSERT INTO activity_logs (
            module_name, action_name, record_type, record_id, user_id, description
        ) VALUES (
            'expense', 'delete', 'expense', ?, ?, ?
        )
    ");
    $stmt->execute([
        $id,
        $_SESSION['user_id'] ?? null,
        $approvalStatus === 'approved'
            ? "Expense '{$title}' deleted and amount " . number_format($amount, 2) . " returned to account ID {$accountId}."
            : "Expense '{$title}' deleted. No balance reversal because status was {$approvalStatus}."
    ]);

    $pdo->commit();
    $_SESSION['success'] = "Expense imefutwa vizuri.";
} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $_SESSION['error'] = $e->getMessage();
}

header("Location: expenses.php");
exit;