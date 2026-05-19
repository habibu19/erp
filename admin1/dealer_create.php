<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";

$pageTitle = "Add Dealer";
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $dealer_name = trim($_POST['dealer_name'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $location = trim($_POST['location'] ?? '');
    $status = trim($_POST['status'] ?? 'active');

    if ($dealer_name === '') {
        $error = 'Dealer name is required.';
    } else {
        $stmt = $pdo->prepare("INSERT INTO dealers (dealer_name, phone, email, location, status, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())");
        $stmt->execute([$dealer_name, $phone ?: null, $email ?: null, $location ?: null, $status, $_SESSION['user_id']]);
        flash('success', 'Dealer added successfully.');
        header("Location: dealers.php");
        exit;
    }
}

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper">
<section class="content-header"><h1>Add Dealer</h1></section>
<section class="content">
<?php if ($error): ?><div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div><?php endif; ?>
<div class="box box-primary">
<form method="post">
<div class="box-body">
  <div class="row">
    <div class="col-md-6"><div class="form-group"><label>Dealer Name</label><input type="text" name="dealer_name" class="form-control" required></div></div>
    <div class="col-md-6"><div class="form-group"><label>Phone</label><input type="text" name="phone" class="form-control"></div></div>
    <div class="col-md-6"><div class="form-group"><label>Email</label><input type="email" name="email" class="form-control"></div></div>
    <div class="col-md-6"><div class="form-group"><label>Location</label><input type="text" name="location" class="form-control"></div></div>
    <div class="col-md-6"><div class="form-group"><label>Status</label><select name="status" class="form-control"><option value="active">Active</option><option value="inactive">Inactive</option></select></div></div>
  </div>
</div>
<div class="box-footer"><button type="submit" class="btn btn-primary">Save Dealer</button> <a href="dealers.php" class="btn btn-default">Back</a></div>
</form>
</div>
</section>
</div>
<?php include "../includes/footer.php"; ?>
