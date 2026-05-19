<?php
require_once "../includes/auth.php";
requireRole(['accountant']);
require_once "../config/db.php";

$pageTitle = "Add Subscription";
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $customer_id = trim($_POST['customer_id'] ?? '');
    $device_id = trim($_POST['device_id'] ?? '');
    $plan_id = trim($_POST['plan_id'] ?? '');
    $invoice_id = trim($_POST['invoice_id'] ?? '');
    $start_date = trim($_POST['start_date'] ?? '');
    $end_date = trim($_POST['end_date'] ?? '');
    $amount = trim($_POST['amount'] ?? '');
    $business_unit = trim($_POST['business_unit'] ?? '');
    $income_account_id = trim($_POST['income_account_id'] ?? '');
    $status = trim($_POST['status'] ?? 'active');
    $notes = trim($_POST['notes'] ?? '');

    if ($customer_id === '' || $device_id === '' || $start_date === '' || $end_date === '' || $amount === '' || $business_unit === '' || $income_account_id === '') {
        $error = 'Please fill all required fields.';
    } else {
        $stmt = $pdo->prepare("INSERT INTO subscriptions (customer_id, device_id, plan_id, invoice_id, start_date, end_date, amount, business_unit, income_account_id, status, created_by, notes) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$customer_id, $device_id, $plan_id ?: null, $invoice_id ?: null, $start_date, $end_date, $amount, $business_unit, $income_account_id, $status, $_SESSION['user_id'], $notes ?: null]);
        flash('success', 'Subscription added successfully.');
        header("Location: subscriptions.php");
        exit;
    }
}

$customers = $pdo->query("SELECT id, customer_name FROM customers ORDER BY customer_name")->fetchAll(PDO::FETCH_ASSOC);
$devices = $pdo->query("SELECT id, device_name, imei_no FROM devices ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
$plans = $pdo->query("SELECT id, plan_name FROM subscription_plans WHERE status='active' ORDER BY plan_name")->fetchAll(PDO::FETCH_ASSOC);
$incomeAccounts = $pdo->query("SELECT id, account_code, account_name FROM chart_of_accounts WHERE statement_section='income' AND status='active' ORDER BY account_code")->fetchAll(PDO::FETCH_ASSOC);
$invoices = $pdo->query("SELECT id, invoice_no FROM invoices ORDER BY id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper">
  <section class="content-header"><h1>Add Subscription</h1></section>
  <section class="content">
    <?php if ($error): ?><div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div><?php endif; ?>
    <div class="box box-primary">
      <form method="post">
        <div class="box-body">
          <div class="row">
            <div class="col-md-6"><div class="form-group"><label>Customer</label><select name="customer_id" class="form-control" required><option value="">Select</option><?php foreach ($customers as $row): ?><option value="<?php echo $row['id']; ?>"><?php echo htmlspecialchars($row['customer_name']); ?></option><?php endforeach; ?></select></div></div>
            <div class="col-md-6"><div class="form-group"><label>Device</label><select name="device_id" class="form-control" required><option value="">Select</option><?php foreach ($devices as $row): ?><option value="<?php echo $row['id']; ?>"><?php echo htmlspecialchars($row['device_name'] . ' - ' . ($row['imei_no'] ?: 'No IMEI')); ?></option><?php endforeach; ?></select></div></div>
            <div class="col-md-4"><div class="form-group"><label>Plan</label><select name="plan_id" class="form-control"><option value="">Select</option><?php foreach ($plans as $row): ?><option value="<?php echo $row['id']; ?>"><?php echo htmlspecialchars($row['plan_name']); ?></option><?php endforeach; ?></select></div></div>
            <div class="col-md-4"><div class="form-group"><label>Invoice</label><select name="invoice_id" class="form-control"><option value="">Select</option><?php foreach ($invoices as $row): ?><option value="<?php echo $row['id']; ?>"><?php echo htmlspecialchars($row['invoice_no']); ?></option><?php endforeach; ?></select></div></div>
            <div class="col-md-4"><div class="form-group"><label>Status</label><select name="status" class="form-control"><option value="active">Active</option><option value="expired">Expired</option><option value="renewed">Renewed</option><option value="cancelled">Cancelled</option></select></div></div>
            <div class="col-md-4"><div class="form-group"><label>Start Date</label><input type="date" name="start_date" class="form-control" required></div></div>
            <div class="col-md-4"><div class="form-group"><label>End Date</label><input type="date" name="end_date" class="form-control" required></div></div>
            <div class="col-md-4"><div class="form-group"><label>Amount</label><input type="number" step="0.01" name="amount" class="form-control" required></div></div>
            <div class="col-md-6"><div class="form-group"><label>Business Unit</label><select name="business_unit" class="form-control" required><option value="">Select</option><option value="Lesotech">Lesotech</option><option value="Personal">Personal</option></select></div></div>
            <div class="col-md-6"><div class="form-group"><label>Income Account Category</label><select name="income_account_id" class="form-control" required><option value="">Select</option><?php foreach ($incomeAccounts as $row): ?><option value="<?php echo $row['id']; ?>"><?php echo htmlspecialchars($row['account_code'] . ' - ' . $row['account_name']); ?></option><?php endforeach; ?></select></div></div>
            <div class="col-md-12"><div class="form-group"><label>Notes</label><textarea name="notes" class="form-control" rows="3"></textarea></div></div>
          </div>
        </div>
        <div class="box-footer"><button type="submit" class="btn btn-primary">Save</button> <a href="subscriptions.php" class="btn btn-default">Back</a></div>
      </form>
    </div>
  </section>
</div>
<?php include "../includes/footer.php"; ?>
