<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";

$pageTitle = "Edit Invoice";

$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) {
    die("Invalid invoice ID");
}

$error = '';
$success = '';

function getPaymentStatus($paid, $total)
{
    $paid = (float)$paid;
    $total = (float)$total;

    if ($paid <= 0) {
        return 'unpaid';
    }

    if ($paid >= $total && $total > 0) {
        return 'paid';
    }

    return 'partial';
}

/*
|--------------------------------------------------------------------------
| DELETE WHOLE INVOICE
|--------------------------------------------------------------------------
*/
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_invoice'])) {
    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("DELETE FROM installations WHERE invoice_id = ?");
        $stmt->execute([$id]);

        $stmt = $pdo->prepare("DELETE FROM invoice_approvals WHERE invoice_id = ?");
        $stmt->execute([$id]);

        $stmt = $pdo->prepare("DELETE FROM invoice_items WHERE invoice_id = ?");
        $stmt->execute([$id]);

        $stmt = $pdo->prepare("DELETE FROM invoices WHERE id = ?");
        $stmt->execute([$id]);

        $pdo->commit();
        $_SESSION['success'] = "Invoice deleted successfully.";
        header("Location: invoices.php");
        exit;
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $error = "Failed to delete invoice: " . $e->getMessage();
    }
}

/*
|--------------------------------------------------------------------------
| FETCH INVOICE
|--------------------------------------------------------------------------
*/
$stmt = $pdo->prepare("SELECT * FROM invoices WHERE id = ?");
$stmt->execute([$id]);
$invoice = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$invoice) {
    die("Invoice not found");
}

/*
|--------------------------------------------------------------------------
| FETCH ITEMS
|--------------------------------------------------------------------------
*/
$stmt = $pdo->prepare("SELECT * FROM invoice_items WHERE invoice_id = ?");
$stmt->execute([$id]);
$items = $stmt->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| FETCH CUSTOMERS
|--------------------------------------------------------------------------
*/
$customers = $pdo->query("
    SELECT id, customer_name, phone
    FROM customers
    ORDER BY customer_name ASC
")->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| FETCH SALES PEOPLE
|--------------------------------------------------------------------------
*/
$salesPeople = $pdo->query("
    SELECT id, full_name
    FROM users
    WHERE status = 'active'
    ORDER BY full_name ASC
")->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| FETCH DEVICES
|--------------------------------------------------------------------------
*/
$devices = $pdo->query("
    SELECT id, imei_no, device_name, simcard_no, plate_no, selling_price
    FROM devices
    ORDER BY imei_no ASC
")->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| UPDATE INVOICE
|--------------------------------------------------------------------------
*/
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_invoice'])) {
    $customer_id = (int)($_POST['customer_id'] ?? 0);
    $sales_person_id = !empty($_POST['sales_person_id']) ? (int)$_POST['sales_person_id'] : null;
    $invoice_date = trim($_POST['invoice_date'] ?? '');
    $due_date = trim($_POST['due_date'] ?? '');
    $reference = trim($_POST['reference'] ?? '');
    $invoice_note = trim($_POST['invoice_note'] ?? '');

    $device_ids   = $_POST['device_id'] ?? [];
    $descriptions = $_POST['description'] ?? [];
    $plate_nos    = $_POST['plate_no'] ?? [];
    $simcards     = $_POST['simcard_no'] ?? [];
    $amounts      = $_POST['amount'] ?? [];
    $imei_nos     = $_POST['imei_no'] ?? [];

    if ($customer_id <= 0) {
        $error = "Please select client.";
    } elseif ($invoice_date === '') {
        $error = "Invoice date is required.";
    } else {
        $hasItem = false;
        foreach ($descriptions as $d) {
            if (trim($d) !== '') {
                $hasItem = true;
                break;
            }
        }
        if (!$hasItem) {
            $error = "Add at least one invoice item.";
        }
    }

    if ($error === '') {
        try {
            $pdo->beginTransaction();

            $subtotal = 0;
            $totalAmount = 0;

            // get old paid amount before update
            $stmtOld = $pdo->prepare("SELECT paid_amount FROM invoices WHERE id = ? LIMIT 1");
            $stmtOld->execute([$id]);
            $oldInvoice = $stmtOld->fetch(PDO::FETCH_ASSOC);
            $oldPaidAmount = (float)($oldInvoice['paid_amount'] ?? 0);

            // delete old items
            $stmtDelete = $pdo->prepare("DELETE FROM invoice_items WHERE invoice_id = ?");
            $stmtDelete->execute([$id]);

            for ($i = 0; $i < count($descriptions); $i++) {
                $description = trim($descriptions[$i] ?? '');
                if ($description === '') {
                    continue;
                }

                $deviceId = !empty($device_ids[$i]) ? (int)$device_ids[$i] : null;
                $amount   = (float)($amounts[$i] ?? 0);
                $plateNo  = trim($plate_nos[$i] ?? '');
                $simNo    = trim($simcards[$i] ?? '');
                $imeiNo   = trim($imei_nos[$i] ?? '');

                if ($deviceId && $imeiNo === '') {
                    $stmtDevice = $pdo->prepare("SELECT imei_no FROM devices WHERE id = ? LIMIT 1");
                    $stmtDevice->execute([$deviceId]);
                    $deviceRow = $stmtDevice->fetch(PDO::FETCH_ASSOC);
                    $imeiNo = $deviceRow['imei_no'] ?? null;
                }

                $subtotal += $amount;
                $totalAmount += $amount;

                $stmtItem = $pdo->prepare("
                    INSERT INTO invoice_items (
                        invoice_id,
                        item_type,
                        device_id,
                        description,
                        qty,
                        unit_price,
                        discount_amount,
                        tax_amount,
                        line_total,
                        plate_no,
                        simcard_no,
                        imei_no
                    ) VALUES (
                        ?, 'device', ?, ?, 1, ?, 0, 0, ?, ?, ?, ?
                    )
                ");
                $stmtItem->execute([
                    $id,
                    $deviceId ?: null,
                    $description,
                    $amount,
                    $amount,
                    $plateNo !== '' ? $plateNo : null,
                    $simNo !== '' ? $simNo : null,
                    $imeiNo !== '' ? $imeiNo : null
                ]);
            }

            // adjust paid amount against new total
            $paidAmount = $oldPaidAmount;
            if ($paidAmount > $totalAmount) {
                $paidAmount = $totalAmount;
            }

            $balanceAmount = $totalAmount - $paidAmount;
            if ($balanceAmount < 0) {
                $balanceAmount = 0;
            }

            $paymentStatus = getPaymentStatus($paidAmount, $totalAmount);

            $stmtUpdate = $pdo->prepare("
                UPDATE invoices
                SET
                    customer_id = ?,
                    sales_person_id = ?,
                    invoice_date = ?,
                    due_date = ?,
                    reference = ?,
                    notes = ?,
                    subtotal = ?,
                    discount_amount = 0,
                    tax_amount = 0,
                    total_amount = ?,
                    paid_amount = ?,
                    balance_amount = ?,
                    payment_status = ?
                WHERE id = ?
            ");
            $stmtUpdate->execute([
                $customer_id,
                $sales_person_id,
                $invoice_date,
                $due_date !== '' ? $due_date : null,
                $reference !== '' ? $reference : null,
                $invoice_note !== '' ? $invoice_note : null,
                $subtotal,
                $totalAmount,
                $paidAmount,
                $balanceAmount,
                $paymentStatus,
                $id
            ]);

            $pdo->commit();
            $success = "Invoice updated successfully.";

            // refresh data
            $stmt = $pdo->prepare("SELECT * FROM invoices WHERE id = ?");
            $stmt->execute([$id]);
            $invoice = $stmt->fetch(PDO::FETCH_ASSOC);

            $stmt = $pdo->prepare("SELECT * FROM invoice_items WHERE invoice_id = ?");
            $stmt->execute([$id]);
            $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = "Failed to update invoice: " . $e->getMessage();
        }
    }
}

include "../includes/header.php";
include "../includes/sidebar.php";
?>

<link rel="stylesheet" href="../bower_components/select2/dist/css/select2.min.css">

<style>
.select2-container--default .select2-selection--single{
    border-radius: 0 !important;
    border-color: #d2d6de !important;
    height: 34px !important;
}
.select2-container--default .select2-selection--single .select2-selection__rendered{
    color: #555 !important;
    line-height: 32px !important;
    padding-left: 10px !important;
}
.select2-container--default .select2-selection--single .select2-selection__arrow{
    height: 32px !important;
}
.select2-container{
    width: 100% !important;
}
.table td,
.table th{
    vertical-align: middle !important;
}
.item-row-flex{
    display:flex;
    gap:6px;
    align-items:flex-start;
    flex-wrap:nowrap;
}
.item-row-flex .form-control{
    min-width:auto;
}
.item-device{width:180px;}
.item-desc{width:190px;}
.item-plate{width:120px;}
.item-sim{width:120px;}
.item-amount{width:120px;}
@media (max-width: 768px){
    .item-row-flex{
        flex-wrap:wrap;
    }
    .item-device,
    .item-desc,
    .item-plate,
    .item-sim,
    .item-amount{
        width:100%;
    }
}
</style>

<div class="content-wrapper">
    <section class="content-header">
        <h1>Edit Invoice</h1>
        <ol class="breadcrumb">
            <li><a href="../admin/index.php"><i class="fa fa-dashboard"></i> Home</a></li>
            <li><a href="../admin/invoices.php">Invoices</a></li>
            <li class="active">Edit Invoice</li>
        </ol>
    </section>

    <section class="content">

        <?php if ($success): ?>
            <div class="alert alert-success alert-dismissible">
                <button type="button" class="close" data-dismiss="alert">&times;</button>
                <?php echo htmlspecialchars($success); ?>
            </div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="alert alert-danger alert-dismissible">
                <button type="button" class="close" data-dismiss="alert">&times;</button>
                <?php echo htmlspecialchars($error); ?>
            </div>
        <?php endif; ?>

        <form method="post" id="invoiceForm">
            <input type="hidden" name="update_invoice" value="1">

            <div class="row">
                <div class="col-md-8">
                    <div class="box box-primary">
                        <div class="box-header with-border">
                            <h3 class="box-title">Invoice Details</h3>
                        </div>
                        <div class="box-body">

                            <div class="form-group">
                                <label>Customer</label>
                                <select name="customer_id" id="customer_id" class="form-control customer-select" required>
                                    <option value="">Select client</option>
                                    <?php foreach ($customers as $c): ?>
                                        <option value="<?php echo $c['id']; ?>"
                                                data-name="<?php echo htmlspecialchars($c['customer_name'] ?? '', ENT_QUOTES); ?>"
                                                data-phone="<?php echo htmlspecialchars($c['phone'] ?? '', ENT_QUOTES); ?>"
                                                <?php echo ((int)$invoice['customer_id'] === (int)$c['id']) ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($c['customer_name'] . (!empty($c['phone']) ? ' - ' . $c['phone'] : '')); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="form-group">
                                <label>Sales Person</label>
                                <select name="sales_person_id" class="form-control sales-select">
                                    <option value="">Select Sales Person</option>
                                    <?php foreach ($salesPeople as $sp): ?>
                                        <option value="<?php echo $sp['id']; ?>" <?php echo ((int)$invoice['sales_person_id'] === (int)$sp['id']) ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($sp['full_name']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="row">
                                <div class="col-md-6">
                                    <div class="form-group">
                                        <label>Invoice No</label>
                                        <input type="text" class="form-control" value="<?php echo htmlspecialchars($invoice['invoice_no']); ?>" readonly>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <div class="form-group">
                                        <label>Reference</label>
                                        <input type="text" name="reference" class="form-control" value="<?php echo htmlspecialchars($invoice['reference'] ?? ''); ?>">
                                    </div>
                                </div>
                            </div>

                            <div class="row">
                                <div class="col-md-6">
                                    <div class="form-group">
                                        <label>Invoice Date</label>
                                        <input type="date" name="invoice_date" class="form-control" value="<?php echo htmlspecialchars($invoice['invoice_date']); ?>" required>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <div class="form-group">
                                        <label>Due Date</label>
                                        <input type="date" name="due_date" class="form-control" value="<?php echo htmlspecialchars($invoice['due_date'] ?? ''); ?>">
                                    </div>
                                </div>
                            </div>

                            <div class="form-group">
                                <label>Invoice Note</label>
                                <textarea name="invoice_note" class="form-control" rows="3"><?php echo htmlspecialchars($invoice['notes'] ?? ''); ?></textarea>
                            </div>

                        </div>
                    </div>

                    <div class="box box-info">
                        <div class="box-header with-border">
                            <h3 class="box-title">Invoice Items</h3>
                            <div class="box-tools pull-right">
                                <button type="button" class="btn btn-success btn-sm" id="addRowBtn">
                                    <i class="fa fa-plus"></i> Add Row
                                </button>
                            </div>
                        </div>
                        <div class="box-body table-responsive">
                            <table class="table table-bordered table-striped" id="itemsTable">
                                <thead>
                                    <tr>
                                        <th style="min-width:580px;">Device / Details</th>
                                        <th style="width:140px;">Amount</th>
                                        <th style="width:70px;">Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (!empty($items)): ?>
                                        <?php foreach ($items as $item): ?>
                                            <tr>
                                                <td>
                                                    <div class="item-row-flex">
                                                        <select name="device_id[]" class="form-control device-select item-device">
                                                            <option value="">Select IMEI</option>
                                                            <?php foreach ($devices as $d): ?>
                                                                <option
                                                                    value="<?php echo $d['id']; ?>"
                                                                    data-imei="<?php echo htmlspecialchars($d['imei_no'], ENT_QUOTES); ?>"
                                                                    data-name="<?php echo htmlspecialchars($d['device_name'], ENT_QUOTES); ?>"
                                                                    data-sim="<?php echo htmlspecialchars($d['simcard_no'], ENT_QUOTES); ?>"
                                                                    data-plate="<?php echo htmlspecialchars($d['plate_no'], ENT_QUOTES); ?>"
                                                                    data-price="<?php echo (float)$d['selling_price']; ?>"
                                                                    <?php echo ((int)$item['device_id'] === (int)$d['id']) ? 'selected' : ''; ?>
                                                                >
                                                                    <?php echo htmlspecialchars($d['imei_no'] . ' | ' . $d['device_name']); ?>
                                                                </option>
                                                            <?php endforeach; ?>
                                                        </select>

                                                        <input type="hidden" name="imei_no[]" class="imei-hidden" value="<?php echo htmlspecialchars($item['imei_no'] ?? ''); ?>">
                                                        <input type="text" name="description[]" class="form-control item-desc desc-input" value="<?php echo htmlspecialchars($item['description'] ?? ''); ?>" placeholder="Device name">
                                                        <input type="text" name="plate_no[]" class="form-control item-plate plate-input" value="<?php echo htmlspecialchars($item['plate_no'] ?? ''); ?>" placeholder="Plate">
                                                        <input type="text" name="simcard_no[]" class="form-control item-sim sim-input" value="<?php echo htmlspecialchars($item['simcard_no'] ?? ''); ?>" placeholder="SIM">
                                                    </div>
                                                </td>
                                                <td>
                                                    <input type="number" step="0.01" name="amount[]" class="form-control item-amount amount-input" value="<?php echo htmlspecialchars($item['line_total'] ?? 0); ?>">
                                                </td>
                                                <td>
                                                    <button type="button" class="btn btn-danger btn-sm remove-row">
                                                        <i class="fa fa-times"></i>
                                                    </button>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <div class="col-md-4">
                    <div class="box box-default">
                        <div class="box-header with-border">
                            <h3 class="box-title">Client Preview</h3>
                        </div>
                        <div class="box-body">
                            <p id="client_name_line"></p>
                            <p id="client_phone_line"></p>
                        </div>
                    </div>

                    <div class="box box-success">
                        <div class="box-header with-border">
                            <h3 class="box-title">Totals</h3>
                        </div>
                        <div class="box-body">
                            <table class="table table-bordered">
                                <tr>
                                    <th>Subtotal</th>
                                    <td id="sum_subtotal">0.00</td>
                                </tr>
                                <tr>
                                    <th>Total</th>
                                    <td id="sum_total"><strong>0.00</strong></td>
                                </tr>
                                <tr>
                                    <th>Paid</th>
                                    <td id="sum_paid"><?php echo number_format((float)($invoice['paid_amount'] ?? 0), 2); ?></td>
                                </tr>
                                <tr>
                                    <th>Balance</th>
                                    <td id="sum_balance"><?php echo number_format((float)($invoice['balance_amount'] ?? 0), 2); ?></td>
                                </tr>
                                <tr>
                                    <th>Status</th>
                                    <td id="sum_payment_status"><?php echo htmlspecialchars(ucfirst($invoice['payment_status'] ?? 'unpaid')); ?></td>
                                </tr>
                            </table>
                        </div>
                        <div class="box-footer">
                            <button type="submit" class="btn btn-primary btn-block">
                                <i class="fa fa-save"></i> Update Invoice
                            </button>
                        </div>
                    </div>

                    <div class="box box-danger">
                        <div class="box-header with-border">
                            <h3 class="box-title">Danger Zone</h3>
                        </div>
                        <div class="box-body">
                            <p>Delete this invoice completely.</p>
                            <button type="button" class="btn btn-danger btn-block" data-toggle="modal" data-target="#deleteInvoiceModal">
                                <i class="fa fa-trash"></i> Delete Invoice
                            </button>
                            <a href="../admin/invoices.php" class="btn btn-default btn-block">Cancel</a>
                        </div>
                    </div>
                </div>
            </div>
        </form>

    </section>
</div>

<div class="modal fade" id="deleteInvoiceModal">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="post">
                <div class="modal-header bg-red">
                    <button type="button" class="close" data-dismiss="modal">&times;</button>
                    <h4 class="modal-title">Delete Invoice</h4>
                </div>
                <div class="modal-body">
                    <p>Are you sure you want to delete invoice <strong><?php echo htmlspecialchars($invoice['invoice_no']); ?></strong>?</p>
                    <p>This action will also delete invoice items, approvals, and installations linked to this invoice.</p>
                </div>
                <div class="modal-footer">
                    <button type="submit" name="delete_invoice" value="1" class="btn btn-danger">
                        <i class="fa fa-trash"></i> Yes, Delete
                    </button>
                    <button type="button" class="btn btn-default" data-dismiss="modal">Cancel</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script src="../bower_components/jquery/dist/jquery.min.js"></script>
<script src="../bower_components/select2/dist/js/select2.full.min.js"></script>

<script>
const deviceData = <?php
echo json_encode(array_map(function($d){
    return [
        'id'    => $d['id'],
        'imei'  => $d['imei_no'] ?: '',
        'name'  => $d['device_name'] ?: '',
        'sim'   => $d['simcard_no'] ?: '',
        'plate' => $d['plate_no'] ?: '',
        'price' => (float)($d['selling_price'] ?: 0)
    ];
}, $devices));
?>;

const existingPaid = <?php echo json_encode((float)($invoice['paid_amount'] ?? 0)); ?>;

function renderDeviceOptions() {
    let html = '<option value="">Select IMEI</option>';
    deviceData.forEach(d => {
        const text = `${d.imei || 'No IMEI'}${d.name ? ' | ' + d.name : ''}`;
        html += `<option value="${d.id}" data-imei="${escapeHtml(d.imei || '')}" data-name="${escapeHtml(d.name || '')}" data-sim="${escapeHtml(d.sim || '')}" data-plate="${escapeHtml(d.plate || '')}" data-price="${parseFloat(d.price || 0)}">${text}</option>`;
    });
    return html;
}

function escapeHtml(text) {
    return String(text)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#039;');
}

function updateClientDetails() {
    const sel = document.getElementById('customer_id');
    const opt = sel.options[sel.selectedIndex];

    if (!opt || !opt.value) {
        document.getElementById('client_name_line').innerHTML = '';
        document.getElementById('client_phone_line').textContent = '';
        return;
    }

    document.getElementById('client_name_line').innerHTML = '<strong>' + (opt.getAttribute('data-name') || '') + '</strong>';
    document.getElementById('client_phone_line').textContent = opt.getAttribute('data-phone') || '';
}

function initCustomerSearch() {
    $('.customer-select').select2({
        width: '100%',
        placeholder: 'Select client',
        allowClear: true,
        matcher: function(params, data) {
            if ($.trim(params.term) === '') return data;
            if (typeof data.text === 'undefined') return null;
            const term = params.term.toLowerCase();
            const text = data.text.toLowerCase();
            return text.indexOf(term) > -1 ? data : null;
        }
    }).on('change', function() {
        updateClientDetails();
    });
}

function initSalesSearch() {
    $('.sales-select').select2({
        width: '100%',
        placeholder: 'Select Sales Person',
        allowClear: true,
        matcher: function(params, data) {
            if ($.trim(params.term) === '') return data;
            if (typeof data.text === 'undefined') return null;
            const term = params.term.toLowerCase();
            const text = data.text.toLowerCase();
            return text.indexOf(term) > -1 ? data : null;
        }
    });
}

function initDeviceSearch(selectEl) {
    $(selectEl).select2({
        width: '180px',
        placeholder: 'Select IMEI',
        allowClear: true,
        minimumInputLength: 1,
        matcher: function(params, data) {
            if ($.trim(params.term) === '') return data;
            if (typeof data.text === 'undefined') return null;
            const term = params.term.toLowerCase();
            const text = data.text.toLowerCase();
            return text.indexOf(term) > -1 ? data : null;
        }
    });
}

function bindRow(tr) {
    const select = tr.querySelector('.device-select');
    const amountInput = tr.querySelector('.amount-input');
    const descInput = tr.querySelector('.desc-input');
    const simInput = tr.querySelector('.sim-input');
    const plateInput = tr.querySelector('.plate-input');
    const imeiHidden = tr.querySelector('.imei-hidden');

    $(select).on('change', function() {
        const selected = this.options[this.selectedIndex];

        if (!selected || !selected.value) {
            descInput.value = '';
            simInput.value = '';
            plateInput.value = '';
            amountInput.value = '0.00';
            imeiHidden.value = '';
            calculateAll();
            return;
        }

        descInput.value = selected.getAttribute('data-name') || '';
        simInput.value = selected.getAttribute('data-sim') || '';
        plateInput.value = selected.getAttribute('data-plate') || '';
        amountInput.value = parseFloat(selected.getAttribute('data-price') || 0).toFixed(2);
        imeiHidden.value = selected.getAttribute('data-imei') || '';
        calculateAll();
    });

    amountInput.addEventListener('input', calculateAll);

    tr.querySelector('.remove-row').addEventListener('click', function() {
        tr.remove();
        calculateAll();
    });

    initDeviceSearch(select);
}

function addRow() {
    const tbody = document.querySelector('#itemsTable tbody');
    const tr = document.createElement('tr');

    tr.innerHTML = `
        <td>
            <div class="item-row-flex">
                <select name="device_id[]" class="form-control device-select item-device">
                    ${renderDeviceOptions()}
                </select>
                <input type="hidden" name="imei_no[]" class="imei-hidden">
                <input type="text" name="description[]" class="form-control item-desc desc-input" placeholder="Device name">
                <input type="text" name="plate_no[]" class="form-control item-plate plate-input" placeholder="Plate">
                <input type="text" name="simcard_no[]" class="form-control item-sim sim-input" placeholder="SIM">
            </div>
        </td>
        <td>
            <input type="number" step="0.01" name="amount[]" class="form-control item-amount amount-input" value="0">
        </td>
        <td>
            <button type="button" class="btn btn-danger btn-sm remove-row">
                <i class="fa fa-times"></i>
            </button>
        </td>
    `;

    tbody.appendChild(tr);
    bindRow(tr);
    calculateAll();
}

function calculateAll() {
    let total = 0;
    document.querySelectorAll('.amount-input').forEach(el => {
        total += parseFloat(el.value || 0);
    });

    let paid = parseFloat(existingPaid || 0);
    if (paid > total) {
        paid = total;
    }

    let balance = total - paid;
    if (balance < 0) {
        balance = 0;
    }

    let status = 'Unpaid';
    if (paid <= 0) {
        status = 'Unpaid';
    } else if (paid >= total && total > 0) {
        status = 'Paid';
    } else {
        status = 'Partial';
    }

    document.getElementById('sum_subtotal').textContent = total.toFixed(2);
    document.getElementById('sum_total').innerHTML = '<strong>' + total.toFixed(2) + '</strong>';
    document.getElementById('sum_paid').textContent = paid.toFixed(2);
    document.getElementById('sum_balance').textContent = balance.toFixed(2);
    document.getElementById('sum_payment_status').textContent = status;
}

$(function() {
    initCustomerSearch();
    initSalesSearch();

    document.querySelectorAll('#itemsTable tbody tr').forEach(tr => {
        bindRow(tr);
    });

    $('#addRowBtn').on('click', addRow);

    updateClientDetails();
    calculateAll();
});
</script>

<?php include "../includes/footer.php"; ?>