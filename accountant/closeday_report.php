<?php
require_once "../includes/auth.php";
requireRole(['accountant', 'admin', 'manager']);
require_once "../config/db.php";

$pageTitle = "Close Day Report";

/*
|--------------------------------------------------------------------------
| CLOSE DAY REPORT - FIXED
|--------------------------------------------------------------------------
| Main rule:
|   Opening ya siku = balance kabla ya siku hiyo.
|   Closing ya siku = Opening + IN za siku - OUT za siku.
|
| NOTE:
| - daily_close_day_totals inatumika kuhifadhi closing tu, siyo source kuu ya hesabu.
| - Hii inaondoa shida ya saved totals za 0.00 au duplicate zilizoharibu report.
| - Ukifilter single date, closing yake itasave automatically ili kesho iwe reference.
*/

/* DATE RANGE FILTER - old ?date=YYYY-MM-DD still works */
$startDate = $_GET['from_date'] ?? ($_GET['date'] ?? date('Y-m-d'));
$endDate   = $_GET['to_date']   ?? ($_GET['date'] ?? $startDate);

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)) $startDate = date('Y-m-d');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)) $endDate = $startDate;

if (strtotime($startDate) > strtotime($endDate)) {
    $tmp = $startDate;
    $startDate = $endDate;
    $endDate = $tmp;
}

$reportDate = $startDate;
$isSingleDateRange = ($startDate === $endDate);
$rangeTitle = $isSingleDateRange
    ? date('d/m/Y', strtotime($startDate))
    : date('d/m/Y', strtotime($startDate)) . ' - ' . date('d/m/Y', strtotime($endDate));

$yesterdayDate = date('Y-m-d', strtotime($startDate . ' -1 day'));

function h($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function nf($v){
    $num = (float)$v;
    if (abs($num) < 0.0000001) $num = 0;
    // Kama ni namba kamili, ionekane kamili. Kama ina decimal, ionekane na decimal.
    if (floor($num) == $num) {
        return number_format($num, 0);
    }
    return number_format($num, 2);
}

function tableExists(PDO $pdo, string $table): bool {
    try {
        $s = $pdo->prepare("SHOW TABLES LIKE ?");
        $s->execute([$table]);
        return (bool)$s->fetchColumn();
    } catch(Throwable $e){ return false; }
}

function tableHasColumn(PDO $pdo, string $table, string $column): bool {
    try {
        $s = $pdo->prepare("SHOW COLUMNS FROM `$table` LIKE ?");
        $s->execute([$column]);
        return (bool)$s->fetch(PDO::FETCH_ASSOC);
    } catch(Throwable $e){ return false; }
}

function sumQuery(PDO $pdo, string $sql, array $params = []): float {
    try {
        $s = $pdo->prepare($sql);
        $s->execute($params);
        return (float)$s->fetchColumn();
    } catch(Throwable $e) {
        return 0;
    }
}

function fetchRows(PDO $pdo, string $sql, array $params = []): array {
    try {
        $s = $pdo->prepare($sql);
        $s->execute($params);
        return $s->fetchAll(PDO::FETCH_ASSOC);
    } catch(Throwable $e) {
        return [];
    }
}

function ensureCloseDayTotalsTable(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS daily_close_day_totals (
            id INT AUTO_INCREMENT PRIMARY KEY,
            report_date DATE NOT NULL,
            column_key VARCHAR(80) NOT NULL,
            closing_total DECIMAL(18,2) NOT NULL DEFAULT 0,
            created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_report_column (report_date, column_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

function saveClosingTotal(PDO $pdo, string $date, string $columnKey, float $total): void {
    ensureCloseDayTotalsTable($pdo);
    $s = $pdo->prepare("
        INSERT INTO daily_close_day_totals (report_date, column_key, closing_total)
        VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE
            closing_total = VALUES(closing_total),
            updated_at = CURRENT_TIMESTAMP
    ");
    $s->execute([$date, $columnKey, $total]);
}

function closeDayKey(string $prefix, string $label): string {
    $key = strtoupper(trim($prefix . '_' . $label));
    $key = preg_replace('/[^A-Z0-9]+/', '_', $key);
    return trim($key, '_');
}

function collectionExcludeInvoiceSql(PDO $pdo): string {
    $sql = "";

    if (tableHasColumn($pdo, 'daily_collections', 'source_table')) {
        $sql .= " AND (source_table IS NULL OR source_table NOT IN ('invoices','invoice','invoice_payments')) ";
    }

    if (tableHasColumn($pdo, 'daily_collections', 'source_type')) {
        $sql .= " AND (source_type IS NULL OR source_type NOT IN ('invoice','invoices','invoice_payment','invoice_payments')) ";
    }

    if (tableHasColumn($pdo, 'daily_collections', 'invoice_id')) {
        $sql .= " AND (invoice_id IS NULL OR invoice_id = 0) ";
    }

    return $sql;
}

function getAccountIdByKeywords(array $accounts, array $keys): int {
    foreach ($accounts as $a) {
        $name = strtoupper(trim(($a['account_name'] ?? '') . ' ' . ($a['bank_name'] ?? '')));
        foreach ($keys as $k) {
            if (strpos($name, strtoupper($k)) !== false) return (int)$a['id'];
        }
    }
    return 0;
}

function invoiceDateColumn(PDO $pdo): string {
    return tableHasColumn($pdo, 'invoices', 'invoice_date') ? 'invoice_date' : 'created_at';
}

function invoiceAmountColumn(PDO $pdo): string {
    if (tableHasColumn($pdo, 'invoices', 'paid_amount')) return 'paid_amount';
    if (tableHasColumn($pdo, 'invoices', 'amount_paid')) return 'amount_paid';
    if (tableHasColumn($pdo, 'invoices', 'pamnt')) return 'pamnt';
    if (tableHasColumn($pdo, 'invoices', 'total_amount')) return 'total_amount';
    return '0';
}

function invoiceStatusSql(PDO $pdo, string $alias = ''): string {
    if (!tableExists($pdo, 'invoices')) return '';
    $p = $alias ? $alias . '.' : '';

    if (tableHasColumn($pdo, 'invoices', 'invoice_status')) {
        return " AND {$p}`invoice_status` IN ('approved','paid','Paid','APPROVED') ";
    }

    if (tableHasColumn($pdo, 'invoices', 'status')) {
        return " AND {$p}`status` IN ('approved','paid','Paid','APPROVED') ";
    }

    return "";
}

/*
|--------------------------------------------------------------------------
| BANK / CASH MOVEMENTS
|--------------------------------------------------------------------------
| Avoid double counting:
| - SALES = invoice paid amount by invoice.bank_account_id
| - COLLECTION = daily_collections without invoice source
| - TRANSFERS = approved cash_transfers
| - EXPENSES = approved expenses
| - bank_ledger is NOT added on top because it usually mirrors those transactions.
*/

function accountSales(PDO $pdo, int $accountId, string $from, string $to): float {
    if (!$accountId || !tableExists($pdo, 'invoices') || !tableHasColumn($pdo, 'invoices', 'bank_account_id')) return 0;

    $dateCol = invoiceDateColumn($pdo);
    $amountCol = invoiceAmountColumn($pdo);
    $statusSql = invoiceStatusSql($pdo);

    return sumQuery($pdo, "
        SELECT COALESCE(SUM($amountCol),0)
        FROM invoices
        WHERE bank_account_id = ?
          AND DATE(`$dateCol`) BETWEEN ? AND ?
          $statusSql
    ", [$accountId, $from, $to]);
}

function accountSalesBefore(PDO $pdo, int $accountId, string $date): float {
    if (!$accountId || !tableExists($pdo, 'invoices') || !tableHasColumn($pdo, 'invoices', 'bank_account_id')) return 0;

    $dateCol = invoiceDateColumn($pdo);
    $amountCol = invoiceAmountColumn($pdo);
    $statusSql = invoiceStatusSql($pdo);

    return sumQuery($pdo, "
        SELECT COALESCE(SUM($amountCol),0)
        FROM invoices
        WHERE bank_account_id = ?
          AND DATE(`$dateCol`) < ?
          $statusSql
    ", [$accountId, $date]);
}

function accountCollections(PDO $pdo, int $accountId, string $from, string $to): float {
    if (!$accountId || !tableExists($pdo, 'daily_collections')) return 0;

    $dateCol = tableHasColumn($pdo, 'daily_collections', 'collection_date') ? 'collection_date' : 'created_at';
    $accountCol = tableHasColumn($pdo, 'daily_collections', 'account_id') ? 'account_id' : (tableHasColumn($pdo, 'daily_collections', 'bank_account_id') ? 'bank_account_id' : '');
    if (!$accountCol) return 0;

    $excludeInvoiceSql = collectionExcludeInvoiceSql($pdo);

    return sumQuery($pdo, "
        SELECT COALESCE(SUM(amount),0)
        FROM daily_collections
        WHERE `$accountCol` = ?
          AND DATE(`$dateCol`) BETWEEN ? AND ?
          $excludeInvoiceSql
    ", [$accountId, $from, $to]);
}

function accountCollectionsBefore(PDO $pdo, int $accountId, string $date): float {
    if (!$accountId || !tableExists($pdo, 'daily_collections')) return 0;

    $dateCol = tableHasColumn($pdo, 'daily_collections', 'collection_date') ? 'collection_date' : 'created_at';
    $accountCol = tableHasColumn($pdo, 'daily_collections', 'account_id') ? 'account_id' : (tableHasColumn($pdo, 'daily_collections', 'bank_account_id') ? 'bank_account_id' : '');
    if (!$accountCol) return 0;

    $excludeInvoiceSql = collectionExcludeInvoiceSql($pdo);

    return sumQuery($pdo, "
        SELECT COALESCE(SUM(amount),0)
        FROM daily_collections
        WHERE `$accountCol` = ?
          AND DATE(`$dateCol`) < ?
          $excludeInvoiceSql
    ", [$accountId, $date]);
}

function transferCols(PDO $pdo): array {
    $fromCol = tableHasColumn($pdo, 'cash_transfers', 'from_account_id') ? 'from_account_id' : (tableHasColumn($pdo, 'cash_transfers', 'from_account') ? 'from_account' : '');
    $toCol   = tableHasColumn($pdo, 'cash_transfers', 'to_account_id') ? 'to_account_id' : (tableHasColumn($pdo, 'cash_transfers', 'to_account') ? 'to_account' : '');
    $dateCol = tableHasColumn($pdo, 'cash_transfers', 'transfer_date') ? 'transfer_date' : 'created_at';
    return [$fromCol, $toCol, $dateCol];
}

function accountTransfersIn(PDO $pdo, int $accountId, string $from, string $to): float {
    if (!$accountId || !tableExists($pdo, 'cash_transfers')) return 0;
    [$fromCol, $toCol, $dateCol] = transferCols($pdo);
    if (!$toCol) return 0;

    $statusSql = tableHasColumn($pdo, 'cash_transfers', 'approval_status') ? " AND approval_status='approved' " : "";

    return sumQuery($pdo, "
        SELECT COALESCE(SUM(amount),0)
        FROM cash_transfers
        WHERE `$toCol` = ?
          AND DATE(`$dateCol`) BETWEEN ? AND ?
          $statusSql
    ", [$accountId, $from, $to]);
}

function accountTransfersInBefore(PDO $pdo, int $accountId, string $date): float {
    if (!$accountId || !tableExists($pdo, 'cash_transfers')) return 0;
    [$fromCol, $toCol, $dateCol] = transferCols($pdo);
    if (!$toCol) return 0;

    $statusSql = tableHasColumn($pdo, 'cash_transfers', 'approval_status') ? " AND approval_status='approved' " : "";

    return sumQuery($pdo, "
        SELECT COALESCE(SUM(amount),0)
        FROM cash_transfers
        WHERE `$toCol` = ?
          AND DATE(`$dateCol`) < ?
          $statusSql
    ", [$accountId, $date]);
}

function accountTransfersOut(PDO $pdo, int $accountId, string $from, string $to): float {
    if (!$accountId || !tableExists($pdo, 'cash_transfers')) return 0;
    [$fromCol, $toCol, $dateCol] = transferCols($pdo);
    if (!$fromCol) return 0;

    $statusSql = tableHasColumn($pdo, 'cash_transfers', 'approval_status') ? " AND approval_status='approved' " : "";

    return sumQuery($pdo, "
        SELECT COALESCE(SUM(amount),0)
        FROM cash_transfers
        WHERE `$fromCol` = ?
          AND DATE(`$dateCol`) BETWEEN ? AND ?
          $statusSql
    ", [$accountId, $from, $to]);
}

function accountTransfersOutBefore(PDO $pdo, int $accountId, string $date): float {
    if (!$accountId || !tableExists($pdo, 'cash_transfers')) return 0;
    [$fromCol, $toCol, $dateCol] = transferCols($pdo);
    if (!$fromCol) return 0;

    $statusSql = tableHasColumn($pdo, 'cash_transfers', 'approval_status') ? " AND approval_status='approved' " : "";

    return sumQuery($pdo, "
        SELECT COALESCE(SUM(amount),0)
        FROM cash_transfers
        WHERE `$fromCol` = ?
          AND DATE(`$dateCol`) < ?
          $statusSql
    ", [$accountId, $date]);
}

function accountExpenses(PDO $pdo, int $accountId, string $from, string $to): float {
    if (!$accountId || !tableExists($pdo, 'expenses')) return 0;

    $dateCol = tableHasColumn($pdo, 'expenses', 'expense_date') ? 'expense_date' : 'created_at';
    $accountCol = tableHasColumn($pdo, 'expenses', 'account_id') ? 'account_id' : (tableHasColumn($pdo, 'expenses', 'bank_account_id') ? 'bank_account_id' : '');
    if (!$accountCol) return 0;

    $statusSql = tableHasColumn($pdo, 'expenses', 'approval_status') ? " AND approval_status='approved' " : "";

    return sumQuery($pdo, "
        SELECT COALESCE(SUM(amount),0)
        FROM expenses
        WHERE `$accountCol` = ?
          AND DATE(`$dateCol`) BETWEEN ? AND ?
          $statusSql
    ", [$accountId, $from, $to]);
}

function accountExpensesBefore(PDO $pdo, int $accountId, string $date): float {
    if (!$accountId || !tableExists($pdo, 'expenses')) return 0;

    $dateCol = tableHasColumn($pdo, 'expenses', 'expense_date') ? 'expense_date' : 'created_at';
    $accountCol = tableHasColumn($pdo, 'expenses', 'account_id') ? 'account_id' : (tableHasColumn($pdo, 'expenses', 'bank_account_id') ? 'bank_account_id' : '');
    if (!$accountCol) return 0;

    $statusSql = tableHasColumn($pdo, 'expenses', 'approval_status') ? " AND approval_status='approved' " : "";

    return sumQuery($pdo, "
        SELECT COALESCE(SUM(amount),0)
        FROM expenses
        WHERE `$accountCol` = ?
          AND DATE(`$dateCol`) < ?
          $statusSql
    ", [$accountId, $date]);
}

function accountOpening(PDO $pdo, int $accountId, string $date): float {
    if (!$accountId) return 0;

    $baseOpening = sumQuery($pdo, "
        SELECT COALESCE(opening_balance,0)
        FROM bank_accounts
        WHERE id = ?
        LIMIT 1
    ", [$accountId]);

    return
        $baseOpening
        + accountSalesBefore($pdo, $accountId, $date)
        + accountCollectionsBefore($pdo, $accountId, $date)
        + accountTransfersInBefore($pdo, $accountId, $date)
        - accountTransfersOutBefore($pdo, $accountId, $date)
        - accountExpensesBefore($pdo, $accountId, $date);
}

/*
|--------------------------------------------------------------------------
| STOCK / INVOICE ITEM HELPERS
|--------------------------------------------------------------------------
*/

function stockActivityExists(PDO $pdo): bool {
    return tableExists($pdo, 'stock_activity')
        && tableHasColumn($pdo, 'stock_activity', 'stock_type')
        && tableHasColumn($pdo, 'stock_activity', 'quantity_added')
        && tableHasColumn($pdo, 'stock_activity', 'activity_date');
}

function stockTypeWhere(string $alias = ''): string {
    $p = $alias ? $alias . '.' : '';
    return "LOWER(TRIM({$p}stock_type)) IN ('simcard','sim_card','halotel','halotel line','line')";
}

function invoiceBusinessUnitExpr(PDO $pdo): string {
    return tableHasColumn($pdo, 'invoices', 'business_unit') ? "COALESCE(i.business_unit, '')" : "''";
}

function approvedInvoiceItemsQty(PDO $pdo, string $startDate, string $endDate, ?string $businessUnit = null): float {
    if (!tableExists($pdo, 'invoices') || !tableExists($pdo, 'invoice_items')) return 0;

    $invoiceDateCol = invoiceDateColumn($pdo);
    $statusSql = invoiceStatusSql($pdo, 'i');
    $qtyExpr = tableHasColumn($pdo, 'invoice_items', 'qty') ? 'COALESCE(ii.qty,0)' : (tableHasColumn($pdo, 'invoice_items', 'quantity') ? 'COALESCE(ii.quantity,0)' : '1');
    $businessUnitSql = invoiceBusinessUnitExpr($pdo);

    $unitFilter = '';
    if ($businessUnit === 'PERSONAL') {
        $unitFilter = " AND UPPER(TRIM($businessUnitSql)) = 'PERSONAL'";
    } elseif ($businessUnit === 'LESOTECH') {
        $unitFilter = " AND UPPER(TRIM($businessUnitSql)) IN ('LESOTECH','LESOTEK')";
    }

    return sumQuery($pdo, "
        SELECT COALESCE(SUM($qtyExpr),0)
        FROM invoice_items ii
        INNER JOIN invoices i ON i.id = ii.invoice_id
        WHERE DATE(i.`$invoiceDateCol`) BETWEEN ? AND ?
          $statusSql
          $unitFilter
    ", [$startDate, $endDate]);
}

function approvedInvoiceItemsQtyBefore(PDO $pdo, string $date, ?string $businessUnit = null): float {
    if (!tableExists($pdo, 'invoices') || !tableExists($pdo, 'invoice_items')) return 0;

    $invoiceDateCol = invoiceDateColumn($pdo);
    $statusSql = invoiceStatusSql($pdo, 'i');
    $qtyExpr = tableHasColumn($pdo, 'invoice_items', 'qty') ? 'COALESCE(ii.qty,0)' : (tableHasColumn($pdo, 'invoice_items', 'quantity') ? 'COALESCE(ii.quantity,0)' : '1');
    $businessUnitSql = invoiceBusinessUnitExpr($pdo);

    $unitFilter = '';
    if ($businessUnit === 'PERSONAL') {
        $unitFilter = " AND UPPER(TRIM($businessUnitSql)) = 'PERSONAL'";
    } elseif ($businessUnit === 'LESOTECH') {
        $unitFilter = " AND UPPER(TRIM($businessUnitSql)) IN ('LESOTECH','LESOTEK')";
    }

    return sumQuery($pdo, "
        SELECT COALESCE(SUM($qtyExpr),0)
        FROM invoice_items ii
        INNER JOIN invoices i ON i.id = ii.invoice_id
        WHERE DATE(i.`$invoiceDateCol`) < ?
          $statusSql
          $unitFilter
    ", [$date]);
}

function stockBalanceBefore(PDO $pdo, string $date, string $whereSql): float {
    if (!stockActivityExists($pdo)) return 0;
    return sumQuery($pdo, "
        SELECT COALESCE(SUM(quantity_added),0)
        FROM stock_activity
        WHERE {$whereSql}
          AND DATE(activity_date) < ?
    ", [$date]);
}

function stockInBetween(PDO $pdo, string $startDate, string $endDate, string $whereSql): float {
    if (!stockActivityExists($pdo)) return 0;

    return sumQuery($pdo, "
        SELECT COALESCE(SUM(quantity_added),0)
        FROM stock_activity
        WHERE {$whereSql}
          AND quantity_added > 0
          AND DATE(activity_date) BETWEEN ? AND ?
    ", [$startDate, $endDate]);
}

function stockOutBetween(PDO $pdo, string $startDate, string $endDate, string $whereSql): float {
    if (!stockActivityExists($pdo)) return 0;

    return abs(sumQuery($pdo, "
        SELECT COALESCE(SUM(quantity_added),0)
        FROM stock_activity
        WHERE {$whereSql}
          AND quantity_added < 0
          AND DATE(activity_date) BETWEEN ? AND ?
    ", [$startDate, $endDate]));
}

function businessUnitStockWhere(string $unit): string {
    $unit = strtoupper($unit);
    $notSim = "LOWER(TRIM(stock_type)) NOT IN ('simcard','sim_card','halotel','halotel line','line')";

    if ($unit === 'PERSONAL') {
        return "{$notSim} AND UPPER(TRIM(COALESCE(business_unit,''))) = 'PERSONAL'";
    }

    return "{$notSim} AND UPPER(TRIM(COALESCE(business_unit,''))) IN ('LESOTECH','LESOTEK')";
}

function currentSimcardFallback(PDO $pdo): float {
    if (!tableExists($pdo, 'simcard_stock')) return 0;
    if (tableHasColumn($pdo, 'simcard_stock', 'total')) {
        return sumQuery($pdo, "SELECT COALESCE(SUM(total),0) FROM simcard_stock");
    }
    if (tableHasColumn($pdo, 'simcard_stock', 'quantity')) {
        return sumQuery($pdo, "SELECT COALESCE(SUM(quantity),0) FROM simcard_stock");
    }
    return 0;
}

function businessUnitCurrentFallback(PDO $pdo, string $unit): float {
    if (!tableExists($pdo, 'business_unit_stock')) return 0;

    $unitCondition = strtoupper($unit) === 'PERSONAL'
        ? "UPPER(TRIM(business_unit)) = 'PERSONAL'"
        : "UPPER(TRIM(business_unit)) IN ('LESOTECH','LESOTEK')";

    if (tableHasColumn($pdo, 'business_unit_stock', 'total')) {
        return sumQuery($pdo, "SELECT COALESCE(SUM(total),0) FROM business_unit_stock WHERE {$unitCondition}");
    }

    if (tableHasColumn($pdo, 'business_unit_stock', 'quantity')) {
        return sumQuery($pdo, "SELECT COALESCE(SUM(quantity),0) FROM business_unit_stock WHERE {$unitCondition}");
    }

    return 0;
}

/*
|--------------------------------------------------------------------------
| LOAD ACCOUNTS
|--------------------------------------------------------------------------
*/

$accounts = $pdo->query("
    SELECT id, account_name, bank_name, opening_balance, current_balance
    FROM bank_accounts
    WHERE status='active' OR status IS NULL
    ORDER BY id ASC
")->fetchAll(PDO::FETCH_ASSOC);

$accountColumns = [
    'CASH'        => getAccountIdByKeywords($accounts, ['CASH']),
    'CREDIT'      => getAccountIdByKeywords($accounts, ['CREDIT']),
    'EQUITY BANK' => getAccountIdByKeywords($accounts, ['EQUITY']),
    'NMB'         => getAccountIdByKeywords($accounts, ['NMB']),
    'UTT'         => getAccountIdByKeywords($accounts, ['UTT']),
    'CRDB'        => getAccountIdByKeywords($accounts, ['CRDB']),
    'ADVANCE'     => getAccountIdByKeywords($accounts, ['ADVANCE']),
];

$simuAccountId  = getAccountIdByKeywords($accounts, ['LESOTECH MOBILE', 'PHONE SIMU', 'SIMU']);
$vifaaAccountId = getAccountIdByKeywords($accounts, ['LESOTECH VIFAA', 'PHONE VIFAA', 'VIFAA']);

$opening = $sales = $collection = $cashFromOthers = $purchasing = $cashToExchange = $expenses = $bankBalance = $totalRow = [];

foreach ($accountColumns as $label => $aid) {
    $opening[$label] = $aid ? accountOpening($pdo, $aid, $startDate) : 0;
    $sales[$label] = $aid ? accountSales($pdo, $aid, $startDate, $endDate) : 0;
    $collection[$label] = $aid ? accountCollections($pdo, $aid, $startDate, $endDate) : 0;
    $cashFromOthers[$label] = $aid ? accountTransfersIn($pdo, $aid, $startDate, $endDate) : 0;
    $purchasing[$label] = 0;
    $cashToExchange[$label] = $aid ? accountTransfersOut($pdo, $aid, $startDate, $endDate) : 0;
    $expenses[$label] = $aid ? accountExpenses($pdo, $aid, $startDate, $endDate) : 0;

    $bankBalance[$label] =
        $opening[$label]
        + $sales[$label]
        + $collection[$label]
        + $cashFromOthers[$label]
        - $purchasing[$label]
        - $cashToExchange[$label]
        - $expenses[$label];

    $totalRow[$label] = $bankBalance[$label];
}

$simuOpening = $simuAccountId ? accountOpening($pdo, $simuAccountId, $startDate) : 0;
$simuSales = $simuAccountId ? accountSales($pdo, $simuAccountId, $startDate, $endDate) : 0;
$simuCollection = $simuAccountId ? accountCollections($pdo, $simuAccountId, $startDate, $endDate) : 0;
$simuCashIn = $simuAccountId ? accountTransfersIn($pdo, $simuAccountId, $startDate, $endDate) : 0;
$simuCashOut = $simuAccountId ? accountTransfersOut($pdo, $simuAccountId, $startDate, $endDate) : 0;
$simuExpenses = $simuAccountId ? accountExpenses($pdo, $simuAccountId, $startDate, $endDate) : 0;
$simuClosing = $simuOpening + $simuSales + $simuCollection + $simuCashIn - $simuCashOut - $simuExpenses;

$vifaaOpening = $vifaaAccountId ? accountOpening($pdo, $vifaaAccountId, $startDate) : 0;
$vifaaSales = $vifaaAccountId ? accountSales($pdo, $vifaaAccountId, $startDate, $endDate) : 0;
$vifaaCollection = $vifaaAccountId ? accountCollections($pdo, $vifaaAccountId, $startDate, $endDate) : 0;
$vifaaCashIn = $vifaaAccountId ? accountTransfersIn($pdo, $vifaaAccountId, $startDate, $endDate) : 0;
$vifaaCashOut = $vifaaAccountId ? accountTransfersOut($pdo, $vifaaAccountId, $startDate, $endDate) : 0;
$vifaaExpenses = $vifaaAccountId ? accountExpenses($pdo, $vifaaAccountId, $startDate, $endDate) : 0;
$vifaaClosing = $vifaaOpening + $vifaaSales + $vifaaCollection + $vifaaCashIn - $vifaaCashOut - $vifaaExpenses;

/*
|--------------------------------------------------------------------------
| STOCK CALCULATION - FIXED FOR IMEI / SIMCARD MATCH
|--------------------------------------------------------------------------
| Kanuni ya biashara:
|   Device/IMEI 1 inayouzwa = SIM card 1 inayotumika.
|
| Kwa hiyo:
|   HALOTEL LINE SOLD = PERSONAL SOLD + LESOTECH SOLD
|   HALOTEL LINE OPENING = PERSONAL OPENING + LESOTECH OPENING
|   HALOTEL LINE CLOSING = PERSONAL CLOSING + LESOTECH CLOSING
|
| Muhimu:
| - Hatutumii SUM(qty) peke yake kwa stock sales kwa sababu inaweza kuongeza
|   tofauti kama item ina qty au duplicate.
| - Tunahesabu DISTINCT device/IMEI iliyopo kwenye invoice_items.
| - daily_close_day_totals inatumika kusave closing tu, siyo source ya stock.
| - Negative stock inaachwa kama ilivyo.
*/

function deviceCountSelectExpr(PDO $pdo): string {
    if (tableHasColumn($pdo, 'invoice_items', 'device_id')) {
        return "COUNT(DISTINCT CASE
                    WHEN ii.device_id IS NOT NULL AND ii.device_id <> 0 THEN CONCAT('D', ii.device_id)
                    WHEN ii.imei_no IS NOT NULL AND TRIM(ii.imei_no) <> '' THEN CONCAT('I', TRIM(ii.imei_no))
                    ELSE CONCAT('R', ii.id)
                END)";
    }

    if (tableHasColumn($pdo, 'invoice_items', 'imei_no')) {
        return "COUNT(DISTINCT CASE
                    WHEN ii.imei_no IS NOT NULL AND TRIM(ii.imei_no) <> '' THEN CONCAT('I', TRIM(ii.imei_no))
                    ELSE CONCAT('R', ii.id)
                END)";
    }

    return "COUNT(DISTINCT ii.id)";
}

function invoiceDeviceWhereSql(PDO $pdo): string {
    $where = "";

    if (tableHasColumn($pdo, 'invoice_items', 'item_type')) {
        $where .= " AND (ii.item_type IS NULL OR ii.item_type = '' OR LOWER(ii.item_type) = 'device') ";
    }

    // Avoid counting empty service/accessory rows as devices when there is no device/IMEI.
    if (tableHasColumn($pdo, 'invoice_items', 'device_id') && tableHasColumn($pdo, 'invoice_items', 'imei_no')) {
        $where .= " AND ((ii.device_id IS NOT NULL AND ii.device_id <> 0) OR (ii.imei_no IS NOT NULL AND TRIM(ii.imei_no) <> '')) ";
    } elseif (tableHasColumn($pdo, 'invoice_items', 'device_id')) {
        $where .= " AND (ii.device_id IS NOT NULL AND ii.device_id <> 0) ";
    } elseif (tableHasColumn($pdo, 'invoice_items', 'imei_no')) {
        $where .= " AND (ii.imei_no IS NOT NULL AND TRIM(ii.imei_no) <> '') ";
    }

    return $where;
}

function approvedInvoiceDeviceCount(PDO $pdo, string $startDate, string $endDate, ?string $businessUnit = null): float {
    if (!tableExists($pdo, 'invoices') || !tableExists($pdo, 'invoice_items')) return 0;

    $invoiceDateCol = invoiceDateColumn($pdo);
    $statusSql = invoiceStatusSql($pdo, 'i');
    $businessUnitSql = invoiceBusinessUnitExpr($pdo);
    $countExpr = deviceCountSelectExpr($pdo);
    $deviceWhere = invoiceDeviceWhereSql($pdo);

    $unitFilter = '';
    if ($businessUnit === 'PERSONAL') {
        $unitFilter = " AND UPPER(TRIM($businessUnitSql)) = 'PERSONAL'";
    } elseif ($businessUnit === 'LESOTECH') {
        $unitFilter = " AND UPPER(TRIM($businessUnitSql)) IN ('LESOTECH','LESOTEK')";
    }

    return sumQuery($pdo, "
        SELECT COALESCE($countExpr,0)
        FROM invoice_items ii
        INNER JOIN invoices i ON i.id = ii.invoice_id
        WHERE DATE(i.`$invoiceDateCol`) BETWEEN ? AND ?
          $statusSql
          $deviceWhere
          $unitFilter
    ", [$startDate, $endDate]);
}

function approvedInvoiceDeviceCountBefore(PDO $pdo, string $date, ?string $businessUnit = null): float {
    if (!tableExists($pdo, 'invoices') || !tableExists($pdo, 'invoice_items')) return 0;

    $invoiceDateCol = invoiceDateColumn($pdo);
    $statusSql = invoiceStatusSql($pdo, 'i');
    $businessUnitSql = invoiceBusinessUnitExpr($pdo);
    $countExpr = deviceCountSelectExpr($pdo);
    $deviceWhere = invoiceDeviceWhereSql($pdo);

    $unitFilter = '';
    if ($businessUnit === 'PERSONAL') {
        $unitFilter = " AND UPPER(TRIM($businessUnitSql)) = 'PERSONAL'";
    } elseif ($businessUnit === 'LESOTECH') {
        $unitFilter = " AND UPPER(TRIM($businessUnitSql)) IN ('LESOTECH','LESOTEK')";
    }

    return sumQuery($pdo, "
        SELECT COALESCE($countExpr,0)
        FROM invoice_items ii
        INNER JOIN invoices i ON i.id = ii.invoice_id
        WHERE DATE(i.`$invoiceDateCol`) < ?
          $statusSql
          $deviceWhere
          $unitFilter
    ", [$date]);
}

function stockPositiveInBefore(PDO $pdo, string $date, string $whereSql): float {
    if (!stockActivityExists($pdo)) return 0;

    return sumQuery($pdo, "
        SELECT COALESCE(SUM(quantity_added),0)
        FROM stock_activity
        WHERE {$whereSql}
          AND quantity_added > 0
          AND DATE(activity_date) < ?
    ", [$date]);
}

$personalWhere = businessUnitStockWhere('PERSONAL');
$lesotechWhere = businessUnitStockWhere('LESOTECH');

// Stock IN before selected date minus devices sold before selected date.
$personalOpening = stockPositiveInBefore($pdo, $startDate, $personalWhere)
    - approvedInvoiceDeviceCountBefore($pdo, $startDate, 'PERSONAL');

$lesotechOpening = stockPositiveInBefore($pdo, $startDate, $lesotechWhere)
    - approvedInvoiceDeviceCountBefore($pdo, $startDate, 'LESOTECH');

$personalStockIn = stockInBetween($pdo, $startDate, $endDate, $personalWhere);
$lesotechStockIn = stockInBetween($pdo, $startDate, $endDate, $lesotechWhere);

$soldQtyPersonal = approvedInvoiceDeviceCount($pdo, $startDate, $endDate, 'PERSONAL');
$soldQtyLesotech = approvedInvoiceDeviceCount($pdo, $startDate, $endDate, 'LESOTECH');

$personalClosing = $personalOpening + $personalStockIn - $soldQtyPersonal;
$lesotechClosing = $lesotechOpening + $lesotechStockIn - $soldQtyLesotech;

// HALOTEL must match total sold devices because every sold IMEI uses one SIM card.
$halotelOpening = $personalOpening + $lesotechOpening;
$halotelStockIn = $personalStockIn + $lesotechStockIn;
$soldQtyTotal = $soldQtyPersonal + $soldQtyLesotech;
$halotelClosing = $personalClosing + $lesotechClosing;

// Hakuna ABS/GREATEST hapa: kama stock ni negative, ibaki negative.
/*
|--------------------------------------------------------------------------
| SAVE CLOSING TOTALS FOR REFERENCE
|--------------------------------------------------------------------------
*/

if ($isSingleDateRange) {
    saveClosingTotal($pdo, $reportDate, 'HALOTEL_LINE', (float)$halotelClosing);
    saveClosingTotal($pdo, $reportDate, 'STOCK_PERSONAL', (float)$personalClosing);
    saveClosingTotal($pdo, $reportDate, 'STOCK_LESOTECH', (float)$lesotechClosing);

    saveClosingTotal($pdo, $reportDate, closeDayKey('ACCOUNT', 'SIMU'), (float)$simuClosing);
    saveClosingTotal($pdo, $reportDate, closeDayKey('ACCOUNT', 'VIFAA'), (float)$vifaaClosing);

    foreach ($accountColumns as $label => $aid) {
        saveClosingTotal($pdo, $reportDate, closeDayKey('ACCOUNT', $label), (float)$totalRow[$label]);
    }
}

/*
|--------------------------------------------------------------------------
| LOWER TABLES
|--------------------------------------------------------------------------
*/

$expenseRows = [];
if (tableExists($pdo, 'expenses')) {
    $dateCol = tableHasColumn($pdo, 'expenses', 'expense_date') ? 'expense_date' : 'created_at';
    $titleCol = tableHasColumn($pdo, 'expenses', 'title') ? 'title' : (tableHasColumn($pdo, 'expenses', 'description') ? 'description' : 'id');
    $statusSql = tableHasColumn($pdo, 'expenses', 'approval_status') ? " AND approval_status='approved' " : "";

    $expenseRows = fetchRows($pdo, "
        SELECT `$titleCol` AS title, amount
        FROM expenses
        WHERE DATE(`$dateCol`) BETWEEN ? AND ?
          $statusSql
        ORDER BY id DESC
    ", [$startDate, $endDate]);
}

$collectionRows = [];
if (tableExists($pdo, 'daily_collections')) {
    $excludeInvoiceSql = collectionExcludeInvoiceSql($pdo);
    $dateCol = tableHasColumn($pdo, 'daily_collections', 'collection_date') ? 'collection_date' : 'created_at';

    $labelCol = 'id';
    foreach (['reference_no','title','remarks','note'] as $c) {
        if (tableHasColumn($pdo, 'daily_collections', $c)) {
            $labelCol = $c;
            break;
        }
    }

    $collectionRows = fetchRows($pdo, "
        SELECT CONCAT('COLLECTION - ', COALESCE(`$labelCol`, '')) AS item_name, amount
        FROM daily_collections
        WHERE DATE(`$dateCol`) BETWEEN ? AND ?
          $excludeInvoiceSql
        ORDER BY id DESC
    ", [$startDate, $endDate]);
}

$transferRows = [];
if (tableExists($pdo, 'cash_transfers')) {
    [$fromCol, $toCol, $dateCol] = transferCols($pdo);
    if ($fromCol && $toCol) {
        $referenceSelect = tableHasColumn($pdo, 'cash_transfers', 'reference_no') ? "ct.reference_no AS reference_no" : "'' AS reference_no";
        $notesSelect = tableHasColumn($pdo, 'cash_transfers', 'notes') ? "ct.notes AS notes" : "'' AS notes";
        $statusSql = tableHasColumn($pdo, 'cash_transfers', 'approval_status') ? " AND ct.approval_status='approved' " : "";

        $transferRows = fetchRows($pdo, "
            SELECT
                $referenceSelect,
                $notesSelect,
                ct.amount,
                COALESCE(fa.account_name, CONCAT('Account #', ct.`$fromCol`)) AS from_account_name,
                COALESCE(ta.account_name, CONCAT('Account #', ct.`$toCol`)) AS to_account_name
            FROM cash_transfers ct
            LEFT JOIN bank_accounts fa ON fa.id = ct.`$fromCol`
            LEFT JOIN bank_accounts ta ON ta.id = ct.`$toCol`
            WHERE DATE(ct.`$dateCol`) BETWEEN ? AND ?
              $statusSql
            ORDER BY ct.id DESC
        ", [$startDate, $endDate]);
    }
}

include "../includes/header.php";
include "../includes/sidebar.php";
?>

<style>
.excel-report{background:#e9eef4;padding:8px;font-family:Arial, Helvetica, sans-serif;}
.excel-wrap{background:#fff;padding:4px;overflow-x:auto;}
.excel-table{width:100%;min-width:1260px;border-collapse:collapse;table-layout:fixed;font-size:10px;color:#000;}
.excel-table th,.excel-table td{border:1px solid #000;padding:3px 4px;height:18px;line-height:1.1;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
.excel-table th{font-weight:bold;text-align:center;background:#fff;}
.date-head{font-weight:bold;text-align:center;background:#fff;}
.details{width:210px;font-weight:bold;}
.money{text-align:right;}
.center{text-align:center;}
.blue{background:#00b0f0!important;}
.orange{background:#ed7d31!important;}
.green{background:#00b050!important;font-weight:bold;}
.lightgreen{background:#e2f0d9!important;font-weight:bold;}
.gray{background:#e7e6e6!important;font-weight:bold;}
.yellow{background:#ffff00!important;}
.note-green{background:#70ad47!important;}
.bottom-grid{min-width:1260px;display:grid;grid-template-columns:385px 590px 285px;gap:0;margin-top:0;}
.mini{border-collapse:collapse;width:100%;table-layout:fixed;font-size:10px;}
.mini td,.mini th{border:1px solid #000;padding:3px 4px;height:20px;vertical-align:top;}
.section-title{border:1px solid #000;border-bottom:none;text-align:center;font-weight:bold;height:20px;line-height:20px;background:#fff;}
.filter-area{margin-bottom:8px;display:flex;gap:8px;align-items:end;flex-wrap:wrap;}
.alert-note{background:#fff3cd;border:1px solid #ffeeba;padding:8px;margin-bottom:8px;font-size:12px;}
@media print{
    .no-print,.main-sidebar,.main-header{display:none!important;}
    .content-wrapper{margin-left:0!important;}
    .excel-report{background:#fff!important;padding:0!important;}
    .excel-wrap{padding:0!important;}
}
</style>

<div class="content-wrapper excel-report">
<section class="content">

<div class="filter-area no-print">
    <form method="get" style="display:flex;gap:8px;align-items:end;flex-wrap:wrap;">
        <div>
            <label>From Date</label>
            <input type="date" name="from_date" value="<?= h($startDate); ?>" class="form-control">
        </div>
        <div>
            <label>To Date</label>
            <input type="date" name="to_date" value="<?= h($endDate); ?>" class="form-control">
        </div>
        <button class="btn btn-primary btn-sm"><i class="fa fa-filter"></i> Filter</button>
        <button type="button" onclick="window.print()" class="btn btn-success btn-sm"><i class="fa fa-print"></i> Print</button>
    </form>
</div>

<div class="alert-note no-print">
    <b>Formula:</b> Opening = balance kabla ya <?= h($startDate); ?>. Closing = Opening + IN - OUT. 
    Closing ya single date inasave kwenye <b>daily_close_day_totals</b> kwa reference, lakini report haisomi saved 0.00 zilizoharibika.
</div>

<div class="excel-wrap">

<table class="excel-table">
    <thead>
        <tr>
            <th colspan="7" class="date-head"><?= h($rangeTitle); ?></th>
            <th colspan="7" class="date-head"><?= h($rangeTitle); ?></th>
        </tr>
        <tr>
            <th>S/N</th>
            <th>DETAILS</th>
            <th>HALOTEL LINE</th>
            <th colspan="2">STOCK</th>
            <th colspan="2">PHONE</th>
            <th colspan="7">LESOTECH</th>
        </tr>
        <tr>
            <th>S/N</th>
            <th>DETAILS</th>
            <th>HALOTEL LINE</th>
            <th>PERSONAL</th>
            <th>LESOTECH</th>
            <th>SIMU</th>
            <th>VIFAA</th>
            <th>CASH</th>
            <th>CREDIT</th>
            <th>EQUITY BANK</th>
            <th>NMB</th>
            <th>UTT</th>
            <th>CRDB</th>
            <th>ADVANCE</th>
        </tr>
    </thead>

    <tbody>
        <tr>
            <td class="center">1</td>
            <td class="details">OPENING BALANCE</td>
            <td class="money"><?= nf($halotelOpening); ?></td>
            <td class="money"><?= nf($personalOpening); ?></td>
            <td class="money"><?= nf($lesotechOpening); ?></td>
            <td class="money"><?= nf($simuOpening); ?></td>
            <td class="money"><?= nf($vifaaOpening); ?></td>
            <td class="money"><?= nf($opening['CASH']); ?></td>
            <td class="money"><?= nf($opening['CREDIT']); ?></td>
            <td class="money"><?= nf($opening['EQUITY BANK']); ?></td>
            <td class="money"><?= nf($opening['NMB']); ?></td>
            <td class="money"><?= nf($opening['UTT']); ?></td>
            <td class="money"><?= nf($opening['CRDB']); ?></td>
            <td class="money"><?= nf($opening['ADVANCE']); ?></td>
        </tr>

        <tr>
            <td class="center">2</td>
            <td>SALES</td>
            <td class="money"><?= nf($soldQtyTotal); ?></td>
            <td class="money"><?= nf($soldQtyPersonal); ?></td>
            <td class="money"><?= nf($soldQtyLesotech); ?></td>
            <td class="money"><?= nf($simuSales); ?></td>
            <td class="money"><?= nf($vifaaSales); ?></td>
            <td class="money"><?= nf($sales['CASH']); ?></td>
            <td class="money"><?= nf($sales['CREDIT']); ?></td>
            <td class="money"><?= nf($sales['EQUITY BANK']); ?></td>
            <td class="money"><?= nf($sales['NMB']); ?></td>
            <td class="money"><?= nf($sales['UTT']); ?></td>
            <td class="money"><?= nf($sales['CRDB']); ?></td>
            <td class="money"><?= nf($sales['ADVANCE']); ?></td>
        </tr>

        <tr>
            <td class="center">3</td>
            <td>COLLECTION</td>
            <td class="money"><?= nf($halotelStockIn); ?></td>
            <td class="money"><?= nf($personalStockIn); ?></td>
            <td class="money"><?= nf($lesotechStockIn); ?></td>
            <td class="money"><?= nf($simuCollection); ?></td>
            <td class="money"><?= nf($vifaaCollection); ?></td>
            <td class="money"><?= nf($collection['CASH']); ?></td>
            <td class="money"><?= nf($collection['CREDIT']); ?></td>
            <td class="money"><?= nf($collection['EQUITY BANK']); ?></td>
            <td class="money"><?= nf($collection['NMB']); ?></td>
            <td class="money"><?= nf($collection['UTT']); ?></td>
            <td class="money"><?= nf($collection['CRDB']); ?></td>
            <td class="money"><?= nf($collection['ADVANCE']); ?></td>
        </tr>

        <tr>
            <td class="center">4</td>
            <td>CASH FROM OTHERS</td>
            <td></td><td></td><td></td>
            <td class="money"><?= nf($simuCashIn); ?></td>
            <td class="money"><?= nf($vifaaCashIn); ?></td>
            <td class="orange money"><?= nf($cashFromOthers['CASH']); ?></td>
            <td class="money"><?= nf($cashFromOthers['CREDIT']); ?></td>
            <td class="money"><?= nf($cashFromOthers['EQUITY BANK']); ?></td>
            <td class="money"><?= nf($cashFromOthers['NMB']); ?></td>
            <td class="money"><?= nf($cashFromOthers['UTT']); ?></td>
            <td class="money"><?= nf($cashFromOthers['CRDB']); ?></td>
            <td class="money"><?= nf($cashFromOthers['ADVANCE']); ?></td>
        </tr>

        <tr>
            <td class="center">5</td>
            <td>PURCHASING</td>
            <td></td><td></td><td></td><td></td><td></td>
            <td class="money"><?= nf($purchasing['CASH']); ?></td>
            <td class="money"><?= nf($purchasing['CREDIT']); ?></td>
            <td class="money"><?= nf($purchasing['EQUITY BANK']); ?></td>
            <td class="money"><?= nf($purchasing['NMB']); ?></td>
            <td class="money"><?= nf($purchasing['UTT']); ?></td>
            <td class="money"><?= nf($purchasing['CRDB']); ?></td>
            <td class="money"><?= nf($purchasing['ADVANCE']); ?></td>
        </tr>

        <tr>
            <td class="center">6</td>
            <td>CASH TO / EXCHANGE</td>
            <td></td><td></td><td></td>
            <td class="money"><?= nf($simuCashOut); ?></td>
            <td class="money"><?= nf($vifaaCashOut); ?></td>
            <td class="blue money"><?= nf($cashToExchange['CASH']); ?></td>
            <td class="money"><?= nf($cashToExchange['CREDIT']); ?></td>
            <td class="money"><?= nf($cashToExchange['EQUITY BANK']); ?></td>
            <td class="money"><?= nf($cashToExchange['NMB']); ?></td>
            <td class="money"><?= nf($cashToExchange['UTT']); ?></td>
            <td class="money"><?= nf($cashToExchange['CRDB']); ?></td>
            <td class="money"><?= nf($cashToExchange['ADVANCE']); ?></td>
        </tr>

        <tr class="green">
            <td class="center">7</td>
            <td>EXPENSES / SALES</td>
            <td class="money"><?= nf($soldQtyTotal); ?></td>
            <td class="money"><?= nf($soldQtyPersonal); ?></td>
            <td class="money"><?= nf($soldQtyLesotech); ?></td>
            <td class="money"><?= nf($simuExpenses); ?></td>
            <td class="money"><?= nf($vifaaExpenses); ?></td>
            <td class="money"><?= nf($expenses['CASH']); ?></td>
            <td class="money"><?= nf($expenses['CREDIT']); ?></td>
            <td class="money"><?= nf($expenses['EQUITY BANK']); ?></td>
            <td class="money"><?= nf($expenses['NMB']); ?></td>
            <td class="money"><?= nf($expenses['UTT']); ?></td>
            <td class="money"><?= nf($expenses['CRDB']); ?></td>
            <td class="money"><?= nf($expenses['ADVANCE']); ?></td>
        </tr>

        <tr class="lightgreen">
            <td class="center">8</td>
            <td>PHONE/CASH</td>
            <td class="money"><?= nf($halotelClosing); ?></td>
            <td class="money"><?= nf($personalClosing); ?></td>
            <td class="money"><?= nf($lesotechClosing); ?></td>
            <td class="money"><?= nf($simuClosing); ?></td>
            <td class="money"><?= nf($vifaaClosing); ?></td>
            <td class="money"><?= nf($bankBalance['CASH']); ?></td>
            <td class="money"><?= nf($bankBalance['CREDIT']); ?></td>
            <td class="money"><?= nf($bankBalance['EQUITY BANK']); ?></td>
            <td class="money"><?= nf($bankBalance['NMB']); ?></td>
            <td class="money"><?= nf($bankBalance['UTT']); ?></td>
            <td class="money"><?= nf($bankBalance['CRDB']); ?></td>
            <td class="money"><?= nf($bankBalance['ADVANCE']); ?></td>
        </tr>

        <tr class="gray">
            <td class="center">9</td>
            <td>TOTAL</td>
            <td class="money"><?= nf($halotelClosing); ?></td>
            <td class="money"><?= nf($personalClosing); ?></td>
            <td class="money"><?= nf($lesotechClosing); ?></td>
            <td class="money"><?= nf($simuClosing); ?></td>
            <td class="money"><?= nf($vifaaClosing); ?></td>
            <td class="money"><?= nf($totalRow['CASH']); ?></td>
            <td class="money"><?= nf($totalRow['CREDIT']); ?></td>
            <td class="money"><?= nf($totalRow['EQUITY BANK']); ?></td>
            <td class="money"><?= nf($totalRow['NMB']); ?></td>
            <td class="money"><?= nf($totalRow['UTT']); ?></td>
            <td class="money"><?= nf($totalRow['CRDB']); ?></td>
            <td class="money"><?= nf($totalRow['ADVANCE']); ?></td>
        </tr>
    </tbody>
</table>

<div class="bottom-grid">
    <div>
        <div class="section-title">EXPENSES</div>
        <table class="mini">
            <tbody>
                <?php foreach($expenseRows as $e): ?>
                    <tr class="green">
                        <td><?= h($e['title']); ?></td>
                        <td class="money"><?= nf($e['amount']); ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if(empty($expenseRows)): ?>
                    <tr class="green"><td>&nbsp;</td><td>&nbsp;</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <div>
        <div class="section-title">COLLECTION</div>
        <table class="mini">
            <tbody>
                <?php foreach($collectionRows as $c): ?>
                    <tr>
                        <td><?= h($c['item_name']); ?></td>
                        <td class="money"><?= nf($c['amount']); ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if(empty($collectionRows)): ?>
                    <tr><td>&nbsp;</td><td>&nbsp;</td></tr>
                <?php endif; ?>
            </tbody>
        </table>

        <div class="section-title">CASH FROM / TO</div>
        <table class="mini">
            <tbody>
                <?php foreach($transferRows as $t): ?>
                    <tr>
                        <td>
                            <?= h($t['from_account_name']); ?> → <?= h($t['to_account_name']); ?>
                            <?= !empty($t['notes']) ? ' | ' . h($t['notes']) : ''; ?>
                        </td>
                        <td class="money"><?= nf($t['amount']); ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if(empty($transferRows)): ?>
                    <tr><td>&nbsp;</td><td>&nbsp;</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <div>
        <div class="section-title">NOTES</div>
        <table class="mini">
            <tbody>
                <?php for($i=0;$i<14;$i++): ?>
                    <tr class="note-green"><td>&nbsp;</td></tr>
                <?php endfor; ?>
            </tbody>
        </table>
    </div>
</div>

</div>
</section>
</div>

<?php include "../includes/footer.php"; ?>
