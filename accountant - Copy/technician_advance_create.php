<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant', 'manager', 'technician']);
require_once "../config/db.php";

$pageTitle = "Add Technician Advance";
$error = '';

$technicians = [];
$accounts = [];

$form = [
    'technician_id' => $_POST['technician_id'] ?? '',
    'amount' => $_POST['amount'] ?? '',
    'collection_date' => $_POST['collection_date'] ?? date('Y-m-d'),
    'account_id' => $_POST['account_id'] ?? '',
    'business_unit' => $_POST['business_unit'] ?? '',
    'notes' => $_POST['notes'] ?? ''
];

try {
    $stmt = $pdo->query("SELECT id, full_name FROM users ORDER BY full_name ASC");
    $technicians = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

try {
    $stmt = $pdo->query("
        SELECT id, account_name, bank_name, account_number
        FROM bank_accounts
        WHERE status='active'
        ORDER BY account_name ASC
    ");
    $accounts = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_advance'])) {
    $technician_id = (int)($_POST['technician_id'] ?? 0);
    $amount = (float)($_POST['amount'] ?? 0);
    $collection_date = trim($_POST['collection_date'] ?? date('Y-m-d'));
    $account_id = (int)($_POST['account_id'] ?? 0);
    $business_unit = trim($_POST['business_unit'] ?? '');
    $notes = trim($_POST['notes'] ?? '');
    $form = $_POST;

    if ($technician_id <= 0 || $amount <= 0 || $collection_date === '' || $account_id <= 0 || $business_unit === '') {
        $error = "Jaza taarifa zote muhimu vizuri.";
    } else {
        try {
            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                INSERT INTO technician_advances (
                    technician_id,
                    amount,
                    allocated_amount,
                    balance_amount,
                    collection_date,
                    account_id,
                    business_unit,
                    approval_status,
                    ledger_posted,
                    allocation_status,
                    notes,
                    created_by,
                    created_at,
                    updated_at
                ) VALUES (
                    ?, ?, 0, ?, ?, ?, ?, 'pending', 0, 'unallocated', ?, ?, NOW(), NOW()
                )
            ");
            $stmt->execute([
                $technician_id,
                $amount,
                $amount,
                $collection_date,
                $account_id,
                $business_unit,
                $notes !== '' ? $notes : null,
                $_SESSION['user_id'] ?? null
            ]);

            $advanceId = (int)$pdo->lastInsertId();

            try {
                $stmt = $pdo->prepare("
                    INSERT INTO activity_logs (
                        module_name, action_name, record_type, record_id, user_id, description, created_at
                    ) VALUES (
                        'technician_advance', 'create', 'technician_advance', ?, ?, ?, NOW()
                    )
                ");
                $stmt->execute([
                    $advanceId,
                    $_SESSION['user_id'] ?? null,
                    "Technician advance created and waiting approval. Amount: " . number_format($amount, 2)
                ]);
            } catch (Exception $e) {}

            $pdo->commit();
            $_SESSION['success'] = "Technician advance saved successfully and is pending approval.";
            header("Location: technician_advances.php");
            exit;
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error = $e->getMessage();
        }
    }
}

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper">
    <section class="content-header"><h1>Add Technician Advance</h1></section>
    <section class="content">
        <?php if ($error): ?><div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div><?php endif; ?>
        <div class="box box-primary">
            <div class="box-header with-border"><h3 class="box-title">Advance Form</h3></div>
            <form method="post">
                <div class="box-body">
                    <div class="row">
                        <div class="col-md-4">
                            <label>Technician</label>
                            <select name="technician_id" class="form-control" required>
                                <option value="">Select Technician</option>
                                <?php foreach ($technicians as $t): ?>
                                    <option value="<?php echo (int)$t['id']; ?>" <?php echo ((int)$form['technician_id'] === (int)$t['id']) ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($t['full_name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label>Amount</label>
                            <input type="number" step="0.01" min="0.01" name="amount" class="form-control" value="<?php echo htmlspecialchars((string)$form['amount']); ?>" required>
                        </div>
                        <div class="col-md-4">
                            <label>Collection Date</label>
                            <input type="date" name="collection_date" class="form-control" value="<?php echo htmlspecialchars($form['collection_date']); ?>" required>
                        </div>
                        <div class="col-md-4">
                            <label>Account Received</label>
                            <select name="account_id" class="form-control" required>
                                <option value="">Select Account</option>
                                <?php foreach ($accounts as $acc): ?>
                                    <option value="<?php echo (int)$acc['id']; ?>" <?php echo ((int)$form['account_id'] === (int)$acc['id']) ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($acc['account_name'] . ' - ' . $acc['bank_name'] . ' - ' . $acc['account_number']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label>Business Unit</label>
                            <select name="business_unit" class="form-control" required>
                                <option value="">Select</option>
                                <option value="Lesotech" <?php echo $form['business_unit'] === 'Lesotech' ? 'selected' : ''; ?>>Lesotech</option>
                                <option value="Personal" <?php echo $form['business_unit'] === 'Personal' ? 'selected' : ''; ?>>Personal</option>
                            </select>
                        </div>
                        <div class="col-md-12">
                            <label>Notes</label>
                            <textarea name="notes" class="form-control" rows="4"><?php echo htmlspecialchars($form['notes']); ?></textarea>
                        </div>
                    </div>
                </div>
                <div class="box-footer">
                    <button type="submit" name="save_advance" class="btn btn-primary"><i class="fa fa-save"></i> Save Advance</button>
                    <a href="technician_advances.php" class="btn btn-default">Back</a>
                </div>
            </form>
        </div>
    </section>
</div>
<?php include "../includes/footer.php"; ?>
