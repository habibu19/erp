<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";

$pageTitle = "Add Customer";
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $customer_name = trim($_POST['customer_name'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $address = trim($_POST['address'] ?? '');
    $status = trim($_POST['status'] ?? 'active');

    if ($customer_name === '') {
        $error = 'Customer name is required.';
    } else {
        $stmt = $pdo->prepare("INSERT INTO customers (customer_type, customer_name, phone, email, address, status, created_by, created_at, updated_at) VALUES ('individual', ?, ?, ?, ?, ?, ?, NOW(), NOW())");
        $stmt->execute([$customer_name, $phone ?: null, $email ?: null, $address ?: null, $status, $_SESSION['user_id']]);
        flash('success', 'Customer added successfully.');
        header("Location: customers.php");
        exit;
    }
}

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper">
<section class="content-header"><h1>Add Customer</h1></section>
<section class="content">
<?php if ($error): ?><div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div><?php endif; ?>
<div class="box box-primary">
<form method="post">
<div class="box-body">
  <div class="row">
    <div class="col-md-6"><div class="form-group"><label>Customer Name</label><input type="text" name="customer_name" class="form-control" required></div></div>
    <div class="col-md-6"><div class="form-group"><label>Phone</label><input type="text" name="phone" class="form-control"></div></div>
    <div class="col-md-6"><div class="form-group"><label>Email</label><input type="email" name="email" class="form-control"></div></div>
    <div class="col-md-6"><div class="form-group"><label>Status</label><select name="status" class="form-control"><option value="active">Active</option><option value="inactive">Inactive</option></select></div></div>
    <div class="col-md-12"><div class="form-group"><label>Address</label><textarea name="address" class="form-control" rows="3"></textarea></div></div>
  </div>
</div>
<div class="box-footer"><button type="submit" class="btn btn-primary">Save Customer</button> <a href="customers.php" class="btn btn-default">Back</a></div>
</form>
</div>
</section>
</div>
<?php include "../includes/footer.php"; ?>
