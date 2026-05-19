<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant', 'manager']);
require_once "../config/db.php";
require_once "../includes/bank_ledger.php";

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($id <= 0) {
    $_SESSION['error'] = "Invalid subscription ID.";
    header("Location: subscriptions.php");
    exit;
}

try {
    $pdo->beginTransaction();

    $stmt = $pdo->prepare("SELECT * FROM subscriptions WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $subscription = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$subscription) {
        throw new Exception("Subscription not found.");
    }

    /*
    |--------------------------------------------------------------------------
    | Tafuta payment zote za subscription hii
    |--------------------------------------------------------------------------
    */
    $stmt = $pdo->prepare("
        SELECT *
        FROM daily_collections
        WHERE source_type = 'subscription'
          AND reference_id = ?
        ORDER BY id ASC
    ");
    $stmt->execute([$id]);
    $payments = $stmt->fetchAll(PDO::FETCH_ASSOC);

    /*
    |--------------------------------------------------------------------------
    | Reverse ledger + delete payments
    |--------------------------------------------------------------------------
    */
    foreach ($payments as $payment) {
        $paymentId = (int)$payment['id'];

        // reverse ledger ya payment hii
        ledger_reverse_entries($pdo, 'daily_collections', $paymentId, $_SESSION['user_id'] ?? null);

        // futa payment record
        $del = $pdo->prepare("DELETE FROM daily_collections WHERE id = ?");
        $del->execute([$paymentId]);

        try {
            $log = $pdo->prepare("
                INSERT INTO activity_logs (
                    module_name, action_name, record_type, record_id, user_id, description, created_at
                ) VALUES (
                    'subscription', 'delete_payment', 'subscription_payment', ?, ?, ?, NOW()
                )
            ");
            $log->execute([
                $paymentId,
                $_SESSION['user_id'] ?? null,
                "Subscription payment reversed and deleted for plate " . ($subscription['plate_no'] ?? '-') . ", amount " . number_format((float)$payment['amount'], 2)
            ]);
        } catch (Exception $e) {
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Futa subscription yenyewe
    |--------------------------------------------------------------------------
    */
    $stmt = $pdo->prepare("DELETE FROM subscriptions WHERE id = ?");
    $stmt->execute([$id]);

    try {
        $log = $pdo->prepare("
            INSERT INTO activity_logs (
                module_name, action_name, record_type, record_id, user_id, description, created_at
            ) VALUES (
                'subscription', 'delete', 'subscription', ?, ?, ?, NOW()
            )
        ");
        $log->execute([
            $id,
            $_SESSION['user_id'] ?? null,
            "Subscription for plate " . ($subscription['plate_no'] ?? '-') . " deleted together with linked payments."
        ]);
    } catch (Exception $e) {
    }

    $pdo->commit();
    $_SESSION['success'] = "Subscription and linked payments deleted successfully.";
} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $_SESSION['error'] = $e->getMessage();
}

header("Location: subscriptions.php");
exit;