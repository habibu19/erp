<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";

$pageTitle = "Edit Device";
$success = flash('success');
$error = flash('error');

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($id <= 0) {
    die("Invalid device ID");
}

$stmt = $pdo->prepare("SELECT * FROM devices WHERE id = ?");
$stmt->execute([$id]);
$row = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$row) {
    die("Device not found");
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $device_name  = trim($_POST['device_name'] ?? '');
    $imei_no      = trim($_POST['imei_no'] ?? '');
    $simcard_no   = trim($_POST['simcard_no'] ?? '');
    $plate_no     = trim($_POST['plate_no'] ?? '');
    $status       = trim($_POST['status'] ?? 'active');
    $selling_price = isset($_POST['selling_price']) ? (float)$_POST['selling_price'] : 0;

    if ($device_name === '') {
        $error = "Device name is required.";
    } else {
        $update = $pdo->prepare("UPDATE devices 
            SET device_name = ?, imei_no = ?, simcard_no = ?, plate_no = ?, status = ?, selling_price = ?
            WHERE id = ?");
        $update->execute([
            $device_name,
            $imei_no !== '' ? $imei_no : null,
            $simcard_no !== '' ? $simcard_no : null,
            $plate_no !== '' ? $plate_no : null,
            $status,
            $selling_price,
            $id
        ]);

        if (function_exists('flash')) {
            flash('success', 'Device updated successfully.');
        }
        header("Location: devices.php");
        exit;
    }
}

include "../includes/header.php";
include "../includes/sidebar.php";
?>

<div class="content-wrapper">
    <section class="content-header">
        <h1>
            Edit Device
            <small>Update device details</small>
        </h1>
        <ol class="breadcrumb">
            <li><a href="../dashboard.php"><i class="fa fa-dashboard"></i> Home</a></li>
            <li><a href="devices.php">Devices</a></li>
            <li class="active">Edit Device</li>
        </ol>
    </section>

    <section class="content">
        <?php if (!empty($success)): ?>
            <div class="alert alert-success alert-dismissible">
                <button type="button" class="close" data-dismiss="alert" aria-hidden="true">&times;</button>
                <?php echo htmlspecialchars($success); ?>
            </div>
        <?php endif; ?>

        <?php if (!empty($error)): ?>
            <div class="alert alert-danger alert-dismissible">
                <button type="button" class="close" data-dismiss="alert" aria-hidden="true">&times;</button>
                <?php echo htmlspecialchars($error); ?>
            </div>
        <?php endif; ?>

        <div class="row">
            <div class="col-md-8">
                <div class="box box-warning">
                    <div class="box-header with-border">
                        <h3 class="box-title"><i class="fa fa-edit"></i> Device Information</h3>
                    </div>

                    <form method="POST">
                        <div class="box-body">
                            <div class="row">
                                <div class="col-md-6">
                                    <div class="form-group">
                                        <label>Device Name <span class="text-danger">*</span></label>
                                        <input type="text" name="device_name" class="form-control"
                                               value="<?php echo htmlspecialchars($row['device_name'] ?? ''); ?>"
                                               placeholder="Enter device name" required>
                                    </div>
                                </div>

                                <div class="col-md-6">
                                    <div class="form-group">
                                        <label>IMEI Number</label>
                                        <input type="text" name="imei_no" class="form-control"
                                               value="<?php echo htmlspecialchars($row['imei_no'] ?? ''); ?>"
                                               placeholder="Enter IMEI number">
                                    </div>
                                </div>

                                <div class="col-md-6">
                                    <div class="form-group">
                                        <label>SIM Card Number</label>
                                        <input type="text" name="simcard_no" class="form-control"
                                               value="<?php echo htmlspecialchars($row['simcard_no'] ?? ''); ?>"
                                               placeholder="Enter SIM card number">
                                    </div>
                                </div>

                                <div class="col-md-6">
                                    <div class="form-group">
                                        <label>Plate Number</label>
                                        <input type="text" name="plate_no" class="form-control"
                                               value="<?php echo htmlspecialchars($row['plate_no'] ?? ''); ?>"
                                               placeholder="Enter plate number">
                                    </div>
                                </div>

                                <div class="col-md-6">
                                    <div class="form-group">
                                        <label>Status</label>
                                        <select name="status" class="form-control">
                                            <?php
                                            $statuses = ['active', 'available', 'installed', 'pending', 'inactive', 'damaged', 'sold'];
                                            $currentStatus = strtolower((string)($row['status'] ?? 'active'));
                                            foreach ($statuses as $st):
                                            ?>
                                                <option value="<?php echo $st; ?>" <?php echo $currentStatus === $st ? 'selected' : ''; ?>>
                                                    <?php echo ucfirst($st); ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                </div>

                                <div class="col-md-6">
                                    <div class="form-group">
                                        <label>Selling Price</label>
                                        <input type="number" step="0.01" min="0" name="selling_price" class="form-control"
                                               value="<?php echo htmlspecialchars((string)($row['selling_price'] ?? '0')); ?>"
                                               placeholder="Enter selling price">
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="box-footer">
                            <button type="submit" class="btn btn-success">
                                <i class="fa fa-save"></i> Update Device
                            </button>
                            <a href="device_view.php?id=<?php echo (int)$id; ?>" class="btn btn-info">
                                <i class="fa fa-eye"></i> View
                            </a>
                            <a href="devices.php" class="btn btn-default">
                                <i class="fa fa-arrow-left"></i> Back
                            </a>
                        </div>
                    </form>
                </div>
            </div>

            <div class="col-md-4">
                <div class="box box-primary">
                    <div class="box-header with-border">
                        <h3 class="box-title"><i class="fa fa-info-circle"></i> Device Summary</h3>
                    </div>
                    <div class="box-body">
                        <p><strong>ID:</strong> <?php echo (int)$row['id']; ?></p>
                        <p><strong>Name:</strong> <?php echo htmlspecialchars($row['device_name'] ?? '-'); ?></p>
                        <p><strong>IMEI:</strong> <?php echo htmlspecialchars($row['imei_no'] ?? '-'); ?></p>
                        <p><strong>Status:</strong> <?php echo htmlspecialchars(ucfirst($row['status'] ?? '-')); ?></p>
                        <p><strong>Price:</strong> <?php echo number_format((float)($row['selling_price'] ?? 0), 2); ?></p>
                    </div>
                </div>
            </div>
        </div>
    </section>
</div>

<?php include "../includes/footer.php"; ?>
