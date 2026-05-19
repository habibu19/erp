<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant']);
require_once "../config/db.php";

$pageTitle = "Multiple Device Transfer by Scan";
$error = '';
$success = '';

$userId = (int)($_SESSION['user_id'] ?? 0);

function cleanImeiValue($value)
{
    $value = trim((string)$value);
    $value = preg_replace('/imei\s*[:\-]?\s*/i', '', $value);
    $value = preg_replace('/[^0-9]/', '', $value);

    if (preg_match('/\d{14,16}/', $value, $m)) {
        return $m[0];
    }

    return $value;
}

function findOpenAllocation(PDO $pdo, int $deviceId, int $technicianId)
{
    $stmt = $pdo->prepare("
        SELECT *
        FROM device_allocations
        WHERE device_id = ?
          AND technician_id = ?
          AND allocation_status = 'allocated'
        ORDER BY id DESC
        LIMIT 1
    ");
    $stmt->execute([$deviceId, $technicianId]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

function findAnyOpenAllocation(PDO $pdo, int $deviceId)
{
    $stmt = $pdo->prepare("
        SELECT *
        FROM device_allocations
        WHERE device_id = ?
          AND allocation_status = 'allocated'
        ORDER BY id DESC
        LIMIT 1
    ");
    $stmt->execute([$deviceId]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

/*
|--------------------------------------------------------------------------
| AJAX SEARCH DEVICE BY IMEI
|--------------------------------------------------------------------------
*/
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_scan_imei'])) {
    header('Content-Type: application/json');

    $imei = cleanImeiValue($_POST['ajax_scan_imei'] ?? '');
    $fromTechId = (int)($_POST['from_technician_id'] ?? 0);

    if ($imei === '') {
        echo json_encode(['success' => false, 'message' => 'Missing IMEI.']);
        exit;
    }

    try {
        if ($fromTechId > 0) {
            // search under selected sender
            $stmt = $pdo->prepare("
                SELECT 
                    d.id,
                    d.device_name,
                    d.imei_no,
                    d.simcard_no,
                    d.plate_no,
                    d.status,
                    d.current_holder_type,
                    d.current_holder_id,
                    u.full_name AS holder_name
                FROM devices d
                LEFT JOIN users u ON u.id = d.current_holder_id
                INNER JOIN device_allocations da 
                    ON da.device_id = d.id
                   AND da.technician_id = ?
                   AND da.allocation_status = 'allocated'
                WHERE REPLACE(TRIM(d.imei_no), ' ', '') = ?
                LIMIT 1
            ");
            $stmt->execute([$fromTechId, $imei]);
        } else {
            // search store / unassigned / non-technician-held
            $stmt = $pdo->prepare("
                SELECT 
                    d.id,
                    d.device_name,
                    d.imei_no,
                    d.simcard_no,
                    d.plate_no,
                    d.status,
                    d.current_holder_type,
                    d.current_holder_id,
                    CASE 
                        WHEN d.current_holder_type = 'technician' THEN u.full_name
                        WHEN d.current_holder_type = 'store' THEN 'Store'
                        WHEN d.current_holder_type IS NULL OR d.current_holder_type = '' THEN 'Unassigned'
                        ELSE COALESCE(d.current_holder_type, 'Unknown')
                    END AS holder_name
                FROM devices d
                LEFT JOIN users u ON u.id = d.current_holder_id
                LEFT JOIN device_allocations da
                    ON da.device_id = d.id
                   AND da.allocation_status = 'allocated'
                WHERE REPLACE(TRIM(d.imei_no), ' ', '') = ?
                  AND (
                        da.id IS NULL
                        OR d.current_holder_type IS NULL
                        OR d.current_holder_type <> 'technician'
                        OR d.status IN ('in_store', 'available')
                  )
                LIMIT 1
            ");
            $stmt->execute([$imei]);
        }

        $device = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$device) {
            echo json_encode([
                'success' => false,
                'message' => $fromTechId > 0
                    ? 'Device not found under selected sender.'
                    : 'Device not found in store/unassigned devices.'
            ]);
            exit;
        }

        echo json_encode([
            'success' => true,
            'device' => $device
        ]);
        exit;

    } catch (Exception $e) {
        echo json_encode([
            'success' => false,
            'message' => $e->getMessage()
        ]);
        exit;
    }
}

/*
|--------------------------------------------------------------------------
| SAVE TRANSFER
|--------------------------------------------------------------------------
*/
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_transfer'])) {
    $fromTechId = (int)($_POST['from_technician_id'] ?? 0); // optional
    $toTechId   = (int)($_POST['to_technician_id'] ?? 0);
    $notes      = trim($_POST['notes'] ?? '');
    $deviceIds  = $_POST['device_ids'] ?? [];
    $imeis      = $_POST['imeis'] ?? [];

    if ($toTechId <= 0) {
        $error = "Select receiver.";
    } elseif (empty($deviceIds)) {
        $error = "Scan at least one device.";
    } elseif ($fromTechId > 0 && $fromTechId === $toTechId) {
        $error = "Sender and receiver cannot be the same.";
    } else {
        try {
            $pdo->beginTransaction();

            $fromTech = null;
            if ($fromTechId > 0) {
                $stmtUser = $pdo->prepare("SELECT id, full_name FROM users WHERE id = ? LIMIT 1");
                $stmtUser->execute([$fromTechId]);
                $fromTech = $stmtUser->fetch(PDO::FETCH_ASSOC);
            }

            $stmtUser = $pdo->prepare("SELECT id, full_name FROM users WHERE id = ? LIMIT 1");
            $stmtUser->execute([$toTechId]);
            $toTech = $stmtUser->fetch(PDO::FETCH_ASSOC);

            if (!$toTech) {
                throw new Exception("Invalid receiver.");
            }

            $transferred = 0;

            foreach ($deviceIds as $index => $rawDeviceId) {
                $deviceId = (int)$rawDeviceId;
                $imei = cleanImeiValue($imeis[$index] ?? '');

                if ($deviceId <= 0) {
                    continue;
                }

                $stmtDevice = $pdo->prepare("
                    SELECT id, imei_no, status, current_holder_id, current_holder_type
                    FROM devices
                    WHERE id = ?
                    LIMIT 1
                ");
                $stmtDevice->execute([$deviceId]);
                $device = $stmtDevice->fetch(PDO::FETCH_ASSOC);

                if (!$device) {
                    continue;
                }

                if ($fromTechId > 0) {
                    // transfer from sender to receiver
                    $openAlloc = findOpenAllocation($pdo, $deviceId, $fromTechId);
                    if (!$openAlloc) {
                        continue;
                    }

                    $stmtClose = $pdo->prepare("
                        UPDATE device_allocations
                        SET allocation_status = 'closed',
                            closed_at = NOW(),
                            notes = CONCAT(COALESCE(notes,''), ' | Transferred by scan')
                        WHERE id = ?
                    ");
                    $stmtClose->execute([$openAlloc['id']]);

                    $stmtNew = $pdo->prepare("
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
                    $stmtNew->execute([
                        $deviceId,
                        $toTechId,
                        $userId,
                        $notes !== ''
                            ? $notes
                            : ('Transferred from ' . ($fromTech['full_name'] ?? 'Unknown') . ' to ' . $toTech['full_name'])
                    ]);

                    $stmtUpdateDevice = $pdo->prepare("
                        UPDATE devices
                        SET current_holder_type = 'technician',
                            current_holder_id = ?,
                            status = 'assigned',
                            updated_at = NOW()
                        WHERE id = ?
                    ");
                    $stmtUpdateDevice->execute([$toTechId, $deviceId]);

                    $stmtMove = $pdo->prepare("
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
                            ?, 'transfer', ?, ?, 'assigned', 'assigned', ?, NOW(), ?, ?
                        )
                    ");
                    $stmtMove->execute([
                        $deviceId,
                        'technician:' . $fromTechId,
                        'technician:' . $toTechId,
                        $toTechId,
                        $userId,
                        'Transferred by scan IMEI (' . ($imei !== '' ? $imei : ($device['imei_no'] ?? '')) . ') from ' . ($fromTech['full_name'] ?? 'Unknown') . ' to ' . $toTech['full_name']
                    ]);
                } else {
                    // assign from store / unassigned to technician
                    $existingOpen = findAnyOpenAllocation($pdo, $deviceId);
                    if ($existingOpen) {
                        $stmtCloseAny = $pdo->prepare("
                            UPDATE device_allocations
                            SET allocation_status = 'closed',
                                closed_at = NOW(),
                                notes = CONCAT(COALESCE(notes,''), ' | Closed before assignment from store/unassigned')
                            WHERE id = ?
                        ");
                        $stmtCloseAny->execute([$existingOpen['id']]);
                    }

                    $stmtNew = $pdo->prepare("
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
                    $stmtNew->execute([
                        $deviceId,
                        $toTechId,
                        $userId,
                        $notes !== ''
                            ? $notes
                            : ('Assigned from store/unassigned to ' . $toTech['full_name'])
                    ]);

                    $stmtUpdateDevice = $pdo->prepare("
                        UPDATE devices
                        SET current_holder_type = 'technician',
                            current_holder_id = ?,
                            status = 'assigned',
                            updated_at = NOW()
                        WHERE id = ?
                    ");
                    $stmtUpdateDevice->execute([$toTechId, $deviceId]);

                    $fromLocation = 'store';
                    if (!empty($device['current_holder_type']) && $device['current_holder_type'] !== 'technician') {
                        $fromLocation = $device['current_holder_type'] . ':' . ($device['current_holder_id'] ?? 0);
                    }

                    $stmtMove = $pdo->prepare("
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
                            ?, 'assignment', ?, ?, ?, 'assigned', ?, NOW(), ?, ?
                        )
                    ");
                    $stmtMove->execute([
                        $deviceId,
                        $fromLocation,
                        'technician:' . $toTechId,
                        $device['status'] ?? 'in_store',
                        $toTechId,
                        $userId,
                        'Assigned by scan IMEI (' . ($imei !== '' ? $imei : ($device['imei_no'] ?? '')) . ') to ' . $toTech['full_name']
                    ]);
                }

                $transferred++;
            }

            $pdo->commit();
            $success = $transferred . " device(s) processed successfully.";

        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = $e->getMessage();
        }
    }
}

/*
|--------------------------------------------------------------------------
| LOAD TECHNICIANS
|--------------------------------------------------------------------------
*/
$technicians = [];
try {
    $stmt = $pdo->query("
        SELECT u.id, u.full_name
        FROM users u
        LEFT JOIN roles r ON r.id = u.role_id
        WHERE LOWER(r.role_name) = 'technician'
          AND u.status = 'active'
        ORDER BY u.full_name ASC
    ");
    $technicians = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $technicians = [];
}

include "../includes/header.php";
include "../includes/sidebar.php";
?>

<link rel="stylesheet" href="../bower_components/datatables.net-bs/css/dataTables.bootstrap.min.css">

<style>
#reader {
    width: 100%;
    max-width: 520px;
    margin: 0 auto;
}
.scanned-summary {
    font-size: 13px;
    color: #666;
}
.camera-note {
    font-size: 12px;
    color: #777;
}
</style>

<div class="content-wrapper">
    <section class="content-header">
        <h1>Multiple Device Transfer by Scan</h1>
    </section>

    <section class="content">
        <?php if ($error): ?>
            <div class="alert alert-danger alert-dismissible">
                <button type="button" class="close" data-dismiss="alert">&times;</button>
                <?php echo htmlspecialchars($error); ?>
            </div>
        <?php endif; ?>

        <?php if ($success): ?>
            <div class="alert alert-success alert-dismissible">
                <button type="button" class="close" data-dismiss="alert">&times;</button>
                <?php echo htmlspecialchars($success); ?>
            </div>
        <?php endif; ?>

        <form method="post" id="transferForm">
            <div class="box box-primary">
                <div class="box-header with-border">
                    <h3 class="box-title">Transfer Details</h3>
                </div>
                <div class="box-body">
                    <div class="row">
                        <div class="col-md-4">
                            <div class="form-group">
                                <label>Sending Technician</label>
                                <select name="from_technician_id" id="from_technician_id" class="form-control">
                                    <option value="">Store / Unassigned / No Sender</option>
                                    <?php foreach ($technicians as $tech): ?>
                                        <option value="<?php echo (int)$tech['id']; ?>">
                                            <?php echo htmlspecialchars($tech['full_name']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <p class="help-block">Weka sender kama unahamisha kutoka kwa fundi. Acha wazi kama ni kutoka store/unassigned.</p>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="form-group">
                                <label>Receiving Technician</label>
                                <select name="to_technician_id" id="to_technician_id" class="form-control" required>
                                    <option value="">Select Receiver</option>
                                    <?php foreach ($technicians as $tech): ?>
                                        <option value="<?php echo (int)$tech['id']; ?>">
                                            <?php echo htmlspecialchars($tech['full_name']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="form-group">
                                <label>Notes</label>
                                <input type="text" name="notes" class="form-control" placeholder="Optional notes">
                            </div>
                        </div>

                        <div class="col-md-12">
                            <div class="form-group">
                                <label>Scan / Enter IMEI</label>
                                <div class="input-group">
                                    <input type="text" id="scan_imei" class="form-control" placeholder="Scan IMEI here and press Enter">
                                    <span class="input-group-btn">
                                        <button type="button" id="startCameraBtn" class="btn btn-primary">
                                            <i class="fa fa-camera"></i> Start Camera Scan
                                        </button>
                                        <button type="button" id="stopCameraBtn" class="btn btn-danger" style="display:none;">
                                            <i class="fa fa-stop"></i> Stop Camera
                                        </button>
                                    </span>
                                </div>
                                <p class="help-block">Scanner atasafisha format kama <code>IMEI:863874087053470</code> na atatafuta namba tu.</p>
                                <p class="camera-note">Kwa barcode kama ya sticker ya IMEI, tumia mwanga mzuri na weka barcode straight ndani ya box ya scan.</p>
                            </div>
                        </div>

                        <div class="col-md-12">
                            <div class="form-group">
                                <label>Paste / Scan Multiple IMEIs</label>
                                <textarea id="bulk_imeis" class="form-control" rows="4" placeholder="Bandika IMEI nyingi hapa. Mfano: moja kila line, au zikitenganishwa kwa comma / semicolon / nafasi"></textarea>
                                <br>
                                <button type="button" id="processBulkBtn" class="btn btn-info">
                                    <i class="fa fa-list"></i> Process Multiple IMEIs
                                </button>
                            </div>
                        </div>

                        <div class="col-md-12" id="cameraSection" style="display:none;">
                            <div class="box box-default">
                                <div class="box-header with-border">
                                    <h3 class="box-title">Camera Scanner</h3>
                                </div>
                                <div class="box-body">
                                    <div id="reader"></div>
                                </div>
                            </div>
                        </div>

                        <div class="col-md-12">
                            <p class="scanned-summary">
                                Scanned devices will appear below. Duplicate IMEIs are ignored.
                            </p>
                        </div>
                    </div>
                </div>
            </div>

            <div class="box box-info">
                <div class="box-header with-border">
                    <h3 class="box-title">Scanned Devices</h3>
                </div>
                <div class="box-body table-responsive">
                    <table class="table table-bordered table-striped" id="scannedTable">
                        <thead>
                            <tr>
                                <th>#</th>
                                <th>IMEI</th>
                                <th>Device</th>
                                <th>SIM</th>
                                <th>Plate</th>
                                <th>Current Holder</th>
                                <th>Status</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                    </table>
                </div>
                <div class="box-footer">
                    <button type="submit" name="save_transfer" class="btn btn-success">
                        <i class="fa fa-exchange"></i> Process Devices
                    </button>
                </div>
            </div>
        </form>
    </section>
</div>

<script src="../bower_components/jquery/dist/jquery.min.js"></script>
<script src="../bower_components/datatables.net/js/jquery.dataTables.min.js"></script>
<script src="../bower_components/datatables.net-bs/js/dataTables.bootstrap.min.js"></script>
<script src="https://unpkg.com/html5-qrcode" type="text/javascript"></script>

<script>
$(function () {
    let scannedMap = {};
    let html5QrCode = null;
    let cameraRunning = false;

    const dataTable = $('#scannedTable').DataTable({
        paging: true,
        searching: true,
        ordering: true,
        info: true,
        autoWidth: false
    });

    function cleanScannedImei(rawText) {
        let text = String(rawText || '').trim();
        text = text.replace(/imei\s*[:\-]?\s*/i, '');
        text = text.replace(/[^\d]/g, '');

        const match = text.match(/\d{14,16}/);
        return match ? match[0] : text;
    }

    function normalizeImeiList(text) {
        return text
            .split(/[\n,\s;]+/)
            .map(v => cleanScannedImei(v))
            .filter(v => v !== '');
    }

    function renderRows() {
        dataTable.clear();

        let i = 1;
        Object.keys(scannedMap).forEach(function(key) {
            const d = scannedMap[key];
            dataTable.row.add([
                i++,
                d.imei_no || '',
                d.device_name || '',
                d.simcard_no || '',
                d.plate_no || '',
                d.holder_name || '',
                d.status || '',
                `
                <button type="button" class="btn btn-danger btn-sm remove-row" data-key="${key}">
                    <i class="fa fa-trash"></i>
                </button>
                <input type="hidden" name="device_ids[]" value="${d.id}">
                <input type="hidden" name="imeis[]" value="${d.imei_no || ''}">
                `
            ]);
        });

        dataTable.draw(false);
    }

    function addDeviceByImei(imei) {
        imei = cleanScannedImei(imei);
        if (!imei) return;

        $.ajax({
            url: '',
            type: 'POST',
            dataType: 'json',
            data: {
                ajax_scan_imei: imei,
                from_technician_id: $('#from_technician_id').val() || 0
            },
            success: function(response) {
                if (response.success && response.device) {
                    const d = response.device;

                    if (!scannedMap[d.id]) {
                        scannedMap[d.id] = d;
                        renderRows();
                    }
                } else {
                    alert(response.message || ('Device not found for IMEI: ' + imei));
                }
            },
            error: function() {
                alert('Failed to scan IMEI: ' + imei);
            }
        });
    }

    $('#scan_imei').on('keypress', function(e) {
        if (e.which !== 13) return;
        e.preventDefault();

        const imei = $(this).val().trim();
        addDeviceByImei(imei);
        $(this).val('');
    });

    $('#processBulkBtn').on('click', function() {
        const raw = $('#bulk_imeis').val().trim();
        if (!raw) {
            alert('Paste IMEIs first.');
            return;
        }

        const imeis = normalizeImeiList(raw);
        if (!imeis.length) {
            alert('No valid IMEIs found.');
            return;
        }

        imeis.forEach(function(imei) {
            addDeviceByImei(imei);
        });

        $('#bulk_imeis').val('');
    });

    $(document).on('click', '.remove-row', function() {
        const key = $(this).data('key');
        delete scannedMap[key];
        renderRows();
    });

    function onScanSuccess(decodedText) {
        const imei = cleanScannedImei(decodedText);
        if (imei) {
            addDeviceByImei(imei);
        }
    }

    function getScannerConfig() {
        return {
            fps: 10,
            qrbox: { width: 280, height: 120 },
            aspectRatio: 1.7778,
            experimentalFeatures: {
                useBarCodeDetectorIfSupported: true
            },
            formatsToSupport: [
                Html5QrcodeSupportedFormats.CODE_128,
                Html5QrcodeSupportedFormats.CODE_39,
                Html5QrcodeSupportedFormats.CODE_93,
                Html5QrcodeSupportedFormats.EAN_13,
                Html5QrcodeSupportedFormats.EAN_8,
                Html5QrcodeSupportedFormats.UPC_A,
                Html5QrcodeSupportedFormats.UPC_E
            ]
        };
    }

    function startBackCamera() {
        html5QrCode = new Html5Qrcode("reader");
        const config = getScannerConfig();

        html5QrCode.start(
            { facingMode: { exact: "environment" } },
            config,
            onScanSuccess,
            function() {}
        ).then(() => {
            cameraRunning = true;
        }).catch(() => {
            Html5Qrcode.getCameras().then(cameras => {
                if (!cameras || !cameras.length) {
                    alert('No camera found.');
                    $('#cameraSection').hide();
                    $('#startCameraBtn').show();
                    $('#stopCameraBtn').hide();
                    return;
                }

                let backCamera = cameras.find(cam =>
                    /back|rear|environment/i.test(cam.label || '')
                );

                let cameraId = backCamera ? backCamera.id : cameras[cameras.length - 1].id;

                html5QrCode.start(
                    cameraId,
                    config,
                    onScanSuccess,
                    function() {}
                ).then(() => {
                    cameraRunning = true;
                }).catch(() => {
                    alert('Failed to start camera scanner.');
                    $('#cameraSection').hide();
                    $('#startCameraBtn').show();
                    $('#stopCameraBtn').hide();
                });
            }).catch(() => {
                alert('Unable to access camera.');
                $('#cameraSection').hide();
                $('#startCameraBtn').show();
                $('#stopCameraBtn').hide();
            });
        });
    }

    $('#startCameraBtn').on('click', function() {
        if (cameraRunning) return;

        $('#cameraSection').show();
        $('#startCameraBtn').hide();
        $('#stopCameraBtn').show();

        startBackCamera();
    });

    $('#stopCameraBtn').on('click', function() {
        if (html5QrCode && cameraRunning) {
            html5QrCode.stop().then(() => {
                cameraRunning = false;
                $('#cameraSection').hide();
                $('#startCameraBtn').show();
                $('#stopCameraBtn').hide();
            }).catch(() => {
                cameraRunning = false;
                $('#cameraSection').hide();
                $('#startCameraBtn').show();
                $('#stopCameraBtn').hide();
            });
        } else {
            $('#cameraSection').hide();
            $('#startCameraBtn').show();
            $('#stopCameraBtn').hide();
        }
    });
});
</script>

<?php include "../includes/footer.php"; ?>