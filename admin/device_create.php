<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";

$pageTitle = "Add Device";
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $category_id = trim($_POST['category_id'] ?? '');
    $brand_id = trim($_POST['brand_id'] ?? '');
    $device_name = trim($_POST['device_name'] ?? '');
    $imei_no = trim($_POST['imei_no'] ?? '');
    $serial_no = trim($_POST['serial_no'] ?? '');
    $simcard_no = trim($_POST['simcard_no'] ?? '');
    $plate_no = trim($_POST['plate_no'] ?? '');
    $purchase_price = trim($_POST['purchase_price'] ?? '0');
    $selling_price = trim($_POST['selling_price'] ?? '0');
    $status = trim($_POST['status'] ?? 'in_store');

    if ($device_name === '') {
        $error = 'Device name is required.';
    } else {
        $stmt = $pdo->prepare("INSERT INTO devices (category_id, brand_id, device_name, imei_no, serial_no, simcard_no, plate_no, purchase_price, selling_price, status, current_holder_type, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'store', ?, NOW(), NOW())");
        $stmt->execute([$category_id ?: null, $brand_id ?: null, $device_name, $imei_no ?: null, $serial_no ?: null, $simcard_no ?: null, $plate_no ?: null, $purchase_price, $selling_price, $status, $_SESSION['user_id']]);
        flash('success', 'Device added successfully.');
        header("Location: devices.php");
        exit;
    }
}

$categories = $pdo->query("SELECT id, category_name FROM device_categories ORDER BY category_name")->fetchAll(PDO::FETCH_ASSOC);
$brands = $pdo->query("SELECT id, brand_name FROM brands ORDER BY brand_name")->fetchAll(PDO::FETCH_ASSOC);

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper">
<section class="content-header"><h1>Add Device</h1></section>
<section class="content">
<?php if ($error): ?><div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div><?php endif; ?>
<div class="box box-primary">
<form method="post">
<div class="box-body">
  <div class="row">
    <div class="col-md-4"><div class="form-group"><label>Category</label><select name="category_id" class="form-control"><option value="">Select</option><?php foreach ($categories as $r): ?><option value="<?php echo $r['id']; ?>"><?php echo htmlspecialchars($r['category_name']); ?></option><?php endforeach; ?></select></div></div>
    <div class="col-md-4"><div class="form-group"><label>Brand</label><select name="brand_id" class="form-control"><option value="">Select</option><?php foreach ($brands as $r): ?><option value="<?php echo $r['id']; ?>"><?php echo htmlspecialchars($r['brand_name']); ?></option><?php endforeach; ?></select></div></div>
    <div class="col-md-4"><div class="form-group"><label>Device Name</label><input type="text" name="device_name" class="form-control" required></div></div>
    <div class="col-md-4"><div class="form-group"><label>IMEI</label><input type="text" name="imei_no" class="form-control"></div></div>
    <div class="col-md-4"><div class="form-group"><label>Serial No</label><input type="text" name="serial_no" class="form-control"></div></div>
    <div class="col-md-4"><div class="form-group"><label>SIM Card</label><input type="text" name="simcard_no" class="form-control"></div></div>
    <div class="col-md-4"><div class="form-group"><label>Plate No</label><input type="text" name="plate_no" class="form-control"></div></div>
    <div class="col-md-4"><div class="form-group"><label>Purchase Price</label><input type="number" step="0.01" name="purchase_price" class="form-control" value="0"></div></div>
    <div class="col-md-4"><div class="form-group"><label>Selling Price</label><input type="number" step="0.01" name="selling_price" class="form-control" value="0"></div></div>
    <div class="col-md-4"><div class="form-group"><label>Status</label><select name="status" class="form-control"><option value="in_store">In Store</option><option value="assigned">Assigned</option><option value="sold">Sold</option><option value="exchange">Exchange</option></select></div></div>
  </div>
</div>
<div class="box-footer"><button type="submit" class="btn btn-primary">Save Device</button> <a href="devices.php" class="btn btn-default">Back</a></div>
</form>
</div>
</section>
</div>
<?php include "../includes/footer.php"; ?>
