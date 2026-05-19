<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant']);
require_once "../config/db.php";

$pageTitle = "Import Devices";
$error = '';
$success = '';

function h($v) {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

function tableExists(PDO $pdo, $tableName) {
    try {
        $stmt = $pdo->prepare("SHOW TABLES LIKE ?");
        $stmt->execute([$tableName]);
        return (bool)$stmt->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

function columnExists(PDO $pdo, $tableName, $columnName) {
    try {
        $stmt = $pdo->prepare("SHOW COLUMNS FROM `$tableName` LIKE ?");
        $stmt->execute([$columnName]);
        return (bool)$stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return false;
    }
}

function validId(PDO $pdo, $table, $id) {
    if (!$id || !is_numeric($id)) {
        return null;
    }

    try {
        $stmt = $pdo->prepare("SELECT id FROM `$table` WHERE id = ? LIMIT 1");
        $stmt->execute([(int)$id]);
        return $stmt->fetchColumn() ? (int)$id : null;
    } catch (Throwable $e) {
        return null;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['device_file'])) {
    if ($_FILES['device_file']['error'] !== 0) {
        $error = 'Failed to upload file.';
    } else {
        $fileName = $_FILES['device_file']['name'];
        $tmpName = $_FILES['device_file']['tmp_name'];
        $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

        if ($ext !== 'csv') {
            $error = 'Only CSV files are supported. Save Excel file as CSV first.';
        } else {
            $handle = fopen($tmpName, 'r');

            if (!$handle) {
                $error = 'Unable to read uploaded file.';
            } else {
                try {
                    $pdo->beginTransaction();

                    $header = fgetcsv($handle);

                    if (!$header) {
                        throw new Exception('CSV file is empty.');
                    }

                    $header = array_map(function ($h) {
                        return strtolower(trim($h));
                    }, $header);

                    $requiredColumns = ['device_name', 'imei_no'];

                    foreach ($requiredColumns as $col) {
                        if (!in_array($col, $header, true)) {
                            throw new Exception("Missing required column: {$col}");
                        }
                    }

                    $hasCategoryTable = tableExists($pdo, 'device_categories');
                    $hasBrandTable    = tableExists($pdo, 'brands');

                    $hasStockMovements = tableExists($pdo, 'stock_movements');

                    $inserted = 0;
                    $skipped = 0;
                    $errors = [];

                    while (($row = fgetcsv($handle)) !== false) {
                        if (count(array_filter($row, fn($v) => trim((string)$v) !== '')) === 0) {
                            continue;
                        }

                        $data = [];

                        foreach ($header as $index => $colName) {
                            $data[$colName] = isset($row[$index]) ? trim($row[$index]) : null;
                        }

                        $device_name    = trim($data['device_name'] ?? '');
                        $imei_no        = trim($data['imei_no'] ?? '');
                        $serial_no      = trim($data['serial_no'] ?? '');
                        $simcard_no     = trim($data['simcard_no'] ?? '');
                        $plate_no       = trim($data['plate_no'] ?? '');
                        $purchase_price = trim($data['purchase_price'] ?? '0');
                        $selling_price  = trim($data['selling_price'] ?? '0');
                        $status         = trim($data['status'] ?? 'in_store');
                        $category_id    = trim($data['category_id'] ?? '');
                        $brand_id       = trim($data['brand_id'] ?? '');

                        if ($device_name === '' || $imei_no === '') {
                            $skipped++;
                            continue;
                        }

                        $check = $pdo->prepare("SELECT id FROM devices WHERE TRIM(imei_no) = TRIM(?) LIMIT 1");
                        $check->execute([$imei_no]);

                        if ($check->fetch()) {
                            $skipped++;
                            continue;
                        }

                        $category_id = $hasCategoryTable ? validId($pdo, 'device_categories', $category_id) : null;
                        $brand_id    = $hasBrandTable ? validId($pdo, 'brands', $brand_id) : null;

                        if ($status === '') {
                            $status = 'in_store';
                        }

                        $stmt = $pdo->prepare("
                            INSERT INTO devices (
                                category_id,
                                brand_id,
                                device_name,
                                imei_no,
                                serial_no,
                                simcard_no,
                                plate_no,
                                purchase_price,
                                selling_price,
                                status,
                                current_holder_type,
                                created_by,
                                created_at,
                                updated_at
                            ) VALUES (
                                ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'store', ?, NOW(), NOW()
                            )
                        ");

                        $stmt->execute([
                            $category_id,
                            $brand_id,
                            $device_name,
                            $imei_no,
                            $serial_no !== '' ? $serial_no : null,
                            $simcard_no !== '' ? $simcard_no : null,
                            $plate_no !== '' ? $plate_no : null,
                            is_numeric($purchase_price) ? $purchase_price : 0,
                            is_numeric($selling_price) ? $selling_price : 0,
                            $status,
                            $_SESSION['user_id']
                        ]);

                        $deviceId = $pdo->lastInsertId();

                        if ($hasStockMovements) {
                            try {
                                $move = $pdo->prepare("
                                    INSERT INTO stock_movements (
                                        device_id,
                                        movement_type,
                                        from_location,
                                        to_location,
                                        from_status,
                                        to_status,
                                        movement_date,
                                        done_by,
                                        notes
                                    ) VALUES (
                                        ?, 'import', 'file', 'store', NULL, ?, NOW(), ?, 'Imported from CSV'
                                    )
                                ");

                                $move->execute([
                                    $deviceId,
                                    $status,
                                    $_SESSION['user_id']
                                ]);
                            } catch (Throwable $e) {
                                // Import device should not fail because stock movement failed.
                            }
                        }

                        $inserted++;
                    }

                    fclose($handle);
                    $pdo->commit();

                    $success = "Import completed. Inserted: {$inserted}, Skipped: {$skipped}";
                } catch (Exception $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }

                    if (isset($handle) && is_resource($handle)) {
                        fclose($handle);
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
        <h1>Import Devices</h1>
    </section>

    <section class="content">
        <?php if ($error): ?>
            <div class="alert alert-danger"><?php echo h($error); ?></div>
        <?php endif; ?>

        <?php if ($success): ?>
            <div class="alert alert-success"><?php echo h($success); ?></div>
        <?php endif; ?>

        <div class="box box-primary">
            <form method="post" enctype="multipart/form-data">
                <div class="box-body">

                    <div class="form-group">
                        <a href="../samples/devices_import_sample.csv" class="btn btn-success">
                            <i class="fa fa-download"></i> Download Sample File
                        </a>
                    </div>

                    <div class="form-group">
                        <label>Select CSV File</label>
                        <input type="file" name="device_file" class="form-control" accept=".csv" required>
                    </div>

                    <div class="alert alert-info">
                        <strong>Required columns:</strong> device_name, imei_no<br>
                        <strong>Optional columns:</strong> serial_no, simcard_no, plate_no, purchase_price, selling_price, status, category_id, brand_id<br>
                        <strong>Note:</strong> Kama category_id au brand_id haipo kwenye database, system itaweka NULL badala ya kuleta foreign key error.
                    </div>

                    <div class="form-group">
                        <label>Sample CSV format</label>
                        <pre>device_name,imei_no,serial_no,simcard_no,plate_no,purchase_price,selling_price,status,category_id,brand_id
GPS Tracker,123456789012345,SN001,255700000001,T123ABC,45000,80000,in_store,1,1
GPS Tracker,123456789012346,SN002,255700000002,T234BCD,45000,80000,in_store,,</pre>
                    </div>
                </div>

                <div class="box-footer">
                    <button type="submit" class="btn btn-primary">
                        <i class="fa fa-upload"></i> Import Devices
                    </button>
                    <a href="devices.php" class="btn btn-default">Back</a>
                </div>
            </form>
        </div>
    </section>
</div>

<?php include "../includes/footer.php"; ?>