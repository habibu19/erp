<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant']);
require_once "../config/db.php";

$pageTitle = "Multiple Device Transfer";
$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_multi_transfer'])) {
    $technician_id = (int)($_POST['technician_id'] ?? 0);
    $device_ids = $_POST['device_ids'] ?? [];
    $notes = trim($_POST['notes'] ?? '');

    if ($technician_id <= 0) {
        $error = "Technician is required.";
    } elseif (empty($device_ids) || !is_array($device_ids)) {
        $error = "Please select at least one device.";
    } elseif (empty($_SESSION['user_id'])) {
        $error = "Session expired. Please login again.";
    } else {
        try {
            $pdo->beginTransaction();

            // confirm technician
            $stmt = $pdo->prepare("
                SELECT u.id, u.full_name
                FROM users u
                LEFT JOIN roles r ON u.role_id = r.id
                WHERE u.id = ?
                  AND LOWER(r.role_name) = 'technician'
                  AND u.status = 'active'
                LIMIT 1
            ");
            $stmt->execute([$technician_id]);
            $technician = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$technician) {
                throw new Exception("Selected technician is invalid or inactive.");
            }

            $transferred = 0;
            $skipped = 0;

            foreach ($device_ids as $rawDeviceId) {
                $device_id = (int)$rawDeviceId;
                if ($device_id <= 0) {
                    $skipped++;
                    continue;
                }

                // check device is available in store
                $stmt = $pdo->prepare("
                    SELECT id, device_name, imei_no, status
                    FROM devices
                    WHERE id = ? AND status = 'in_store'
                    LIMIT 1
                ");
                $stmt->execute([$device_id]);
                $device = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$device) {
                    $skipped++;
                    continue;
                }

                // ensure no open allocation
                $stmt = $pdo->prepare("
                    SELECT id
                    FROM device_allocations
                    WHERE device_id = ?
                      AND allocation_status = 'allocated'
                    LIMIT 1
                ");
                $stmt->execute([$device_id]);
                $openAllocation = $stmt->fetch(PDO::FETCH_ASSOC);

                if ($openAllocation) {
                    $skipped++;
                    continue;
                }

                // insert allocation
                $stmt = $pdo->prepare("
                    INSERT INTO device_allocations (
                        device_id,
                        technician_id,
                        assigned_by,
                        assigned_at,
                        allocation_status,
                        notes
                    ) VALUES (
                        ?, ?, ?, NOW(), 'allocated', ?
                    )
                ");
                $stmt->execute([
                    $device_id,
                    $technician_id,
                    $_SESSION['user_id'],
                    $notes ?: 'Bulk device transfer'
                ]);

                // update device
                $stmt = $pdo->prepare("
                    UPDATE devices
                    SET status = 'assigned',
                        current_holder_type = 'technician',
                        current_holder_id = ?,
                        updated_at = NOW()
                    WHERE id = ? AND status = 'in_store'
                ");
                $stmt->execute([
                    $technician_id,
                    $device_id
                ]);

                if ($stmt->rowCount() === 0) {
                    $skipped++;
                    continue;
                }

                // stock movement
                $stmt = $pdo->prepare("
                    INSERT INTO stock_movements (
                        device_id,
                        movement_type,
                        from_location,
                        to_location,
                        from_status,
                        to_status,
                        technician_id,
                        movement_date,
                        done_by,
                        notes
                    ) VALUES (
                        ?, 'transfer', 'store', 'technician',
                        'in_store', 'assigned', ?, NOW(), ?, ?
                    )
                ");
                $stmt->execute([
                    $device_id,
                    $technician_id,
                    $_SESSION['user_id'],
                    $notes ?: 'Bulk device transfer'
                ]);

                $transferred++;
            }

            $pdo->commit();
            $success = "Transfer completed successfully. Transferred: {$transferred}, Skipped: {$skipped}";

        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = $e->getMessage();
        }
    }
}

// fetch technicians
$technicians = [];
try {
    $stmt = $pdo->query("
        SELECT u.id, u.full_name
        FROM users u
        LEFT JOIN roles r ON u.role_id = r.id
        WHERE LOWER(r.role_name) = 'technician'
          AND u.status = 'active'
        ORDER BY u.full_name ASC
    ");
    $technicians = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $technicians = [];
}

// fetch in-store devices
$devices = [];
try {
    $stmt = $pdo->query("
        SELECT id, device_name, imei_no, simcard_no, plate_no, selling_price
        FROM devices
        WHERE status = 'in_store'
        ORDER BY id DESC
    ");
    $devices = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $devices = [];
}

// recent bulk transfer history
$history = [];
try {
    $stmt = $pdo->query("
        SELECT
            da.id,
            da.assigned_at,
            da.allocation_status,
            da.notes,
            d.device_name,
            d.imei_no,
            d.simcard_no,
            d.plate_no,
            tech.full_name AS technician_name,
            usr.full_name AS assigned_by_name
        FROM device_allocations da
        LEFT JOIN devices d ON da.device_id = d.id
        LEFT JOIN users tech ON da.technician_id = tech.id
        LEFT JOIN users usr ON da.assigned_by = usr.id
        ORDER BY da.id DESC
        LIMIT 100
    ");
    $history = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $history = [];
}

include "../includes/header.php";
include "../includes/sidebar.php";
?>

<link rel="stylesheet" href="../bower_components/datatables.net-bs/css/dataTables.bootstrap.min.css">

<div class="content-wrapper">
    <section class="content-header">
        <h1>Multiple Device Transfer</h1>
    </section>

    <section class="content">
        <?php if ($error): ?>
            <div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>

        <?php if ($success): ?>
            <div class="alert alert-success"><?php echo htmlspecialchars($success); ?></div>
        <?php endif; ?>

        <div class="box box-primary">
            <div class="box-header with-border">
                <h3 class="box-title">Bulk Transfer Form</h3>
            </div>

            <form method="post">
                <div class="box-body">
                    <div class="row">
                        <div class="col-md-5">
                            <div class="form-group">
                                <label>Select Technician</label>
                                <select name="technician_id" class="form-control" required>
                                    <option value="">Select Technician</option>
                                    <?php foreach ($technicians as $tech): ?>
                                        <option value="<?php echo $tech['id']; ?>">
                                            <?php echo htmlspecialchars($tech['full_name']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="col-md-7">
                            <div class="form-group">
                                <label>Notes</label>
                                <input type="text" name="notes" class="form-control" placeholder="Optional notes for this bulk transfer">
                            </div>
                        </div>

                        <div class="col-md-12">
                            <div class="form-group">
                                <label>Select Devices (Multiple)</label>
                                <div class="table-responsive" style="max-height: 350px; overflow-y: auto; border:1px solid #ddd; padding:10px;">
                                    <table class="table table-bordered table-striped">
                                        <thead>
                                            <tr>
                                                <th style="width:50px;" class="text-center">
                                                    <input type="checkbox" id="check_all_devices">
                                                </th>
                                                <th>Device</th>
                                                <th>IMEI</th>
                                                <th>SIM</th>
                                                <th>Plate</th>
                                                <th>Sell Price</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php if (!empty($devices)): ?>
                                                <?php foreach ($devices as $device): ?>
                                                    <tr>
                                                        <td class="text-center">
                                                            <input type="checkbox" name="device_ids[]" value="<?php echo $device['id']; ?>" class="device-checkbox">
                                                        </td>
                                                        <td><?php echo htmlspecialchars($device['device_name'] ?? '-'); ?></td>
                                                        <td><?php echo htmlspecialchars($device['imei_no'] ?? '-'); ?></td>
                                                        <td><?php echo htmlspecialchars($device['simcard_no'] ?? '-'); ?></td>
                                                        <td><?php echo htmlspecialchars($device['plate_no'] ?? '-'); ?></td>
                                                        <td><?php echo number_format((float)($device['selling_price'] ?? 0), 2); ?></td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            <?php else: ?>
                                                <tr>
                                                    <td colspan="6" class="text-center">No devices available in store.</td>
                                                </tr>
                                            <?php endif; ?>
                                        </tbody>
                                    </table>
                                </div>
                                <p class="help-block">Only devices with status <strong>in_store</strong> are shown here.</p>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="box-footer">
                    <button type="submit" name="save_multi_transfer" class="btn btn-primary">
                        <i class="fa fa-exchange"></i> Transfer Selected Devices
                    </button>
                    <a href="index.php" class="btn btn-default">Back</a>
                </div>
            </form>
        </div>

        <div class="box">
            <div class="box-header with-border">
                <h3 class="box-title">Recent Transfer History</h3>
            </div>

            <div class="box-body table-responsive">
                <table id="transferHistoryTable" class="table table-bordered table-striped">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Device</th>
                            <th>IMEI</th>
                            <th>SIM</th>
                            <th>Plate</th>
                            <th>Technician</th>
                            <th>Assigned By</th>
                            <th>Assigned At</th>
                            <th>Status</th>
                            <th>Notes</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($history as $row): ?>
                            <tr>
                                <td><?php echo (int)$row['id']; ?></td>
                                <td><?php echo htmlspecialchars($row['device_name'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['imei_no'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['simcard_no'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['plate_no'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['technician_name'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['assigned_by_name'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['assigned_at'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['allocation_status'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['notes'] ?? '-'); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>
</div>

<script src="../bower_components/datatables.net/js/jquery.dataTables.min.js"></script>
<script src="../bower_components/datatables.net-bs/js/dataTables.bootstrap.min.js"></script>
<script>
$(function () {
    $('#transferHistoryTable').DataTable({
        responsive: true,
        autoWidth: false,
        pageLength: 10,
        order: [[0, 'desc']]
    });

    $('#check_all_devices').on('change', function () {
        $('.device-checkbox').prop('checked', $(this).is(':checked'));
    });
});
</script>

<?php include "../includes/footer.php"; ?>