<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";

$pageTitle = "Create Invoice For Technician";
$error = '';
$success = '';

$adminId = (int)($_SESSION['user_id'] ?? 0);
if ($adminId <= 0) {
    die("Invalid session.");
}

/*
|--------------------------------------------------------------------------
| HELPERS
|--------------------------------------------------------------------------
*/
function normalize_text($value)
{
    return trim((string)$value);
}

function find_open_allocation(PDO $pdo, int $deviceId, int $technicianId = 0)
{
    if ($technicianId > 0) {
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
    } else {
        $stmt = $pdo->prepare("
            SELECT *
            FROM device_allocations
            WHERE device_id = ?
              AND allocation_status = 'allocated'
            ORDER BY id DESC
            LIMIT 1
        ");
        $stmt->execute([$deviceId]);
    }

    return $stmt->fetch(PDO::FETCH_ASSOC);
}

function fetch_device_by_id(PDO $pdo, int $deviceId)
{
    $stmt = $pdo->prepare("
        SELECT
            d.id,
            d.device_name,
            d.imei_no,
            d.simcard_no,
            d.plate_no,
            d.selling_price,
            d.status,
            d.current_holder_type,
            d.current_holder_id,
            holder.full_name AS holder_name
        FROM devices d
        LEFT JOIN users holder ON d.current_holder_id = holder.id
        WHERE d.id = ?
          AND d.status IN ('assigned', 'in_store')
        LIMIT 1
    ");
    $stmt->execute([$deviceId]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

function fetch_device_by_imei(PDO $pdo, string $imei)
{
    $stmt = $pdo->prepare("
        SELECT
            d.id,
            d.device_name,
            d.imei_no,
            d.simcard_no,
            d.plate_no,
            d.selling_price,
            d.status,
            d.current_holder_type,
            d.current_holder_id,
            holder.full_name AS holder_name
        FROM devices d
        LEFT JOIN users holder ON d.current_holder_id = holder.id
        WHERE TRIM(d.imei_no) = TRIM(?)
          AND d.status IN ('assigned', 'in_store')
        LIMIT 1
    ");
    $stmt->execute([$imei]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

/*
|--------------------------------------------------------------------------
| AJAX DEVICE FETCH BY ID OR IMEI
|--------------------------------------------------------------------------
*/
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_fetch_device'])) {
    header('Content-Type: application/json');

    $deviceId = (int)($_POST['ajax_device_id'] ?? 0);
    $imei = normalize_text($_POST['ajax_imei_no'] ?? '');

    try {
        $device = null;

        if ($deviceId > 0) {
            $device = fetch_device_by_id($pdo, $deviceId);
        } elseif ($imei !== '') {
            $device = fetch_device_by_imei($pdo, $imei);
        }

        if (!$device) {
            echo json_encode(['success' => false]);
            exit;
        }

        echo json_encode([
            'success' => true,
            'device' => $device
        ]);
        exit;

    } catch (Exception $e) {
        echo json_encode(['success' => false]);
        exit;
    }
}

/*
|--------------------------------------------------------------------------
| SAVE INVOICE
|--------------------------------------------------------------------------
*/
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_invoice'])) {
    $customer_id = (int)($_POST['customer_id'] ?? 0);
    $technician_id = (int)($_POST['technician_id'] ?? 0);
    $sales_person_id = !empty($_POST['sales_person_id']) ? (int)$_POST['sales_person_id'] : null;
    $invoice_date = normalize_text($_POST['invoice_date'] ?? date('Y-m-d'));
    $due_date = normalize_text($_POST['due_date'] ?? '');
    $invoice_note = normalize_text($_POST['invoice_note'] ?? '');

    $device_ids   = $_POST['device_id'] ?? [];
    $descriptions = $_POST['description'] ?? [];
    $plate_nos    = $_POST['plate_no'] ?? [];
    $simcards     = $_POST['simcard_no'] ?? [];
    $imeis        = $_POST['imei_no'] ?? [];
    $prices       = $_POST['unit_price'] ?? [];

    if ($customer_id <= 0) {
        $error = "Customer is required.";
    } elseif ($technician_id <= 0) {
        $error = "Technician is required.";
    } elseif ((empty($device_ids) || !is_array($device_ids)) && (empty($imeis) || !is_array($imeis))) {
        $error = "Add at least one invoice item.";
    } else {
        try {
            $pdo->beginTransaction();

            // customer
            $stmt = $pdo->prepare("
                SELECT id, customer_name
                FROM customers
                WHERE id = ?
                LIMIT 1
            ");
            $stmt->execute([$customer_id]);
            $customer = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$customer) {
                throw new Exception("Invalid customer selected.");
            }

            // technician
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
            $selectedTechnician = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$selectedTechnician) {
                throw new Exception("Invalid technician selected.");
            }

            // sales person = any active user
            if (!empty($sales_person_id)) {
                $stmt = $pdo->prepare("
                    SELECT id, full_name
                    FROM users
                    WHERE id = ?
                      AND status = 'active'
                    LIMIT 1
                ");
                $stmt->execute([$sales_person_id]);
                $salesUser = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$salesUser) {
                    throw new Exception("Invalid sales person selected.");
                }
            }

            $validatedItems = [];
            $subtotal = 0;
            $transferLogs = [];

            $maxRows = max(count($device_ids), count($imeis));

            for ($index = 0; $index < $maxRows; $index++) {
                $deviceId = (int)($device_ids[$index] ?? 0);
                $description = normalize_text($descriptions[$index] ?? '');
                $plateNo     = normalize_text($plate_nos[$index] ?? '');
                $simcardNo   = normalize_text($simcards[$index] ?? '');
                $imeiNo      = normalize_text($imeis[$index] ?? '');
                $unitPrice   = (float)($prices[$index] ?? 0);

                $device = null;

                if ($deviceId > 0) {
                    $device = fetch_device_by_id($pdo, $deviceId);
                } elseif ($imeiNo !== '') {
                    $device = fetch_device_by_imei($pdo, $imeiNo);
                }

                if (!$device) {
                    continue;
                }

                $deviceId = (int)$device['id'];
                $oldHolderId = !empty($device['current_holder_id']) ? (int)$device['current_holder_id'] : 0;
                $oldHolderType = $device['current_holder_type'] ?? 'store';
                $oldHolderName = $device['holder_name'] ?? 'Store';

                /*
                |--------------------------------------------------------------------------
                | REALLOCATE DEVICE TO SELECTED TECHNICIAN IF NEEDED
                |--------------------------------------------------------------------------
                */
                if ($oldHolderType === 'technician' && $oldHolderId > 0 && $oldHolderId !== $technician_id) {
                    // close old allocation
                    $stmt = $pdo->prepare("
                        UPDATE device_allocations
                        SET allocation_status = 'closed',
                            closed_at = NOW(),
                            notes = CONCAT(COALESCE(notes,''), ' | Closed by admin during invoice creation')
                        WHERE device_id = ?
                          AND technician_id = ?
                          AND allocation_status = 'allocated'
                    ");
                    $stmt->execute([$deviceId, $oldHolderId]);

                    // new allocation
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
                        $deviceId,
                        $technician_id,
                        $adminId,
                        'Admin reassigned device from ' . $oldHolderName . ' to ' . $selectedTechnician['full_name'] . ' during invoice creation'
                    ]);

                    // update device holder
                    $stmt = $pdo->prepare("
                        UPDATE devices
                        SET current_holder_type = 'technician',
                            current_holder_id = ?,
                            status = 'assigned',
                            updated_at = NOW()
                        WHERE id = ?
                    ");
                    $stmt->execute([$technician_id, $deviceId]);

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
                            ?, 'transfer', ?, ?, 'assigned', 'assigned', ?, NOW(), ?, ?
                        )
                    ");
                    $stmt->execute([
                        $deviceId,
                        'technician:' . $oldHolderId,
                        'technician:' . $technician_id,
                        $technician_id,
                        $adminId,
                        'Device moved from ' . $oldHolderName . ' to ' . $selectedTechnician['full_name'] . ' during admin invoice creation'
                    ]);

                    $transferLogs[] = [
                        'device_id' => $deviceId,
                        'from_technician_id' => $oldHolderId,
                        'to_technician_id' => $technician_id,
                        'message' => 'Device IMEI ' . $device['imei_no'] . ' moved from ' . $oldHolderName . ' to ' . $selectedTechnician['full_name'] . ' during admin invoice creation.'
                    ];
                }

                /*
                |--------------------------------------------------------------------------
                | FROM STORE TO SELECTED TECHNICIAN
                |--------------------------------------------------------------------------
                */
                if ($device['status'] === 'in_store' || $oldHolderType === 'store') {
                    $existingAlloc = find_open_allocation($pdo, $deviceId, $technician_id);

                    if (!$existingAlloc) {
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
                            $deviceId,
                            $technician_id,
                            $adminId,
                            'Allocated from store to ' . $selectedTechnician['full_name'] . ' during admin invoice creation'
                        ]);
                    }

                    $stmt = $pdo->prepare("
                        UPDATE devices
                        SET current_holder_type = 'technician',
                            current_holder_id = ?,
                            status = 'assigned',
                            updated_at = NOW()
                        WHERE id = ?
                    ");
                    $stmt->execute([$technician_id, $deviceId]);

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
                            ?, 'transfer', 'store', ?, 'in_store', 'assigned', ?, NOW(), ?, ?
                        )
                    ");
                    $stmt->execute([
                        $deviceId,
                        'technician:' . $technician_id,
                        $technician_id,
                        $adminId,
                        'Device allocated from store to ' . $selectedTechnician['full_name'] . ' during admin invoice creation'
                    ]);
                }

                /*
                |--------------------------------------------------------------------------
                | SAME TECHNICIAN BUT NO OPEN ALLOCATION
                |--------------------------------------------------------------------------
                */
                if ($oldHolderType === 'technician' && $oldHolderId === $technician_id) {
                    $existingAlloc = find_open_allocation($pdo, $deviceId, $technician_id);
                    if (!$existingAlloc) {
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
                            $deviceId,
                            $technician_id,
                            $adminId,
                            'Allocation restored during admin invoice creation'
                        ]);
                    }
                }

                if ($description === '') {
                    $description = $device['device_name'];
                }
                if ($imeiNo === '') {
                    $imeiNo = $device['imei_no'];
                }
                if ($simcardNo === '') {
                    $simcardNo = $device['simcard_no'];
                }
                if ($plateNo === '') {
                    $plateNo = $device['plate_no'];
                }
                if ($unitPrice <= 0) {
                    $unitPrice = (float)$device['selling_price'];
                }

                $lineTotal = $unitPrice;
                $subtotal += $lineTotal;

                $validatedItems[] = [
                    'device_id'   => $deviceId,
                    'description' => $description,
                    'plate_no'    => $plateNo !== '' ? $plateNo : null,
                    'simcard_no'  => $simcardNo !== '' ? $simcardNo : null,
                    'imei_no'     => $imeiNo !== '' ? $imeiNo : null,
                    'unit_price'  => $unitPrice,
                    'line_total'  => $lineTotal
                ];
            }

            if (empty($validatedItems)) {
                throw new Exception("No valid devices selected.");
            }

            $discountAmount = 0;
            $taxAmount = 0;
            $totalAmount = $subtotal;
            $paidAmount = 0;
            $balanceAmount = $totalAmount;
            $invoiceNo = 'INV-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -5));

            $stmt = $pdo->prepare("
                INSERT INTO invoices (
                    invoice_no,
                    customer_id,
                    created_by,
                    technician_id,
                    sales_person_id,
                    invoice_date,
                    due_date,
                    subtotal,
                    discount_amount,
                    tax_amount,
                    total_amount,
                    paid_amount,
                    balance_amount,
                    payment_status,
                    invoice_status,
                    notes,
                    submitted_by,
                    submitted_at,
                    created_at,
                    updated_at
                ) VALUES (
                    ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'unpaid', 'pending_approval', ?, ?, NOW(), NOW(), NOW()
                )
            ");
            $stmt->execute([
                $invoiceNo,
                $customer_id,
                $adminId,
                $technician_id,
                $sales_person_id,
                $invoice_date,
                $due_date !== '' ? $due_date : null,
                $subtotal,
                $discountAmount,
                $taxAmount,
                $totalAmount,
                $paidAmount,
                $balanceAmount,
                $invoice_note !== '' ? $invoice_note : null,
                $adminId
            ]);

            $invoiceId = (int)$pdo->lastInsertId();

            $stmtItem = $pdo->prepare("
                INSERT INTO invoice_items (
                    invoice_id,
                    device_id,
                    description,
                    plate_no,
                    simcard_no,
                    imei_no,
                    unit_price,
                    line_total,
                    created_at,
                    updated_at
                ) VALUES (
                    ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW()
                )
            ");

            foreach ($validatedItems as $item) {
                $stmtItem->execute([
                    $invoiceId,
                    $item['device_id'],
                    $item['description'],
                    $item['plate_no'],
                    $item['simcard_no'],
                    $item['imei_no'],
                    $item['unit_price'],
                    $item['line_total']
                ]);
            }

            /*
            |--------------------------------------------------------------------------
            | SAVE TRANSFER NOTIFICATIONS
            |--------------------------------------------------------------------------
            */
            if (!empty($transferLogs)) {
                $stmtNotify = $pdo->prepare("
                    INSERT INTO device_transfer_notifications (
                        device_id,
                        from_technician_id,
                        to_technician_id,
                        invoice_id,
                        message,
                        is_read,
                        created_by,
                        created_at
                    ) VALUES (
                        ?, ?, ?, ?, ?, 0, ?, NOW()
                    )
                ");

                foreach ($transferLogs as $log) {
                    $stmtNotify->execute([
                        $log['device_id'],
                        $log['from_technician_id'],
                        $log['to_technician_id'],
                        $invoiceId,
                        $log['message'],
                        $adminId
                    ]);
                }
            }

            $pdo->commit();
            $success = "Invoice created successfully for technician " . htmlspecialchars($selectedTechnician['full_name']) . ". Invoice No: " . htmlspecialchars($invoiceNo);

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
| FETCH DATA FOR SEARCH
|--------------------------------------------------------------------------
*/
$customers = [];
$technicians = [];
$salesPeople = [];
$devices = [];

$stmt = $pdo->query("
    SELECT id, customer_name, phone
    FROM customers
    ORDER BY customer_name ASC
");
$customers = $stmt->fetchAll(PDO::FETCH_ASSOC);

$stmt = $pdo->query("
    SELECT u.id, u.full_name
    FROM users u
    LEFT JOIN roles r ON u.role_id = r.id
    WHERE LOWER(r.role_name) = 'technician'
      AND u.status = 'active'
    ORDER BY u.full_name ASC
");
$technicians = $stmt->fetchAll(PDO::FETCH_ASSOC);

/* sales person = users wote active */
$stmt = $pdo->query("
    SELECT id, full_name, username
    FROM users
    WHERE status = 'active'
    ORDER BY full_name ASC
");
$salesPeople = $stmt->fetchAll(PDO::FETCH_ASSOC);

$stmt = $pdo->query("
    SELECT
        d.id,
        d.device_name,
        d.imei_no,
        d.simcard_no,
        d.plate_no,
        d.selling_price,
        d.current_holder_type,
        d.current_holder_id,
        holder.full_name AS holder_name
    FROM devices d
    LEFT JOIN users holder ON d.current_holder_id = holder.id
    WHERE d.status IN ('assigned', 'in_store')
    ORDER BY d.id DESC
");
$devices = $stmt->fetchAll(PDO::FETCH_ASSOC);

include "../includes/header.php";
include "../includes/sidebar.php";
?>

<style>
.datalist-input {
    width: 100%;
}
.small-help {
    font-size: 12px;
    color: #666;
    margin-top: 4px;
}
</style>

<div class="content-wrapper">
    <section class="content-header">
        <h1>Create Invoice For Technician</h1>
    </section>

    <section class="content">
        <?php if ($error): ?>
            <div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>

        <?php if ($success): ?>
            <div class="alert alert-success"><?php echo $success; ?></div>
        <?php endif; ?>

        <form method="post" id="invoiceForm">
            <div class="box box-primary">
                <div class="box-header with-border">
                    <h3 class="box-title">Invoice Information</h3>
                </div>

                <div class="box-body">
                    <div class="row">
                        <div class="col-md-3">
                            <div class="form-group">
                                <label>Technician</label>
                                <input list="technicianList" id="technician_search" class="form-control datalist-input" placeholder="Search technician" autocomplete="off" required>
                                <datalist id="technicianList">
                                    <?php foreach ($technicians as $tech): ?>
                                        <option value="<?php echo htmlspecialchars($tech['full_name']); ?>"></option>
                                    <?php endforeach; ?>
                                </datalist>
                                <input type="hidden" name="technician_id" id="technician_id">
                            </div>
                        </div>

                        <div class="col-md-3">
                            <div class="form-group">
                                <label>Customer</label>
                                <input list="customerList" id="customer_search" class="form-control datalist-input" placeholder="Search customer" autocomplete="off" required>
                                <datalist id="customerList">
                                    <?php foreach ($customers as $customer): ?>
                                        <option value="<?php echo htmlspecialchars($customer['customer_name'] . (!empty($customer['phone']) ? ' - ' . $customer['phone'] : '')); ?>"></option>
                                    <?php endforeach; ?>
                                </datalist>
                                <input type="hidden" name="customer_id" id="customer_id">
                            </div>
                        </div>

                        <div class="col-md-3">
                            <div class="form-group">
                                <label>Sales Person</label>
                                <input list="salesList" id="sales_search" class="form-control datalist-input" placeholder="Search user" autocomplete="off">
                                <datalist id="salesList">
                                    <?php foreach ($salesPeople as $sales): ?>
                                        <option value="<?php echo htmlspecialchars($sales['full_name'] . ' | ' . $sales['username']); ?>"></option>
                                    <?php endforeach; ?>
                                </datalist>
                                <input type="hidden" name="sales_person_id" id="sales_person_id">
                            </div>
                        </div>

                        <div class="col-md-2">
                            <div class="form-group">
                                <label>Invoice Date</label>
                                <input type="date" name="invoice_date" class="form-control" value="<?php echo date('Y-m-d'); ?>" required>
                            </div>
                        </div>

                        <div class="col-md-1">
                            <div class="form-group">
                                <label>Due Date</label>
                                <input type="date" name="due_date" class="form-control">
                            </div>
                        </div>

                        <div class="col-md-12">
                            <div class="form-group">
                                <label>Note</label>
                                <textarea name="invoice_note" class="form-control" rows="3" placeholder="Optional note"></textarea>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="box box-default">
                <div class="box-header with-border">
                    <h3 class="box-title">Invoice Items</h3>
                    <div class="box-tools pull-right">
                        <button type="button" class="btn btn-primary btn-sm" id="addRowBtn">
                            <i class="fa fa-plus"></i> Add Item
                        </button>
                    </div>
                </div>

                <div class="box-body table-responsive">
                    <table class="table table-bordered" id="itemsTable">
                        <thead>
                            <tr>
                                <th style="width:290px;">IMEI No</th>
                                <th>Description</th>
                                <th style="width:150px;">Plate No</th>
                                <th style="width:150px;">SIM Card</th>
                                <th style="width:120px;">Price</th>
                                <th style="width:80px;">Remove</th>
                            </tr>
                        </thead>
                        <tbody id="invoiceItemsBody">
                            <tr>
                                <td>
                                    <input list="deviceList" class="form-control device-search" placeholder="Search or paste IMEI" autocomplete="off" required>
                                    <input type="hidden" name="device_id[]" class="device-id-input">
                                    <input type="text" name="imei_no[]" class="form-control imei-input" style="margin-top:6px;" placeholder="Or type/paste exact IMEI">
                                    <div class="small-help holder-info"></div>
                                </td>
                                <td><input type="text" name="description[]" class="form-control description-input" required></td>
                                <td><input type="text" name="plate_no[]" class="form-control plate-input"></td>
                                <td><input type="text" name="simcard_no[]" class="form-control sim-input"></td>
                                <td><input type="number" step="0.01" min="0" name="unit_price[]" class="form-control price-input" required></td>
                                <td class="text-center">
                                    <button type="button" class="btn btn-danger btn-sm removeRowBtn">
                                        <i class="fa fa-trash"></i>
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                        <tfoot>
                            <tr>
                                <th colspan="4" style="text-align:right;">Total</th>
                                <th><input type="text" id="grandTotal" class="form-control" readonly></th>
                                <th></th>
                            </tr>
                        </tfoot>
                    </table>

                    <datalist id="deviceList">
                        <?php foreach ($devices as $device): ?>
                            <option value="<?php
                                echo htmlspecialchars(
                                    $device['imei_no'] . ' | ' .
                                    ($device['device_name'] ?? '-') . ' | Holder: ' .
                                    ($device['holder_name'] ?? 'Store')
                                );
                            ?>"></option>
                        <?php endforeach; ?>
                    </datalist>
                </div>

                <div class="box-footer">
                    <button type="submit" name="save_invoice" class="btn btn-success">
                        <i class="fa fa-save"></i> Save Invoice
                    </button>
                </div>
            </div>
        </form>
    </section>
</div>

<script src="../bower_components/jquery/dist/jquery.min.js"></script>
<script>
const customersData = <?php
echo json_encode(array_map(function($c){
    return [
        'id' => (int)$c['id'],
        'label' => $c['customer_name'] . (!empty($c['phone']) ? ' - ' . $c['phone'] : '')
    ];
}, $customers));
?>;

const techniciansData = <?php
echo json_encode(array_map(function($t){
    return [
        'id' => (int)$t['id'],
        'label' => $t['full_name']
    ];
}, $technicians));
?>;

const salesData = <?php
echo json_encode(array_map(function($s){
    return [
        'id' => (int)$s['id'],
        'label' => $s['full_name'] . ' | ' . $s['username']
    ];
}, $salesPeople));
?>;

const devicesData = <?php
echo json_encode(array_map(function($d){
    return [
        'id' => (int)$d['id'],
        'label' => $d['imei_no'] . ' | ' . ($d['device_name'] ?? '-') . ' | Holder: ' . ($d['holder_name'] ?? 'Store'),
        'device_name' => $d['device_name'] ?? '',
        'imei_no' => $d['imei_no'] ?? '',
        'simcard_no' => $d['simcard_no'] ?? '',
        'plate_no' => $d['plate_no'] ?? '',
        'selling_price' => (float)($d['selling_price'] ?? 0),
        'holder_name' => $d['holder_name'] ?? 'Store'
    ];
}, $devices));
?>;

function matchDatalistValue(data, value) {
    value = (value || '').trim();
    return data.find(item => item.label === value) || null;
}

function bindMainSearches() {
    $('#customer_search').on('change input', function () {
        const matched = matchDatalistValue(customersData, $(this).val());
        $('#customer_id').val(matched ? matched.id : '');
    });

    $('#technician_search').on('change input', function () {
        const matched = matchDatalistValue(techniciansData, $(this).val());
        $('#technician_id').val(matched ? matched.id : '');
    });

    $('#sales_search').on('change input', function () {
        const matched = matchDatalistValue(salesData, $(this).val());
        $('#sales_person_id').val(matched ? matched.id : '');
    });
}

function recalcTotal() {
    let total = 0;
    $('.price-input').each(function () {
        total += parseFloat($(this).val()) || 0;
    });
    $('#grandTotal').val(total.toFixed(2));
}

function fillRowFromDevice(currentRow, device) {
    currentRow.find('.device-id-input').val(device.id);
    currentRow.find('.description-input').val(device.device_name || '');
    currentRow.find('.plate-input').val(device.plate_no || '');
    currentRow.find('.sim-input').val(device.simcard_no || '');
    currentRow.find('.imei-input').val(device.imei_no || '');
    currentRow.find('.price-input').val(parseFloat(device.selling_price || 0).toFixed(2));
    currentRow.find('.holder-info').text('Current holder: ' + (device.holder_name || 'Store'));
    recalcTotal();
}

function fetchDeviceByAjax(currentRow, payload) {
    $.ajax({
        url: '',
        type: 'POST',
        dataType: 'json',
        data: payload,
        success: function (response) {
            if (response.success && response.device) {
                fillRowFromDevice(currentRow, response.device);
            }
        }
    });
}

function bindDeviceRows(row) {
    row.find('.device-search').off('change input').on('change input', function () {
        const matched = matchDatalistValue(devicesData, $(this).val());
        const currentRow = $(this).closest('tr');

        if (!matched) {
            return;
        }

        fetchDeviceByAjax(currentRow, {
            ajax_fetch_device: 1,
            ajax_device_id: matched.id
        });
    });

    row.find('.imei-input').off('change blur').on('change blur', function () {
        const imei = ($(this).val() || '').trim();
        const currentRow = $(this).closest('tr');

        if (!imei) {
            return;
        }

        fetchDeviceByAjax(currentRow, {
            ajax_fetch_device: 1,
            ajax_imei_no: imei
        });
    });
}

$(function () {
    bindMainSearches();
    bindDeviceRows($('#invoiceItemsBody tr'));

    $('#addRowBtn').on('click', function () {
        const row = `
            <tr>
                <td>
                    <input list="deviceList" class="form-control device-search" placeholder="Search or paste IMEI" autocomplete="off" required>
                    <input type="hidden" name="device_id[]" class="device-id-input">
                    <input type="text" name="imei_no[]" class="form-control imei-input" style="margin-top:6px;" placeholder="Or type/paste exact IMEI">
                    <div class="small-help holder-info"></div>
                </td>
                <td><input type="text" name="description[]" class="form-control description-input" required></td>
                <td><input type="text" name="plate_no[]" class="form-control plate-input"></td>
                <td><input type="text" name="simcard_no[]" class="form-control sim-input"></td>
                <td><input type="number" step="0.01" min="0" name="unit_price[]" class="form-control price-input" required></td>
                <td class="text-center">
                    <button type="button" class="btn btn-danger btn-sm removeRowBtn">
                        <i class="fa fa-trash"></i>
                    </button>
                </td>
            </tr>
        `;
        $('#invoiceItemsBody').append(row);
        bindDeviceRows($('#invoiceItemsBody tr:last'));
    });

    $(document).on('click', '.removeRowBtn', function () {
        if ($('#invoiceItemsBody tr').length > 1) {
            $(this).closest('tr').remove();
            recalcTotal();
        }
    });

    $(document).on('input', '.price-input', function () {
        recalcTotal();
    });

    $('#invoiceForm').on('submit', function (e) {
        if (!$('#customer_id').val()) {
            e.preventDefault();
            alert('Select valid customer from search list.');
            return;
        }

        if (!$('#technician_id').val()) {
            e.preventDefault();
            alert('Select valid technician from search list.');
            return;
        }

        let hasValidDevice = true;
        $('.device-id-input').each(function () {
            if (!$(this).val()) {
                hasValidDevice = false;
            }
        });

        if (!hasValidDevice) {
            e.preventDefault();
            alert('Each row must have a valid IMEI/device.');
            return;
        }
    });

    recalcTotal();
});
</script>

<?php include "../includes/footer.php"; ?>