<?php
require_once "../includes/auth.php";
requireRole(['accountant']);
require_once "../config/db.php";

$pageTitle = "Add Asset";
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $asset_category_id = trim($_POST['asset_category_id'] ?? '');
    $asset_code = trim($_POST['asset_code'] ?? '');
    $asset_name = trim($_POST['asset_name'] ?? '');
    $purchase_price = trim($_POST['purchase_price'] ?? '');
    $asset_account_id = trim($_POST['asset_account_id'] ?? '');
    $expense_account_id = trim($_POST['expense_account_id'] ?? '');
    $business_unit = trim($_POST['business_unit'] ?? '');
    $purchase_date = trim($_POST['purchase_date'] ?? '');
    $supplier_name = trim($_POST['supplier_name'] ?? '');
    $serial_no = trim($_POST['serial_no'] ?? '');
    $useful_life_years = trim($_POST['useful_life_years'] ?? '');
    $salvage_value = trim($_POST['salvage_value'] ?? '0');
    $status = trim($_POST['status'] ?? 'active');
    $location = trim($_POST['location'] ?? '');
    $notes = trim($_POST['notes'] ?? '');

    if ($asset_category_id === '' || $asset_code === '' || $asset_name === '' || $purchase_price === '' || $asset_account_id === '' || $business_unit === '' || $purchase_date === '') {
        $error = 'Please fill all required fields.';
    } else {
        $stmt = $pdo->prepare("INSERT INTO assets (asset_category_id, asset_code, asset_name, purchase_price, asset_account_id, expense_account_id, business_unit, purchase_date, supplier_name, serial_no, useful_life_years, salvage_value, status, location, notes, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$asset_category_id, $asset_code, $asset_name, $purchase_price, $asset_account_id, $expense_account_id ?: null, $business_unit, $purchase_date, $supplier_name ?: null, $serial_no ?: null, $useful_life_years ?: null, $salvage_value, $status, $location ?: null, $notes ?: null, $_SESSION['user_id']]);
        flash('success', 'Asset added successfully.');
        header("Location: assets.php");
        exit;
    }
}

$categories = $pdo->query("SELECT id, category_name FROM asset_categories ORDER BY category_name")->fetchAll(PDO::FETCH_ASSOC);
$coa = $pdo->query("SELECT id, account_code, account_name FROM chart_of_accounts WHERE status='active' ORDER BY account_code")->fetchAll(PDO::FETCH_ASSOC);

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper">
  <section class="content-header"><h1>Add Asset</h1></section>
  <section class="content">
    <?php if ($error): ?><div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div><?php endif; ?>
    <div class="box box-primary">
      <form method="post">
        <div class="box-body">
          <div class="row">
            <div class="col-md-4"><div class="form-group"><label>Asset Category</label><select name="asset_category_id" class="form-control" required><option value="">Select</option><?php foreach ($categories as $row): ?><option value="<?php echo $row['id']; ?>"><?php echo htmlspecialchars($row['category_name']); ?></option><?php endforeach; ?></select></div></div>
            <div class="col-md-4"><div class="form-group"><label>Asset Code</label><input type="text" name="asset_code" class="form-control" required></div></div>
            <div class="col-md-4"><div class="form-group"><label>Asset Name</label><input type="text" name="asset_name" class="form-control" required></div></div>
            <div class="col-md-4"><div class="form-group"><label>Purchase Price</label><input type="number" step="0.01" name="purchase_price" class="form-control" required></div></div>
            <div class="col-md-4"><div class="form-group"><label>Asset Account</label><select name="asset_account_id" class="form-control" required><option value="">Select</option><?php foreach ($coa as $row): ?><option value="<?php echo $row['id']; ?>"><?php echo htmlspecialchars($row['account_code'] . ' - ' . $row['account_name']); ?></option><?php endforeach; ?></select></div></div>
            <div class="col-md-4"><div class="form-group"><label>Expense Account</label><select name="expense_account_id" class="form-control"><option value="">Select</option><?php foreach ($coa as $row): ?><option value="<?php echo $row['id']; ?>"><?php echo htmlspecialchars($row['account_code'] . ' - ' . $row['account_name']); ?></option><?php endforeach; ?></select></div></div>
            <div class="col-md-4"><div class="form-group"><label>Business Unit</label><select name="business_unit" class="form-control" required><option value="">Select</option><option value="Lesotech">Lesotech</option><option value="Personal">Personal</option></select></div></div>
            <div class="col-md-4"><div class="form-group"><label>Purchase Date</label><input type="date" name="purchase_date" class="form-control" required></div></div>
            <div class="col-md-4"><div class="form-group"><label>Status</label><select name="status" class="form-control"><option value="active">Active</option><option value="damaged">Damaged</option><option value="disposed">Disposed</option></select></div></div>
            <div class="col-md-4"><div class="form-group"><label>Supplier Name</label><input type="text" name="supplier_name" class="form-control"></div></div>
            <div class="col-md-4"><div class="form-group"><label>Serial No</label><input type="text" name="serial_no" class="form-control"></div></div>
            <div class="col-md-4"><div class="form-group"><label>Useful Life (Years)</label><input type="number" name="useful_life_years" class="form-control"></div></div>
            <div class="col-md-4"><div class="form-group"><label>Salvage Value</label><input type="number" step="0.01" name="salvage_value" class="form-control" value="0"></div></div>
            <div class="col-md-6"><div class="form-group"><label>Location</label><input type="text" name="location" class="form-control"></div></div>
            <div class="col-md-12"><div class="form-group"><label>Notes</label><textarea name="notes" class="form-control" rows="3"></textarea></div></div>
          </div>
        </div>
        <div class="box-footer"><button type="submit" class="btn btn-primary">Save</button> <a href="assets.php" class="btn btn-default">Back</a></div>
      </form>
    </div>
  </section>
</div>
<?php include "../includes/footer.php"; ?>
