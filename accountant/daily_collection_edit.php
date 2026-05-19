<?php
require_once "../includes/auth.php";
requireRole(['admin', 'manager', 'accountant']);
require_once "../config/db.php";
require_once "../includes/bank_ledger.php";

$pageTitle = "Edit Daily Collection";
$error = '';

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($id <= 0) {
    $_SESSION['error'] = 'Collection ID si sahihi.';
    header('Location: daily_collection.php');
    exit;
}

$stmt = $pdo->prepare("SELECT * FROM daily_collections WHERE id = ? LIMIT 1");
$stmt->execute([$id]);
$collection = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$collection) {
    $_SESSION['error'] = 'Collection haikupatikana.';
    header('Location: daily_collection.php');
    exit;
}

$form = [
    'collection_date' => $_POST['collection_date'] ?? $collection['collection_date'],
    'source_type' => $_POST['source_type'] ?? $collection['source_type'],
    'invoice_id' => $_POST['invoice_id'] ?? $collection['invoice_id'],
    'reference_id' => $_POST['reference_id'] ?? $collection['reference_id'],
    'customer_id' => $_POST['customer_id'] ?? $collection['customer_id'],
    'account_id' => $_POST['account_id'] ?? $collection['account_id'],
    'business_unit' => $_POST['business_unit'] ?? $collection['business_unit'],
    'income_account_id' => $_POST['income_account_id'] ?? $collection['income_account_id'],
    'amount' => $_POST['amount'] ?? $collection['amount'],
    'received_by' => $_POST['received_by'] ?? $collection['received_by'],
    'notes' => $_POST['notes'] ?? $collection['notes']
];

$bankAccounts = $pdo->query("SELECT id, account_name, bank_name, account_number, current_balance FROM bank_accounts WHERE status='active' ORDER BY account_name ASC")->fetchAll(PDO::FETCH_ASSOC);
$incomeAccounts = $pdo->query("SELECT id, account_name FROM chart_of_accounts WHERE statement_section='income' ORDER BY account_name ASC")->fetchAll(PDO::FETCH_ASSOC);
$customers = $pdo->query("SELECT id, customer_name FROM customers WHERE status='active' ORDER BY customer_name ASC LIMIT 500")->fetchAll(PDO::FETCH_ASSOC);
$invoices = $pdo->query("SELECT id, invoice_no, customer_id, balance_amount FROM invoices ORDER BY id DESC LIMIT 300")->fetchAll(PDO::FETCH_ASSOC);
$users = $pdo->query("SELECT id, full_name FROM users WHERE status='active' ORDER BY full_name ASC")->fetchAll(PDO::FETCH_ASSOC);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_collection'])) {
    $collection_date = trim($_POST['collection_date'] ?? date('Y-m-d'));
    $source_type = trim($_POST['source_type'] ?? 'invoice');
    $invoice_id = (int)($_POST['invoice_id'] ?? 0);
    $reference_id = trim((string)($_POST['reference_id'] ?? ''));
    $customer_id = (int)($_POST['customer_id'] ?? 0);
    $account_id = (int)($_POST['account_id'] ?? 0);
    $business_unit = trim($_POST['business_unit'] ?? '');
    $income_account_id = (int)($_POST['income_account_id'] ?? 0);
    $amount = (float)($_POST['amount'] ?? 0);
    $received_by = (int)($_POST['received_by'] ?? 0);
    $notes = trim($_POST['notes'] ?? '');

    $form = compact('collection_date','source_type','invoice_id','reference_id','customer_id','account_id','business_unit','income_account_id','amount','received_by','notes');

    if ($collection_date === '' || $source_type === '' || $account_id <= 0 || $business_unit === '' || $income_account_id <= 0 || $amount <= 0 || $received_by <= 0) {
        $error = 'Jaza taarifa zote muhimu kwa usahihi.';
    } elseif (!in_array($source_type, ['invoice','subscription','other'], true)) {
        $error = 'Source type si sahihi.';
    } else {
        try {
            $pdo->beginTransaction();

            if ($source_type === 'invoice') {
                if ($invoice_id <= 0) throw new Exception('Chagua invoice sahihi.');
                $stmt = $pdo->prepare("SELECT id, customer_id FROM invoices WHERE id=? LIMIT 1");
                $stmt->execute([$invoice_id]);
                $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$invoice) throw new Exception('Selected invoice is invalid.');
                if ($customer_id <= 0) $customer_id = (int)($invoice['customer_id'] ?? 0);
                $reference_id = (string)$invoice_id;
            } elseif ($source_type === 'subscription') {
                if ((int)$reference_id <= 0) throw new Exception('Weka subscription reference ID sahihi.');
                $stmt = $pdo->prepare("SELECT id, customer_id FROM subscriptions WHERE id=? LIMIT 1");
                $stmt->execute([(int)$reference_id]);
                $subscription = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$subscription) throw new Exception('Selected subscription is invalid.');
                if ($customer_id <= 0) $customer_id = (int)($subscription['customer_id'] ?? 0);
                $invoice_id = null;
            } else {
                $invoice_id = null;
                if ($notes === '') throw new Exception('Weka notes kwa collection ya other.');
            }

            ledger_reverse_entries($pdo, 'daily_collections', $id, $_SESSION['user_id'] ?? null);

            $stmt = $pdo->prepare("UPDATE daily_collections SET collection_date=?, invoice_id=?, customer_id=?, source_type=?, reference_id=?, account_id=?, business_unit=?, income_account_id=?, amount=?, received_by=?, notes=?, updated_at=NOW() WHERE id=?");
            $stmt->execute([
                $collection_date,
                $invoice_id ?: null,
                $customer_id ?: null,
                $source_type,
                $reference_id !== '' ? (int)$reference_id : null,
                $account_id,
                $business_unit,
                $income_account_id,
                $amount,
                $received_by,
                $notes !== '' ? $notes : null,
                $id
            ]);

            ledger_add_entry($pdo, [
                'account_id' => $account_id,
                'entry_type' => 'collection',
                'direction' => 'in',
                'amount' => $amount,
                'reference_no' => 'COL-' . $id,
                'source_table' => 'daily_collections',
                'source_id' => $id,
                'description' => 'Daily collection updated via ' . $source_type,
                'created_by' => $_SESSION['user_id'] ?? null,
                'entry_date' => $collection_date . ' 00:00:00'
            ]);

            try {
                $stmt = $pdo->prepare("INSERT INTO activity_logs (module_name, action_name, record_type, record_id, user_id, description, created_at) VALUES ('daily_collection','update','daily_collection',?,?,?,NOW())");
                $stmt->execute([$id, $_SESSION['user_id'] ?? null, "Daily collection updated. New amount: " . number_format($amount, 2) . ", Source: {$source_type}, Account ID: {$account_id}."]);
            } catch (Exception $e) {}

            $pdo->commit();
            $_SESSION['success'] = 'Daily collection updated successfully.';
            header('Location: daily_collection.php');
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
    <section class="content-header"><h1>Edit Daily Collection</h1></section>
    <section class="content">
        <?php if ($error): ?><div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div><?php endif; ?>
        <div class="box box-primary">
            <div class="box-header with-border"><h3 class="box-title">Collection Form</h3></div>
            <form method="post">
                <div class="box-body">
                    <div class="row">
                        <div class="col-md-3"><div class="form-group"><label>Collection Date</label><input type="date" name="collection_date" class="form-control" value="<?php echo htmlspecialchars($form['collection_date']); ?>" required></div></div>
                        <div class="col-md-3"><div class="form-group"><label>Source Type</label><select name="source_type" class="form-control" required><option value="invoice" <?php echo $form['source_type']==='invoice'?'selected':''; ?>>Invoice</option><option value="subscription" <?php echo $form['source_type']==='subscription'?'selected':''; ?>>Subscription</option><option value="other" <?php echo $form['source_type']==='other'?'selected':''; ?>>Other</option></select></div></div>
                        <div class="col-md-3"><div class="form-group"><label>Invoice</label><select name="invoice_id" class="form-control"><option value="">Select Invoice</option><?php foreach ($invoices as $inv): ?><option value="<?php echo (int)$inv['id']; ?>" <?php echo ((int)$form['invoice_id']===(int)$inv['id'])?'selected':''; ?>><?php echo htmlspecialchars(($inv['invoice_no'] ?: ('Invoice #'.$inv['id'])) . ' | Bal: ' . number_format((float)$inv['balance_amount'],2)); ?></option><?php endforeach; ?></select></div></div>
                        <div class="col-md-3"><div class="form-group"><label>Subscription/Reference ID</label><input type="number" name="reference_id" class="form-control" value="<?php echo htmlspecialchars((string)$form['reference_id']); ?>"></div></div>

                        <div class="col-md-4"><div class="form-group"><label>Customer</label><select name="customer_id" class="form-control"><option value="">Select Customer</option><?php foreach ($customers as $customer): ?><option value="<?php echo (int)$customer['id']; ?>" <?php echo ((int)$form['customer_id']===(int)$customer['id'])?'selected':''; ?>><?php echo htmlspecialchars($customer['customer_name']); ?></option><?php endforeach; ?></select></div></div>
                        <div class="col-md-4"><div class="form-group"><label>Bank Account</label><select name="account_id" class="form-control" required><option value="">Select Account</option><?php foreach ($bankAccounts as $acc): ?><option value="<?php echo (int)$acc['id']; ?>" <?php echo ((int)$form['account_id']===(int)$acc['id'])?'selected':''; ?>><?php echo htmlspecialchars(($acc['account_name'] ?? '') . ' - ' . ($acc['bank_name'] ?? '') . ' | Balance: ' . number_format((float)($acc['current_balance'] ?? 0),2)); ?></option><?php endforeach; ?></select></div></div>
                        <div class="col-md-4"><div class="form-group"><label>Business Unit</label><select name="business_unit" class="form-control" required><option value="">Select Business Unit</option><option value="Lesotech" <?php echo $form['business_unit']==='Lesotech'?'selected':''; ?>>Lesotech</option><option value="Personal" <?php echo $form['business_unit']==='Personal'?'selected':''; ?>>Personal</option></select></div></div>

                        <div class="col-md-4"><div class="form-group"><label>Income Account</label><select name="income_account_id" class="form-control" required><option value="">Select Income Account</option><?php foreach ($incomeAccounts as $acc): ?><option value="<?php echo (int)$acc['id']; ?>" <?php echo ((int)$form['income_account_id']===(int)$acc['id'])?'selected':''; ?>><?php echo htmlspecialchars($acc['account_name']); ?></option><?php endforeach; ?></select></div></div>
                        <div class="col-md-4"><div class="form-group"><label>Amount</label><input type="number" step="0.01" min="0.01" name="amount" class="form-control" value="<?php echo htmlspecialchars((string)$form['amount']); ?>" required></div></div>
                        <div class="col-md-4"><div class="form-group"><label>Received By</label><select name="received_by" class="form-control" required><option value="">Select User</option><?php foreach ($users as $u): ?><option value="<?php echo (int)$u['id']; ?>" <?php echo ((int)$form['received_by']===(int)$u['id'])?'selected':''; ?>><?php echo htmlspecialchars($u['full_name']); ?></option><?php endforeach; ?></select></div></div>

                        <div class="col-md-12"><div class="form-group"><label>Notes</label><textarea name="notes" class="form-control" rows="4"><?php echo htmlspecialchars($form['notes']); ?></textarea></div></div>
                    </div>
                </div>
                <div class="box-footer"><button type="submit" name="update_collection" class="btn btn-primary"><i class="fa fa-save"></i> Update Collection</button> <a href="daily_collection.php" class="btn btn-default">Back</a></div>
            </form>
        </div>
    </section>
</div>
<?php include "../includes/footer.php"; ?>
