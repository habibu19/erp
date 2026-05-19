<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant', 'manager']);
require_once "../config/db.php";

$pageTitle = "Import Manual Invoices";
$error = '';
$success = '';
$importReport = [];

/*
|--------------------------------------------------------------------------
| HELPERS
|--------------------------------------------------------------------------
*/
function cleanHeader($value)
{
    $value = trim((string)$value);
    $value = preg_replace('/^\xEF\xBB\xBF/', '', $value);
    $value = strtolower($value);
    $value = str_replace([' ', '-'], '_', $value);
    return $value;
}

function cleanText($value)
{
    return trim((string)$value);
}

function cleanAmount($value)
{
    $value = trim((string)$value);
    $value = str_replace([',', 'TZS', 'tzs', 'Sh', 'sh', ' '], '', $value);
    return is_numeric($value) ? (float)$value : 0;
}

function normalizeDateValue($value)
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
    if ($ts !== false) {
        return date('Y-m-d', $ts);
    }

    return null;
}

function normalizeName($value)
{
    $value = trim((string)$value);
    $value = strtolower($value);
    $value = str_replace(['.', ',', '-', '_', '/', '\\', '(', ')', '&', "'", '"'], ' ', $value);
    $value = preg_replace('/\s+/', ' ', $value);
    return trim($value);
}

function generateUsername(PDO $pdo, $name, $prefix = 'user')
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

function getRoleId(PDO $pdo, array $roleNames)
{
    $placeholders = implode(',', array_fill(0, count($roleNames), '?'));
    $stmt = $pdo->prepare("
        SELECT id, role_name
        FROM roles
        WHERE LOWER(role_name) IN ($placeholders)
        ORDER BY id ASC
        LIMIT 1
    ");
    $stmt->execute(array_map('strtolower', $roleNames));
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ? (int)$row['id'] : null;
}

function findCustomerId(PDO $pdo, $customerValue)
{
    $customerValue = cleanText($customerValue);
    if ($customerValue === '') {
        return null;
    }

    if (ctype_digit($customerValue)) {
        $stmt = $pdo->prepare("SELECT id FROM customers WHERE id = ? LIMIT 1");
        $stmt->execute([(int)$customerValue]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            return (int)$row['id'];
        }
    }

    $stmt = $pdo->prepare("
        SELECT id
        FROM customers
        WHERE LOWER(TRIM(customer_name)) = LOWER(TRIM(?))
        LIMIT 1
    ");
    $stmt->execute([$customerValue]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        return (int)$row['id'];
    }

    $stmt = $pdo->query("SELECT id, customer_name FROM customers");
    $customers = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $target = normalizeName($customerValue);

    foreach ($customers as $customer) {
        $dbName = normalizeName($customer['customer_name'] ?? '');
        if ($dbName === $target) {
            return (int)$customer['id'];
        }
    }

    foreach ($customers as $customer) {
        $dbName = normalizeName($customer['customer_name'] ?? '');
        if ($dbName !== '' && $target !== '') {
            if (strpos($dbName, $target) !== false || strpos($target, $dbName) !== false) {
                return (int)$customer['id'];
            }
        }
    }

    return null;
}

function createCustomer(PDO $pdo, $customerName, $createdBy)
{
    $stmt = $pdo->prepare("
        INSERT INTO customers (
            customer_name,
            created_by,
            created_at,
            updated_at
        ) VALUES (
            ?, ?, NOW(), NOW()
        )
    ");
    $stmt->execute([
        $customerName,
        $createdBy
    ]);

    return (int)$pdo->lastInsertId();
}

function findUserIdByRole(PDO $pdo, $value, array $roles)
{
    $value = cleanText($value);
    if ($value === '') {
        return null;
    }

    $rolePlaceholders = implode(',', array_fill(0, count($roles), '?'));

    if (ctype_digit($value)) {
        $params = array_merge([(int)$value], array_map('strtolower', $roles));
        $stmt = $pdo->prepare("
            SELECT u.id
            FROM users u
            LEFT JOIN roles r ON u.role_id = r.id
            WHERE u.id = ?
              AND LOWER(r.role_name) IN ($rolePlaceholders)
            LIMIT 1
        ");
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            return (int)$row['id'];
        }
    }

    $params = array_merge([$value, $value, $value, $value], array_map('strtolower', $roles));
    $stmt = $pdo->prepare("
        SELECT u.id
        FROM users u
        LEFT JOIN roles r ON u.role_id = r.id
        WHERE (
            LOWER(TRIM(u.full_name)) = LOWER(TRIM(?))
            OR LOWER(TRIM(u.username)) = LOWER(TRIM(?))
            OR LOWER(TRIM(COALESCE(u.email,''))) = LOWER(TRIM(?))
            OR LOWER(TRIM(COALESCE(u.phone,''))) = LOWER(TRIM(?))
        )
        AND LOWER(r.role_name) IN ($rolePlaceholders)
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
        LEFT JOIN roles r ON u.role_id = r.id
        WHERE (
            LOWER(u.full_name) LIKE LOWER(?)
            OR LOWER(u.username) LIKE LOWER(?)
        )
        AND LOWER(r.role_name) IN ($rolePlaceholders)
        ORDER BY u.id ASC
        LIMIT 1
    ");
    $stmt->execute($params);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ? (int)$row['id'] : null;
}

function createUserByRole(PDO $pdo, $fullName, $roleName, $createdBy)
{
    $fullName = cleanText($fullName);
    if ($fullName === '') {
        return null;
    }

    $roleMap = [
        'sales_person' => ['sales_person', 'sales'],
        'technician'   => ['technician']
    ];

    $roleNames = $roleMap[$roleName] ?? [$roleName];
    $roleId = getRoleId($pdo, $roleNames);

    if (!$roleId) {
        throw new Exception("Role not found for " . $roleName);
    }

    $username = generateUsername($pdo, $fullName, $roleName);
    $defaultPassword = password_hash('123456', PASSWORD_DEFAULT);

    $stmt = $pdo->prepare("
        INSERT INTO users (
            role_id,
            full_name,
            username,
            password,
            status,
            created_at,
            updated_at
        ) VALUES (
            ?, ?, ?, ?, 'active', NOW(), NOW()
        )
    ");
    $stmt->execute([
        $roleId,
        $fullName,
        $username,
        $defaultPassword
    ]);

    return (int)$pdo->lastInsertId();
}

function findDeviceIdByImei(PDO $pdo, $imei)
{
    $imei = cleanText($imei);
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

/*
|--------------------------------------------------------------------------
| IMPORT
|--------------------------------------------------------------------------
*/
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['csv_file'])) {
    if ($_FILES['csv_file']['error'] !== 0) {
        $error = "Failed to upload file.";
    } else {
        $tmpName = $_FILES['csv_file']['tmp_name'];
        $ext = strtolower(pathinfo($_FILES['csv_file']['name'], PATHINFO_EXTENSION));

        if ($ext !== 'csv') {
            $error = "Only CSV files are allowed. Save the Excel file as CSV first.";
        } else {
            $handle = fopen($tmpName, 'r');

            if (!$handle) {
                $error = "Unable to read uploaded file.";
            } else {
                try {
                    $pdo->beginTransaction();

                    $header = fgetcsv($handle);
                    if (!$header) {
                        throw new Exception("CSV file is empty.");
                    }

                    $header = array_map('cleanHeader', $header);

                    $requiredColumns = [
                        'invoice_no',
                        'customer_name',
                        'invoice_date',
                        'total_amount',
                        'paid_amount',
                        'business_unit'
                    ];

                    foreach ($requiredColumns as $col) {
                        if (!in_array($col, $header, true)) {
                            throw new Exception("Missing required column: {$col}");
                        }
                    }

                    $inserted = 0;
                    $skipped = 0;
                    $rowNumber = 1;
                    $createdCustomers = 0;
                    $createdSalesUsers = 0;
                    $createdTechnicians = 0;

                    while (($row = fgetcsv($handle)) !== false) {
                        $rowNumber++;

                        if (count(array_filter($row, function ($v) {
                            return trim((string)$v) !== '';
                        })) === 0) {
                            continue;
                        }

                        $data = [];
                        foreach ($header as $index => $columnName) {
                            $data[$columnName] = isset($row[$index]) ? cleanText($row[$index]) : '';
                        }

                        $invoiceNo    = cleanText($data['invoice_no'] ?? '');
                        $customerRaw  = cleanText($data['customer_name'] ?? '');
                        $salesRaw     = cleanText($data['sales_person'] ?? '');
                        $techRaw      = cleanText($data['technician'] ?? '');
                        $invoiceDate  = normalizeDateValue($data['invoice_date'] ?? '');
                        $dueDate      = normalizeDateValue($data['due_date'] ?? '');
                        $totalAmount  = cleanAmount($data['total_amount'] ?? 0);
                        $paidAmount   = cleanAmount($data['paid_amount'] ?? 0);
                        $businessUnit = cleanText($data['business_unit'] ?? '');
                        $description  = cleanText($data['description'] ?? '');
                        $imeiNo       = cleanText($data['imei_no'] ?? '');
                        $plateNo      = cleanText($data['plate_no'] ?? '');
                        $simcardNo    = cleanText($data['simcard_no'] ?? '');
                        $notes        = cleanText($data['notes'] ?? '');

                        if ($invoiceNo === '') {
                            $skipped++;
                            $importReport[] = "Row {$rowNumber}: skipped - invoice_no is empty.";
                            continue;
                        }

                        if ($customerRaw === '') {
                            $skipped++;
                            $importReport[] = "Row {$rowNumber} ({$invoiceNo}): skipped - customer_name is empty.";
                            continue;
                        }

                        if (!$invoiceDate) {
                            $skipped++;
                            $importReport[] = "Row {$rowNumber} ({$invoiceNo}): skipped - invalid invoice_date.";
                            continue;
                        }

                        if ($totalAmount <= 0) {
                            $skipped++;
                            $importReport[] = "Row {$rowNumber} ({$invoiceNo}): skipped - total_amount must be greater than 0.";
                            continue;
                        }

                        if ($businessUnit === '') {
                            $skipped++;
                            $importReport[] = "Row {$rowNumber} ({$invoiceNo}): skipped - business_unit is empty.";
                            continue;
                        }

                        $stmt = $pdo->prepare("SELECT id FROM invoices WHERE invoice_no = ? LIMIT 1");
                        $stmt->execute([$invoiceNo]);
                        if ($stmt->fetch(PDO::FETCH_ASSOC)) {
                            $skipped++;
                            $importReport[] = "Row {$rowNumber} ({$invoiceNo}): skipped - duplicate invoice number.";
                            continue;
                        }

                        // customer find or create
                        $customerId = findCustomerId($pdo, $customerRaw);
                        if (!$customerId) {
                            $customerId = createCustomer($pdo, $customerRaw, $_SESSION['user_id']);
                            $createdCustomers++;
                            $importReport[] = "Row {$rowNumber} ({$invoiceNo}): customer created ({$customerRaw}).";
                        }

                        // sales find or create
                        $salesPersonId = null;
                        if ($salesRaw !== '') {
                            $salesPersonId = findUserIdByRole($pdo, $salesRaw, ['sales_person', 'sales']);
                            if (!$salesPersonId) {
                                $salesPersonId = createUserByRole($pdo, $salesRaw, 'sales_person', $_SESSION['user_id']);
                                $createdSalesUsers++;
                                $importReport[] = "Row {$rowNumber} ({$invoiceNo}): sales person created ({$salesRaw}).";
                            }
                        }

                        // technician find or create
                        $technicianId = null;
                        if ($techRaw !== '') {
                            $technicianId = findUserIdByRole($pdo, $techRaw, ['technician']);
                            if (!$technicianId) {
                                $technicianId = createUserByRole($pdo, $techRaw, 'technician', $_SESSION['user_id']);
                                $createdTechnicians++;
                                $importReport[] = "Row {$rowNumber} ({$invoiceNo}): technician created ({$techRaw}).";
                            }
                        }

                        if ($paidAmount < 0) {
                            $paidAmount = 0;
                        }
                        if ($paidAmount > $totalAmount) {
                            $paidAmount = $totalAmount;
                        }

                        $balanceAmount = $totalAmount - $paidAmount;

                        if ($paidAmount <= 0) {
                            $paymentStatus = 'unpaid';
                        } elseif ($paidAmount < $totalAmount) {
                            $paymentStatus = 'partial';
                        } else {
                            $paymentStatus = 'paid';
                            $balanceAmount = 0;
                        }

                        $invoiceStatus = 'approved';
                        $deviceId = findDeviceIdByImei($pdo, $imeiNo);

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
                            $invoiceNo,
                            $customerId,
                            $_SESSION['user_id'],
                            $technicianId,
                            $salesPersonId,
                            $invoiceDate,
                            $dueDate,
                            $totalAmount,
                            $totalAmount,
                            $paidAmount,
                            $balanceAmount,
                            $paymentStatus,
                            $invoiceStatus,
                            $businessUnit,
                            $notes !== '' ? $notes : null,
                            $_SESSION['user_id'],
                            $_SESSION['user_id']
                        ]);

                        $invoiceId = (int)$pdo->lastInsertId();

                        $itemDescription = $description !== '' ? $description : 'Manual Imported Item';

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
                            $plateNo !== '' ? $plateNo : null,
                            $simcardNo !== '' ? $simcardNo : null,
                            $imeiNo !== '' ? $imeiNo : null,
                            $totalAmount,
                            $totalAmount
                        ]);

                        $inserted++;
                        $importReport[] = "Row {$rowNumber} ({$invoiceNo}): inserted successfully.";
                    }

                    fclose($handle);
                    $pdo->commit();

                    $success = "Import completed. Inserted: {$inserted}, Skipped: {$skipped}, New Customers: {$createdCustomers}, New Sales Users: {$createdSalesUsers}, New Technicians: {$createdTechnicians}";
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
        <h1>Import Manual Invoices</h1>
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
                        <strong>Required columns:</strong><br>
                        invoice_no, customer_name, invoice_date, total_amount, paid_amount, business_unit
                        <br><br>
                        <strong>Optional columns:</strong><br>
                        sales_person, technician, due_date, description, imei_no, plate_no, simcard_no, notes
                        <br><br>
                        <strong>Improved behavior:</strong><br>
                        customer akiwa hayupo → ataongezwa<br>
                        sales person akiwa hayupo → ataongezwa kama user wa sales<br>
                        technician akiwa hayupo → ataongezwa kama user wa technician<br>
                        default password ya user mpya: <strong>123456</strong>
                    </div>

<pre>invoice_no,customer_name,sales_person,technician,invoice_date,due_date,total_amount,paid_amount,business_unit,description,imei_no,plate_no,simcard_no,notes
INV-OLD-001,ABC Company,John Sales,Ali Technician,2026-03-01,2026-03-05,150000,150000,Lesotech,GPS Tracker,860123456789012,T123ABC,0712345678,Old manual invoice fully paid
INV-OLD-002,XYZ Traders,Mary Sales,Ali Technician,2026-03-02,2026-03-10,200000,50000,Lesotech,Fuel Sensor,860987654321000,T456DEF,0744556677,Old manual invoice partial paid
INV-OLD-003,Home Customer,,Ali Technician,2026-03-03,,120000,0,Personal,Dash Cam,860111222333444,,0755667788,Old manual invoice unpaid</pre>
                </div>

                <div class="box-footer">
                    <button type="submit" class="btn btn-primary">
                        <i class="fa fa-upload"></i> Import Invoices
                    </button>
                    <a href="index.php" class="btn btn-default">Back</a>
                </div>
            </form>
        </div>

        <?php if (!empty($importReport)): ?>
            <div class="box">
                <div class="box-header with-border">
                    <h3 class="box-title">Import Report</h3>
                </div>
                <div class="box-body" style="max-height: 400px; overflow-y: auto;">
                    <ul>
                        <?php foreach ($importReport as $line): ?>
                            <li><?php echo htmlspecialchars($line); ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>
        <?php endif; ?>
    </section>
</div>

<?php include "../includes/footer.php"; ?>