<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant', 'manager']);
require_once "../config/db.php";
require_once "../includes/bank_ledger.php";

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($id <= 0) {
    $_SESSION['error'] = "Expense ID si sahihi.";
    header("Location: expenses.php");
    exit;
}

try {
    $pdo->beginTransaction();

    $stmt = $pdo->prepare("
        SELECT id, title, amount, account_id, approval_status, reference_no
        FROM expenses
        WHERE id = ?
        LIMIT 1
    ");
    $stmt->execute([$id]);
    $expense = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$expense) {
        throw new Exception("Expense haikupatikana.");
    }

    $title = trim((string)$expense['title']);
    $amount = (float)$expense['amount'];
    $accountId = (int)$expense['account_id'];

    // Reverse all ledger entries linked to this expense
    ledger_reverse_entries($pdo, 'expenses', $id, $_SESSION['user_id'] ?? null);

    $stmt = $pdo->prepare("DELETE FROM expenses WHERE id = ?");
    $stmt->execute([$id]);

    if ($stmt->rowCount() < 1) {
        throw new Exception("Expense haijafutwa.");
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
                'expense',
                'delete',
                'expense',
                ?,
                ?,
                ?,
                NOW()
            )
        ");
        $stmt->execute([
            $id,
            $_SESSION['user_id'] ?? null,
            "Expense '{$title}' deleted. Ledger reversed. Amount: " . number_format($amount, 2) . ", Account ID: {$accountId}."
        ]);
    } catch (Exception $e) {
        // ignore log error
    }

    $pdo->commit();
    $_SESSION['success'] = "Expense imefutwa vizuri na balance imerekebishwa.";
} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $_SESSION['error'] = $e->getMessage();
}

header("Location: expenses.php");
exit;