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
    $_SESSION['error'] = 'Collection ID si sahihi.';
    header('Location: daily_collection.php');
    exit;
}

try {
    $pdo->beginTransaction();

    $stmt = $pdo->prepare("SELECT id, amount, account_id, source_type FROM daily_collections WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $collection = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$collection) {
        throw new Exception('Collection haikupatikana.');
    }

    ledger_reverse_entries($pdo, 'daily_collections', $id, $_SESSION['user_id'] ?? null);

    $stmt = $pdo->prepare("DELETE FROM daily_collections WHERE id = ?");
    $stmt->execute([$id]);

    if ($stmt->rowCount() < 1) {
        throw new Exception('Collection haijafutwa.');
    }

    try {
        $stmt = $pdo->prepare("INSERT INTO activity_logs (module_name, action_name, record_type, record_id, user_id, description, created_at) VALUES ('daily_collection','delete','daily_collection',?,?,?,NOW())");
        $stmt->execute([
            $id,
            $_SESSION['user_id'] ?? null,
            "Daily collection deleted and ledger reversed. Amount: " . number_format((float)$collection['amount'], 2) . ", Account ID: " . (int)$collection['account_id'] . "."
        ]);
    } catch (Exception $e) {}

    $pdo->commit();
    $_SESSION['success'] = 'Daily collection deleted successfully.';
} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $_SESSION['error'] = $e->getMessage();
}

header('Location: daily_collection.php');
exit;
