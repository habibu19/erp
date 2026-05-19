<?php
require_once "../includes/auth.php";
requireRole(['accountant']);
require_once "../config/db.php";
$pageTitle = "Add Loan / Debt";
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $borrower_name = trim($_POST['borrower_name'] ?? '');
    $borrower_phone = trim($_POST['borrower_phone'] ?? '');
    $borrower_type = trim($_POST['borrower_type'] ?? 'external');
    $account_id = (int)($_POST['account_id'] ?? 0);
    $business_unit = trim($_POST['business_unit'] ?? '');
    $loan_account_id = (int)($_POST['loan_account_id'] ?? 0);
    $amount = (float)($_POST['amount'] ?? 0);
    $issue_date = trim($_POST['issue_date'] ?? '');
    $due_date = trim($_POST['due_date'] ?? '');
    $interest_rate = (float)($_POST['interest_rate'] ?? 0);
    $notes = trim($_POST['notes'] ?? '');
    if ($borrower_name === '' || $account_id <= 0 || $business_unit === '' || $loan_account_id <= 0 || $amount <= 0 || $issue_date === '') {
        $error = 'Please fill all required fields correctly.';
    } else {
        $stmt = $pdo->prepare("INSERT INTO loans (borrower_name, borrower_phone, borrower_type, account_id, business_unit, loan_account_id, amount, issue_date, due_date, interest_rate, status, issued_by, notes, approval_status, paid_amount) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active', ?, ?, 'pending', 0)");
        $stmt->execute([$borrower_name, $borrower_phone ?: null, $borrower_type, $account_id, $business_unit, $loan_account_id, $amount, $issue_date, $due_date ?: null, $interest_rate, $_SESSION['user_id'], $notes ?: null]);
        flash('success', 'Loan request saved successfully and is waiting for admin approval.');
        header("Location: loans.php"); exit;
    }
}
$accounts = $pdo->query("SELECT id, account_name, bank_name FROM bank_accounts WHERE status='active' ORDER BY account_name")->fetchAll(PDO::FETCH_ASSOC);
$coa = $pdo->query("SELECT id, account_code, account_name FROM chart_of_accounts WHERE status='active' ORDER BY account_code")->fetchAll(PDO::FETCH_ASSOC);
include "../includes/header.php"; include "../includes/sidebar.php"; ?>
<div class="content-wrapper"><section class="content-header"><h1>Add Loan / Debt</h1></section><section class="content"><?php if ($error): ?><div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div><?php endif; ?><div class="box box-primary"><form method="post"><div class="box-body"><div class="row"><div class="col-md-6"><div class="form-group"><label>Borrower Name *</label><input type="text" name="borrower_name" class="form-control" required></div></div><div class="col-md-6"><div class="form-group"><label>Borrower Phone</label><input type="text" name="borrower_phone" class="form-control"></div></div><div class="col-md-4"><div class="form-group"><label>Borrower Type *</label><select name="borrower_type" class="form-control" required><option value="external">External</option><option value="staff">Staff</option><option value="partner">Partner</option></select></div></div><div class="col-md-4"><div class="form-group"><label>Source Account *</label><select name="account_id" class="form-control" required><option value="">Select</option><?php foreach ($accounts as $row): ?><option value="<?php echo (int)$row['id']; ?>"><?php echo htmlspecialchars($row['account_name'].' - '.$row['bank_name']); ?></option><?php endforeach; ?></select></div></div><div class="col-md-4"><div class="form-group"><label>Business Unit *</label><select name="business_unit" class="form-control" required><option value="">Select</option><option value="Lesotech">Lesotech</option><option value="Personal">Personal</option></select></div></div><div class="col-md-6"><div class="form-group"><label>Loan Account (COA) *</label><select name="loan_account_id" class="form-control" required><option value="">Select</option><?php foreach ($coa as $row): ?><option value="<?php echo (int)$row['id']; ?>"><?php echo htmlspecialchars($row['account_code'].' - '.$row['account_name']); ?></option><?php endforeach; ?></select></div></div><div class="col-md-3"><div class="form-group"><label>Amount *</label><input type="number" step="0.01" min="0.01" name="amount" class="form-control" required></div></div><div class="col-md-3"><div class="form-group"><label>Interest Rate (%)</label><input type="number" step="0.01" min="0" name="interest_rate" class="form-control" value="0"></div></div><div class="col-md-3"><div class="form-group"><label>Issue Date *</label><input type="date" name="issue_date" class="form-control" value="<?php echo date('Y-m-d'); ?>" required></div></div><div class="col-md-3"><div class="form-group"><label>Due Date</label><input type="date" name="due_date" class="form-control"></div></div><div class="col-md-12"><div class="form-group"><label>Notes</label><textarea name="notes" class="form-control" rows="3"></textarea></div></div></div></div><div class="box-footer"><button type="submit" class="btn btn-primary">Save Loan Request</button><a href="loans.php" class="btn btn-default">Back</a></div></form></div></section></div><?php include "../includes/footer.php"; ?>
