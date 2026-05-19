<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant', 'manager']);
require_once "../config/db.php";
require_once "../includes/bank_ledger.php";

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($id <= 0) {
    $_SESSION['error'] = "Invalid advance ID.";
    header("Location: technician_advances.php");
    exit;
}

try {
    $pdo->beginTransaction();

    $stmt = $pdo->prepare("SELECT * FROM technician_advances WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $advance = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$advance) {
        throw new Exception("Advance not found.");
    }

    if ((float)$advance['allocated_amount'] > 0) {
        throw new Exception("This advance has allocations. Remove allocations first.");
    }

    if ((int)($advance['ledger_posted'] ?? 0) === 1) {
        ledger_reverse_entries($pdo, 'technician_advances', $id, $_SESSION['user_id'] ?? null);
    }

    $stmt = $pdo->prepare("DELETE FROM technician_advances WHERE id = ?");
    $stmt->execute([$id]);

    try {
        $stmt = $pdo->prepare("
            INSERT INTO activity_logs (
                module_name, action_name, record_type, record_id, user_id, description, created_at
            ) VALUES (
                'technician_advance', 'delete', 'technician_advance', ?, ?, ?, NOW()
            )
        ");
        $stmt->execute([
            $id,
            $_SESSION['user_id'] ?? null,
            "Technician advance deleted. Amount: " . number_format((float)$advance['amount'], 2)
        ]);
    } catch (Exception $e) {}

    $pdo->commit();
    $_SESSION['success'] = "Advance deleted successfully.";
} catch (Exception $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $_SESSION['error'] = $e->getMessage();
}

header("Location: technician_advances.php");
exit;
