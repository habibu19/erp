<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";

$pageTitle = "Edit Bank Account";
$id = isset($_GET['id']) ? (int)$_GET['id'] : (isset($_POST['id']) ? (int)$_POST['id'] : 0);
if ($id <= 0) {
    flash('error', 'Invalid account selected.');
    header('Location: accounts.php');
    exit;
}

$stmt = $pdo->prepare("SELECT * FROM bank_accounts WHERE id = ? LIMIT 1");
$stmt->execute([$id]);
$row = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$row) {
    flash('error', 'Account record not found.');
    header('Location: accounts.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $account_name = trim($_POST['account_name'] ?? '');
    $bank_name = trim($_POST['bank_name'] ?? '');
    $account_number = trim($_POST['account_number'] ?? '');
    $branch_name = trim($_POST['branch_name'] ?? '');
    $business_unit = trim($_POST['business_unit'] ?? '');
    $opening_balance = (float)($_POST['opening_balance'] ?? 0);
    $current_balance = (float)($_POST['current_balance'] ?? 0);
    $status = trim($_POST['status'] ?? 'active');

    if ($account_name === '' || $bank_name === '') {
        flash('error', 'Account name and bank name are required.');
        header('Location: account_edit.php?id=' . $id);
        exit;
    }

    $upd = $pdo->prepare("UPDATE bank_accounts SET account_name=?, bank_name=?, account_number=?, branch_name=?, business_unit=?, opening_balance=?, current_balance=?, status=? WHERE id=?");
    $upd->execute([$account_name, $bank_name, $account_number, $branch_name, $business_unit, $opening_balance, $current_balance, $status, $id]);

    flash('success', 'Account updated successfully.');
    header('Location: accounts.php');
    exit;
}

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper">
  <section class="content-header"><h1>Edit Bank Account</h1></section>
  <section class="content">
    <div class="box box-primary">
      <form method="post" action="account_edit.php?id=<?php echo (int)$id; ?>">
        <input type="hidden" name="id" value="<?php echo (int)$id; ?>">
        <div class="box-body">
          <div class="row">
            <div class="col-md-6"><div class="form-group"><label>Account Name</label><input type="text" name="account_name" class="form-control" value="<?php echo htmlspecialchars($row['account_name'] ?? ''); ?>" required></div></div>
            <div class="col-md-6"><div class="form-group"><label>Bank Name</label><input type="text" name="bank_name" class="form-control" value="<?php echo htmlspecialchars($row['bank_name'] ?? ''); ?>" required></div></div>
            <div class="col-md-4"><div class="form-group"><label>Account Number</label><input type="text" name="account_number" class="form-control" value="<?php echo htmlspecialchars($row['account_number'] ?? ''); ?>"></div></div>
            <div class="col-md-4"><div class="form-group"><label>Branch</label><input type="text" name="branch_name" class="form-control" value="<?php echo htmlspecialchars($row['branch_name'] ?? ''); ?>"></div></div>
            <div class="col-md-4"><div class="form-group"><label>Business Unit</label><input type="text" name="business_unit" class="form-control" value="<?php echo htmlspecialchars($row['business_unit'] ?? ''); ?>"></div></div>
            <div class="col-md-4"><div class="form-group"><label>Opening Balance</label><input type="number" step="0.01" name="opening_balance" class="form-control" value="<?php echo htmlspecialchars((string)($row['opening_balance'] ?? 0)); ?>"></div></div>
            <div class="col-md-4"><div class="form-group"><label>Current Balance</label><input type="number" step="0.01" name="current_balance" class="form-control" value="<?php echo htmlspecialchars((string)($row['current_balance'] ?? 0)); ?>"></div></div>
            <div class="col-md-4"><div class="form-group"><label>Status</label><select name="status" class="form-control"><option value="active" <?php echo (($row['status'] ?? '') === 'active') ? 'selected' : ''; ?>>Active</option><option value="inactive" <?php echo (($row['status'] ?? '') === 'inactive') ? 'selected' : ''; ?>>Inactive</option></select></div></div>
          </div>
        </div>
        <div class="box-footer">
          <a href="accounts.php" class="btn btn-default">Back</a>
          <button type="submit" class="btn btn-primary"><i class="fa fa-save"></i> Update Account</button>
        </div>
      </form>
    </div>
  </section>
</div>
<?php include "../includes/footer.php"; ?>
