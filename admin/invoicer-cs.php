<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant', 'manager']);
require_once "../config/db.php";

$pageTitle = "Import Invoices With Items";
$error = '';
$success = '';
$report = [];

function clean_header($value)
{
    $value = trim((string)$value);
    $value = preg_replace('/^\xEF\xBB\xBF/', '', $value);
    $value = strtolower($value);
    $value = str_replace([' ', '-'], '_', $value);
    return $value;
}

function clean_text($value)
{
    return trim((string)$value);
}

function clean_amount($value)
{
    $value = trim((string)$value);
    $value = str_replace([',', 'TZS', 'tzs', 'Sh', 'sh', ' '], '', $value);
    return is_numeric($value) ? (float)$value : 0;
}

function normalize_date_value($value)
{
    $value = trim((string)$value);
    if ($value === '') {
        return null;
    }

    $formats = ['Y-m-d', 'd/m/Y', 'd-m-Y', 'm/d/Y', 'm-d-Y', 'd.m.Y'];
    foreach ($formats as $format) {
        $dt = DateTime::createFromFormat($format, $value);
        if ($dt && $dt->format($format) === $value) {
            return $dt->format('Y-m-d');
        }
    }

    $ts = strtotime($value);
    return $ts !== false ? date('Y-m-d', $ts) : null;
}

function normalize_name($value)
{
    $value = trim((string)$value);
    $value = strtolower($value);
    $value = str_replace(['.', ',', '-', '_', '/', '\\', '(', ')', '&', "'", '"'], ' ', $value);
    $value = preg_replace('/\s+/', ' ', $value);
    return trim($value);
}

function generate_username(PDO $pdo, $name, $prefix = 'user')
{
    $base = strtolower(trim((string)$name));
    $base = preg_replace('/[^a-z0-9]+/', '.', $base);
    $base = trim($base, '.');

    if ($base === '') {
        $base = $prefix;
    }

    $username = $base;
    $counter = 1;

    while (true) {
        $stmt = $pdo->prepare("SELECT id FROM users WHERE username = ? LIMIT 1");
        $stmt->execute([$username]);
        $exists = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$exists) {
            return $username;
        }

        $username = $base . $counter;
        $counter++;
    }
}

function get_role_id(PDO $pdo, array $roleNames)
{
    $placeholders = implode(',', array_fill(0, count($roleNames), '?'));
    $stmt = $pdo->prepare("
        SELECT id
        FROM roles
        WHERE LOWER(role_name) IN ($placeholders)
        ORDER BY id ASC
        LIMIT 1
    ");
    $stmt->execute(array_map('strtolower', $roleNames));
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ? (int)$row['id'] : null;
}

function find_customer_id(PDO $pdo, $customerName)
{
    $customerName = clean_text($customerName);
    if ($customerName === '') {
        return null;
    }

    $stmt = $pdo->prepare("
        SELECT id
        FROM customers
        WHERE LOWER(TRIM(customer_name)) = LOWER(TRIM(?))
        LIMIT 1
    ");
    $stmt->execute([$customerName]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        return (int)$row['id'];
    }

    $stmt = $pdo->query("SELECT id, customer_name FROM customers");
    $customers = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $target = normalize_name($customerName);

    foreach ($customers as $customer) {
        $dbName = normalize_name($customer['customer_name'] ?? '');
        if ($dbName === $target) {
            return (int)$customer['id'];
        }
    }

    foreach ($customers as $customer) {
        $dbName = normalize_name($customer['customer_name'] ?? '');
        if ($dbName !== '' && $target !== '') {
            if (strpos($dbName, $target) !== false || strpos($target, $dbName) !== false) {
                return (int)$customer['id'];
            }
        }
    }

    return null;
}

function create_customer(PDO $pdo, $customerName, $createdBy)
{
    $stmt = $pdo->prepare("
        INSERT INTO customers (
            customer_type,
            customer_name,
            status,
            created_by,
            created_at,
            updated_at
        ) VALUES (
            'individual', ?, 'active', ?, NOW(), NOW()
        )
    ");
    $stmt->execute([$customerName, $createdBy]);

    return (int)$pdo->lastInsertId();
}

function find_active_user_any_role(PDO $pdo, $value)
{
    $value = clean_text($value);
    if ($value === '') {
        return null;
    }

    $stmt = $pdo->prepare("
        SELECT id
        FROM users
        WHERE (
            LOWER(TRIM(full_name)) = LOWER(TRIM(?))
            OR LOWER(TRIM(username)) = LOWER(TRIM(?))
            OR LOWER(TRIM(COALESCE(email,''))) = LOWER(TRIM(?))
            OR LOWER(TRIM(COALESCE(phone,''))) = LOWER(TRIM(?))
            OR id = ?
        )
        AND status = 'active'
        LIMIT 1
    ");
    $stmt->execute([$value, $value, $value, $value, ctype_digit($value) ? (int)$value : 0]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($row) {
        return (int)$row['id'];
    }

    $stmt = $pdo->prepare("
        SELECT id
        FROM users
        WHERE (
            LOWER(full_name) LIKE LOWER(?)
            OR LOWER(username) LIKE LOWER(?)
        )
        AND status = 'active'
        ORDER BY id ASC
        LIMIT 1
    ");
    $stmt->execute(['%' . $value . '%', '%' . $value . '%']);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ? (int)$row['id'] : null;
}

function find_user_by_role(PDO $pdo, $value, array $roles)
{
    $value = clean_text($value);
    if ($value === '') {
        return null;
    }

    $placeholders = implode(',', array_fill(0, count($roles), '?'));

    $params = array_merge([$value, $value, $value, $value], array_map('strtolower', $roles));
    $stmt = $pdo->prepare("
        SELECT u.id
        FROM users u
        JOIN roles r ON u.role_id = r.id
        WHERE (
            LOWER(TRIM(u.full_name)) = LOWER(TRIM(?))
            OR LOWER(TRIM(u.username)) = LOWER(TRIM(?))
            OR LOWER(TRIM(COALESCE(u.email,''))) = LOWER(TRIM(?))
            OR LOWER(TRIM(COALESCE(u.phone,''))) = LOWER(TRIM(?))
        )
        AND LOWER(r.role_name) IN ($placeholders)
        AND u.status = 'active'
        LIMIT 1
    ");
    $stmt->execute($params);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        return (int)$row['id'];
    }

    $params = array_merge(['%' . $value . '%', '%' . $value . '%'], array_map('strtolower', $roles));
    $stmt = $pdo->prepare("
        SELECT u.id
        FROM users u
        JOIN roles r ON u.role_id = r.id
        WHERE (
            LOWER(u.full_name) LIKE LOWER(?)
            OR LOWER(u.username) LIKE LOWER(?)
        )
        AND LOWER(r.role_name) IN ($placeholders)
        AND u.status = 'active'
        ORDER BY u.id ASC
        LIMIT 1
    ");
    $stmt->execute($params);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ? (int)$row['id'] : null;
}

function create_user_with_role(PDO $pdo, $fullName, $roleName)
{
    $roleMap = [
        'sales_person' => ['sales_person'],
        'technician'   => ['technician']
    ];

    $roleId = get_role_id($pdo, $roleMap[$roleName] ?? [$roleName]);
    if (!$roleId) {
        throw new Exception("Role not found: " . $roleName);
    }

    $username = generate_username($pdo, $fullName, $roleName);
    $passwordHash = password_hash('123456', PASSWORD_DEFAULT);

    $stmt = $pdo->prepare("
        INSERT INTO users (
            full_name,
            username,
            email,
            phone,
            password,
            role_id,
            status,
            created_at,
            updated_at
        ) VALUES (
            ?, ?, NULL, NULL, ?, ?, 'active', NOW(), NOW()
        )
    ");
    $stmt->execute([
        $fullName,
        $username,
        $passwordHash,
        $roleId
    ]);

    return (int)$pdo->lastInsertId();
}

function find_device_id_by_imei(PDO $pdo, $imei)
{
    $imei = clean_text($imei);
    if ($imei === '') {
        return null;
    }

    $stmt = $pdo->prepare("
        SELECT id
        FROM devices
        WHERE TRIM(imei_no) = TRIM(?)
        LIMIT 1
    ");
    $stmt->execute([$imei]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ? (int)$row['id'] : null;
}

function close_technician_allocation(PDO $pdo, int $deviceId, int $technicianId)
{
    $stmt = $pdo->prepare("
        UPDATE device_allocations
        SET allocation_status = 'closed',
            closed_at = NOW(),
            notes = CONCAT(COALESCE(notes,''), ' | Closed by invoice import')
        WHERE device_id = ?
          AND technician_id = ?
          AND allocation_status = 'allocated'
    ");
    $stmt->execute([$deviceId, $technicianId]);
}

function update_device_as_sold(PDO $pdo, int $deviceId, int $customerId)
{
    $stmt = $pdo->prepare("
        UPDATE devices
        SET status = 'sold',
            current_holder_type = 'customer',
            current_holder_id = ?,
            updated_at = NOW()
        WHERE id = ?
    ");
    $stmt->execute([$customerId, $deviceId]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['csv_file'])) {
    if ($_FILES['csv_file']['error'] !== 0) {
        $error = "Failed to upload file.";
    } else {
        $tmpName = $_FILES['csv_file']['tmp_name'];
        $ext = strtolower(pathinfo($_FILES['csv_file']['name'], PATHINFO_EXTENSION));

        if ($ext !== 'csv') {
            $error = "Only CSV files are allowed.";
        } else {
            $handle = fopen($tmpName, 'r');

            if (!$handle) {
                $error = "Unable to read uploaded file.";
            } else {
                try {
                    $header = fgetcsv($handle);
                    if (!$header) {
                        throw new Exception("CSV file is empty.");
                    }

                    $header = array_map('clean_header', $header);

                    $requiredColumns = [
                        'invoice_no',
                        'customer_name',
                        'technician_name',
                        'sales_person_name',
                        'invoice_date',
                        'due_date',
                        'business_unit',
                        'notes',
                        'description',
                        'imei_no',
                        'plate_no',
                        'simcard_no',
                        'qty',
                        'unit_price',
                        'discount_amount',
                        'tax_amount',
                        'item_type'
                    ];

                    foreach ($requiredColumns as $col) {
                        if (!in_array($col, $header, true)) {
                            throw new Exception("Missing required column: {$col}");
                        }
                    }

                    $rows = [];
                    $rowNumber = 1;

                    while (($csvRow = fgetcsv($handle)) !== false) {
                        $rowNumber++;

                        if (count(array_filter($csvRow, function ($v) {
                            return trim((string)$v) !== '';
                        })) === 0) {
                            continue;
                        }

                        $data = [];
                        foreach ($header as $index => $columnName) {
                            $data[$columnName] = isset($csvRow[$index]) ? trim($csvRow[$index]) : '';
                        }

                        $invoiceNo = clean_text($data['invoice_no'] ?? '');
                        if ($invoiceNo === '') {
                            $report[] = "Row {$rowNumber}: skipped - invoice_no is empty.";
                            continue;
                        }

                        $rows[] = [
                            'row_number'        => $rowNumber,
                            'invoice_no'        => $invoiceNo,
                            'customer_name'     => clean_text($data['customer_name'] ?? ''),
                            'technician_name'   => clean_text($data['technician_name'] ?? ''),
                            'sales_person_name' => clean_text($data['sales_person_name'] ?? ''),
                            'invoice_date'      => normalize_date_value($data['invoice_date'] ?? ''),
                            'due_date'          => normalize_date_value($data['due_date'] ?? ''),
                            'business_unit'     => clean_text($data['business_unit'] ?? ''),
                            'notes'             => clean_text($data['notes'] ?? ''),
                            'description'       => clean_text($data['description'] ?? ''),
                            'imei_no'           => clean_text($data['imei_no'] ?? ''),
                            'plate_no'          => clean_text($data['plate_no'] ?? ''),
                            'simcard_no'        => clean_text($data['simcard_no'] ?? ''),
                            'qty'               => max(1, (int)($data['qty'] ?? 1)),
                            'unit_price'        => clean_amount($data['unit_price'] ?? 0),
                            'discount_amount'   => clean_amount($data['discount_amount'] ?? 0),
                            'tax_amount'        => clean_amount($data['tax_amount'] ?? 0),
                            'item_type'         => clean_text($data['item_type'] ?? 'device'),
                        ];
                    }

                    fclose($handle);

                    if (empty($rows)) {
                        throw new Exception("No valid rows found in CSV.");
                    }

                    $grouped = [];
                    foreach ($rows as $r) {
                        $grouped[$r['invoice_no']][] = $r;
                    }

                    $insertedInvoices = 0;
                    $insertedItems = 0;
                    $skippedInvoices = 0;
                    $createdCustomers = 0;
                    $createdSalesUsers = 0;
                    $createdTechnicians = 0;

                    $pdo->beginTransaction();

                    foreach ($grouped as $invoiceNo => $items) {
                        $first = $items[0];

                        $stmt = $pdo->prepare("SELECT id FROM invoices WHERE invoice_no = ? LIMIT 1");
                        $stmt->execute([$invoiceNo]);
                        if ($stmt->fetch(PDO::FETCH_ASSOC)) {
                            $skippedInvoices++;
                            $report[] = "Invoice {$invoiceNo}: skipped - already exists.";
                            continue;
                        }

                        $customerId = find_customer_id($pdo, $first['customer_name']);
                        if (!$customerId) {
                            $customerId = create_customer($pdo, $first['customer_name'], $_SESSION['user_id']);
                            $createdCustomers++;
                            $report[] = "Invoice {$invoiceNo}: customer created (" . $first['customer_name'] . ").";
                        }

                        $technicianId = null;
                        if ($first['technician_name'] !== '') {
                            $technicianId = find_user_by_role($pdo, $first['technician_name'], ['technician']);
                            if (!$technicianId) {
                                $technicianId = create_user_with_role($pdo, $first['technician_name'], 'technician');
                                $createdTechnicians++;
                                $report[] = "Invoice {$invoiceNo}: technician created (" . $first['technician_name'] . ").";
                            }
                        }

                        $salesPersonId = null;
                        if ($first['sales_person_name'] !== '') {
                            $salesPersonId = find_active_user_any_role($pdo, $first['sales_person_name']);
                            if (!$salesPersonId) {
                                $salesPersonId = create_user_with_role($pdo, $first['sales_person_name'], 'sales_person');
                                $createdSalesUsers++;
                                $report[] = "Invoice {$invoiceNo}: sales person created (" . $first['sales_person_name'] . ").";
                            }
                        }

                        if (!$first['invoice_date']) {
                            $skippedInvoices++;
                            $report[] = "Invoice {$invoiceNo}: skipped - invalid invoice_date.";
                            continue;
                        }

                        $subTotal = 0;
                        $discountTotal = 0;
                        $taxTotal = 0;
                        $grandTotal = 0;
                        $preparedItems = [];

                        foreach ($items as $item) {
                            if ($item['description'] === '' && $item['imei_no'] === '') {
                                continue;
                            }

                            $deviceId = find_device_id_by_imei($pdo, $item['imei_no']);
                            $lineSub = $item['qty'] * $item['unit_price'];
                            $lineTax = $item['tax_amount'];
                            $lineDiscount = $item['discount_amount'];
                            $lineTotal = ($lineSub - $lineDiscount) + $lineTax;

                            $subTotal += $lineSub;
                            $discountTotal += $lineDiscount;
                            $taxTotal += $lineTax;
                            $grandTotal += $lineTotal;

                            $preparedItems[] = [
                                'item_type'       => $item['item_type'] !== '' ? $item['item_type'] : 'device',
                                'device_id'       => $deviceId,
                                'description'     => $item['description'] !== '' ? $item['description'] : ($item['imei_no'] !== '' ? $item['imei_no'] : 'Imported Item'),
                                'qty'             => $item['qty'],
                                'unit_price'      => $item['unit_price'],
                                'discount_amount' => $lineDiscount,
                                'tax_amount'      => $lineTax,
                                'line_total'      => $lineTotal,
                                'plate_no'        => $item['plate_no'] !== '' ? $item['plate_no'] : null,
                                'simcard_no'      => $item['simcard_no'] !== '' ? $item['simcard_no'] : null,
                                'imei_no'         => $item['imei_no'] !== '' ? $item['imei_no'] : null,
                                'business_unit'   => $item['business_unit'] !== '' ? $item['business_unit'] : null,
                            ];
                        }

                        if (empty($preparedItems)) {
                            $skippedInvoices++;
                            $report[] = "Invoice {$invoiceNo}: skipped - no valid items.";
                            continue;
                        }

                        // import as pending approval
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
                                ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, 'unpaid', 'pending_approval', ?, ?, NOW(), NOW(), NOW()
                            )
                        ");
                        $stmt->execute([
                            $invoiceNo,
                            $customerId,
                            $_SESSION['user_id'],
                            $technicianId,
                            $salesPersonId,
                            $first['invoice_date'],
                            $first['due_date'],
                            $subTotal,
                            $discountTotal,
                            $taxTotal,
                            $grandTotal,
                            $grandTotal,
                            $first['notes'] !== '' ? $first['notes'] : null,
                            $_SESSION['user_id']
                        ]);

                        $invoiceId = (int)$pdo->lastInsertId();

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
                                imei_no,
                                business_unit
                            ) VALUES (
                                ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?
                            )
                        ");

                        foreach ($preparedItems as $item) {
                            $stmtItem->execute([
                                $invoiceId,
                                $item['item_type'],
                                $item['device_id'],
                                $item['description'],
                                $item['qty'],
                                $item['unit_price'],
                                $item['discount_amount'],
                                $item['tax_amount'],
                                $item['line_total'],
                                $item['plate_no'],
                                $item['simcard_no'],
                                $item['imei_no'],
                                $item['business_unit']
                            ]);

                            $invoiceItemId = (int)$pdo->lastInsertId();

                            if (!empty($item['device_id'])) {
                                // reduce technician stock immediately
                                if (!empty($technicianId)) {
                                    close_technician_allocation($pdo, (int)$item['device_id'], (int)$technicianId);
                                }

                                update_device_as_sold($pdo, (int)$item['device_id'], (int)$customerId);

                                // record stock movement
                                $stmtMove = $pdo->prepare("
                                    INSERT INTO stock_movements (
                                        device_id,
                                        movement_type,
                                        from_location,
                                        to_location,
                                        from_status,
                                        to_status,
                                        technician_id,
                                        customer_id,
                                        invoice_id,
                                        movement_date,
                                        done_by,
                                        notes
                                    ) VALUES (
                                        ?, 'sale_approval', ?, ?, 'assigned', 'sold', ?, ?, ?, NOW(), ?, ?
                                    )
                                ");
                                $stmtMove->execute([
                                    $item['device_id'],
                                    !empty($technicianId) ? 'technician:' . $technicianId : 'technician:unknown',
                                    'customer:' . $customerId,
                                    $technicianId,
                                    $customerId,
                                    $invoiceId,
                                    $_SESSION['user_id'],
                                    'Device marked sold during invoice CSV import'
                                ]);

                                $stmtInstallation = $pdo->prepare("
                                    INSERT INTO installations (
                                        invoice_id,
                                        invoice_item_id,
                                        customer_id,
                                        device_id,
                                        technician_id,
                                        installation_date,
                                        vehicle_plate_no,
                                        simcard_no,
                                        status,
                                        remarks,
                                        created_at,
                                        updated_at
                                    ) VALUES (
                                        ?, ?, ?, ?, ?, NOW(), ?, ?, 'pending', 'Auto-created from invoice import', NOW(), NOW()
                                    )
                                ");
                                $stmtInstallation->execute([
                                    $invoiceId,
                                    $invoiceItemId,
                                    $customerId,
                                    $item['device_id'],
                                    $technicianId,
                                    $item['plate_no'],
                                    $item['simcard_no']
                                ]);
                            }

                            $insertedItems++;
                        }

                        // log import action only, not approved
                        $stmtApproval = $pdo->prepare("
                            INSERT INTO invoice_approvals (
                                invoice_id,
                                action,
                                action_by,
                                comments,
                                action_date
                            ) VALUES (
                                ?, 'submitted', ?, ?, NOW()
                            )
                        ");
                        $stmtApproval->execute([
                            $invoiceId,
                            $_SESSION['user_id'],
                            'Invoice imported from CSV and waiting approval'
                        ]);

                        $insertedInvoices++;
                        $report[] = "Invoice {$invoiceNo}: imported successfully with " . count($preparedItems) . " item(s).";
                    }

                    $pdo->commit();

                    $success = "Import completed. Invoices inserted: {$insertedInvoices}, Items inserted: {$insertedItems}, Skipped invoices: {$skippedInvoices}, New customers: {$createdCustomers}, New sales users: {$createdSalesUsers}, New technicians: {$createdTechnicians}";
                } catch (Exception $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    $error = $e->getMessage();
                }
            }
        }
    }
}

include "../includes/header.php";
include "../includes/sidebar.php";
?>

<div class="content-wrapper">
    <section class="content-header">
        <h1>Import Invoices With Items</h1>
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
                <h3 class="box-title">Upload CSV</h3>
            </div>

            <form method="post" enctype="multipart/form-data">
                <div class="box-body">
                    <div class="form-group">
                        <label>Select CSV File</label>
                        <input type="file" name="csv_file" class="form-control" accept=".csv" required>
                    </div>

                    <div class="alert alert-info">
                        CSV columns:<br>
                        <strong>invoice_no, customer_name, technician_name, sales_person_name, invoice_date, due_date, business_unit, notes, description, imei_no, plate_no, simcard_no, qty, unit_price, discount_amount, tax_amount, item_type</strong>
                        <br><br>
                        Rules:
                        <br>- customer hayupo: ataundwa
                        <br>- sales person: user yeyote active anakubalika
                        <br>- sales person hayupo: ataundwa
                        <br>- technician hayupo: ataundwa
                        <br>- invoice status: pending_approval
                        <br>- payment status: unpaid
                        <br>- device ikipelekwa kwenye invoice: stock ya technician inapungua mara moja
                    </div>
                </div>

                <div class="box-footer">
                    <button type="submit" class="btn btn-primary">
                        <i class="fa fa-upload"></i> Import
                    </button>
                </div>
            </form>
        </div>

        <?php if (!empty($report)): ?>
            <div class="box">
                <div class="box-header with-border">
                    <h3 class="box-title">Import Report</h3>
                </div>
                <div class="box-body" style="max-height: 400px; overflow-y: auto;">
                    <ul>
                        <?php foreach ($report as $line): ?>
                            <li><?php echo htmlspecialchars($line); ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>
        <?php endif; ?>
    </section>
</div>

<?php include "../includes/footer.php"; ?>