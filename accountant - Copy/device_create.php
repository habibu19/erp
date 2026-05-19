<?php
require_once "../includes/auth.php";
requireRole(['accountant']);
require_once "../config/db.php";

$pageTitle = "Add Device";
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $category_id = trim($_POST['category_id'] ?? '');
    $brand_id = trim($_POST['brand_id'] ?? '');
    $device_name = trim($_POST['device_name'] ?? '');
    $model = trim($_POST['model'] ?? '');
    $imei_no = trim($_POST['imei_no'] ?? '');
    $serial_no = trim($_POST['serial_no'] ?? '');
    $simcard_no = trim($_POST['simcard_no'] ?? '');
    $plate_no = trim($_POST['plate_no'] ?? '');
    $purchase_price = trim($_POST['purchase_price'] ?? '0');
    $selling_price = trim($_POST['selling_price'] ?? '0');
    $subscription_price = trim($_POST['subscription_price'] ?? '0');
    $condition_status = trim($_POST['condition_status'] ?? 'new');
    $purchase_date = trim($_POST['purchase_date'] ?? '');
    $notes = trim($_POST['notes'] ?? '');

    if ($category_id === '' || $device_name === '') {
        $error = 'Category and device name are required.';
    } else {
        try {
            $stmt = $pdo->prepare("INSERT INTO devices (category_id, brand_id, device_name, model, imei_no, serial_no, simcard_no, plate_no, purchase_price, selling_price, subscription_price, status, condition_status, current_holder_type, purchase_date, notes, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'in_store', ?, 'store', ?, ?, ?)");
            $stmt->execute([$category_id, $brand_id ?: null, $device_name, $model ?: null, $imei_no ?: null, $serial_no ?: null, $simcard_no ?: null, $plate_no ?: null, $purchase_price, $selling_price, $subscription_price, $condition_status, $purchase_date ?: null, $notes ?: null, $_SESSION['user_id']]);
            $deviceId = $pdo->lastInsertId();

            $stmt = $pdo->prepare("INSERT INTO stock_movements (device_id, movement_type, from_location, to_location, to_status, movement_date, done_by, notes) VALUES (?, 'purchase', 'supplier', 'store', 'in_store', NOW(), ?, ?)");
            $stmt->execute([$deviceId, $_SESSION['user_id'], $notes ?: 'Initial stock entry']);

            flash('success', 'Device added successfully.');
            header('Location: devices.php');
            exit;
        } catch (PDOException $e) {
            $error = 'Failed to save device: ' . $e->getMessage();
        }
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
            <div class="col-md-4"><div class="form-group"><label>Category</label><select name="category_id" class="form-control" required><option value="">Select</option><?php foreach ($categories as $row): ?><option value="<?php echo $row['id']; ?>"><?php echo htmlspecialchars($row['category_name']); ?></option><?php endforeach; ?></select></div></div>
            <div class="col-md-4"><div class="form-group"><label>Brand</label><select name="brand_id" class="form-control"><option value="">Select</option><?php foreach ($brands as $row): ?><option value="<?php echo $row['id']; ?>"><?php echo htmlspecialchars($row['brand_name']); ?></option><?php endforeach; ?></select></div></div>
            <div class="col-md-4"><div class="form-group"><label>Device Name</label><input type="text" name="device_name" class="form-control" required></div></div>
            <div class="col-md-4"><div class="form-group"><label>Model</label><input type="text" name="model" class="form-control"></div></div>
            <div class="col-md-4"><div class="form-group"><label>IMEI</label><input type="text" name="imei_no" class="form-control"></div></div>
            <div class="col-md-4"><div class="form-group"><label>Serial No</label><input type="text" name="serial_no" class="form-control"></div></div>
            <div class="col-md-4"><div class="form-group"><label>SIM Card</label><input type="text" name="simcard_no" class="form-control"></div></div>
            <div class="col-md-4"><div class="form-group"><label>Plate No</label><input type="text" name="plate_no" class="form-control"></div></div>
            <div class="col-md-4"><div class="form-group"><label>Condition</label><select name="condition_status" class="form-control"><option value="new">New</option><option value="used">Used</option><option value="faulty">Faulty</option></select></div></div>
            <div class="col-md-4"><div class="form-group"><label>Purchase Price</label><input type="number" step="0.01" name="purchase_price" class="form-control" value="0"></div></div>
            <div class="col-md-4"><div class="form-group"><label>Selling Price</label><input type="number" step="0.01" name="selling_price" class="form-control" value="0"></div></div>
            <div class="col-md-4"><div class="form-group"><label>Subscription Price</label><input type="number" step="0.01" name="subscription_price" class="form-control" value="0"></div></div>
            <div class="col-md-4"><div class="form-group"><label>Purchase Date</label><input type="date" name="purchase_date" class="form-control"></div></div>
            <div class="col-md-12"><div class="form-group"><label>Notes</label><textarea name="notes" class="form-control" rows="3"></textarea></div></div>
          </div>
        </div>
        <div class="box-footer"><button type="submit" class="btn btn-primary">Save Device</button> <a href="devices.php" class="btn btn-default">Back</a></div>
      </form>
    </div>
  </section>
</div>
<?php include "../includes/footer.php"; ?>
