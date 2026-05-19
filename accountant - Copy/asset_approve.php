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

    $stmt = $pdo->prepare("
        SELECT *
        FROM assets
        WHERE id = ?
        LIMIT 1
    ");
    $stmt->execute([$id]);
    $asset = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$asset) {
        throw new Exception("Asset not found.");
    }

    if ($asset['approval_status'] === 'approved') {
        throw new Exception("Asset already approved.");
    }

    $paymentAccountId = (int)$asset['payment_account_id'];
    $purchasePrice = (float)$asset['purchase_price'];
    $assetName = trim((string)$asset['asset_name']);

    if ($paymentAccountId <= 0) {
        throw new Exception("Payment account is missing.");
    }

    $availableBalance = ledger_get_account_balance($pdo, $paymentAccountId);
    if ($availableBalance < $purchasePrice) {
        throw new Exception("Insufficient account balance. Available balance is " . number_format($availableBalance, 2));
    }

    ledger_add_entry($pdo, [
        'account_id'   => $paymentAccountId,
        'entry_type'   => 'adjustment',
        'direction'    => 'out',
        'amount'       => $purchasePrice,
        'reference_no' => 'AST-' . $id,
        'source_table' => 'assets',
        'source_id'    => $id,
        'description'  => "Asset purchase approved: {$assetName}",
        'created_by'   => $_SESSION['user_id'] ?? null
    ]);

    $stmt = $pdo->prepare("
        UPDATE assets
        SET approval_status = 'approved',
            approved_by = ?,
            approved_at = NOW(),
            updated_at = NOW()
        WHERE id = ?
    ");
    $stmt->execute([
        $_SESSION['user_id'] ?? null,
        $id
    ]);

    $stmt = $pdo->prepare("
        INSERT INTO activity_logs (
            module_name, action_name, record_type, record_id, user_id, description, created_at
        ) VALUES (
            'asset', 'approve', 'asset', ?, ?, ?, NOW()
        )
    ");
    $stmt->execute([
        $id,
        $_SESSION['user_id'] ?? null,
        "Asset '{$assetName}' approved. Purchase price " . number_format($purchasePrice, 2) . " deducted from account ID {$paymentAccountId}."
    ]);

    $pdo->commit();
    $_SESSION['success'] = "Asset approved successfully.";
} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $_SESSION['error'] = $e->getMessage();
}

header("Location: assets.php");
exit;