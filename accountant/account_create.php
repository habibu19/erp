<?php
require_once "../includes/auth.php";
requireRole(['accountant']);
require_once "../config/db.php";

$pageTitle = "Add Bank Account";
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $account_name = trim($_POST['account_name'] ?? '');
    $bank_name = trim($_POST['bank_name'] ?? '');
    $account_number = trim($_POST['account_number'] ?? '');
    $branch_name = trim($_POST['branch_name'] ?? '');
    $current_balance = trim($_POST['current_balance'] ?? '0');
    $business_unit = trim($_POST['business_unit'] ?? '');
    $coa_account_id = trim($_POST['coa_account_id'] ?? '');
    $opening_balance = trim($_POST['opening_balance'] ?? '0');
    $opening_balance_date = trim($_POST['opening_balance_date'] ?? '');
    $status = trim($_POST['status'] ?? 'active');

    if ($account_name === '' || $bank_name === '' || $coa_account_id === '') {
        $error = 'Account name, bank name and chart account are required.';
    } else {
        $stmt = $pdo->prepare("INSERT INTO bank_accounts (account_name, bank_name, account_number, branch_name, current_balance, business_unit, coa_account_id, opening_balance, opening_balance_date, status, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$account_name, $bank_name, $account_number ?: null, $branch_name ?: null, $current_balance, $business_unit ?: null, $coa_account_id, $opening_balance, $opening_balance_date ?: null, $status, $_SESSION['user_id']]);
        flash('success', 'Bank account added successfully.');
        header("Location: accounts.php");
        exit;
    }
}

$coa = $pdo->query("SELECT id, account_code, account_name FROM chart_of_accounts WHERE status='active' ORDER BY account_code ASC")->fetchAll(PDO::FETCH_ASSOC);

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper">
  <section class="content-header"><h1>Add Bank Account</h1></section>
  <section class="content">
    <?php if ($error): ?><div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div><?php endif; ?>
    <div class="box box-primary">
      <form method="post">
        <div class="box-body">
          <div class="row">
            <div class="col-md-6"><div class="form-group"><label>Account Name</label><input type="text" name="account_name" class="form-control" required></div></div>
            <div class="col-md-6"><div class="form-group"><label>Bank Name</label><input type="text" name="bank_name" class="form-control" required></div></div>
            <div class="col-md-6"><div class="form-group"><label>Account Number</label><input type="text" name="account_number" class="form-control"></div></div>
            <div class="col-md-6"><div class="form-group"><label>Branch Name</label><input type="text" name="branch_name" class="form-control"></div></div>
            <div class="col-md-4"><div class="form-group"><label>Current Balance</label><input type="number" step="0.01" name="current_balance" class="form-control" value="0"></div></div>
            <div class="col-md-4"><div class="form-group"><label>Opening Balance</label><input type="number" step="0.01" name="opening_balance" class="form-control" value="0"></div></div>
            <div class="col-md-4"><div class="form-group"><label>Opening Balance Date</label><input type="date" name="opening_balance_date" class="form-control"></div></div>
            <div class="col-md-6"><div class="form-group"><label>Business Unit</label><select name="business_unit" class="form-control"><option value="">Select</option><option value="Lesotech">Lesotech</option><option value="Personal">Personal</option></select></div></div>
            <div class="col-md-6"><div class="form-group"><label>Chart Account</label><select name="coa_account_id" class="form-control" required><option value="">Select</option><?php foreach ($coa as $row): ?><option value="<?php echo $row['id']; ?>"><?php echo htmlspecialchars($row['account_code'] . ' - ' . $row['account_name']); ?></option><?php endforeach; ?></select></div></div>
            <div class="col-md-6"><div class="form-group"><label>Status</label><select name="status" class="form-control"><option value="active">Active</option><option value="inactive">Inactive</option></select></div></div>
          </div>
        </div>
        <div class="box-footer">
          <button type="submit" class="btn btn-primary">Save</button>
          <a href="accounts.php" class="btn btn-default">Back</a>
        </div>
      </form>
    </div>
  </section>
</div>
<?php include "../includes/footer.php"; ?>
