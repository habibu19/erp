<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant', 'manager']);
require_once "../config/db.php";
require_once "../includes/bank_ledger.php";

$pageTitle = "Add Loan";
$error = '';
$form = [
    'borrower_name' => $_POST['borrower_name'] ?? '',
    'borrower_phone' => $_POST['borrower_phone'] ?? '',
    'borrower_type' => $_POST['borrower_type'] ?? 'external',
    'account_id' => $_POST['account_id'] ?? '',
    'business_unit' => $_POST['business_unit'] ?? '',
    'loan_account_id' => $_POST['loan_account_id'] ?? '',
    'amount' => $_POST['amount'] ?? '',
    'issue_date' => $_POST['issue_date'] ?? date('Y-m-d'),
    'due_date' => $_POST['due_date'] ?? '',
    'interest_rate' => $_POST['interest_rate'] ?? '0',
    'status' => $_POST['status'] ?? 'pending',
    'notes' => $_POST['notes'] ?? '',
    'approval_status' => $_POST['approval_status'] ?? 'pending'
];

$accounts = [];
$loanAccounts = [];
try {
    $accounts = $pdo->query("SELECT id, account_name, bank_name, account_number, current_balance FROM bank_accounts WHERE status='active' ORDER BY account_name ASC")->fetchAll(PDO::FETCH_ASSOC);
    $loanAccounts = $pdo->query("SELECT id, account_name FROM chart_of_accounts WHERE statement_section='asset' OR statement_section='liability' ORDER BY account_name ASC")->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_loan'])) {
    $borrower_name = trim($_POST['borrower_name'] ?? '');
    $borrower_phone = trim($_POST['borrower_phone'] ?? '');
    $borrower_type = trim($_POST['borrower_type'] ?? 'external');
    $account_id = (int)($_POST['account_id'] ?? 0);
    $business_unit = trim($_POST['business_unit'] ?? '');
    $loan_account_id = (int)($_POST['loan_account_id'] ?? 0);
    $amount = (float)($_POST['amount'] ?? 0);
    $issue_date = trim($_POST['issue_date'] ?? date('Y-m-d'));
    $due_date = trim($_POST['due_date'] ?? '');
    $interest_rate = (float)($_POST['interest_rate'] ?? 0);
    $status = trim($_POST['status'] ?? 'pending');
    $notes = trim($_POST['notes'] ?? '');
    $approval_status = trim($_POST['approval_status'] ?? 'pending');
    $form = $_POST;

    if ($borrower_name === '' || $account_id <= 0 || $business_unit === '' || $loan_account_id <= 0 || $amount <= 0 || $issue_date === '') {
        $error = 'All required fields must be filled correctly.';
    } elseif (!in_array($approval_status, ['pending','approved','rejected'], true)) {
        $error = 'Invalid approval status.';
    } else {
        try {
            $pdo->beginTransaction();
            $approvedBy = null; $approvedAt = null;
            if ($approval_status === 'approved') {
                $availableBalance = ledger_get_account_balance($pdo, $account_id);
                if ($availableBalance < $amount) throw new Exception('Insufficient account balance. Available balance is '.number_format($availableBalance,2));
                $approvedBy = $_SESSION['user_id'] ?? null;
                $approvedAt = date('Y-m-d H:i:s');
                if ($status === 'pending' || $status === '') $status = 'active';
            }
            $stmt = $pdo->prepare("INSERT INTO loans (borrower_name, borrower_phone, borrower_type, account_id, business_unit, loan_account_id, amount, issue_date, due_date, interest_rate, status, issued_by, notes, approval_status, approved_by, approved_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())");
            $stmt->execute([$borrower_name, $borrower_phone !== '' ? $borrower_phone : null, $borrower_type, $account_id, $business_unit, $loan_account_id, $amount, $issue_date, $due_date !== '' ? $due_date : null, $interest_rate, $status, $_SESSION['user_id'] ?? null, $notes !== '' ? $notes : null, $approval_status, $approvedBy, $approvedAt]);
            $loanId = (int)$pdo->lastInsertId();
            if ($approval_status === 'approved') {
                ledger_add_entry($pdo, [
                    'account_id' => $account_id,
                    'entry_type' => 'adjustment',
                    'direction' => 'out',
                    'amount' => $amount,
                    'reference_no' => 'LN-' . $loanId,
                    'source_table' => 'loans',
                    'source_id' => $loanId,
                    'description' => "Loan disbursement: {$borrower_name}",
                    'created_by' => $_SESSION['user_id'] ?? null
                ]);
            }
            try {
                $stmt = $pdo->prepare("INSERT INTO activity_logs (module_name, action_name, record_type, record_id, user_id, description, created_at) VALUES ('loan', 'create', 'loan', ?, ?, ?, NOW())");
                $stmt->execute([$loanId, $_SESSION['user_id'] ?? null, "Loan '{$borrower_name}' created with status {$approval_status}. Amount: ".number_format($amount,2)]);
            } catch (Exception $e) {}
            $pdo->commit();
            $_SESSION['success'] = 'Loan saved successfully.';
            header('Location: loans.php');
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
<div class="content-wrapper"><section class="content-header"><h1>Add Loan</h1></section><section class="content"><?php if ($error): ?><div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div><?php endif; ?><div class="box box-primary"><div class="box-header with-border"><h3 class="box-title">Loan Form</h3></div><form method="post"><div class="box-body"><div class="row">
<div class="col-md-4"><div class="form-group"><label>Borrower Name</label><input type="text" name="borrower_name" class="form-control" value="<?php echo htmlspecialchars($form['borrower_name']); ?>" required></div></div>
<div class="col-md-4"><div class="form-group"><label>Borrower Phone</label><input type="text" name="borrower_phone" class="form-control" value="<?php echo htmlspecialchars($form['borrower_phone']); ?>"></div></div>
<div class="col-md-4"><div class="form-group"><label>Borrower Type</label><select name="borrower_type" class="form-control"><option value="staff" <?php echo ($form['borrower_type']==='staff')?'selected':''; ?>>Staff</option><option value="external" <?php echo ($form['borrower_type']==='external')?'selected':''; ?>>External</option><option value="partner" <?php echo ($form['borrower_type']==='partner')?'selected':''; ?>>Partner</option></select></div></div>
<div class="col-md-4"><div class="form-group"><label>Disbursement Account</label><select name="account_id" class="form-control" required><option value="">Select Account</option><?php foreach($accounts as $acc): ?><option value="<?php echo (int)$acc['id']; ?>" <?php echo ((int)$form['account_id']===(int)$acc['id'])?'selected':''; ?>><?php echo htmlspecialchars($acc['account_name'].' - '.$acc['bank_name'].' - '.$acc['account_number'].' | Balance: '.number_format((float)$acc['current_balance'],2)); ?></option><?php endforeach; ?></select></div></div>
<div class="col-md-4"><div class="form-group"><label>Business Unit</label><select name="business_unit" class="form-control" required><option value="">Select</option><option value="Lesotech" <?php echo ($form['business_unit']==='Lesotech')?'selected':''; ?>>Lesotech</option><option value="Personal" <?php echo ($form['business_unit']==='Personal')?'selected':''; ?>>Personal</option></select></div></div>
<div class="col-md-4"><div class="form-group"><label>Loan Account</label><select name="loan_account_id" class="form-control" required><option value="">Select Loan Account</option><?php foreach($loanAccounts as $row): ?><option value="<?php echo (int)$row['id']; ?>" <?php echo ((int)$form['loan_account_id']===(int)$row['id'])?'selected':''; ?>><?php echo htmlspecialchars($row['account_name']); ?></option><?php endforeach; ?></select></div></div>
<div class="col-md-4"><div class="form-group"><label>Amount</label><input type="number" step="0.01" min="0.01" name="amount" class="form-control" value="<?php echo htmlspecialchars((string)$form['amount']); ?>" required></div></div>
<div class="col-md-4"><div class="form-group"><label>Issue Date</label><input type="date" name="issue_date" class="form-control" value="<?php echo htmlspecialchars($form['issue_date']); ?>" required></div></div>
<div class="col-md-4"><div class="form-group"><label>Due Date</label><input type="date" name="due_date" class="form-control" value="<?php echo htmlspecialchars($form['due_date']); ?>"></div></div>
<div class="col-md-4"><div class="form-group"><label>Interest Rate</label><input type="number" step="0.01" min="0" name="interest_rate" class="form-control" value="<?php echo htmlspecialchars((string)$form['interest_rate']); ?>"></div></div>
<div class="col-md-4"><div class="form-group"><label>Loan Status</label><select name="status" class="form-control"><option value="pending" <?php echo ($form['status']==='pending')?'selected':''; ?>>Pending</option><option value="active" <?php echo ($form['status']==='active')?'selected':''; ?>>Active</option><option value="paid" <?php echo ($form['status']==='paid')?'selected':''; ?>>Paid</option><option value="defaulted" <?php echo ($form['status']==='defaulted')?'selected':''; ?>>Defaulted</option><option value="cancelled" <?php echo ($form['status']==='cancelled')?'selected':''; ?>>Cancelled</option></select></div></div>
<div class="col-md-4"><div class="form-group"><label>Approval Status</label><select name="approval_status" class="form-control" required><option value="pending" <?php echo ($form['approval_status']==='pending')?'selected':''; ?>>Pending</option><option value="approved" <?php echo ($form['approval_status']==='approved')?'selected':''; ?>>Approved</option><option value="rejected" <?php echo ($form['approval_status']==='rejected')?'selected':''; ?>>Rejected</option></select></div></div>
<div class="col-md-12"><div class="form-group"><label>Notes</label><textarea name="notes" class="form-control" rows="4"><?php echo htmlspecialchars($form['notes']); ?></textarea></div></div>
</div></div><div class="box-footer"><button type="submit" name="save_loan" class="btn btn-primary"><i class="fa fa-save"></i> Save Loan</button><a href="loans.php" class="btn btn-default">Back</a></div></form></div></section></div>
<?php include "../includes/footer.php"; ?>
