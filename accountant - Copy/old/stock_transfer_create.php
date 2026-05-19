<?php
require_once "../includes/auth.php";
requireRole(['accountant']);
require_once "../config/db.php";

$pageTitle = "Stock Transfer";
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $device_id = trim($_POST['device_id'] ?? '');
    $technician_id = trim($_POST['technician_id'] ?? '');
    $assigned_at = trim($_POST['assigned_at'] ?? '');
    $notes = trim($_POST['notes'] ?? '');

    if ($device_id === '' || $technician_id === '' || $assigned_at === '') {
        $error = 'Please select device, technician and assigned date.';
    } else {
        try {
            $pdo->beginTransaction();

            $stmt = $pdo->prepare("INSERT INTO device_allocations (device_id, technician_id, assigned_by, assigned_at, allocation_status, notes) VALUES (?, ?, ?, ?, 'allocated', ?)");
            $stmt->execute([$device_id, $technician_id, $_SESSION['user_id'], $assigned_at, $notes ?: null]);

            $stmt = $pdo->prepare("UPDATE devices SET status='assigned', current_holder_type='technician', current_holder_id=? WHERE id=?");
            $stmt->execute([$technician_id, $device_id]);

            $stmt = $pdo->prepare("INSERT INTO stock_movements (device_id, movement_type, from_location, to_location, from_status, to_status, technician_id, movement_date, done_by, notes) VALUES (?, 'allocation', 'store', 'technician', 'in_store', 'assigned', ?, ?, ?, ?)");
            $stmt->execute([$device_id, $technician_id, $assigned_at, $_SESSION['user_id'], $notes ?: null]);

            $pdo->commit();
            flash('success', 'Device transferred successfully.');
            header("Location: stock_transfer.php");
            exit;
        } catch (Exception $e) {
            $pdo->rollBack();
            $error = 'Failed to transfer device: ' . $e->getMessage();
        }
    }
}

$devices = $pdo->query("SELECT id, device_name, imei_no FROM devices WHERE status='in_store' ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
$technicians = $pdo->query("SELECT u.id, u.full_name FROM users u JOIN roles r ON u.role_id=r.id WHERE r.role_name='technician' AND u.status='active' ORDER BY u.full_name")->fetchAll(PDO::FETCH_ASSOC);

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper">
  <section class="content-header"><h1>Transfer Device To Technician</h1></section>
  <section class="content">
    <?php if ($error): ?><div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div><?php endif; ?>
    <div class="box box-primary">
      <form method="post">
        <div class="box-body">
          <div class="row">
            <div class="col-md-6"><div class="form-group"><label>Device</label><select name="device_id" class="form-control" required><option value="">Select</option><?php foreach ($devices as $row): ?><option value="<?php echo $row['id']; ?>"><?php echo htmlspecialchars($row['device_name'] . ' - ' . ($row['imei_no'] ?: 'No IMEI')); ?></option><?php endforeach; ?></select></div></div>
            <div class="col-md-6"><div class="form-group"><label>Technician</label><select name="technician_id" class="form-control" required><option value="">Select</option><?php foreach ($technicians as $row): ?><option value="<?php echo $row['id']; ?>"><?php echo htmlspecialchars($row['full_name']); ?></option><?php endforeach; ?></select></div></div>
            <div class="col-md-6"><div class="form-group"><label>Assigned At</label><input type="datetime-local" name="assigned_at" class="form-control" value="<?php echo date('Y-m-d\TH:i'); ?>" required></div></div>
            <div class="col-md-12"><div class="form-group"><label>Notes</label><textarea name="notes" class="form-control" rows="3"></textarea></div></div>
          </div>
        </div>
        <div class="box-footer"><button type="submit" class="btn btn-primary">Transfer</button> <a href="stock_transfer.php" class="btn btn-default">Back</a></div>
      </form>
    </div>
  </section>
</div>
<?php include "../includes/footer.php"; ?>
