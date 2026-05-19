<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant', 'manager']);
require_once "../config/db.php";
require_once "../includes/bank_ledger.php";

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$action = trim($_GET['action'] ?? '');

if ($id <= 0 || !in_array($action, ['approve', 'reject'], true)) {
    $_SESSION['error'] = "Invalid request.";
    header("Location: technician_advances.php");
    exit;
}

function generateAdvanceReference(): string
{
    return 'TADV-' . date('Ymd') . '-' . rand(1000, 9999);
}

try {
    $pdo->beginTransaction();

    $stmt = $pdo->prepare("SELECT * FROM technician_advances WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $advance = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$advance) {
        throw new Exception("Advance not found.");
    }

    if ($action === 'approve') {
        if (($advance['approval_status'] ?? 'pending') === 'approved') {
            throw new Exception("This advance is already approved.");
        }

        if ((int)($advance['ledger_posted'] ?? 0) === 0) {
            $reference_no = generateAdvanceReference();

            ledger_add_entry($pdo, [
                'account_id'   => (int)$advance['account_id'],
                'entry_type'   => 'collection',
                'direction'    => 'in',
                'amount'       => (float)$advance['amount'],
                'reference_no' => $reference_no,
                'source_table' => 'technician_advances',
                'source_id'    => $id,
                'description'  => "Technician advance approved",
                'created_by'   => $_SESSION['user_id'] ?? null
            ]);
        }

        $stmt = $pdo->prepare("
            UPDATE technician_advances
            SET approval_status = 'approved',
                ledger_posted = 1,
                ledger_posted_at = NOW(),
                approved_by = ?,
                approved_at = NOW(),
                updated_at = NOW()
            WHERE id = ?
        ");
        $stmt->execute([$_SESSION['user_id'] ?? null, $id]);

    } else {
        if ((int)($advance['ledger_posted'] ?? 0) === 1) {
            ledger_reverse_entries($pdo, 'technician_advances', $id, $_SESSION['user_id'] ?? null);
        }

        $stmt = $pdo->prepare("
            UPDATE technician_advances
            SET approval_status = 'rejected',
                ledger_posted = 0,
                approved_by = ?,
                approved_at = NOW(),
                updated_at = NOW()
            WHERE id = ?
        ");
        $stmt->execute([$_SESSION['user_id'] ?? null, $id]);
    }

    try {
        $stmt = $pdo->prepare("
            INSERT INTO activity_logs (
                module_name, action_name, record_type, record_id, user_id, description, created_at
            ) VALUES (
                'technician_advance', ?, 'technician_advance', ?, ?, ?, NOW()
            )
        ");
        $stmt->execute([
            $action,
            $id,
            $_SESSION['user_id'] ?? null,
            "Technician advance {$action}d. Amount: " . number_format((float)$advance['amount'], 2)
        ]);
    } catch (Exception $e) {}

    $pdo->commit();
    $_SESSION['success'] = "Advance " . ($action === 'approve' ? 'approved' : 'rejected') . " successfully.";
} catch (Exception $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $_SESSION['error'] = $e->getMessage();
}

header("Location: technician_advances.php");
exit;
