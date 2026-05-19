<?php
require_once "../includes/auth.php";
requireRole(['technician']);
require_once "../config/db.php";

$pageTitle = "Edit Invoice";
$userId = (int)($_SESSION['user_id'] ?? 0);
$error = '';

$invoiceId = (int)($_GET['id'] ?? 0);
if ($invoiceId <= 0) {
    die('Invalid invoice ID.');
}

function moneyf($value)
{
    return number_format((float)$value, 2, '.', '');
}

$stmt = $pdo->prepare("
    SELECT i.*, c.customer_name
    FROM invoices i
    LEFT JOIN customers c ON c.id = i.customer_id
    WHERE i.id = ?
      AND i.technician_id = ?
    LIMIT 1
");
$stmt->execute([$invoiceId, $userId]);
$invoice = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$invoice) {
    die('Invoice not found or access denied.');
}

if (strtolower((string)($invoice['invoice_status'] ?? '')) === 'approved') {
    die('Approved invoice cannot be edited.');
}

$customers = [];
$salesUsers = [];
$devices = [];
$items = [];

try {
    $customers = $pdo->query("
        SELECT id, customer_name, phone, email, address
        FROM customers
        ORDER BY customer_name ASC
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

try {
    $salesUsers = $pdo->query("
        SELECT id, full_name
        FROM users
        WHERE status = 'active'
        ORDER BY full_name ASC
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

try {
    $stmt = $pdo->prepare("
        SELECT DISTINCT d.id, d.device_name, d.imei_no
        FROM devices d
        LEFT JOIN device_allocations da 
            ON da.device_id = d.id
           AND da.technician_id = ?
           AND da.allocation_status = 'allocated'
        WHERE da.id IS NOT NULL
           OR d.current_holder_id = ?
           OR d.id IN (
                SELECT device_id FROM invoice_items WHERE invoice_id = ?
           )
        ORDER BY d.device_name ASC
    ");
    $stmt->execute([$userId, $userId, $invoiceId]);
    $devices = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

try {
    $stmt = $pdo->prepare("
        SELECT *
        FROM invoice_items
        WHERE invoice_id = ?
        ORDER BY id ASC
    ");
    $stmt->execute([$invoiceId]);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

if (!$items) {
    $items[] = [
        'id' => 0,
        'item_type' => 'device',
        'device_id' => '',
        'description' => '',
        'qty' => 1,
        'unit_price' => 0,
        'line_total' => 0,
        'plate_no' => '',
        'simcard_no' => '',
        'imei_no' => ''
    ];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $invoice_date    = trim($_POST['invoice_date'] ?? '');
    $due_date        = trim($_POST['due_date'] ?? '');
    $customer_id     = (int)($_POST['customer_id'] ?? 0);
    $sales_person_id = (int)($_POST['sales_person_id'] ?? 0);
    $notes           = trim($_POST['notes'] ?? '');

    $item_ids        = $_POST['item_id'] ?? [];
    $item_types      = $_POST['item_type'] ?? [];
    $device_ids      = $_POST['device_id'] ?? [];
    $descriptions    = $_POST['description'] ?? [];
    $qtys            = $_POST['qty'] ?? [];
    $unit_prices     = $_POST['unit_price'] ?? [];
    $plate_nos       = $_POST['plate_no'] ?? [];
    $simcard_nos     = $_POST['simcard_no'] ?? [];
    $imei_nos        = $_POST['imei_no'] ?? [];

    if ($invoice_date === '' || $customer_id <= 0) {
        $error = 'Invoice date and customer are required.';
    } elseif (empty($descriptions)) {
        $error = 'At least one invoice item is required.';
    } else {
        try {
            $pdo->beginTransaction();

            $validItems = [];
            $subtotal = 0;

            for ($i = 0; $i < count($descriptions); $i++) {
                $itemId      = (int)($item_ids[$i] ?? 0);
                $itemType    = trim($item_types[$i] ?? 'device');
                $deviceId    = (int)($device_ids[$i] ?? 0);
                $description = trim($descriptions[$i] ?? '');
                $qty         = (float)($qtys[$i] ?? 0);
                $unitPrice   = (float)($unit_prices[$i] ?? 0);
                $plateNo     = trim($plate_nos[$i] ?? '');
                $simcardNo   = trim($simcard_nos[$i] ?? '');
                $imeiNo      = trim($imei_nos[$i] ?? '');

                if ($description === '' && $deviceId <= 0) {
                    continue;
                }

                if ($qty <= 0) {
                    $qty = 1;
                }

                if ($unitPrice < 0) {
                    $unitPrice = 0;
                }

                if ($description === '' && $deviceId > 0) {
                    foreach ($devices as $dev) {
                        if ((int)$dev['id'] === $deviceId) {
                            $description = $dev['device_name'];
                            if ($imeiNo === '') {
                                $imeiNo = $dev['imei_no'] ?? '';
                            }
                            break;
                        }
                    }
                }

                $lineTotal = $qty * $unitPrice;
                $subtotal += $lineTotal;

                $validItems[] = [
                    'id' => $itemId,
                    'item_type' => $itemType !== '' ? $itemType : 'device',
                    'device_id' => $deviceId > 0 ? $deviceId : null,
                    'description' => $description,
                    'qty' => $qty,
                    'unit_price' => $unitPrice,
                    'line_total' => $lineTotal,
                    'plate_no' => $plateNo,
                    'simcard_no' => $simcardNo,
                    'imei_no' => $imeiNo
                ];
            }

            if (empty($validItems)) {
                throw new Exception('Please enter at least one valid invoice item.');
            }

            $discountAmount = (float)($invoice['discount_amount'] ?? 0);
            $taxAmount      = (float)($invoice['tax_amount'] ?? 0);
            $paidAmount     = (float)($invoice['paid_amount'] ?? 0);

            $totalAmount = $subtotal - $discountAmount + $taxAmount;
            if ($totalAmount < 0) {
                $totalAmount = 0;
            }

            $balanceAmount = $totalAmount - $paidAmount;
            if ($balanceAmount < 0) {
                $balanceAmount = 0;
            }

            if ($paidAmount <= 0) {
                $paymentStatus = 'unpaid';
            } elseif ($balanceAmount > 0) {
                $paymentStatus = 'partial';
            } else {
                $paymentStatus = 'paid';
            }

            $stmt = $pdo->prepare("
                UPDATE invoices
                SET invoice_date = ?,
                    due_date = ?,
                    customer_id = ?,
                    sales_person_id = ?,
                    notes = ?,
                    subtotal = ?,
                    total_amount = ?,
                    balance_amount = ?,
                    payment_status = ?,
                    updated_at = NOW()
                WHERE id = ?
                  AND technician_id = ?
            ");
            $stmt->execute([
                $invoice_date,
                $due_date !== '' ? $due_date : null,
                $customer_id,
                $sales_person_id > 0 ? $sales_person_id : null,
                $notes,
                $subtotal,
                $totalAmount,
                $balanceAmount,
                $paymentStatus,
                $invoiceId,
                $userId
            ]);

            $existingStmt = $pdo->prepare("SELECT id FROM invoice_items WHERE invoice_id = ?");
            $existingStmt->execute([$invoiceId]);
            $existingIds = $existingStmt->fetchAll(PDO::FETCH_COLUMN);
            $keptIds = [];

            foreach ($validItems as $item) {
                if ((int)$item['id'] > 0) {
                    $keptIds[] = (int)$item['id'];

                    $stmt = $pdo->prepare("
                        UPDATE invoice_items
                        SET item_type = ?,
                            device_id = ?,
                            description = ?,
                            qty = ?,
                            unit_price = ?,
                            line_total = ?,
                            plate_no = ?,
                            simcard_no = ?,
                            imei_no = ?
                        WHERE id = ?
                          AND invoice_id = ?
                    ");
                    $stmt->execute([
                        $item['item_type'],
                        $item['device_id'],
                        $item['description'],
                        $item['qty'],
                        $item['unit_price'],
                        $item['line_total'],
                        $item['plate_no'],
                        $item['simcard_no'],
                        $item['imei_no'],
                        $item['id'],
                        $invoiceId
                    ]);
                } else {
                    $stmt = $pdo->prepare("
                        INSERT INTO invoice_items (
                            invoice_id,
                            item_type,
                            device_id,
                            description,
                            qty,
                            unit_price,
                            line_total,
                            plate_no,
                            simcard_no,
                            imei_no
                        ) VALUES (
                            ?, ?, ?, ?, ?, ?, ?, ?, ?, ?
                        )
                    ");
                    $stmt->execute([
                        $invoiceId,
                        $item['item_type'],
                        $item['device_id'],
                        $item['description'],
                        $item['qty'],
                        $item['unit_price'],
                        $item['line_total'],
                        $item['plate_no'],
                        $item['simcard_no'],
                        $item['imei_no']
                    ]);
                    $keptIds[] = (int)$pdo->lastInsertId();
                }
            }

            foreach ($existingIds as $existingId) {
                if (!in_array((int)$existingId, $keptIds, true)) {
                    $stmt = $pdo->prepare("DELETE FROM invoice_items WHERE id = ? AND invoice_id = ?");
                    $stmt->execute([(int)$existingId, $invoiceId]);
                }
            }

            $_SESSION['success'] = 'Invoice updated successfully.';
            $pdo->commit();

            header("Location: invoices.php");
            exit;
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = $e->getMessage();
        }
    }
}

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper">
    <section class="content-header">
        <h1>Edit Invoice</h1>
    </section>

    <section class="content">
        <?php if ($error): ?>
            <div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>

        <div class="box box-primary">
            <div class="box-header with-border">
                <h3 class="box-title">Edit Invoice: <?php echo htmlspecialchars($invoice['invoice_no']); ?></h3>
            </div>

            <form method="post" id="invoiceForm">
                <div class="box-body">
                    <div class="row">
                        <div class="col-md-3">
                            <div class="form-group">
                                <label>Invoice No</label>
                                <input type="text" class="form-control" value="<?php echo htmlspecialchars($invoice['invoice_no']); ?>" readonly>
                            </div>
                        </div>

                        <div class="col-md-3">
                            <div class="form-group">
                                <label>Invoice Date</label>
                                <input type="date" name="invoice_date" class="form-control" value="<?php echo htmlspecialchars($invoice['invoice_date']); ?>" required>
                            </div>
                        </div>

                        <div class="col-md-3">
                            <div class="form-group">
                                <label>Due Date</label>
                                <input type="date" name="due_date" class="form-control" value="<?php echo htmlspecialchars($invoice['due_date'] ?? ''); ?>">
                            </div>
                        </div>

                        <div class="col-md-3">
                            <div class="form-group">
                                <label>Customer</label>
                                <select name="customer_id" class="form-control" required>
                                    <option value="">Select Customer</option>
                                    <?php foreach ($customers as $customer): ?>
                                        <option value="<?php echo (int)$customer['id']; ?>" <?php echo ((int)$invoice['customer_id'] === (int)$customer['id']) ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($customer['customer_name']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="col-md-3">
                            <div class="form-group">
                                <label>Sales Person</label>
                                <select name="sales_person_id" class="form-control">
                                    <option value="">Select Sales Person</option>
                                    <?php foreach ($salesUsers as $user): ?>
                                        <option value="<?php echo (int)$user['id']; ?>" <?php echo ((int)$invoice['sales_person_id'] === (int)$user['id']) ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($user['full_name']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="col-md-3">
                            <div class="form-group">
                                <label>Paid Amount</label>
                                <input type="text" class="form-control" value="<?php echo moneyf($invoice['paid_amount'] ?? 0); ?>" readonly>
                            </div>
                        </div>

                        <div class="col-md-3">
                            <div class="form-group">
                                <label>Status</label>
                                <input type="text" class="form-control" value="<?php echo htmlspecialchars($invoice['invoice_status'] ?? ''); ?>" readonly>
                            </div>
                        </div>

                        <div class="col-md-12">
                            <div class="form-group">
                                <label>Notes</label>
                                <textarea name="notes" class="form-control" rows="3"><?php echo htmlspecialchars($invoice['notes'] ?? ''); ?></textarea>
                            </div>
                        </div>
                    </div>

                    <hr>
                    <h4>Invoice Items</h4>

                    <div class="table-responsive">
                        <table class="table table-bordered" id="itemsTable">
                            <thead>
                                <tr>
                                    <th style="width:120px;">Type</th>
                                    <th style="width:180px;">Device</th>
                                    <th>Description</th>
                                    <th style="width:90px;">Qty</th>
                                    <th style="width:120px;">Unit Price</th>
                                    <th style="width:130px;">Plate No</th>
                                    <th style="width:130px;">SIM No</th>
                                    <th style="width:160px;">IMEI No</th>
                                    <th style="width:120px;">Line Total</th>
                                    <th style="width:70px;">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($items as $item): ?>
                                    <tr>
                                        <td>
                                            <input type="hidden" name="item_id[]" value="<?php echo (int)($item['id'] ?? 0); ?>">
                                            <select name="item_type[]" class="form-control item-type">
                                                <option value="device" <?php echo (($item['item_type'] ?? '') === 'device') ? 'selected' : ''; ?>>Device</option>
                                                <option value="service" <?php echo (($item['item_type'] ?? '') === 'service') ? 'selected' : ''; ?>>Service</option>
                                                <option value="subscription" <?php echo (($item['item_type'] ?? '') === 'subscription') ? 'selected' : ''; ?>>Subscription</option>
                                                <option value="other" <?php echo (($item['item_type'] ?? '') === 'other') ? 'selected' : ''; ?>>Other</option>
                                            </select>
                                        </td>
                                        <td>
                                            <select name="device_id[]" class="form-control device-select">
                                                <option value="">Select Device</option>
                                                <?php foreach ($devices as $device): ?>
                                                    <option
                                                        value="<?php echo (int)$device['id']; ?>"
                                                        data-name="<?php echo htmlspecialchars($device['device_name']); ?>"
                                                        data-imei="<?php echo htmlspecialchars($device['imei_no']); ?>"
                                                        <?php echo ((int)($item['device_id'] ?? 0) === (int)$device['id']) ? 'selected' : ''; ?>>
                                                        <?php echo htmlspecialchars($device['device_name'] . ' - ' . $device['imei_no']); ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </td>
                                        <td><input type="text" name="description[]" class="form-control description" value="<?php echo htmlspecialchars($item['description'] ?? ''); ?>"></td>
                                        <td><input type="number" step="0.01" min="1" name="qty[]" class="form-control qty" value="<?php echo htmlspecialchars((string)($item['qty'] ?? 1)); ?>"></td>
                                        <td><input type="number" step="0.01" min="0" name="unit_price[]" class="form-control unit-price" value="<?php echo htmlspecialchars(moneyf($item['unit_price'] ?? 0)); ?>"></td>
                                        <td><input type="text" name="plate_no[]" class="form-control" value="<?php echo htmlspecialchars($item['plate_no'] ?? ''); ?>"></td>
                                        <td><input type="text" name="simcard_no[]" class="form-control" value="<?php echo htmlspecialchars($item['simcard_no'] ?? ''); ?>"></td>
                                        <td><input type="text" name="imei_no[]" class="form-control imei-input" value="<?php echo htmlspecialchars($item['imei_no'] ?? ''); ?>"></td>
                                        <td><input type="text" class="form-control line-total" value="<?php echo htmlspecialchars(moneyf($item['line_total'] ?? 0)); ?>" readonly></td>
                                        <td>
                                            <button type="button" class="btn btn-danger btn-sm remove-row">
                                                <i class="fa fa-trash"></i>
                                            </button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                            <tfoot>
                                <tr>
                                    <th colspan="8" class="text-right">Subtotal</th>
                                    <th><input type="text" id="subtotalBox" class="form-control" value="<?php echo htmlspecialchars(moneyf($invoice['subtotal'] ?? 0)); ?>" readonly></th>
                                    <th></th>
                                </tr>
                            </tfoot>
                        </table>
                    </div>

                    <p>
                        <button type="button" class="btn btn-default" id="addRowBtn">
                            <i class="fa fa-plus"></i> Add Item
                        </button>
                    </p>
                </div>

                <div class="box-footer">
                    <button type="submit" class="btn btn-primary">
                        <i class="fa fa-save"></i> Update Invoice
                    </button>
                    <a href="my_invoices.php" class="btn btn-default">Back</a>
                </div>
            </form>
        </div>
    </section>
</div>

<script>
(function () {
    const itemsTableBody = document.querySelector('#itemsTable tbody');
    const subtotalBox = document.getElementById('subtotalBox');
    const addRowBtn = document.getElementById('addRowBtn');

    function calculateRow(row) {
        const qtyInput = row.querySelector('.qty');
        const unitPriceInput = row.querySelector('.unit-price');
        const lineTotalInput = row.querySelector('.line-total');

        const qty = parseFloat(qtyInput.value || 0);
        const unitPrice = parseFloat(unitPriceInput.value || 0);
        const total = qty * unitPrice;

        lineTotalInput.value = total.toFixed(2);
        return total;
    }

    function calculateSubtotal() {
        let subtotal = 0;
        document.querySelectorAll('#itemsTable tbody tr').forEach(function(row) {
            subtotal += calculateRow(row);
        });
        subtotalBox.value = subtotal.toFixed(2);
    }

    function bindRow(row) {
        const qtyInput = row.querySelector('.qty');
        const unitPriceInput = row.querySelector('.unit-price');
        const deviceSelect = row.querySelector('.device-select');
        const descriptionInput = row.querySelector('.description');
        const imeiInput = row.querySelector('.imei-input');
        const removeBtn = row.querySelector('.remove-row');

        qtyInput.addEventListener('input', calculateSubtotal);
        unitPriceInput.addEventListener('input', calculateSubtotal);

        if (deviceSelect) {
            deviceSelect.addEventListener('change', function() {
                const selected = this.options[this.selectedIndex];
                const deviceName = selected.getAttribute('data-name') || '';
                const imei = selected.getAttribute('data-imei') || '';

                if (descriptionInput && descriptionInput.value.trim() === '') {
                    descriptionInput.value = deviceName;
                }

                if (imeiInput && imeiInput.value.trim() === '') {
                    imeiInput.value = imei;
                }
            });
        }

        removeBtn.addEventListener('click', function() {
            const rows = document.querySelectorAll('#itemsTable tbody tr');
            if (rows.length > 1) {
                row.remove();
                calculateSubtotal();
            }
        });
    }

    addRowBtn.addEventListener('click', function() {
        const row = document.createElement('tr');
        row.innerHTML = `
            <td>
                <input type="hidden" name="item_id[]" value="0">
                <select name="item_type[]" class="form-control item-type">
                    <option value="device">Device</option>
                    <option value="service">Service</option>
                    <option value="subscription">Subscription</option>
                    <option value="other">Other</option>
                </select>
            </td>
            <td>
                <select name="device_id[]" class="form-control device-select">
                    <option value="">Select Device</option>
                    <?php foreach ($devices as $device): ?>
                        <option value="<?php echo (int)$device['id']; ?>" data-name="<?php echo htmlspecialchars($device['device_name']); ?>" data-imei="<?php echo htmlspecialchars($device['imei_no']); ?>">
                            <?php echo htmlspecialchars($device['device_name'] . ' - ' . $device['imei_no']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </td>
            <td><input type="text" name="description[]" class="form-control description"></td>
            <td><input type="number" step="0.01" min="1" name="qty[]" class="form-control qty" value="1"></td>
            <td><input type="number" step="0.01" min="0" name="unit_price[]" class="form-control unit-price" value="0.00"></td>
            <td><input type="text" name="plate_no[]" class="form-control"></td>
            <td><input type="text" name="simcard_no[]" class="form-control"></td>
            <td><input type="text" name="imei_no[]" class="form-control imei-input"></td>
            <td><input type="text" class="form-control line-total" value="0.00" readonly></td>
            <td>
                <button type="button" class="btn btn-danger btn-sm remove-row">
                    <i class="fa fa-trash"></i>
                </button>
            </td>
        `;
        itemsTableBody.appendChild(row);
        bindRow(row);
        calculateSubtotal();
    });

    document.querySelectorAll('#itemsTable tbody tr').forEach(function(row) {
        bindRow(row);
    });

    calculateSubtotal();
})();
</script>

<?php include "../includes/footer.php"; ?>