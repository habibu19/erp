<?php
require_once "../includes/auth.php";
requireRole(['admin','manager','accountant']);
require_once "../config/db.php";

$pageTitle = "Cash Transfer";
$error=''; $success='';
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['save_transfer'])) {
    $transfer_date=trim($_POST['transfer_date'] ?? date('Y-m-d'));
    $from_account_id=(int)($_POST['from_account_id'] ?? 0);
    $to_account_id=(int)($_POST['to_account_id'] ?? 0);
    $amount=(float)($_POST['amount'] ?? 0);
    $business_unit=trim($_POST['business_unit'] ?? '');
    $reference_no=trim($_POST['reference_no'] ?? '');
    $notes=trim($_POST['notes'] ?? '');
    if ($from_account_id<=0 || $to_account_id<=0 || $amount<=0 || $business_unit==='') {
        $error='Please fill all required fields.';
    } elseif ($from_account_id===$to_account_id) {
        $error='Source and destination accounts cannot be the same.';
    } else {
        try {
            $pdo->beginTransaction();
            $stmt=$pdo->prepare("SELECT * FROM bank_accounts WHERE id=? AND status='active' LIMIT 1");
            $stmt->execute([$from_account_id]); $from=$stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->execute([$to_account_id]); $to=$stmt->fetch(PDO::FETCH_ASSOC);
            if (!$from || !$to) throw new Exception('Selected account is invalid.');
            if ((float)$from['current_balance'] < $amount) throw new Exception('Insufficient balance in source account.');

            $insert = $pdo->prepare("INSERT INTO cash_transfers (from_account, to_account, business_unit, reference_no, transfer_account_id, amount, transfer_date, from_account_id, to_account_id, done_by, approved_by, approval_status, approved_at, notes, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'approved', NOW(), ?, ?, NOW(), NOW())");
            $insert->execute([$from_account_id,$to_account_id,$business_unit,$reference_no?:null,$to_account_id,$amount,$transfer_date,$from_account_id,$to_account_id,$_SESSION['user_id'],$_SESSION['user_id'],$notes?:null,$_SESSION['user_id']]);
            $transferId=(int)$pdo->lastInsertId();
            $pdo->prepare("UPDATE bank_accounts SET current_balance = COALESCE(current_balance,0) - ? WHERE id=?")->execute([$amount,$from_account_id]);
            $pdo->prepare("UPDATE bank_accounts SET current_balance = COALESCE(current_balance,0) + ? WHERE id=?")->execute([$amount,$to_account_id]);
            try {
                $bt=$pdo->prepare("INSERT INTO bank_transactions (account_id, transaction_date, transaction_type, amount, reference_no, source, notes, created_by, created_at) VALUES (?, NOW(), ?, ?, ?, 'cash_transfer', ?, ?, NOW())");
                $ref=$reference_no ?: ('CTR-' . $transferId);
                $bt->execute([$from_account_id,'debit',$amount,$ref,'Cash transfer to account #' . $to_account_id,$_SESSION['user_id']]);
                $bt->execute([$to_account_id,'credit',$amount,$ref,'Cash transfer from account #' . $from_account_id,$_SESSION['user_id']]);
            } catch (Throwable $e) {}
            try {
                $jr=$pdo->prepare("INSERT INTO journal_entries (entry_date, reference_type, reference_id, business_unit, narration, posted_by) VALUES (?, 'cash_transfer', ?, ?, ?, ?)");
                $jr->execute([$transfer_date,$transferId,$business_unit,'Cash transfer from '.$from['account_name'].' to '.$to['account_name'].' amount '.number_format($amount,2),$_SESSION['user_id']]);
            } catch (Throwable $e) {}
            $pdo->commit();
            flash('success','Cash transfer completed successfully.');
            header('Location: cash_transfers.php'); exit;
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); $error=$e->getMessage(); }
    }
}
$accounts=$pdo->query("SELECT id, account_name, account_number, bank_name, current_balance, business_unit FROM bank_accounts WHERE status='active' ORDER BY account_name ASC")->fetchAll(PDO::FETCH_ASSOC);
include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper"><section class="content-header"><h1>Cash Transfer</h1></section><section class="content">
<?php if ($error): ?><div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div><?php endif; ?>
<?php if ($success): ?><div class="alert alert-success"><?php echo htmlspecialchars($success); ?></div><?php endif; ?>
<div class="box box-primary"><div class="box-header with-border"><h3 class="box-title">Transfer Form</h3></div>
<form method="post"><div class="box-body"><div class="row">
<div class="col-md-3"><div class="form-group"><label>Transfer Date</label><input type="date" name="transfer_date" class="form-control" value="<?php echo date('Y-m-d'); ?>" required></div></div>
<div class="col-md-3"><div class="form-group"><label>From Account</label><select name="from_account_id" class="form-control" required><option value="">Select</option><?php foreach ($accounts as $acc): ?><option value="<?php echo (int)$acc['id']; ?>"><?php echo htmlspecialchars($acc['account_name'].' - '.$acc['bank_name'].' | Bal: '.number_format((float)$acc['current_balance'],2)); ?></option><?php endforeach; ?></select></div></div>
<div class="col-md-3"><div class="form-group"><label>To Account</label><select name="to_account_id" class="form-control" required><option value="">Select</option><?php foreach ($accounts as $acc): ?><option value="<?php echo (int)$acc['id']; ?>"><?php echo htmlspecialchars($acc['account_name'].' - '.$acc['bank_name']); ?></option><?php endforeach; ?></select></div></div>
<div class="col-md-3"><div class="form-group"><label>Amount</label><input type="number" step="0.01" name="amount" class="form-control" required></div></div>
<div class="col-md-4"><div class="form-group"><label>Business Unit</label><select name="business_unit" class="form-control" required><option value="">Select</option><option value="Lesotech">Lesotech</option><option value="Personal">Personal</option></select></div></div>
<div class="col-md-4"><div class="form-group"><label>Reference No</label><input type="text" name="reference_no" class="form-control"></div></div>
<div class="col-md-12"><div class="form-group"><label>Notes</label><textarea name="notes" class="form-control" rows="3"></textarea></div></div>
</div></div><div class="box-footer"><button type="submit" name="save_transfer" class="btn btn-primary"><i class="fa fa-exchange"></i> Save Transfer</button> <a href="cash_transfers.php" class="btn btn-default">Back</a></div></form></div></section></div>
<?php include "../includes/footer.php"; ?>