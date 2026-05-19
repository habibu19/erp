<?php
require_once "../includes/auth.php";
requireRole(['accountant']);
require_once "../config/db.php";
$pageTitle = "Add Daily Collection";
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $collection_date = trim($_POST['collection_date'] ?? '');
    $source_type = trim($_POST['source_type'] ?? '');
    $reference_id = (int)($_POST['reference_id'] ?? 0);
    $account_id = (int)($_POST['account_id'] ?? 0);
    $business_unit = trim($_POST['business_unit'] ?? '');
    $income_account_id = (int)($_POST['income_account_id'] ?? 0);
    $amount = (float)($_POST['amount'] ?? 0);
    $notes = trim($_POST['notes'] ?? '');
    if ($collection_date === '' || $source_type === '' || $account_id <= 0 || $business_unit === '' || $income_account_id <= 0 || $amount <= 0) {
        $error = 'All required fields must be filled correctly.';
    } else {
        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("INSERT INTO daily_collections (collection_date, source_type, reference_id, account_id, business_unit, income_account_id, amount, received_by, created_by, notes) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([$collection_date, $source_type, $reference_id ?: null, $account_id, $business_unit, $income_account_id, $amount, $_SESSION['user_id'], $_SESSION['user_id'], $notes ?: null]);
            $collectionId = (int)$pdo->lastInsertId();
            $pdo->prepare("UPDATE bank_accounts SET current_balance = COALESCE(current_balance,0) + ? WHERE id=?")->execute([$amount, $account_id]);
            try { $bt = $pdo->prepare("INSERT INTO bank_transactions (account_id, transaction_date, transaction_type, amount, reference_no, source, notes, created_by, created_at) VALUES (?, ?, 'credit', ?, ?, 'daily_collection', ?, ?, NOW())"); $bt->execute([$account_id, $collection_date, $amount, 'DC-' . $collectionId, $notes ?: ('Daily collection #' . $collectionId), $_SESSION['user_id']]); } catch (Throwable $e) {}
            try { $jr = $pdo->prepare("INSERT INTO journal_entries (entry_date, reference_type, reference_id, business_unit, narration, posted_by) VALUES (?, 'daily_collection', ?, ?, ?, ?)"); $jr->execute([$collection_date, $collectionId, $business_unit, 'Daily collection received amount ' . number_format($amount, 2), $_SESSION['user_id']]); } catch (Throwable $e) {}
            $pdo->commit();
            flash('success', 'Daily collection added successfully and bank balance updated.');
            header("Location: daily_collection.php"); exit;
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); $error = $e->getMessage(); }
    }
}
$accounts = $pdo->query("SELECT id, account_name, bank_name FROM bank_accounts WHERE status='active' ORDER BY account_name")->fetchAll(PDO::FETCH_ASSOC);
$incomeAccounts = $pdo->query("SELECT id, account_code, account_name FROM chart_of_accounts WHERE (statement_section='income' OR account_type_id=6) AND status='active' ORDER BY account_code")->fetchAll(PDO::FETCH_ASSOC);
include "../includes/header.php"; include "../includes/sidebar.php"; ?>
<div class="content-wrapper"><section class="content-header"><h1>Add Daily Collection</h1></section><section class="content"><?php if ($error): ?><div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div><?php endif; ?><div class="box box-primary"><form method="post"><div class="box-body"><div class="row"><div class="col-md-4"><div class="form-group"><label>Date</label><input type="date" name="collection_date" class="form-control" value="<?php echo date('Y-m-d'); ?>" required></div></div><div class="col-md-4"><div class="form-group"><label>Source Type</label><select name="source_type" class="form-control" required><option value="">Select</option><option value="invoice">Invoice</option><option value="subscription">Subscription</option><option value="other">Other</option></select></div></div><div class="col-md-4"><div class="form-group"><label>Reference ID</label><input type="number" name="reference_id" class="form-control"></div></div><div class="col-md-6"><div class="form-group"><label>Account</label><select name="account_id" class="form-control" required><option value="">Select</option><?php foreach ($accounts as $row): ?><option value="<?php echo (int)$row['id']; ?>"><?php echo htmlspecialchars($row['account_name'] . ' - ' . $row['bank_name']); ?></option><?php endforeach; ?></select></div></div><div class="col-md-6"><div class="form-group"><label>Business Unit</label><select name="business_unit" class="form-control" required><option value="">Select</option><option value="Lesotech">Lesotech</option><option value="Personal">Personal</option></select></div></div><div class="col-md-6"><div class="form-group"><label>Income Account Category</label><select name="income_account_id" class="form-control" required><option value="">Select</option><?php foreach ($incomeAccounts as $row): ?><option value="<?php echo (int)$row['id']; ?>"><?php echo htmlspecialchars($row['account_code'] . ' - ' . $row['account_name']); ?></option><?php endforeach; ?></select></div></div><div class="col-md-6"><div class="form-group"><label>Amount</label><input type="number" step="0.01" min="0.01" name="amount" class="form-control" required></div></div><div class="col-md-12"><div class="form-group"><label>Notes</label><textarea name="notes" class="form-control" rows="3"></textarea></div></div></div></div><div class="box-footer"><button type="submit" class="btn btn-primary">Save</button> <a href="daily_collection.php" class="btn btn-default">Back</a></div></form></div></section></div><?php include "../includes/footer.php"; ?>
