<?php
require_once "../includes/auth.php";
requireRole(['accountant']);
require_once "../config/db.php";

$pageTitle = "Stock Transfer";
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $device_ids = $_POST['device_ids'] ?? [];
    $technician_id = trim($_POST['technician_id'] ?? '');
    $assigned_at = trim($_POST['assigned_at'] ?? '');
    $notes = trim($_POST['notes'] ?? '');

    // Safisha device IDs
    $device_ids = array_values(array_unique(array_filter(array_map('intval', (array)$device_ids))));

    if (empty($device_ids) || $technician_id === '' || $assigned_at === '') {
        $error = 'Please select at least one device, technician and assigned date.';
    } else {
        try {
            $pdo->beginTransaction();

            // Hakikisha technician yupo na active
            $techStmt = $pdo->prepare("
                SELECT u.id
                FROM users u
                JOIN roles r ON u.role_id = r.id
                WHERE u.id = ?
                  AND r.role_name = 'technician'
                  AND u.status = 'active'
                LIMIT 1
            ");
            $techStmt->execute([$technician_id]);
            $technician = $techStmt->fetch(PDO::FETCH_ASSOC);

            if (!$technician) {
                throw new Exception('Selected technician is invalid or inactive.');
            }

            // Hakikisha devices zote zipo store
            $placeholders = implode(',', array_fill(0, count($device_ids), '?'));
            $deviceStmt = $pdo->prepare("
                SELECT id, device_name, imei_no
                FROM devices
                WHERE id IN ($placeholders) AND status = 'in_store'
            ");
            $deviceStmt->execute($device_ids);
            $validDevices = $deviceStmt->fetchAll(PDO::FETCH_ASSOC);

            if (count($validDevices) !== count($device_ids)) {
                throw new Exception('Some selected devices are no longer available in store.');
            }

            $insertAllocation = $pdo->prepare("
                INSERT INTO device_allocations
                (device_id, technician_id, assigned_by, assigned_at, allocation_status, notes)
                VALUES (?, ?, ?, ?, 'allocated', ?)
            ");

            $updateDevice = $pdo->prepare("
                UPDATE devices
                SET status = 'assigned',
                    current_holder_type = 'technician',
                    current_holder_id = ?
                WHERE id = ?
            ");

            $insertMovement = $pdo->prepare("
                INSERT INTO stock_movements
                (device_id, movement_type, from_location, to_location, from_status, to_status, technician_id, movement_date, done_by, notes)
                VALUES (?, 'allocation', 'store', 'technician', 'in_store', 'assigned', ?, ?, ?, ?)
            ");

            foreach ($validDevices as $device) {
                $device_id = (int)$device['id'];

                $insertAllocation->execute([
                    $device_id,
                    $technician_id,
                    $_SESSION['user_id'],
                    $assigned_at,
                    $notes !== '' ? $notes : null
                ]);

                $updateDevice->execute([
                    $technician_id,
                    $device_id
                ]);

                $insertMovement->execute([
                    $device_id,
                    $technician_id,
                    $assigned_at,
                    $_SESSION['user_id'],
                    $notes !== '' ? $notes : null
                ]);
            }

            $pdo->commit();
            flash('success', count($validDevices) . ' device(s) transferred successfully.');
            header("Location: stock_transfer.php");
            exit;
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = 'Failed to transfer devices: ' . $e->getMessage();
        }
    }
}

$devices = $pdo->query("
    SELECT id, device_name, imei_no
    FROM devices
    WHERE status = 'in_store'
    ORDER BY id DESC
")->fetchAll(PDO::FETCH_ASSOC);

$technicians = $pdo->query("
    SELECT u.id, u.full_name
    FROM users u
    JOIN roles r ON u.role_id = r.id
    WHERE r.role_name = 'technician'
      AND u.status = 'active'
    ORDER BY u.full_name
")->fetchAll(PDO::FETCH_ASSOC);

include "../includes/header.php";
include "../includes/sidebar.php";
?>

<div class="content-wrapper">
    <section class="content-header">
        <h1>Transfer Multiple Devices To Technician</h1>
    </section>

    <section class="content">
        <?php if ($error): ?>
            <div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>

        <div class="box box-primary">
            <form method="post" id="transferForm">
                <div class="box-body">
                    <div class="row">
                        <div class="col-md-6">
                            <div class="form-group">
                                <label>Technician</label>
                                <select name="technician_id" class="form-control" required>
                                    <option value="">Select Technician</option>
                                    <?php foreach ($technicians as $row): ?>
                                        <option value="<?php echo (int)$row['id']; ?>">
                                            <?php echo htmlspecialchars($row['full_name']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="col-md-6">
                            <div class="form-group">
                                <label>Assigned At</label>
                                <input type="datetime-local" name="assigned_at" class="form-control" value="<?php echo date('Y-m-d\TH:i'); ?>" required>
                            </div>
                        </div>

                        <div class="col-md-12">
                            <div class="form-group">
                                <label>Search Device</label>
                                <input type="text" id="deviceSearch" class="form-control" placeholder="Search by device name or IMEI">
                            </div>
                        </div>

                        <div class="col-md-6">
                            <div class="box box-default">
                                <div class="box-header with-border">
                                    <h3 class="box-title">Available Devices</h3>
                                </div>
                                <div class="box-body" style="max-height: 400px; overflow-y: auto;" id="availableDevices">
                                    <?php if (!empty($devices)): ?>
                                        <?php foreach ($devices as $row): ?>
                                            <?php
                                                $deviceLabel = $row['device_name'] . ' - ' . ($row['imei_no'] ?: 'No IMEI');
                                                $searchText = strtolower($row['device_name'] . ' ' . $row['imei_no']);
                                            ?>
                                            <div class="device-item" data-search="<?php echo htmlspecialchars($searchText); ?>" style="border-bottom: 1px solid #f4f4f4; padding: 8px 0;">
                                                <div class="checkbox">
                                                    <label style="width: 100%;">
                                                        <input type="checkbox" class="device-checkbox" value="<?php echo (int)$row['id']; ?>" data-label="<?php echo htmlspecialchars($deviceLabel); ?>">
                                                        <?php echo htmlspecialchars($deviceLabel); ?>
                                                    </label>
                                                </div>
                                            </div>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <p class="text-muted">No devices available in store.</p>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>

                        <div class="col-md-6">
                            <div class="box box-success">
                                <div class="box-header with-border">
                                    <h3 class="box-title">Selected Devices</h3>
                                </div>
                                <div class="box-body" style="min-height: 400px; max-height: 400px; overflow-y: auto;">
                                    <div id="selectedDevicesList">
                                        <p class="text-muted" id="noSelectedText">No device selected yet.</p>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="col-md-12">
                            <div class="form-group">
                                <label>Notes</label>
                                <textarea name="notes" class="form-control" rows="3"></textarea>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="box-footer">
                    <button type="submit" class="btn btn-primary">
                        <i class="fa fa-exchange"></i> Transfer Selected Devices
                    </button>
                    <a href="stock_transfer.php" class="btn btn-default">Back</a>
                </div>
            </form>
        </div>
    </section>
</div>

<script>
(function () {
    var searchInput = document.getElementById('deviceSearch');
    var deviceItems = document.querySelectorAll('.device-item');
    var deviceCheckboxes = document.querySelectorAll('.device-checkbox');
    var selectedList = document.getElementById('selectedDevicesList');
    var noSelectedText = document.getElementById('noSelectedText');
    var form = document.getElementById('transferForm');

    function updateSelectedDevices() {
        selectedList.innerHTML = '';
        var selectedCount = 0;

        deviceCheckboxes.forEach(function (checkbox) {
            if (checkbox.checked) {
                selectedCount++;

                var wrapper = document.createElement('div');
                wrapper.className = 'alert alert-info';
                wrapper.style.marginBottom = '8px';
                wrapper.style.padding = '8px 12px';

                var hidden = document.createElement('input');
                hidden.type = 'hidden';
                hidden.name = 'device_ids[]';
                hidden.value = checkbox.value;

                var text = document.createElement('span');
                text.textContent = checkbox.getAttribute('data-label');

                var btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'btn btn-xs btn-danger pull-right';
                btn.innerHTML = '<i class="fa fa-times"></i>';
                btn.onclick = function () {
                    checkbox.checked = false;
                    updateSelectedDevices();
                };

                wrapper.appendChild(hidden);
                wrapper.appendChild(text);
                wrapper.appendChild(btn);

                selectedList.appendChild(wrapper);
            }
        });

        if (selectedCount === 0) {
            noSelectedText = document.createElement('p');
            noSelectedText.className = 'text-muted';
            noSelectedText.id = 'noSelectedText';
            noSelectedText.textContent = 'No device selected yet.';
            selectedList.appendChild(noSelectedText);
        }
    }

    deviceCheckboxes.forEach(function (checkbox) {
        checkbox.addEventListener('change', updateSelectedDevices);
    });

    searchInput.addEventListener('keyup', function () {
        var keyword = this.value.toLowerCase().trim();

        deviceItems.forEach(function (item) {
            var haystack = item.getAttribute('data-search') || '';
            if (keyword === '' || haystack.indexOf(keyword) !== -1) {
                item.style.display = '';
            } else {
                item.style.display = 'none';
            }
        });
    });

    form.addEventListener('submit', function (e) {
        var checked = document.querySelectorAll('.device-checkbox:checked').length;
        if (checked === 0) {
            e.preventDefault();
            alert('Please select at least one device.');
        }
    });

    updateSelectedDevices();
})();
</script>

<?php include "../includes/footer.php"; ?>