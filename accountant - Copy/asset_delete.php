<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant', 'manager']);
require_once "../config/db.php";
require_once "../includes/bank_ledger.php";

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($id <= 0) {
    $_SESSION['error'] = "Invalid asset ID.";
    header("Location: assets.php");
    exit;
}

try {
    $pdo->beginTransaction();

    $stmt = $pdo->prepare("SELECT * FROM assets WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $asset = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$asset) {
        throw new Exception("Asset not found.");
    }

    if (($asset['approval_status'] ?? 'pending') === 'approved') {
        ledger_reverse_entries($pdo, 'assets', $id, $_SESSION['user_id'] ?? null);
    }

    $stmt = $pdo->prepare("DELETE FROM assets WHERE id = ?");
    $stmt->execute([$id]);

    try {
        $stmt = $pdo->prepare("
            INSERT INTO activity_logs (
                module_name, action_name, record_type, record_id, user_id, description, created_at
            ) VALUES (
                'asset', 'delete', 'asset', ?, ?, ?, NOW()
            )
        ");
        $stmt->execute([
            $id,
            $_SESSION['user_id'] ?? null,
            "Asset '{$asset['asset_name']}' deleted. Previous approval status: " . ($asset['approval_status'] ?? 'pending')
        ]);
    } catch (Exception $e) {}

    $pdo->commit();
    $_SESSION['success'] = "Asset deleted successfully.";
} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $_SESSION['error'] = $e->getMessage();
}

header("Location: assets.php");
exit;