<?php
require_once "../includes/auth.php";
requireRole(['technician']);
require_once "../config/db.php";

$pageTitle = "Create Invoice";
$userId = $_SESSION['user_id'];
$error = '';
$success = flash('success');

function h($v) {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

/* ====================== ADD NEW CUSTOMER ====================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_customer'])) {
    $customer_name = trim($_POST['new_customer_name'] ?? '');
    $phone = trim($_POST['new_customer_phone'] ?? '');
    $email = trim($_POST['new_customer_email'] ?? '');
    $address = trim($_POST['new_customer_address'] ?? '');

    if ($customer_name === '') {
        $error = 'Customer name is required.';
    } else {
        try {
            $stmt = $pdo->prepare("
                INSERT INTO customers (customer_name, phone, email, address, status, created_at, updated_at)
                VALUES (?, ?, ?, ?, 'active', NOW(), NOW())
            ");
            $stmt->execute([$customer_name, $phone ?: null, $email ?: null, $address ?: null]);
            flash('success', 'Customer added successfully.');
            header("Location: invoice_create.php");
            exit;
        } catch (Exception $e) {
            $error = 'Failed to add customer: ' . $e->getMessage();
        }
    }
}

/* ====================== SAVE INVOICE ====================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_invoice'])) {
    $customer_id = trim($_POST['customer_id'] ?? '');
    $reference = trim($_POST['reference'] ?? '');
    $invoice_date = trim($_POST['invoice_date'] ?? date('Y-m-d'));
    $due_date = trim($_POST['due_date'] ?? date('Y-m-d'));
    $invoice_note = trim($_POST['invoice_note'] ?? '');
    $sales_person_id = trim($_POST['sales_person_id'] ?? '');

    $payment_status_input = strtolower(trim($_POST['payment_status'] ?? 'unpaid'));
    $received_amount_input = (float)($_POST['received_amount'] ?? 0);

    $device_ids = $_POST['device_id'] ?? [];
    $descriptions = $_POST['description'] ?? [];
    $plate_nos = $_POST['plate_no'] ?? [];
    $simcards = $_POST['simcard_no'] ?? [];
    $amounts = $_POST['amount'] ?? [];

    if ($customer_id === '') {
        $error = 'Please select a client.';
    }

    if (!in_array($payment_status_input, ['unpaid', 'partial', 'paid'], true)) {
        $error = 'Invalid payment status.';
    }

    $validItems = [];
    $usedDeviceIds = [];

    if ($error === '') {
        for ($i = 0; $i < count($descriptions); $i++) {
            $description = trim($descriptions[$i] ?? '');
            $deviceId = trim($device_ids[$i] ?? '');
            $plateNo = trim($plate_nos[$i] ?? '');
            $simNo = trim($simcards[$i] ?? '');
            $amount = (float)($amounts[$i] ?? 0);

            if ($description === '' && $deviceId === '') {
                continue;
            }

            if ($deviceId === '') {
                $error = 'Please select device for every invoice item.';
                break;
            }

            if ($simNo === '') {
                $error = 'SIM number is required for every device.';
                break;
            }

            if (isset($usedDeviceIds[$deviceId])) {
                $error = 'Device duplicate detected. One device cannot be added twice in the same invoice.';
                break;
            }

            $usedDeviceIds[$deviceId] = true;

            $stmtCheck = $pdo->prepare("
                SELECT d.id, d.device_name, d.imei_no, d.selling_price
                FROM devices d
                WHERE d.id = ?
                  AND d.status = 'assigned'
                  AND d.current_holder_type = 'technician'
                  AND d.current_holder_id = ?
                  AND NOT EXISTS (
                      SELECT 1
                      FROM invoice_items ii
                      INNER JOIN invoices i ON i.id = ii.invoice_id
                      WHERE TRIM(ii.imei_no) = TRIM(d.imei_no)
                        AND ii.imei_no IS NOT NULL
                        AND TRIM(ii.imei_no) <> ''
                        AND (
                            i.invoice_status IS NULL
                            OR TRIM(i.invoice_status) = ''
                            OR LOWER(TRIM(i.invoice_status)) NOT IN ('cancelled','canceled','rejected','void')
                        )
                  )
                LIMIT 1
            ");
            $stmtCheck->execute([$deviceId, $userId]);
            $device = $stmtCheck->fetch(PDO::FETCH_ASSOC);

            if (!$device) {
                $error = 'Selected device is not available in your stock or already exists in another invoice.';
                break;
            }

            $validItems[] = [
                'device_id' => $deviceId,
                'description' => $description ?: $device['device_name'],
                'imei_no' => $device['imei_no'],
                'plate_no' => $plateNo,
                'simcard_no' => $simNo,
                'amount' => $amount
            ];
        }

        if ($error === '' && count($validItems) === 0) {
            $error = 'Angalia IMEI number ulizoweka kama zipo sawa.';
        }
    }

    if ($error === '') {
        try {
            $pdo->beginTransaction();

            $invoiceNo = 'INV-' . date('YmdHis');
            $subTotal = 0;
            $totalAmount = 0;

            foreach ($validItems as $item) {
                $amount = (float)$item['amount'];
                $subTotal += $amount;
                $totalAmount += $amount;
            }

            if ($payment_status_input === 'unpaid') {
                $paidAmount = 0;
                $balanceAmount = $totalAmount;
                $paymentStatus = 'unpaid';
            } elseif ($payment_status_input === 'paid') {
                $paidAmount = $totalAmount;
                $balanceAmount = 0;
                $paymentStatus = 'paid';
            } else {
                if ($received_amount_input <= 0) {
                    throw new Exception('Weka kiasi kilichopokelewa kwa malipo ya nusu.');
                }

                if ($received_amount_input >= $totalAmount) {
                    throw new Exception('Kwa malipo ya nusu, kiasi kisiwe sawa au kuzidi total amount. Chagua Paid kama amelipa yote.');
                }

                $paidAmount = $received_amount_input;
                $balanceAmount = $totalAmount - $paidAmount;
                $paymentStatus = 'partial';
            }

            $stmt = $pdo->prepare("
                INSERT INTO invoices (
                    invoice_no, customer_id, created_by, technician_id, sales_person_id,
                    invoice_date, due_date, reference, subtotal, discount_amount, tax_amount,
                    total_amount, paid_amount, balance_amount, payment_status, invoice_status,
                    notes, submitted_by, submitted_at
                )
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, ?, ?, ?, ?, 'pending_approval', ?, ?, NOW())
            ");

            $stmt->execute([
                $invoiceNo,
                $customer_id,
                $userId,
                $userId,
                $sales_person_id !== '' ? $sales_person_id : null,
                $invoice_date,
                $due_date !== '' ? $due_date : null,
                $reference !== '' ? $reference : null,
                $subTotal,
                $totalAmount,
                $paidAmount,
                $balanceAmount,
                $paymentStatus,
                $invoice_note !== '' ? $invoice_note : null,
                $userId
            ]);

            $invoiceId = $pdo->lastInsertId();

            foreach ($validItems as $item) {
                $amount = (float)$item['amount'];

                $stmt = $pdo->prepare("
                    INSERT INTO invoice_items (
                        invoice_id, item_type, device_id, description, qty,
                        unit_price, discount_amount, tax_amount, line_total,
                        plate_no, simcard_no, imei_no
                    )
                    VALUES (?, 'device', ?, ?, 1, ?, 0, 0, ?, ?, ?, ?)
                ");

                $stmt->execute([
                    $invoiceId,
                    $item['device_id'],
                    $item['description'],
                    $amount,
                    $amount,
                    $item['plate_no'] !== '' ? $item['plate_no'] : null,
                    $item['simcard_no'],
                    $item['imei_no']
                ]);
            }

            $pdo->commit();

            flash('success', 'Invoice created successfully.');
            header("Location: invoices.php");
            exit;

        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error = 'Failed to create invoice: ' . $e->getMessage();
        }
    }
}

/* LOAD SALES PEOPLE */
$salesPeople = $pdo->query("
    SELECT id, full_name 
    FROM users 
    WHERE status = 'active' 
    ORDER BY full_name
")->fetchAll(PDO::FETCH_ASSOC);

include "../includes/header.php";
include "../includes/sidebar.php";
?>

<style>
.invoice-wrap{max-width:1200px;margin:0 auto}
.invoice-paper{background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:24px;box-shadow:0 1px 3px rgba(0,0,0,.08)}
.invoice-top{display:flex;justify-content:space-between;align-items:flex-start;gap:20px;margin-bottom:24px;flex-wrap:wrap}
.invoice-title{font-size:28px;font-weight:700;margin:0 0 4px}
.section-card{border:1px solid #e5e7eb;border-radius:8px;padding:16px;margin-bottom:18px}
.section-title{font-size:16px;font-weight:700;margin:0 0 12px}
.meta-grid{display:grid;grid-template-columns:repeat(2,minmax(240px,1fr));gap:12px}
.line-label{font-size:12px;color:#6b7280;margin-bottom:4px}
.client-preview{background:#f8fafc;border:1px dashed #cbd5e1;border-radius:8px;padding:12px;min-height:110px}
.frmSearch { position:relative; }
#customer-box-result, .device-search-result {
    position:absolute; z-index:1000; width:100%; background:#fff; border:1px solid #ddd;
    max-height:300px; overflow:auto; box-shadow:0 4px 10px rgba(0,0,0,0.15); display:none;
}
.customer-item, .device-item { padding:10px; cursor:pointer; border-bottom:1px solid #eee; }
.customer-item:hover, .device-item:hover { background:#f0f8ff; }
.inline-item-box { display:flex; gap:8px; align-items:center; flex-wrap:wrap; }
.payment-preview{background:#f9fafb;border:1px solid #e5e7eb;border-radius:8px;padding:12px;margin-top:12px}
</style>

<div class="content-wrapper">
<section class="content-header">
  <h1>Create Invoice</h1>
</section>

<section class="content">
  <div class="invoice-wrap">
    <?php if ($success): ?>
        <div class="alert alert-success"><?php echo h($success); ?></div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="alert alert-danger"><?php echo h($error); ?></div>
    <?php endif; ?>

    <div class="invoice-paper">
      <form method="post" id="invoiceForm">
        <input type="hidden" name="save_invoice" value="1">
        <input type="hidden" name="customer_id" id="customer_id" value="">

        <div class="invoice-top">
          <div>
            <h2 class="invoice-title">Invoice</h2>
            <div style="color:#6b7280;">Create technician invoice with multiple items.</div>
          </div>
          <div>
            <button type="button" class="btn btn-info" data-toggle="modal" data-target="#addClientModal">
              <i class="fa fa-user-plus"></i> Add Client
            </button>
          </div>
        </div>

        <div class="section-card">
          <div class="section-title">Client Information</div>
          <div class="row">
            <div class="col-md-8">
              <div class="form-group frmSearch">
                <label>Search Client</label>
                <input type="text" class="form-control" id="customer-box"
                       placeholder="Enter Customer Name or Mobile Number to search" autocomplete="off">
                <div id="customer-box-result"></div>
              </div>

              <div class="form-group">
                <label>Sales Person</label>
                <select name="sales_person_id" class="form-control">
                  <option value="">Select Sales Person</option>
                  <?php foreach ($salesPeople as $sp): ?>
                    <option value="<?php echo (int)$sp['id']; ?>">
                        <?php echo h($sp['full_name']); ?>
                    </option>
                  <?php endforeach; ?>
                </select>
              </div>
            </div>

            <div class="col-md-4">
              <label>Client Details</label>
              <div class="client-preview">
                <div id="customer_name"></div>
                <div id="customer_phone"></div>
              </div>
            </div>
          </div>
        </div>

        <div class="section-card">
          <div class="section-title">Invoice Information</div>
          <div class="meta-grid">
            <div>
                <div class="line-label">Invoice Number</div>
                <input type="text" class="form-control" value="Auto Generated" readonly>
            </div>
            <div>
                <div class="line-label">Reference</div>
                <input type="text" name="reference" class="form-control" placeholder="Reference #">
            </div>
            <div>
                <div class="line-label">Invoice Date</div>
                <input type="date" name="invoice_date" class="form-control" value="<?php echo date('Y-m-d'); ?>" required>
            </div>
            <div>
                <div class="line-label">Due Date</div>
                <input type="date" name="due_date" class="form-control" value="<?php echo date('Y-m-d'); ?>">
            </div>
          </div>

          <div class="form-group" style="margin-top:12px;">
            <label>Invoice Note</label>
            <textarea name="invoice_note" class="form-control" rows="3"></textarea>
          </div>
        </div>

        <div class="section-card">
          <div class="section-title">Payment Information</div>

          <div class="row">
            <div class="col-md-4">
              <div class="form-group">
                <label>Payment Status</label>
                <select name="payment_status" id="payment_status" class="form-control" required>
                  <option value="unpaid">Haijalipwa</option>
                  <option value="partial">Imelipwa Nusu</option>
                  <option value="paid">Imelipwa Yote</option>
                </select>
              </div>
            </div>

            <div class="col-md-4" id="receivedAmountBox" style="display:none;">
              <div class="form-group">
                <label>Kiasi Kilichopokelewa</label>
                <input type="number" step="0.01" min="0" name="received_amount" id="received_amount" class="form-control" value="0.00">
              </div>
            </div>

            <div class="col-md-4">
              <div class="payment-preview">
                <div><strong>Total:</strong> <span id="preview_total">0.00</span></div>
                <div><strong>Paid:</strong> <span id="preview_paid">0.00</span></div>
                <div><strong>Balance:</strong> <span id="preview_balance">0.00</span></div>
              </div>
            </div>
          </div>
        </div>

        <div class="section-card">
          <div class="section-title">Invoice Items</div>
          <div class="table-responsive">
            <table class="table table-bordered items" id="itemsTable">
              <thead>
                <tr>
                  <th style="min-width:650px;">Device / Details</th>
                  <th style="width:140px;">Amount</th>
                  <th style="width:80px;">Action</th>
                </tr>
              </thead>
              <tbody></tbody>
            </table>
          </div>

          <button type="button" class="btn btn-success" id="addRowBtn">
            <i class="fa fa-plus"></i> Add Row
          </button>
        </div>

        <div class="totals-box">
          <table class="table table-bordered">
            <tr><th>Subtotal</th><td id="sum_subtotal">0.00</td></tr>
            <tr><th>Grand Total</th><td id="sum_total"><strong>0.00</strong></td></tr>
          </table>
        </div>

        <div style="margin-top:16px;">
          <button type="submit" class="btn btn-primary btn-lg">Save Invoice</button>
          <a href="invoices.php" class="btn btn-default btn-lg">Back</a>
        </div>
      </form>
    </div>
  </div>
</section>
</div>

<div class="modal fade" id="addClientModal">
  <div class="modal-dialog">
    <div class="modal-content">
      <form method="post">
        <input type="hidden" name="save_customer" value="1">
        <div class="modal-header">
          <button type="button" class="close" data-dismiss="modal">&times;</button>
          <h4 class="modal-title">Add Client</h4>
        </div>

        <div class="modal-body">
          <div class="form-group">
            <label>Customer Name</label>
            <input type="text" name="new_customer_name" class="form-control" required>
          </div>
          <div class="form-group">
            <label>Phone</label>
            <input type="text" name="new_customer_phone" class="form-control">
          </div>
          <div class="form-group">
            <label>Email</label>
            <input type="email" name="new_customer_email" class="form-control">
          </div>
          <div class="form-group">
            <label>Address</label>
            <textarea name="new_customer_address" class="form-control" rows="3"></textarea>
          </div>
        </div>

        <div class="modal-footer">
          <button type="submit" class="btn btn-primary">Save Client</button>
          <button type="button" class="btn btn-default" data-dismiss="modal">Close</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script src="../bower_components/jquery/dist/jquery.min.js"></script>

<script>
$("#customer-box").keyup(function() {
    var query = $(this).val().trim();

    if (query.length >= 2) {
        $.ajax({
            url: "search_client.php",
            method: "POST",
            data: { type: "client", query: query },
            success: function(data) {
                $("#customer-box-result").html(data).show();
            }
        });
    } else {
        $("#customer-box-result").hide();
    }
});

$(document).on('click', '.customer-item', function() {
    var id = $(this).data('id');
    var name = $(this).data('name');
    var phone = $(this).data('phone');

    $('#customer_id').val(id);
    $('#customer_name').html('<strong>' + name + '</strong>');
    $('#customer_phone').html(phone ? 'Phone: ' + phone : '');
    $('#customer-box').val(name);
    $("#customer-box-result").hide();
});

const selectedDevices = new Set();

function addRow() {
    const tbody = document.querySelector('#itemsTable tbody');
    const tr = document.createElement('tr');

    tr.innerHTML = `
      <td>
        <div class="inline-item-box">
          <div class="frmSearch" style="position:relative; width:280px;">
            <input type="text" class="form-control device-search-input"
                   placeholder="Type IMEI or Device Name" autocomplete="off" required>
            <div class="device-search-result"></div>
          </div>

          <input type="hidden" name="device_id[]" class="device-id-hidden">

          <input type="text" name="description[]" class="form-control desc-input"
                 placeholder="Description" style="width:180px;" readonly>

          <input type="text" name="plate_no[]" class="form-control plate-input"
                 placeholder="Plate" style="width:110px;">

          <input type="text" name="simcard_no[]" class="form-control sim-input"
                 placeholder="SIM Number *" style="width:130px;" required>
        </div>
      </td>

      <td>
        <input type="number" name="amount[]" class="form-control amount-input"
               step="0.01" value="0.00" min="0" style="width:140px;">
      </td>

      <td>
        <button type="button" class="btn btn-danger btn-sm remove-row">
            <i class="fa fa-times"></i>
        </button>
      </td>
    `;

    tbody.appendChild(tr);

    const searchInput = tr.querySelector('.device-search-input');
    const resultDiv = tr.querySelector('.device-search-result');
    const deviceIdHidden = tr.querySelector('.device-id-hidden');
    const descInput = tr.querySelector('.desc-input');
    const amountInput = tr.querySelector('.amount-input');

    $(searchInput).keyup(function() {
        var query = $(this).val().trim();

        if (query.length >= 2) {
            $.ajax({
                url: "search_client.php",
                method: "POST",
                data: { type: "device", query: query },
                success: function(data) {
                    $(resultDiv).html(data).show();
                }
            });
        } else {
            $(resultDiv).hide();
        }
    });

    $(resultDiv).on('click', '.device-item', function() {
        var id = String($(this).data('id'));
        var imei = $(this).data('imei') || '';
        var name = $(this).data('name') || '';
        var price = $(this).data('price') || 0;

        if (selectedDevices.has(id)) {
            alert("Device/IMEI hii tayari imeongezwa kwenye invoice hii.");
            return;
        }

        if (deviceIdHidden.value) {
            selectedDevices.delete(deviceIdHidden.value);
        }

        selectedDevices.add(id);

        deviceIdHidden.value = id;
        searchInput.value = (imei ? imei + ' - ' : '') + name;
        descInput.value = name;
        amountInput.value = parseFloat(price || 0).toFixed(2);

        $(resultDiv).hide();
        calculateAll();
    });

    tr.querySelector('.remove-row').addEventListener('click', function() {
        const id = deviceIdHidden.value;
        if (id) selectedDevices.delete(id);
        tr.remove();
        calculateAll();
    });

    amountInput.addEventListener('input', calculateAll);
}

function getInvoiceTotal() {
    let total = 0;

    document.querySelectorAll('.amount-input').forEach(el => {
        total += parseFloat(el.value || 0);
    });

    return total;
}

function calculateAll() {
    let total = getInvoiceTotal();

    document.getElementById('sum_subtotal').textContent = total.toFixed(2);
    document.getElementById('sum_total').innerHTML = '<strong>' + total.toFixed(2) + '</strong>';

    updatePaymentPreview();
}

function updatePaymentPreview() {
    let total = getInvoiceTotal();
    let status = document.getElementById('payment_status').value;
    let receivedInput = document.getElementById('received_amount');
    let receivedBox = document.getElementById('receivedAmountBox');

    let paid = 0;
    let balance = total;

    if (status === 'unpaid') {
        receivedBox.style.display = 'none';
        receivedInput.value = '0.00';
        paid = 0;
        balance = total;
    }

    if (status === 'paid') {
        receivedBox.style.display = 'none';
        receivedInput.value = total.toFixed(2);
        paid = total;
        balance = 0;
    }

    if (status === 'partial') {
        receivedBox.style.display = 'block';
        paid = parseFloat(receivedInput.value || 0);

        if (paid < 0) paid = 0;
        if (paid > total) paid = total;

        balance = total - paid;
    }

    document.getElementById('preview_total').textContent = total.toFixed(2);
    document.getElementById('preview_paid').textContent = paid.toFixed(2);
    document.getElementById('preview_balance').textContent = balance.toFixed(2);
}

document.getElementById('payment_status').addEventListener('change', updatePaymentPreview);
document.getElementById('received_amount').addEventListener('input', updatePaymentPreview);

document.getElementById('invoiceForm').addEventListener('submit', function(e) {
    const customerId = document.getElementById('customer_id').value.trim();

    if (!customerId) {
        e.preventDefault();
        alert('Please select client first.');
        return false;
    }

    let total = getInvoiceTotal();
    let status = document.getElementById('payment_status').value;
    let received = parseFloat(document.getElementById('received_amount').value || 0);

    if (status === 'partial') {
        if (received <= 0) {
            e.preventDefault();
            alert('Weka kiasi alicholipa kwa malipo ya nusu.');
            return false;
        }

        if (received >= total) {
            e.preventDefault();
            alert('Kiasi cha malipo ya nusu kisiwe sawa au kuzidi total. Kama amelipa yote chagua Imelipwa Yote.');
            return false;
        }
    }

    let ids = [];
    let hasItem = false;
    let duplicate = false;
    let missingSim = false;
    let missingDevice = false;

    document.querySelectorAll('#itemsTable tbody tr').forEach(row => {
        const deviceId = row.querySelector('.device-id-hidden').value.trim();
        const simNo = row.querySelector('.sim-input').value.trim();

        if (deviceId) {
            hasItem = true;

            if (ids.includes(deviceId)) {
                duplicate = true;
            }

            ids.push(deviceId);

            if (!simNo) {
                missingSim = true;
            }
        } else {
            const desc = row.querySelector('.desc-input').value.trim();
            const search = row.querySelector('.device-search-input').value.trim();

            if (desc || search) {
                missingDevice = true;
            }
        }
    });

    if (!hasItem) {
        e.preventDefault();
        alert('Please add at least one device.');
        return false;
    }

    if (missingDevice) {
        e.preventDefault();
        alert('Please select device from search result.');
        return false;
    }

    if (duplicate) {
        e.preventDefault();
        alert('Device duplicate detected. One device cannot be added twice in same invoice.');
        return false;
    }

    if (missingSim) {
        e.preventDefault();
        alert('SIM number is required for every device.');
        return false;
    }
});

document.getElementById('addRowBtn').addEventListener('click', addRow);
addRow();
updatePaymentPreview();
</script>

<?php include "../includes/footer.php"; ?>