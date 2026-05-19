<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant', 'manager']);
require_once "../config/db.php";

$pageTitle = "Manual Bulk Invoice Entry";
$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_bulk_invoices'])) {
    $invoice_no      = $_POST['invoice_no'] ?? [];
    $customer_id     = $_POST['customer_id'] ?? [];
    $sales_person_id = $_POST['sales_person_id'] ?? [];
    $technician_id   = $_POST['technician_id'] ?? [];
    $invoice_date    = $_POST['invoice_date'] ?? [];
    $due_date        = $_POST['due_date'] ?? [];
    $total_amount    = $_POST['total_amount'] ?? [];
    $paid_amount     = $_POST['paid_amount'] ?? [];
    $business_unit   = $_POST['business_unit'] ?? [];
    $description     = $_POST['description'] ?? [];
    $imei_no         = $_POST['imei_no'] ?? [];
    $plate_no        = $_POST['plate_no'] ?? [];
    $simcard_no      = $_POST['simcard_no'] ?? [];
    $notes           = $_POST['notes'] ?? [];

    if (empty($invoice_no) || !is_array($invoice_no)) {
        $error = "Please add at least one invoice row.";
    } else {
        try {
            $pdo->beginTransaction();

            $inserted = 0;
            $skipped = 0;

            for ($i = 0; $i < count($invoice_no); $i++) {
                $invNo       = trim($invoice_no[$i] ?? '');
                $custId      = (int)($customer_id[$i] ?? 0);
                $salesId     = !empty($sales_person_id[$i]) ? (int)$sales_person_id[$i] : null;
                $techId      = !empty($technician_id[$i]) ? (int)$technician_id[$i] : null;
                $invDate     = trim($invoice_date[$i] ?? '');
                $dueDate     = trim($due_date[$i] ?? '');
                $total       = (float)($total_amount[$i] ?? 0);
                $paid        = (float)($paid_amount[$i] ?? 0);
                $unit        = trim($business_unit[$i] ?? '');
                $desc        = trim($description[$i] ?? '');
                $imei        = trim($imei_no[$i] ?? '');
                $plate       = trim($plate_no[$i] ?? '');
                $sim         = trim($simcard_no[$i] ?? '');
                $note        = trim($notes[$i] ?? '');

                if ($invNo === '' || $custId <= 0 || $invDate === '' || $total <= 0 || $unit === '') {
                    $skipped++;
                    continue;
                }

                // duplicate invoice number
                $stmt = $pdo->prepare("SELECT id FROM invoices WHERE invoice_no = ? LIMIT 1");
                $stmt->execute([$invNo]);
                if ($stmt->fetch(PDO::FETCH_ASSOC)) {
                    $skipped++;
                    continue;
                }

                if ($paid < 0) {
                    $paid = 0;
                }

                if ($paid > $total) {
                    $paid = $total;
                }

                $balance = $total - $paid;

                if ($paid <= 0) {
                    $paymentStatus = 'unpaid';
                } elseif ($paid < $total) {
                    $paymentStatus = 'partial';
                } else {
                    $paymentStatus = 'paid';
                    $balance = 0;
                }

                $invoiceStatus = 'pending_approval';

                // optional device lookup by IMEI
                $deviceId = null;
                if ($imei !== '') {
                    $stmt = $pdo->prepare("
                        SELECT id
                        FROM devices
                        WHERE imei_no = ?
                        LIMIT 1
                    ");
                    $stmt->execute([$imei]);
                    $device = $stmt->fetch(PDO::FETCH_ASSOC);
                    if ($device) {
                        $deviceId = (int)$device['id'];
                    }
                }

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
                        business_unit,
                        notes,
                        submitted_by,
                        submitted_at,
                        approved_by,
                        approved_at,
                        created_at,
                        updated_at
                    ) VALUES (
                        ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?, NOW(), NOW(), NOW()
                    )
                ");
                $stmt->execute([
                    $invNo,
                    $custId,
                    $_SESSION['user_id'],
                    $techId,
                    $salesId,
                    $invDate,
                    $dueDate !== '' ? $dueDate : null,
                    $total,
                    $total,
                    $paid,
                    $balance,
                    $paymentStatus,
                    $invoiceStatus,
                    $unit,
                    $note !== '' ? $note : null,
                    $_SESSION['user_id'],
                    $_SESSION['user_id']
                ]);

                $invoiceId = (int)$pdo->lastInsertId();

                $itemDescription = $desc !== '' ? $desc : 'Manual Item';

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
                $stmtItem->execute([
                    $invoiceId,
                    $deviceId,
                    $itemDescription,
                    $plate !== '' ? $plate : null,
                    $sim !== '' ? $sim : null,
                    $imei !== '' ? $imei : null,
                    $total,
                    $total
                ]);

                $inserted++;
            }

            $pdo->commit();
            $success = "Bulk manual invoice entry completed. Inserted: {$inserted}, Skipped: {$skipped}";
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = $e->getMessage();
        }
    }
}

$customers = [];
$salesPeople = [];
$technicians = [];

try {
    $stmt = $pdo->query("
        SELECT id, customer_name
        FROM customers
        ORDER BY customer_name ASC
    ");
    $customers = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $customers = [];
}

try {
    $stmt = $pdo->query("
        SELECT u.id, u.full_name
        FROM users u
        LEFT JOIN roles r ON u.role_id = r.id
        WHERE LOWER(r.role_name) IN ('sales_person','sales','Technician')
          AND u.status = 'active'
        ORDER BY u.full_name ASC
    ");
    $salesPeople = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $salesPeople = [];
}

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

include "../includes/header.php";
include "../includes/sidebar.php";
?>

<div class="content-wrapper">
    <section class="content-header">
        <h1>Manual Bulk Invoice Entry</h1>
    </section>

    <section class="content">
        <?php if ($error): ?>
            <div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>

        <?php if ($success): ?>
            <div class="alert alert-success"><?php echo htmlspecialchars($success); ?></div>
        <?php endif; ?>

        <form method="post">
            <div class="box box-primary">
                <div class="box-header with-border">
                    <h3 class="box-title">Enter Old Manual Invoices</h3>
                    <div class="box-tools pull-right">
                        <button type="button" class="btn btn-primary btn-sm" id="addRowBtn">
                            <i class="fa fa-plus"></i> Add Row
                        </button>
                    </div>
                </div>

                <div class="box-body table-responsive">
                    <table class="table table-bordered table-striped" id="bulkInvoiceTable">
                        <thead>
                            <tr>
                                <th>Invoice No</th>
                                <th>Customer</th>
                                <th>Sales Person</th>
                                <th>Technician</th>
                                <th>Invoice Date</th>
                                <th>Due Date</th>
                                <th>Total</th>
                                <th>Paid</th>
                                <th>Business Unit</th>
                                <th>Description</th>
                                <th>IMEI No</th>
                                <th>Plate No</th>
                                <th>SIM Card</th>
                                <th>Notes</th>
                                <th>Remove</th>
                            </tr>
                        </thead>
                        <tbody id="invoiceRows">
                            <tr>
                                <td><input type="text" name="invoice_no[]" class="form-control" required></td>
                                <td>
                                    <select name="customer_id[]" class="form-control" required>
                                        <option value="">Customer</option>
                                        <?php foreach ($customers as $customer): ?>
                                            <option value="<?php echo $customer['id']; ?>">
                                                <?php echo htmlspecialchars($customer['customer_name']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </td>
                                <td>
                                    <select name="sales_person_id[]" class="form-control">
                                        <option value="">Sales Person</option>
                                        <?php foreach ($salesPeople as $sales): ?>
                                            <option value="<?php echo $sales['id']; ?>">
                                                <?php echo htmlspecialchars($sales['full_name']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </td>
                                <td>
                                    <select name="technician_id[]" class="form-control">
                                        <option value="">Technician</option>
                                        <?php foreach ($technicians as $tech): ?>
                                            <option value="<?php echo $tech['id']; ?>">
                                                <?php echo htmlspecialchars($tech['full_name']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </td>
                                <td><input type="date" name="invoice_date[]" class="form-control" required></td>
                                <td><input type="date" name="due_date[]" class="form-control"></td>
                                <td><input type="number" step="0.01" min="0" name="total_amount[]" class="form-control" required></td>
                                <td><input type="number" step="0.01" min="0" name="paid_amount[]" class="form-control" value="0"></td>
                                <td>
                                    <select name="business_unit[]" class="form-control" required>
                                        <option value="">Business Unit</option>
                                        <option value="Lesotech">Lesotech</option>
                                        <option value="Personal">Personal</option>
                                    </select>
                                </td>
                                <td><input type="text" name="description[]" class="form-control" placeholder="e.g GPS Tracker"></td>
                                <td><input type="text" name="imei_no[]" class="form-control" placeholder="IMEI No"></td>
                                <td><input type="text" name="plate_no[]" class="form-control" placeholder="Plate No"></td>
                                <td><input type="text" name="simcard_no[]" class="form-control" placeholder="SIM Card"></td>
                                <td><input type="text" name="notes[]" class="form-control"></td>
                                <td class="text-center">
                                    <button type="button" class="btn btn-danger btn-sm removeRowBtn">
                                        <i class="fa fa-trash"></i>
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="box-footer">
                    <button type="submit" name="save_bulk_invoices" class="btn btn-success">
                        <i class="fa fa-save"></i> Save Manual Invoices
                    </button>
                </div>
            </div>
        </form>
    </section>
</div>

<script src="../bower_components/jquery/dist/jquery.min.js"></script>
<script>
$(function () {
    const customerOptions = `<?php
        $html = '<option value="">Customer</option>';
        foreach ($customers as $customer) {
            $html .= '<option value="' . (int)$customer['id'] . '">' . htmlspecialchars($customer['customer_name'], ENT_QUOTES) . '</option>';
        }
        echo $html;
    ?>`;

    const salesOptions = `<?php
        $html = '<option value="">Sales Person</option>';
        foreach ($salesPeople as $sales) {
            $html .= '<option value="' . (int)$sales['id'] . '">' . htmlspecialchars($sales['full_name'], ENT_QUOTES) . '</option>';
        }
        echo $html;
    ?>`;

    const technicianOptions = `<?php
        $html = '<option value="">Technician</option>';
        foreach ($technicians as $tech) {
            $html .= '<option value="' . (int)$tech['id'] . '">' . htmlspecialchars($tech['full_name'], ENT_QUOTES) . '</option>';
        }
        echo $html;
    ?>`;

    $('#addRowBtn').on('click', function () {
        const row = `
            <tr>
                <td><input type="text" name="invoice_no[]" class="form-control" required></td>
                <td>
                    <select name="customer_id[]" class="form-control" required>
                        ${customerOptions}
                    </select>
                </td>
                <td>
                    <select name="sales_person_id[]" class="form-control">
                        ${salesOptions}
                    </select>
                </td>
                <td>
                    <select name="technician_id[]" class="form-control">
                        ${technicianOptions}
                    </select>
                </td>
                <td><input type="date" name="invoice_date[]" class="form-control" required></td>
                <td><input type="date" name="due_date[]" class="form-control"></td>
                <td><input type="number" step="0.01" min="0" name="total_amount[]" class="form-control" required></td>
                <td><input type="number" step="0.01" min="0" name="paid_amount[]" class="form-control" value="0"></td>
                <td>
                    <select name="business_unit[]" class="form-control" required>
                        <option value="">Business Unit</option>
                        <option value="Lesotech">Lesotech</option>
                        <option value="Personal">Personal</option>
                    </select>
                </td>
                <td><input type="text" name="description[]" class="form-control" placeholder="e.g GPS Tracker"></td>
                <td><input type="text" name="imei_no[]" class="form-control" placeholder="IMEI No"></td>
                <td><input type="text" name="plate_no[]" class="form-control" placeholder="Plate No"></td>
                <td><input type="text" name="simcard_no[]" class="form-control" placeholder="SIM Card"></td>
                <td><input type="text" name="notes[]" class="form-control"></td>
                <td class="text-center">
                    <button type="button" class="btn btn-danger btn-sm removeRowBtn">
                        <i class="fa fa-trash"></i>
                    </button>
                </td>
            </tr>
        `;
        $('#invoiceRows').append(row);
    });

    $(document).on('click', '.removeRowBtn', function () {
        if ($('#invoiceRows tr').length > 1) {
            $(this).closest('tr').remove();
        }
    });
});
</script>

<?php include "../includes/footer.php"; ?>