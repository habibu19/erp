<?php
require_once "../includes/auth.php";
requireRole(['accountant', 'admin', 'manager']);
require_once "../config/db.php";
require_once "../includes/bank_ledger.php";

$invoice_id = (int)($_GET['id'] ?? 0);
if ($invoice_id <= 0) {
    $_SESSION['error'] = 'Invalid invoice ID.';
    header('Location: invoice_approvals.php');
    exit;
}

try {
    $pdo->beginTransaction();

    $stmt = $pdo->prepare("SELECT * FROM invoices WHERE id = ? LIMIT 1");
    $stmt->execute([$invoice_id]);
    $invoice = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$invoice) {
        throw new Exception('Invoice not found.');
    }

    $paidAmount = (float)($invoice['paid_amount'] ?? 0);

    if ($paidAmount > 0) {
        $stmt = $pdo->prepare("
            SELECT id
            FROM daily_collections
            WHERE source_type = 'invoice'
              AND invoice_id = ?
        ");
        $stmt->execute([$invoice_id]);
        $collections = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($collections as $collection) {
            $collectionId = (int)$collection['id'];
            ledger_reverse_entries($pdo, 'daily_collections', $collectionId, $_SESSION['user_id'] ?? null);
        }

        $pdo->prepare("
            DELETE FROM daily_collections
            WHERE source_type = 'invoice'
              AND invoice_id = ?
        ")->execute([$invoice_id]);
    }

    if ((int)($invoice['ledger_posted'] ?? 0) === 1) {
        try {
            ledger_reverse_entries($pdo, 'invoices', $invoice_id, $_SESSION['user_id'] ?? null);
        } catch (Throwable $e) {
        }
    }

    try {
        $stmt = $pdo->prepare("SELECT id, device_id FROM invoice_items WHERE invoice_id = ?");
        $stmt->execute([$invoice_id]);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($items as $item) {
            if (!empty($item['device_id'])) {
                try {
                    $pdo->prepare("
                        UPDATE devices
                        SET status='available',
                            current_holder_type=NULL,
                            current_holder_id=NULL,
                            assigned_customer_id=NULL
                        WHERE id=?
                    ")->execute([$item['device_id']]);
                } catch (Throwable $e) {}

                try {
                    $pdo->prepare("
                        UPDATE device_allocations
                        SET allocation_status='allocated', closed_at=NULL, invoice_id=NULL
                        WHERE device_id=? AND invoice_id=?
                    ")->execute([$item['device_id'], $invoice_id]);
                } catch (Throwable $e) {}
            }
        }
    } catch (Throwable $e) {
    }

    try {
        $pdo->prepare("DELETE FROM invoice_items WHERE invoice_id = ?")->execute([$invoice_id]);
    } catch (Throwable $e) {}

    try {
        $pdo->prepare("DELETE FROM invoice_approvals WHERE invoice_id = ?")->execute([$invoice_id]);
    } catch (Throwable $e) {}

    try {
        $pdo->prepare("DELETE FROM subscriptions WHERE invoice_id = ?")->execute([$invoice_id]);
    } catch (Throwable $e) {}

    $pdo->prepare("DELETE FROM invoices WHERE id = ?")->execute([$invoice_id]);

    try {
        $pdo->prepare("
            INSERT INTO activity_logs (
                module_name, action_name, record_type, record_id, user_id, description, created_at
            ) VALUES (
                'invoice', 'delete', 'invoice', ?, ?, ?, NOW()
            )
        ")->execute([
            $invoice_id,
            $_SESSION['user_id'] ?? null,
            'Invoice deleted. Invoice No: ' . ($invoice['invoice_no'] ?? '-')
        ]);
    } catch (Throwable $e) {}

    $pdo->commit();
    $_SESSION['success'] = 'Invoice deleted successfully.';
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $_SESSION['error'] = $e->getMessage();
}

header('Location: invoice_approvals.php');
exit;