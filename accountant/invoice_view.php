<?php
require_once "../includes/auth.php";
requireRole(['accountant', 'admin', 'manager']);
require_once "../config/db.php";
require_once "../includes/functions.php";
require_once "../includes/bank_ledger.php";

$pageTitle = "Invoice Approval";
$error = '';
$success = flash('success');
$invoice_id = (int)($_GET['id'] ?? 0);
if ($invoice_id <= 0) die('Invalid invoice ID.');

function paymentBadge($status) {
    $map = ['paid' => 'success', 'partial' => 'warning', 'unpaid' => 'danger'];
    $cls = $map[strtolower($status ?? 'unpaid')] ?? 'default';
    return '<span class="label label-' . $cls . '">' . htmlspecialchars(ucfirst($status ?: 'unpaid')) . '</span>';
}

function invoiceStatusBadge($status) {
    $map = [
        'approved' => 'success',
        'rejected' => 'danger',
        'pending_approval' => 'warning',
        'unapproved' => 'warning',
        'draft' => 'default'
    ];
    $label = str_replace('_', ' ', $status ?: 'draft');
    $cls = $map[strtolower($status ?? 'draft')] ?? 'default';
    return '<span class="label label-' . $cls . '">' . htmlspecialchars(ucwords($label)) . '</span>';
}

function generateInvoiceLedgerRef(): string {
    return 'INV-' . date('Ymd') . '-' . rand(1000, 9999);
}

function h($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function findBankAccount(PDO $pdo, int $bankAccountId): ?array {
    if ($bankAccountId <= 0) return null;

    $stmt = $pdo->prepare("
        SELECT *
        FROM bank_accounts
        WHERE id = ?
        LIMIT 1
    ");
    $stmt->execute([$bankAccountId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ?: null;
}

function addBankAccountBalance(PDO $pdo, int $bankAccountId, float $amount): void {
    if ($bankAccountId <= 0 || $amount <= 0) {
        return;
    }

    $columns = [];
    $stmt = $pdo->query("SHOW COLUMNS FROM bank_accounts");
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $col) {
        $columns[$col['Field']] = true;
    }

    $balanceColumn = null;
    foreach (['current_balance', 'balance', 'account_balance', 'available_balance'] as $candidate) {
        if (isset($columns[$candidate])) {
            $balanceColumn = $candidate;
            break;
        }
    }

    if ($balanceColumn === null) {
        throw new Exception('Hakuna balance column inayopatikana kwenye bank_accounts.');
    }

    $sql = "UPDATE bank_accounts SET {$balanceColumn} = COALESCE({$balanceColumn}, 0) + ? WHERE id = ?";
    $update = $pdo->prepare($sql);
    $update->execute([$amount, $bankAccountId]);

    if ($update->rowCount() === 0) {
        throw new Exception('Imeshindikana kuongeza kiasi kwenye bank account iliyochaguliwa.');
    }
}

function ensureSimpleStockTables(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS simcard_stock (
            id INT AUTO_INCREMENT PRIMARY KEY,
            total INT NOT NULL DEFAULT 0
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS business_unit_stock (
            id INT AUTO_INCREMENT PRIMARY KEY,
            business_unit VARCHAR(50) NOT NULL,
            total INT NOT NULL DEFAULT 0
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $simExists = (int)$pdo->query("SELECT COUNT(*) FROM simcard_stock")->fetchColumn();
    if ($simExists === 0) {
        $pdo->exec("INSERT INTO simcard_stock (total) VALUES (0)");
    }

    $check = $pdo->prepare("SELECT COUNT(*) FROM business_unit_stock WHERE business_unit = ?");
    $insert = $pdo->prepare("INSERT INTO business_unit_stock (business_unit, total) VALUES (?, 0)");

    foreach (['Lesotech', 'Personal'] as $unit) {
        $check->execute([$unit]);
        if ((int)$check->fetchColumn() === 0) {
            $insert->execute([$unit]);
        }
    }
}

function getInvoiceRequiredStockQty(PDO $pdo, int $invoiceId): int {
    $stmt = $pdo->prepare("
        SELECT 
            COALESCE(SUM(
                CASE 
                    WHEN qty IS NULL OR qty <= 0 THEN 1
                    ELSE qty
                END
            ), 0) AS total_qty
        FROM invoice_items
        WHERE invoice_id = ?
    ");
    $stmt->execute([$invoiceId]);
    return (int)($stmt->fetchColumn() ?? 0);
}

function getSimcardStockForUpdate(PDO $pdo): array {
    $stmt = $pdo->query("SELECT * FROM simcard_stock ORDER BY id ASC LIMIT 1 FOR UPDATE");
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        throw new Exception('Simcard stock record haijapatikana.');
    }
    return $row;
}

function getBusinessUnitStockForUpdate(PDO $pdo, string $businessUnit): array {
    $stmt = $pdo->prepare("SELECT * FROM business_unit_stock WHERE business_unit = ? LIMIT 1 FOR UPDATE");
    $stmt->execute([$businessUnit]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        throw new Exception('Business unit stock haijapatikana kwa ' . $businessUnit . '.');
    }
    return $row;
}

function ensureStockActivityTable(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS stock_activity (
        id INT AUTO_INCREMENT PRIMARY KEY,
        stock_type VARCHAR(50) NOT NULL,
        stock_id INT NULL,
        business_unit VARCHAR(50) NULL,
        quantity_added INT NOT NULL DEFAULT 0,
        old_total INT NOT NULL DEFAULT 0,
        new_total INT NOT NULL DEFAULT 0,
        activity_date DATETIME NOT NULL,
        created_by INT NULL,
        note VARCHAR(255) NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function tableColumnExistsInvoiceStock(PDO $pdo, string $table, string $column): bool {
    try {
        $stmt = $pdo->prepare("SHOW COLUMNS FROM `$table` LIKE ?");
        $stmt->execute([$column]);
        return (bool)$stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return false;
    }
}

function normalizeInvoiceBusinessUnit(string $businessUnit): string {
    $u = strtoupper(trim($businessUnit));
    return (strpos($u, 'PERSONAL') !== false) ? 'Personal' : 'Lesotech';
}

function reduceSimpleStocks(PDO $pdo, array $invoice, string $businessUnit, int $qtyNeeded, int $userId): void {
    if ($qtyNeeded <= 0) {
        return;
    }

    ensureSimpleStockTables($pdo);
    ensureStockActivityTable($pdo);

    $invoiceId = (int)($invoice['id'] ?? 0);
    $invoiceNo = (string)($invoice['invoice_no'] ?? $invoiceId);
    $activityDate = !empty($invoice['invoice_date'])
        ? date('Y-m-d H:i:s', strtotime($invoice['invoice_date'] . ' 00:00:00'))
        : date('Y-m-d H:i:s');

    $unitName = normalizeInvoiceBusinessUnit($businessUnit ?: (string)($invoice['business_unit'] ?? 'Lesotech'));

    $sim = getSimcardStockForUpdate($pdo);
    $simOld = (int)($sim['total'] ?? 0);
    $simNew = $simOld - $qtyNeeded;

    $stmt = $pdo->prepare("UPDATE simcard_stock SET total = ? WHERE id = ?");
    $stmt->execute([$simNew, (int)$sim['id']]);

    $insertActivity = $pdo->prepare("
        INSERT INTO stock_activity
        (stock_type, stock_id, business_unit, quantity_added, old_total, new_total, activity_date, created_by, note)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");

    $insertActivity->execute([
        'simcard',
        (int)$sim['id'],
        'HALOTEL LINE',
        -$qtyNeeded,
        $simOld,
        $simNew,
        $activityDate,
        $userId ?: null,
        'Invoice ' . $invoiceNo . ' approved - simcard deducted'
    ]);

    $unitRow = getBusinessUnitStockForUpdate($pdo, $unitName);
    $unitOld = (int)($unitRow['total'] ?? 0);
    $unitNew = $unitOld - $qtyNeeded;

    $stmt = $pdo->prepare("UPDATE business_unit_stock SET total = ? WHERE id = ?");
    $stmt->execute([$unitNew, (int)$unitRow['id']]);

    $insertActivity->execute([
        'business_unit',
        (int)$unitRow['id'],
        $unitName,
        -$qtyNeeded,
        $unitOld,
        $unitNew,
        $activityDate,
        $userId ?: null,
        'Invoice ' . $invoiceNo . ' approved - ' . $unitName . ' stock deducted'
    ]);

    if ($invoiceId > 0 && tableColumnExistsInvoiceStock($pdo, 'invoices', 'simcard_stock_deducted')) {
        $mark = $pdo->prepare("UPDATE invoices SET simcard_stock_deducted = 1 WHERE id = ?");
        $mark->execute([$invoiceId]);
    }
}

/* ====================== ADDITIONAL HELPERS: DEVICE SALE STATUS ====================== */
function tableExistsLocal(PDO $pdo, string $tableName): bool {
    $stmt = $pdo->prepare("SHOW TABLES LIKE ?");
    $stmt->execute([$tableName]);
    return (bool)$stmt->fetchColumn();
}

function tableColumnExistsLocal(PDO $pdo, string $tableName, string $columnName): bool {
    $stmt = $pdo->prepare("SHOW COLUMNS FROM `{$tableName}` LIKE ?");
    $stmt->execute([$columnName]);
    return (bool)$stmt->fetch(PDO::FETCH_ASSOC);
}

function resolveInvoiceItemDeviceId(PDO $pdo, array $item): int {
    $deviceId = (int)($item['device_id'] ?? 0);
    if ($deviceId > 0) {
        return $deviceId;
    }

    $imeiNo = trim((string)($item['imei_no'] ?? ''));
    if ($imeiNo === '') {
        return 0;
    }

    $stmt = $pdo->prepare("SELECT id FROM devices WHERE imei_no = ? LIMIT 1");
    $stmt->execute([$imeiNo]);
    return (int)($stmt->fetchColumn() ?? 0);
}

function moveApprovedInvoiceDevicesToCustomer(PDO $pdo, array $invoice, int $invoiceId, int $approvedByUserId): void {
    $customerId = (int)($invoice['customer_id'] ?? 0);
    if ($customerId <= 0) {
        return;
    }

    $stmt = $pdo->prepare("
        SELECT ii.*
        FROM invoice_items ii
        WHERE ii.invoice_id = ?
    ");
    $stmt->execute([$invoiceId]);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (!$items) {
        return;
    }

    $hasUpdatedAt = tableColumnExistsLocal($pdo, 'devices', 'updated_at');
    $hasAssignedCustomerId = tableColumnExistsLocal($pdo, 'devices', 'assigned_customer_id');
    $hasCurrentHolderType = tableColumnExistsLocal($pdo, 'devices', 'current_holder_type');
    $hasCurrentHolderId = tableColumnExistsLocal($pdo, 'devices', 'current_holder_id');
    $hasStatus = tableColumnExistsLocal($pdo, 'devices', 'status');

    $hasDeviceMovements = tableExistsLocal($pdo, 'device_movements');
    $movementColumns = [];

    if ($hasDeviceMovements) {
        foreach ([
            'device_id',
            'movement_type',
            'from_holder_type',
            'from_holder_id',
            'to_holder_type',
            'to_holder_id',
            'from_status',
            'to_status',
            'user_id',
            'customer_id',
            'reference_id',
            'source_type',
            'invoice_id',
            'movement_date',
            'created_by',
            'notes'
        ] as $col) {
            $movementColumns[$col] = tableColumnExistsLocal($pdo, 'device_movements', $col);
        }
    }

    foreach ($items as $item) {
        $deviceId = resolveInvoiceItemDeviceId($pdo, $item);

        if ($deviceId <= 0) {
            continue;
        }

        $stmtDevice = $pdo->prepare("
            SELECT *
            FROM devices
            WHERE id = ?
            LIMIT 1
            FOR UPDATE
        ");
        $stmtDevice->execute([$deviceId]);
        $device = $stmtDevice->fetch(PDO::FETCH_ASSOC);

        if (!$device) {
            continue;
        }

        $oldHolderType = (string)($device['current_holder_type'] ?? '');
        $oldHolderId   = (int)($device['current_holder_id'] ?? 0);
        $oldStatus     = (string)($device['status'] ?? '');

        $alreadyAssignedToCustomer =
            strtolower(trim($oldHolderType)) === 'customer'
            && $oldHolderId === $customerId
            && strtolower(trim($oldStatus)) === 'sold';

        if ($alreadyAssignedToCustomer) {
            continue;
        }

        $updateParts = [];
        $updateParams = [];

        if ($hasStatus) {
            $updateParts[] = "status = ?";
            $updateParams[] = 'sold';
        }

        if ($hasCurrentHolderType) {
            $updateParts[] = "current_holder_type = ?";
            $updateParams[] = 'customer';
        }

        if ($hasCurrentHolderId) {
            $updateParts[] = "current_holder_id = ?";
            $updateParams[] = $customerId;
        }

        if ($hasAssignedCustomerId) {
            $updateParts[] = "assigned_customer_id = ?";
            $updateParams[] = $customerId;
        }

        if ($hasUpdatedAt) {
            $updateParts[] = "updated_at = NOW()";
        }

        if (!empty($updateParts)) {
            $updateParams[] = $deviceId;

            $sql = "
                UPDATE devices
                SET " . implode(', ', $updateParts) . "
                WHERE id = ?
            ";

            $updateStmt = $pdo->prepare($sql);
            $updateStmt->execute($updateParams);
        }

        if ($hasDeviceMovements) {
            $insertCols = [];
            $insertVals = [];
            $insertParams = [];

            $movementData = [
                'device_id'        => $deviceId,
                'movement_type'    => 'sale',
                'from_holder_type' => $oldHolderType ?: 'technician',
                'from_holder_id'   => $oldHolderId ?: null,
                'to_holder_type'   => 'customer',
                'to_holder_id'     => $customerId,
                'from_status'      => $oldStatus ?: 'assigned',
                'to_status'        => 'sold',
                'user_id'          => $oldHolderId ?: null,
                'customer_id'      => $customerId,
                'reference_id'     => $invoiceId,
                'source_type'      => 'invoice',
                'invoice_id'       => $invoiceId,
                'movement_date'    => date('Y-m-d H:i:s'),
                'created_by'       => $approvedByUserId,
                'notes'            => 'Device changed from assigned technician to customer after invoice approval'
            ];

            foreach ($movementData as $col => $val) {
                if (!empty($movementColumns[$col])) {
                    $insertCols[] = $col;
                    $insertVals[] = '?';
                    $insertParams[] = $val;
                }
            }

            if (!empty($insertCols)) {
                $insertSql = "
                    INSERT INTO device_movements
                    (" . implode(', ', $insertCols) . ")
                    VALUES (" . implode(', ', $insertVals) . ")
                ";

                $insertStmt = $pdo->prepare($insertSql);
                $insertStmt->execute($insertParams);
            }
        }
    }
}
/* ====================== END ADDITIONAL HELPERS ====================== */

// Preserve form values on error
$posted_bank_account_id   = (int)($_POST['bank_account_id'] ?? 0);
$posted_business_unit     = trim($_POST['business_unit'] ?? 'Lesotech');
$posted_income_account_id = (int)($_POST['income_account_id'] ?? 0);
$posted_received_amount   = (float)($_POST['received_amount'] ?? 0);
$posted_funds_amount      = (float)($_POST['funds_amount'] ?? 0);
$posted_contract_note     = trim($_POST['contract_note'] ?? '');

// ====================== PROCESS PAYMENT ======================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_invoice_payment'])) {
    $bank_account_id   = (int)($_POST['bank_account_id'] ?? 0);
    $business_unit     = trim($_POST['business_unit'] ?? '');
    $income_account_id = (int)($_POST['income_account_id'] ?? 0);
    $received_amount   = round((float)($_POST['received_amount'] ?? 0), 2);
    $funds_amount      = round((float)($_POST['funds_amount'] ?? 0), 2);
    $contract_note     = trim($_POST['contract_note'] ?? '');

    try {
        ensureSimpleStockTables($pdo);

        if ($received_amount < 0 || $funds_amount < 0) {
            throw new Exception('Kiasi hakiwezi kuwa hasi.');
        }

        if ($received_amount <= 0 && $funds_amount <= 0) {
            throw new Exception('Weka kiasi cha malipo angalau kwenye Bank/Cash au Technician Funds.');
        }

        if ($income_account_id <= 0) {
            throw new Exception('Tafadhali chagua Income Account.');
        }

        if ($business_unit === '') {
            throw new Exception('Tafadhali chagua Business Unit.');
        }

        $validatedBankAccount = null;
        if (($received_amount + $funds_amount) > 0) {
            if ($bank_account_id <= 0) {
                throw new Exception('Tafadhali chagua Bank Account ambako pesa itaingia.');
            }

            $validatedBankAccount = findBankAccount($pdo, $bank_account_id);

            if (!$validatedBankAccount) {
                throw new Exception('Bank account not found. Selected ID: ' . $bank_account_id);
            }

            if (isset($validatedBankAccount['status']) && trim(strtolower((string)$validatedBankAccount['status'])) !== 'active') {
                throw new Exception('Bank account exists but is inactive. Selected ID: ' . $bank_account_id);
            }
        }

        $stmt = $pdo->prepare("
            SELECT id, account_code, account_name
            FROM chart_of_accounts
            WHERE id = ?
            LIMIT 1
        ");
        $stmt->execute([$income_account_id]);
        $incomeAccount = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$incomeAccount) {
            throw new Exception('Income account not found.');
        }

        $pdo->beginTransaction();

        $stmt = $pdo->prepare("
            SELECT i.*, c.customer_name, c.phone, c.address,
                   tech.full_name AS technician_name,
                   sales.full_name AS sales_person_name
            FROM invoices i
            LEFT JOIN customers c ON c.id = i.customer_id
            LEFT JOIN users tech ON tech.id = i.technician_id
            LEFT JOIN users sales ON sales.id = i.sales_person_id
            WHERE i.id = ? LIMIT 1 FOR UPDATE
        ");
        $stmt->execute([$invoice_id]);
        $invoice = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$invoice) {
            throw new Exception('Invoice haipatikani.');
        }

        $oldInvoiceStatus = strtolower(trim((string)($invoice['invoice_status'] ?? '')));
        $wasAlreadyApproved = ($oldInvoiceStatus === 'approved');

        $technician_id = (int)($invoice['technician_id'] ?? 0);
        $total         = round((float)($invoice['total_amount'] ?? 0), 2);
        $oldPaid       = round((float)($invoice['paid_amount'] ?? 0), 2);
        $remaining     = max(round($total - $oldPaid, 2), 0);

        $total_received_now = round($received_amount + $funds_amount, 2);

        if ($total_received_now > $remaining + 0.009) {
            throw new Exception('Jumla ya malipo haiwezi kuzidi salio lililobaki: ' . number_format($remaining, 2));
        }

        $newPaid = round($oldPaid + $total_received_now, 2);
        if ($newPaid > $total && abs($newPaid - $total) < 0.02) {
            $newPaid = $total;
        }

        $balance = max(round($total - $newPaid, 2), 0);

        $paymentStatus = ($newPaid <= 0) ? 'unpaid' : ($balance > 0 ? 'partial' : 'paid');
        $invoiceStatus = ($newPaid <= 0) ? 'unapproved' : ($balance > 0 ? 'pending_approval' : 'approved');

        // Punguza stock only when invoice is becoming approved now
        if (!$wasAlreadyApproved && $invoiceStatus === 'approved') {
            $requiredQty = getInvoiceRequiredStockQty($pdo, $invoice_id);

            if ($requiredQty <= 0) {
                throw new Exception('Invoice hii haina items za kupunguza stock.');
            }

            reduceSimpleStocks($pdo, $invoice, $business_unit, $requiredQty, (int)($_SESSION['user_id'] ?? 0));
        }

        if ($funds_amount > 0) {
            if ($technician_id <= 0) {
                throw new Exception('Technician wa invoice hii hajapatikana kwa ajili ya kutumia funds.');
            }

            $stmt = $pdo->prepare("
                UPDATE funds
                SET amount = amount - ?, update_date = NOW()
                WHERE user_id = ? AND amount >= ?
            ");
            $stmt->execute([$funds_amount, $technician_id, $funds_amount]);

            if ($stmt->rowCount() === 0) {
                throw new Exception('Funds za technician hazitoshi.');
            }
        }

        $invoiceBankAccountId = ($bank_account_id > 0) ? $bank_account_id : null;

        $pdo->prepare("
            UPDATE invoices
            SET invoice_status = ?, paid_amount = ?, balance_amount = ?, payment_status = ?,
                bank_account_id = ?, revenue_account_id = ?, business_unit = ?,
                approved_by = CASE WHEN ? = 'approved' THEN ? ELSE approved_by END,
                approved_at = CASE WHEN ? = 'approved' THEN NOW() ELSE approved_at END,
                updated_at = NOW()
            WHERE id = ?
        ")->execute([
            $invoiceStatus,
            $newPaid,
            $balance,
            $paymentStatus,
            $invoiceBankAccountId,
            $income_account_id,
            $business_unit,
            $invoiceStatus,
            $_SESSION['user_id'],
            $invoiceStatus,
            $invoice_id
        ]);

        if ($received_amount > 0 && $bank_account_id > 0) {
            $bankNote = 'Invoice payment received';
            if ($contract_note !== '') {
                $bankNote .= ' | ' . $contract_note;
            }

            $stmt = $pdo->prepare("
                INSERT INTO daily_collections
                (collection_date, invoice_id, customer_id, source_type, reference_id, account_id,
                 business_unit, income_account_id, amount, received_by, created_by, notes)
                VALUES (CURDATE(), ?, ?, 'invoice', ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $invoice_id,
                $invoice['customer_id'],
                $invoice_id,
                $bank_account_id,
                $business_unit,
                $income_account_id,
                $received_amount,
                $_SESSION['user_id'],
                $_SESSION['user_id'],
                $bankNote
            ]);

            $collectionId = (int)$pdo->lastInsertId();

            ledger_add_entry($pdo, [
                'account_id'   => $bank_account_id,
                'entry_type'   => 'collection',
                'direction'    => 'in',
                'amount'       => $received_amount,
                'reference_no' => generateInvoiceLedgerRef(),
                'source_table' => 'daily_collections',
                'source_id'    => $collectionId,
                'description'  => 'Invoice payment received for invoice ' . ($invoice['invoice_no'] ?? $invoice_id),
                'created_by'   => $_SESSION['user_id']
            ]);
        }

        if ($funds_amount > 0) {
            $fundsNote = 'Invoice payment received from technician funds';
            if ($contract_note !== '') {
                $fundsNote .= ' | ' . $contract_note;
            }

            $stmt = $pdo->prepare("
                INSERT INTO daily_collections
                (collection_date, invoice_id, customer_id, source_type, reference_id, account_id,
                 business_unit, income_account_id, amount, received_by, created_by, notes)
                VALUES (CURDATE(), ?, ?, 'fund', ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $invoice_id,
                $invoice['customer_id'],
                $invoice_id,
                $bank_account_id,
                $business_unit,
                $income_account_id,
                $funds_amount,
                $_SESSION['user_id'],
                $_SESSION['user_id'],
                $fundsNote
            ]);

            $fundCollectionId = (int)$pdo->lastInsertId();

            ledger_add_entry($pdo, [
                'account_id'   => $bank_account_id,
                'entry_type'   => 'collection',
                'direction'    => 'in',
                'amount'       => $funds_amount,
                'reference_no' => generateInvoiceLedgerRef(),
                'source_table' => 'daily_collections',
                'source_id'    => $fundCollectionId,
                'description'  => 'Invoice payment received from technician funds for invoice ' . ($invoice['invoice_no'] ?? $invoice_id),
                'created_by'   => $_SESSION['user_id']
            ]);
        }

        /* ====================== ADDITIONAL: MARK DEVICES AS SOLD WHEN APPROVED ====================== */
        if ($invoiceStatus === 'approved') {
            moveApprovedInvoiceDevicesToCustomer($pdo, $invoice, $invoice_id, (int)$_SESSION['user_id']);
        }
        /* ====================== END ADDITIONAL ====================== */

        if ($invoiceStatus === 'approved') {
            flash('success', 'Invoice imeidhinishwa kwa mafanikio, stock imepunguzwa, na devices zimehamishwa kwa customer kama sold.');
        } else {
            flash('success', 'Malipo yamehifadhiwa. Invoice bado partial.');
        }

        $pdo->commit();
        header('Location: invoice_approval_view.php?id=' . $invoice_id);
        exit;

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $error = $e->getMessage();
    }
}

// ====================== FETCH DATA ======================
ensureSimpleStockTables($pdo);

$stmt = $pdo->prepare("
    SELECT i.*, c.customer_name, c.phone, c.address,
           tech.full_name AS technician_name,
           sales.full_name AS sales_person_name,
           ba.account_name AS bank_account_name,
           ba.bank_name AS bank_bank_name,
           ba.account_number AS bank_account_number
    FROM invoices i
    LEFT JOIN customers c ON i.customer_id = c.id
    LEFT JOIN users tech ON i.technician_id = tech.id
    LEFT JOIN users sales ON i.sales_person_id = sales.id
    LEFT JOIN bank_accounts ba ON i.bank_account_id = ba.id
    WHERE i.id = ? LIMIT 1
");
$stmt->execute([$invoice_id]);
$invoice = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$invoice) {
    die('Invoice not found.');
}

$technician_id = (int)($invoice['technician_id'] ?? 0);
$technician_funds = 0.00;
$defaultReceiverBankAccountId = 0;
if ($technician_id > 0) {
    $fundColumns = [];
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM funds");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $col) {
            $fundColumns[$col['Field']] = true;
        }

        $where = ["user_id = ?", "amount > 0"];
        $params = [$technician_id];

        if (isset($fundColumns['status'])) {
            $where[] = "LOWER(status) IN ('approved','active')";
        }
        if (isset($fundColumns['receiver_customer_id']) && !empty($invoice['customer_id'])) {
            $where[] = "receiver_customer_id = ?";
            $params[] = (int)$invoice['customer_id'];
        }

        $sumSql = "SELECT COALESCE(SUM(amount), 0) FROM funds WHERE " . implode(' AND ', $where);
        $stmt = $pdo->prepare($sumSql);
        $stmt->execute($params);
        $technician_funds = (float)($stmt->fetchColumn() ?? 0);

        if (isset($fundColumns['receiver_account_id'])) {
            $orderBy = isset($fundColumns['update_date']) ? 'update_date DESC, id DESC' : 'id DESC';
            $bankSql = "SELECT receiver_account_id FROM funds WHERE " . implode(' AND ', $where) . " AND receiver_account_id IS NOT NULL AND receiver_account_id > 0 ORDER BY {$orderBy} LIMIT 1";
            $stmt = $pdo->prepare($bankSql);
            $stmt->execute($params);
            $defaultReceiverBankAccountId = (int)($stmt->fetchColumn() ?? 0);
        }
    } catch (Throwable $e) {
        $stmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM funds WHERE user_id = ?");
        $stmt->execute([$technician_id]);
        $technician_funds = (float)($stmt->fetchColumn() ?? 0);
    }
}

$stmt = $pdo->prepare("
    SELECT ii.*, d.device_name, d.model
    FROM invoice_items ii
    LEFT JOIN devices d ON d.id = ii.device_id
    WHERE ii.invoice_id = ?
");
$stmt->execute([$invoice_id]);
$items = $stmt->fetchAll(PDO::FETCH_ASSOC);

$requiredStockQty = getInvoiceRequiredStockQty($pdo, $invoice_id);

$simStockRow = $pdo->query("SELECT * FROM simcard_stock ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$currentSimStock = (int)($simStockRow['total'] ?? 0);

$currentInvoiceUnit = $invoice['business_unit'] ?? 'Lesotech';
$stmt = $pdo->prepare("SELECT * FROM business_unit_stock WHERE business_unit = ? LIMIT 1");
$stmt->execute([$currentInvoiceUnit]);
$currentUnitStockRow = $stmt->fetch(PDO::FETCH_ASSOC);
$currentUnitStock = (int)($currentUnitStockRow['total'] ?? 0);

$bankAccounts = $pdo->query("
    SELECT id, account_name, account_number, bank_name, current_balance, status
    FROM bank_accounts
    ORDER BY account_name ASC
")->fetchAll(PDO::FETCH_ASSOC);

$incomeAccounts = $pdo->query("
    SELECT id, account_code, account_name
    FROM chart_of_accounts
    WHERE statement_section='income' OR account_type_id=6
    ORDER BY account_code ASC
")->fetchAll(PDO::FETCH_ASSOC);

$remaining = max(round((float)$invoice['total_amount'] - (float)$invoice['paid_amount'], 2), 0);

$defaultFundsAmount = min($remaining, $technician_funds);
$selected_bank_account_id   = ($_SERVER['REQUEST_METHOD'] === 'POST')
    ? $posted_bank_account_id
    : (int)($defaultReceiverBankAccountId ?: ($invoice['bank_account_id'] ?? 0));
$selected_business_unit     = ($_SERVER['REQUEST_METHOD'] === 'POST') ? $posted_business_unit : ($invoice['business_unit'] ?? 'Lesotech');
$selected_income_account_id = ($_SERVER['REQUEST_METHOD'] === 'POST') ? $posted_income_account_id : (int)($invoice['revenue_account_id'] ?? 0);
$selected_received_amount   = ($_SERVER['REQUEST_METHOD'] === 'POST') ? $posted_received_amount : 0;
$selected_funds_amount      = ($_SERVER['REQUEST_METHOD'] === 'POST') ? $posted_funds_amount : $defaultFundsAmount;
$selected_contract_note     = ($_SERVER['REQUEST_METHOD'] === 'POST') ? $posted_contract_note : '';

include "../includes/header.php";
include "../includes/sidebar.php";
?>

<div class="content-wrapper">
    <section class="content-header">
        <h1>Invoice Approval</h1>
        <div class="pull-right" style="margin-top:-30px;">
            <a href="invoice_edit.php?id=<?= (int)$invoice_id; ?>" class="btn btn-primary btn-sm">
                <i class="fa fa-pencil"></i> Edit Invoice
            </a>
            <a href="invoice_approval.php" class="btn btn-default btn-sm">
                <i class="fa fa-arrow-left"></i> Back
            </a>
        </div>
    </section>

    <section class="content">
        <?php if ($error): ?>
            <div class="alert alert-danger"><?= h($error); ?></div>
        <?php endif; ?>

        <?php if ($success): ?>
            <div class="alert alert-success"><?= h($success); ?></div>
        <?php endif; ?>

        <div class="row">
            <div class="col-md-6">
                <div class="box box-primary">
                    <div class="box-header with-border">
                        <h3 class="box-title">Invoice Details</h3>
                    </div>
                    <div class="box-body">
                        <p><strong>Invoice No:</strong> <?= h($invoice['invoice_no'] ?? ''); ?></p>
                        <p><strong>Customer:</strong> <?= h($invoice['customer_name'] ?? '-'); ?></p>
                        <p><strong>Technician:</strong> <?= h($invoice['technician_name'] ?? '-'); ?></p>
                        <p><strong>Total:</strong> <?= number_format((float)$invoice['total_amount'], 2); ?> TZS</p>
                        <p><strong>Paid:</strong> <?= number_format((float)$invoice['paid_amount'], 2); ?> TZS <?= paymentBadge($invoice['payment_status']); ?></p>
                        <p><strong>Balance:</strong> <?= number_format($remaining, 2); ?> TZS</p>
                        <p><strong>Status:</strong> <?= invoiceStatusBadge($invoice['invoice_status']); ?></p>
                        <p><strong>Business Unit:</strong> <?= h($invoice['business_unit'] ?? '-'); ?></p>
                        <p><strong>Required Stock Qty:</strong> <?= (int)$requiredStockQty; ?></p>
                        <p><strong>SIM Card Stock Available:</strong> <?= (int)$currentSimStock; ?></p>
                        <p><strong><?= h($currentInvoiceUnit); ?> Stock Available:</strong> <?= (int)$currentUnitStock; ?></p>
                        <p><strong>Income Account ID:</strong> <?= h($invoice['revenue_account_id'] ?? '-'); ?></p>
                        <p>
                            <strong>Bank Account:</strong>
                            <?php if (!empty($invoice['bank_account_id'])): ?>
                                <?= h(($invoice['bank_account_name'] ?? 'Unknown Account') . ' - ' . ($invoice['bank_bank_name'] ?? '')); ?>
                                <?php if (!empty($invoice['bank_account_number'])): ?>
                                    (<?= h($invoice['bank_account_number']); ?>)
                                <?php endif; ?>
                            <?php else: ?>
                                -
                            <?php endif; ?>
                        </p>
                    </div>
                </div>
            </div>

            <div class="col-md-6">
                <div class="box box-success">
                    <div class="box-header with-border">
                        <h3 class="box-title">Receive Payment / Approve</h3>
                    </div>

                    <form method="post">
                        <div class="box-body">
                            <div class="form-group">
                                <label>Technician Funds Available</label>
                                <div class="well" style="font-size:18px;font-weight:bold;color:#007bff;padding:12px;background:#f8f9fa;">
                                    <?= number_format($technician_funds, 2); ?> TZS
                                </div>
                            </div>

                            <div class="form-group">
                                <label>Bank Account</label>
                                <select name="bank_account_id" class="form-control" required>
                                    <option value="">-- Chagua Bank --</option>
                                    <?php foreach ($bankAccounts as $acc): ?>
                                        <option value="<?= (int)$acc['id']; ?>" <?= ($selected_bank_account_id === (int)$acc['id']) ? 'selected' : ''; ?>>
                                            <?= h('#' . $acc['id'] . ' - ' . $acc['account_name'] . ' - ' . $acc['bank_name'] . (!empty($acc['account_number']) ? ' (' . $acc['account_number'] . ')' : '') . ' [' . $acc['status'] . ']'); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <p class="help-block">Pesa yote ya invoice itaingia kwenye bank account hii, ikiwemo kiasi kinachotoka kwenye funds.</p>
                            </div>

                            <div class="form-group">
                                <label>Business Unit</label>
                                <select name="business_unit" class="form-control" required>
                                    <option value="Lesotech" <?= ($selected_business_unit === 'Lesotech') ? 'selected' : ''; ?>>Lesotech</option>
                                    <option value="Personal" <?= ($selected_business_unit === 'Personal') ? 'selected' : ''; ?>>Personal</option>
                                </select>
                            </div>

                            <div class="alert alert-info">
                                Invoice items zitapunguza stock ya <strong>SIM Card</strong> na <strong>Business Unit Stock</strong> kulingana na quantity ya invoice items pale invoice itakapokuwa <strong>Approved</strong>. Pia device za invoice hiyo zitahamishwa kwa <strong>customer</strong> na status yake kuwa <strong>sold</strong>.
                            </div>

                            <div class="form-group">
                                <label>Income Account</label>
                                <select name="income_account_id" class="form-control" required>
                                    <option value="">-- Chagua --</option>
                                    <?php foreach ($incomeAccounts as $acc): ?>
                                        <option value="<?= (int)$acc['id']; ?>" <?= ($selected_income_account_id === (int)$acc['id']) ? 'selected' : ''; ?>>
                                            <?= h(($acc['account_code'] ? $acc['account_code'] . ' - ' : '') . $acc['account_name']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="form-group">
                                <label>Amount from Bank/Cash (TZS)</label>
                                <input
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    max="<?= h($remaining); ?>"
                                    name="received_amount"
                                    class="form-control"
                                    autocomplete="off"
                                    value="<?= h(number_format((float)$selected_received_amount, 2, '.', '')); ?>"
                                >
                            </div>

                            <div class="form-group">
                                <label>Amount from Technician Funds (TZS)</label>
                                <input
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    max="<?= h($technician_funds); ?>"
                                    name="funds_amount"
                                    class="form-control"
                                    autocomplete="off"
                                    value="<?= h(number_format((float)$selected_funds_amount, 2, '.', '')); ?>"
                                >
                            </div>

                            <div class="form-group">
                                <label>Total Payment Now</label>
                                <div id="total_payment_display" class="well" style="font-size:18px;font-weight:bold;color:#28a745;">
                                    <?= number_format((float)($selected_received_amount + $selected_funds_amount), 2); ?> TZS
                                </div>
                            </div>

                            <div class="form-group">
                                <label>Contract Note</label>
                                <textarea name="contract_note" class="form-control" rows="3"><?= h($selected_contract_note); ?></textarea>
                            </div>
                        </div>

                        <div class="box-footer">
                            <button type="submit" name="save_invoice_payment" class="btn btn-success btn-lg">
                                Save Payment & Approve
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <div class="box">
            <div class="box-header with-border">
                <h3 class="box-title">Invoice Items</h3>
            </div>
            <div class="box-body table-responsive">
                <table class="table table-bordered table-striped">
                    <thead>
                        <tr>
                            <th>Type</th>
                            <th>Description</th>
                            <th>Device</th>
                            <th>Plate</th>
                            <th>SIM</th>
                            <th>IMEI</th>
                            <th>Qty</th>
                            <th>Unit Price</th>
                            <th>Total</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!empty($items)): ?>
                            <?php foreach ($items as $item): ?>
                                <tr>
                                    <td><?= h($item['item_type'] ?? ''); ?></td>
                                    <td><?= h($item['description'] ?? ''); ?></td>
                                    <td><?= h($item['device_name'] ?: '-'); ?></td>
                                    <td><?= h($item['plate_no'] ?: '-'); ?></td>
                                    <td><?= h($item['simcard_no'] ?: '-'); ?></td>
                                    <td><?= h($item['imei_no'] ?: '-'); ?></td>
                                    <td><?= (int)($item['qty'] ?? 0); ?></td>
                                    <td><?= number_format((float)($item['unit_price'] ?? 0), 2); ?></td>
                                    <td><?= number_format((float)($item['line_total'] ?? $item['total_amount'] ?? 0), 2); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="9" class="text-center text-muted">Hakuna invoice items.</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>
</div>

<script src="../bower_components/jquery/dist/jquery.min.js"></script>
<script>
$(document).ready(function() {
    function updateTotal() {
        let bank = parseFloat($('input[name="received_amount"]').val()) || 0;
        let funds = parseFloat($('input[name="funds_amount"]').val()) || 0;
        $('#total_payment_display').text((bank + funds).toFixed(2) + ' TZS');
    }

    $('input[name="received_amount"], input[name="funds_amount"]').on('input', updateTotal);
    updateTotal();
});
</script>

<?php include "../includes/footer.php"; ?>
