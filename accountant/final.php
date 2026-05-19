<?php
require_once "../includes/auth.php";
requireRole(['accountant', 'admin', 'manager']);
require_once "../config/db.php";

$pageTitle = "Close Day Report";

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
function nf($v){ return number_format((float)$v, 2); }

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

function getSavedClosingTotal(PDO $pdo, string $date, string $columnKey, $default = null) {
    ensureCloseDayTotalsTable($pdo);
    $s = $pdo->prepare("
        SELECT closing_total
        FROM daily_close_day_totals
        WHERE report_date = ?
          AND column_key = ?
        LIMIT 1
    ");
    $s->execute([$date, $columnKey]);
    $v = $s->fetchColumn();
    return ($v !== false) ? (float)$v : $default;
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

    if (tableHasColumn($pdo, 'daily_collections', 'invoice_id')) {
        $sql .= " AND (invoice_id IS NULL OR invoice_id = 0) ";
    }

    return $sql;
}

function computeAccountClosingBeforeDate(PDO $pdo, int $accountId, string $date): float {
    $baseOpening = sumQuery($pdo, "
        SELECT COALESCE(opening_balance,0)
        FROM bank_accounts
        WHERE id = ?
        LIMIT 1
    ", [$accountId]);

    $salesBefore = 0;
    if (tableExists($pdo, 'invoices')) {
        $dateCol = tableHasColumn($pdo, 'invoices', 'invoice_date') ? 'invoice_date' : 'created_at';
        $amountCol = tableHasColumn($pdo, 'invoices', 'paid_amount') ? 'paid_amount' : (tableHasColumn($pdo, 'invoices', 'pamnt') ? 'pamnt' : '0');
        $statusCol = tableHasColumn($pdo, 'invoices', 'invoice_status') ? 'invoice_status' : (tableHasColumn($pdo, 'invoices', 'status') ? 'status' : '');
        $statusSql = $statusCol ? " AND `$statusCol` IN ('approved','paid','Paid','APPROVED')" : "";

        $salesBefore = sumQuery($pdo, "
            SELECT COALESCE(SUM($amountCol),0)
            FROM invoices
            WHERE bank_account_id = ?
              AND DATE(`$dateCol`) < ?
              $statusSql
        ", [$accountId, $date]);
    }

    $collectionsBefore = 0;
    if (tableExists($pdo, 'daily_collections')) {
        $excludeInvoiceSql = collectionExcludeInvoiceSql($pdo);

        $collectionsBefore = sumQuery($pdo, "
            SELECT COALESCE(SUM(amount),0)
            FROM daily_collections
            WHERE account_id = ?
              AND collection_date < ?
              $excludeInvoiceSql
        ", [$accountId, $date]);
    }

    $transfersInBefore = 0;
    $transfersOutBefore = 0;
    if (tableExists($pdo, 'cash_transfers')) {
        $toExpr = tableHasColumn($pdo, 'cash_transfers', 'to_account_id')
            ? "to_account_id"
            : (tableHasColumn($pdo, 'cash_transfers', 'to_account') ? "to_account" : "0");

        $fromExpr = tableHasColumn($pdo, 'cash_transfers', 'from_account_id')
            ? "from_account_id"
            : (tableHasColumn($pdo, 'cash_transfers', 'from_account') ? "from_account" : "0");

        $transfersInBefore = sumQuery($pdo, "
            SELECT COALESCE(SUM(amount),0)
            FROM cash_transfers
            WHERE COALESCE(NULLIF($toExpr,0),0) = ?
              AND transfer_date < ?
              AND approval_status = 'approved'
        ", [$accountId, $date]);

        $transfersOutBefore = sumQuery($pdo, "
            SELECT COALESCE(SUM(amount),0)
            FROM cash_transfers
            WHERE COALESCE(NULLIF($fromExpr,0),0) = ?
              AND transfer_date < ?
              AND approval_status = 'approved'
        ", [$accountId, $date]);
    }

    $expensesBefore = 0;
    if (tableExists($pdo, 'expenses')) {
        $expensesBefore = sumQuery($pdo, "
            SELECT COALESCE(SUM(amount),0)
            FROM expenses
            WHERE account_id = ?
              AND expense_date < ?
              AND approval_status = 'approved'
        ", [$accountId, $date]);
    }

    return $baseOpening + $salesBefore + $collectionsBefore + $transfersInBefore - $expensesBefore - $transfersOutBefore;
}

function getPreviousAccountTotalAsOpening(PDO $pdo, int $accountId, string $date, string $label): float {
    $yesterday = date('Y-m-d', strtotime($date . ' -1 day'));
    $key = closeDayKey('ACCOUNT', $label);

    $saved = getSavedClosingTotal($pdo, $yesterday, $key, null);
    if ($saved !== null) {
        return (float)$saved;
    }

    $computed = computeAccountClosingBeforeDate($pdo, $accountId, $date);
    saveClosingTotal($pdo, $yesterday, $key, (float)$computed);
    return (float)$computed;
}

function getAccountIdByKeywords(array $accounts, array $keys): int {
    foreach ($accounts as $a) {
        $name = strtoupper($a['account_name'] ?? '');
        foreach ($keys as $k) {
            if (strpos($name, strtoupper($k)) !== false) return (int)$a['id'];
        }
    }
    return 0;
}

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

$simuAccountId  = getAccountIdByKeywords($accounts, ['LESOTECH MOBILE']);
$vifaaAccountId = getAccountIdByKeywords($accounts, ['LESOTECH VIFAA']);

$opening = $sales = $collection = $cashFromOthers = $purchasing = $cashToExchange = $expenses = $bankBalance = $totalRow = [];

foreach ($accountColumns as $label => $aid) {
    $opening[$label] = $aid ? getPreviousAccountTotalAsOpening($pdo, $aid, $reportDate, $label) : 0;
    $sales[$label] = 0;
    $collection[$label] = 0;
    $cashFromOthers[$label] = 0;
    $purchasing[$label] = 0;
    $cashToExchange[$label] = 0;
    $expenses[$label] = 0;
    $bankBalance[$label] = 0;
    $totalRow[$label] = 0;
}

$simuOpening  = $simuAccountId ? getPreviousAccountTotalAsOpening($pdo, $simuAccountId, $reportDate, 'SIMU') : 0;
$vifaaOpening = $vifaaAccountId ? getPreviousAccountTotalAsOpening($pdo, $vifaaAccountId, $reportDate, 'VIFAA') : 0;

$simuSales = 0;
$simuCollection = 0;
$simuCashIn = 0;
$simuCashOut = 0;
$simuExpenses = 0;

$vifaaSales = 0;
$vifaaCollection = 0;
$vifaaCashIn = 0;
$vifaaCashOut = 0;
$vifaaExpenses = 0;

/* SALES */
if (tableExists($pdo, 'invoices')) {
    $dateCol = tableHasColumn($pdo, 'invoices', 'invoice_date') ? 'invoice_date' : 'created_at';
    $amountCol = tableHasColumn($pdo, 'invoices', 'paid_amount') ? 'paid_amount' : (tableHasColumn($pdo, 'invoices', 'pamnt') ? 'pamnt' : '0');
    $statusCol = tableHasColumn($pdo, 'invoices', 'invoice_status') ? 'invoice_status' : (tableHasColumn($pdo, 'invoices', 'status') ? 'status' : '');
    $statusSql = $statusCol ? " AND `$statusCol` IN ('approved','paid','Paid','APPROVED')" : "";

    $stmt = $pdo->prepare("
        SELECT bank_account_id, COALESCE(SUM($amountCol),0) AS total
        FROM invoices
        WHERE DATE(`$dateCol`) BETWEEN ? AND ?
          AND bank_account_id IS NOT NULL
          $statusSql
        GROUP BY bank_account_id
    ");
    $stmt->execute([$startDate, $endDate]);

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $aid = (int)$r['bank_account_id'];
        $amount = (float)$r['total'];

        foreach ($accountColumns as $label => $colAid) {
            if ($colAid === $aid) $sales[$label] += $amount;
        }

        if ($simuAccountId && $aid === $simuAccountId) $simuSales += $amount;
        if ($vifaaAccountId && $aid === $vifaaAccountId) $vifaaSales += $amount;
    }
}

/* COLLECTION */
if (tableExists($pdo, 'daily_collections')) {
    $excludeInvoiceSql = collectionExcludeInvoiceSql($pdo);

    $stmt = $pdo->prepare("
        SELECT account_id, COALESCE(SUM(amount),0) AS total
        FROM daily_collections
        WHERE collection_date BETWEEN ? AND ?
          $excludeInvoiceSql
        GROUP BY account_id
    ");
    $stmt->execute([$startDate, $endDate]);

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $aid = (int)$r['account_id'];
        $amount = (float)$r['total'];

        foreach ($accountColumns as $label => $colAid) {
            if ($colAid === $aid) $collection[$label] += $amount;
        }

        if ($simuAccountId && $aid === $simuAccountId) $simuCollection += $amount;
        if ($vifaaAccountId && $aid === $vifaaAccountId) $vifaaCollection += $amount;
    }
}

/* CASH TRANSFERS */
if (tableExists($pdo, 'cash_transfers')) {
    $fromCol = tableHasColumn($pdo, 'cash_transfers', 'from_account_id') ? 'from_account_id' : (tableHasColumn($pdo, 'cash_transfers', 'from_account') ? 'from_account' : 'from_account_id');
    $toCol   = tableHasColumn($pdo, 'cash_transfers', 'to_account_id') ? 'to_account_id' : (tableHasColumn($pdo, 'cash_transfers', 'to_account') ? 'to_account' : 'to_account_id');

    $stmt = $pdo->prepare("
        SELECT `$fromCol` AS from_account_id, `$toCol` AS to_account_id, COALESCE(SUM(amount),0) AS total
        FROM cash_transfers
        WHERE transfer_date BETWEEN ? AND ?
          AND approval_status = 'approved'
        GROUP BY `$fromCol`, `$toCol`
    ");
    $stmt->execute([$startDate, $endDate]);

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $fromId = (int)$r['from_account_id'];
        $toId   = (int)$r['to_account_id'];
        $amount = (float)$r['total'];

        foreach ($accountColumns as $label => $colAid) {
            if ($colAid === $toId) $cashFromOthers[$label] += $amount;
            if ($colAid === $fromId) $cashToExchange[$label] += $amount;
        }

        if ($simuAccountId && $toId === $simuAccountId) $simuCashIn += $amount;
        if ($simuAccountId && $fromId === $simuAccountId) $simuCashOut += $amount;

        if ($vifaaAccountId && $toId === $vifaaAccountId) $vifaaCashIn += $amount;
        if ($vifaaAccountId && $fromId === $vifaaAccountId) $vifaaCashOut += $amount;
    }
}

/* EXPENSES */
if (tableExists($pdo, 'expenses')) {
    $stmt = $pdo->prepare("
        SELECT account_id, COALESCE(SUM(amount),0) AS total
        FROM expenses
        WHERE expense_date BETWEEN ? AND ?
          AND approval_status = 'approved'
        GROUP BY account_id
    ");
    $stmt->execute([$startDate, $endDate]);

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $aid = (int)$r['account_id'];
        $amount = (float)$r['total'];

        foreach ($accountColumns as $label => $colAid) {
            if ($colAid === $aid) $expenses[$label] += $amount;
        }

        if ($simuAccountId && $aid === $simuAccountId) $simuExpenses += $amount;
        if ($vifaaAccountId && $aid === $vifaaAccountId) $vifaaExpenses += $amount;
    }
}

/* STOCK FROM DATABASE / ACTIVITY
|--------------------------------------------------------------------------
| HALOTEL LINE (SIMCARD)
|--------------------------------------------------------------------------
| Rule:
| - Opening ya siku/range = balance iliyobaki kabla ya startDate (jana).
| - Stock IN ya siku/range inatokana na stock_activity positive quantity_added.
| - Used/Sales inatokana na stock_activity negative quantity_added.
| - Kama hakuna negative OUT kwenye stock_activity, report itatumia approved invoice_items
|   kama fallback ili hata stock ikiwa 0, invoice item 1 ionyeshe closing -1.
| - Closing inaweza kuwa negative, hatutumii GREATEST(...,0).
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

function stockBalanceBefore(PDO $pdo, string $date, string $stockTypeSql): float {
    if (!stockActivityExists($pdo)) return 0;

    /*
     * IMPORTANT:
     * Do NOT use stock_activity.new_total here.
     * In old/backfilled records, new_total may be -1 for every invoice.
     * The reliable balance is SUM(quantity_added): positive IN + negative OUT.
     */
    return sumQuery($pdo, "\n        SELECT COALESCE(SUM(quantity_added),0)\n        FROM stock_activity\n        WHERE {$stockTypeSql}\n          AND DATE(activity_date) < ?\n    ", [$date]);
}

function stockBalanceUntil(PDO $pdo, string $date, string $stockTypeSql): float {
    if (!stockActivityExists($pdo)) return 0;

    return sumQuery($pdo, "\n        SELECT COALESCE(SUM(quantity_added),0)\n        FROM stock_activity\n        WHERE {$stockTypeSql}\n          AND DATE(activity_date) <= ?\n    ", [$date]);
}

function invoiceBusinessUnitExpr(PDO $pdo): string {
    /*
     * IMPORTANT:
     * Business unit stock must follow the INVOICE business_unit, not invoice_items.business_unit.
     * If invoice is LESOTECH, all its items deduct LESOTECH.
     * If invoice is PERSONAL, all its items deduct PERSONAL.
     */
    return tableHasColumn($pdo, 'invoices', 'business_unit') ? "COALESCE(i.business_unit, '')" : "''";
}

function paidApprovedInvoiceSql(PDO $pdo, string $alias = 'i'): string {
    $p = $alias ? $alias . '.' : '';

    $statusCol = tableHasColumn($pdo, 'invoices', 'invoice_status') ? 'invoice_status' : (tableHasColumn($pdo, 'invoices', 'status') ? 'status' : '');
    $statusSql = $statusCol ? " AND LOWER(TRIM(COALESCE({$p}`$statusCol`,''))) = 'approved' " : "";

    /*
     * FINAL STOCK LOGIC:
     * Approved but unpaid/partial invoices must NOT reduce stock.
     *
     * If payment_status column exists, it is the source of truth:
     *      payment_status must be 'paid'
     *
     * If payment_status column does not exist, fallback to amount check:
     *      paid_amount >= total_amount AND paid_amount > 0
     *
     * NOTE: Do NOT use OR between payment_status and amount check.
     * Some old invoices have balance 0 even when payment_status is unpaid.
     */
    if (tableHasColumn($pdo, 'invoices', 'payment_status')) {
        return $statusSql . " AND LOWER(TRIM(COALESCE({$p}`payment_status`,''))) = 'paid' ";
    }

    $paidCol = tableHasColumn($pdo, 'invoices', 'paid_amount') ? 'paid_amount' : (tableHasColumn($pdo, 'invoices', 'pamnt') ? 'pamnt' : '');
    $totalCol = tableHasColumn($pdo, 'invoices', 'total_amount') ? 'total_amount' : (tableHasColumn($pdo, 'invoices', 'total') ? 'total' : (tableHasColumn($pdo, 'invoices', 'grand_total') ? 'grand_total' : ''));

    if ($paidCol && $totalCol) {
        return $statusSql . " AND COALESCE({$p}`$paidCol`,0) > 0 AND COALESCE({$p}`$paidCol`,0) >= COALESCE({$p}`$totalCol`,0) ";
    }

    return $statusSql . " AND 1=0 ";
}

function invoiceItemDeviceSql(PDO $pdo, string $alias = 'ii'): string {
    $p = $alias ? $alias . '.' : '';
    $sql = "";

    if (tableHasColumn($pdo, 'invoice_items', 'item_type')) {
        $sql .= " AND LOWER(TRIM(COALESCE({$p}`item_type`,''))) = 'device' ";
    }

    if (tableHasColumn($pdo, 'invoice_items', 'imei_no')) {
        $sql .= " AND {$p}`imei_no` IS NOT NULL AND TRIM({$p}`imei_no`) <> '' ";
    }

    return $sql;
}

function approvedInvoiceItemsQty(PDO $pdo, string $startDate, string $endDate, ?string $businessUnit = null): float {
    if (!tableExists($pdo, 'invoices') || !tableExists($pdo, 'invoice_items')) return 0;

    $invoiceDateCol = tableHasColumn($pdo, 'invoices', 'invoice_date') ? 'invoice_date' : 'created_at';
    $paidApprovedSql = paidApprovedInvoiceSql($pdo, 'i');
    $deviceSql = invoiceItemDeviceSql($pdo, 'ii');

    $businessUnitSql = invoiceBusinessUnitExpr($pdo);

    $unitFilter = '';
    $params = [$startDate, $endDate];

    if ($businessUnit === 'PERSONAL') {
        $unitFilter = " AND UPPER(TRIM($businessUnitSql)) = 'PERSONAL'";
    } elseif ($businessUnit === 'LESOTECH') {
        $unitFilter = " AND UPPER(TRIM($businessUnitSql)) IN ('LESOTECH','LESOTEK')";
    }

    /*
     * NEW LOGIC:
     * Count real sold devices only:
     * - invoice approved
     * - invoice paid
     * - item_type device
     * - unique IMEI only
     * This prevents duplicate invoice_items and approved-unpaid invoices from reducing stock.
     */
    return sumQuery($pdo, "
        SELECT COUNT(DISTINCT TRIM(ii.imei_no))
        FROM invoice_items ii
        INNER JOIN invoices i ON i.id = ii.invoice_id
        WHERE DATE(i.`$invoiceDateCol`) BETWEEN ? AND ?
          $paidApprovedSql
          $deviceSql
          $unitFilter
    ", $params);
}

function approvedInvoiceItemsQtyBefore(PDO $pdo, string $date, ?string $businessUnit = null): float {
    if (!tableExists($pdo, 'invoices') || !tableExists($pdo, 'invoice_items')) return 0;

    $invoiceDateCol = tableHasColumn($pdo, 'invoices', 'invoice_date') ? 'invoice_date' : 'created_at';
    $paidApprovedSql = paidApprovedInvoiceSql($pdo, 'i');
    $deviceSql = invoiceItemDeviceSql($pdo, 'ii');

    $businessUnitSql = invoiceBusinessUnitExpr($pdo);

    $unitFilter = '';
    $params = [$date];

    if ($businessUnit === 'PERSONAL') {
        $unitFilter = " AND UPPER(TRIM($businessUnitSql)) = 'PERSONAL'";
    } elseif ($businessUnit === 'LESOTECH') {
        $unitFilter = " AND UPPER(TRIM($businessUnitSql)) IN ('LESOTECH','LESOTEK')";
    }

    /*
     * NEW LOGIC:
     * Opening must also ignore approved-unpaid and duplicate IMEIs.
     */
    return sumQuery($pdo, "
        SELECT COUNT(DISTINCT TRIM(ii.imei_no))
        FROM invoice_items ii
        INNER JOIN invoices i ON i.id = ii.invoice_id
        WHERE DATE(i.`$invoiceDateCol`) < ?
          $paidApprovedSql
          $deviceSql
          $unitFilter
    ", $params);
}

$halotelOpening = 0;
$halotelClosing = 0;
$soldQtyTotal = 0;
$halotelStockIn = 0;

if (stockActivityExists($pdo)) {
    $simcardWhere = stockTypeWhere();

    $halotelOpening = stockBalanceBefore($pdo, $startDate, $simcardWhere);

    $halotelStockIn = sumQuery($pdo, "\n        SELECT COALESCE(SUM(quantity_added),0)\n        FROM stock_activity\n        WHERE {$simcardWhere}\n          AND quantity_added > 0\n          AND DATE(activity_date) BETWEEN ? AND ?\n    ", [$startDate, $endDate]);

    /*
     * NEW LOGIC:
     * Do NOT trust negative stock_activity deductions for sales, because old records
     * were posted when invoice was approved even if payment_status was unpaid.
     * Use paid approved invoice device IMEIs only.
     */
    $soldQtyTotal = approvedInvoiceItemsQty($pdo, $startDate, $endDate, null);
    $halotelClosing = $halotelOpening + $halotelStockIn - $soldQtyTotal;
} else {
    // Fallback when stock_activity table does not exist.
    $simcardCurrent = tableExists($pdo, 'simcard_stock')
        ? (float)$pdo->query("SELECT COALESCE(SUM(total),0) FROM simcard_stock")->fetchColumn()
        : 0;
    $soldQtyTotal = approvedInvoiceItemsQty($pdo, $startDate, $endDate, null);
    $halotelOpening = $simcardCurrent + $soldQtyTotal;
    $halotelClosing = $simcardCurrent;
}

/* BUSINESS UNIT STOCK
|--------------------------------------------------------------------------
| Personal / Lesotech REAL stock logic.
|--------------------------------------------------------------------------
| IMPORTANT:
| - Device stock sales are calculated from invoices.business_unit ONLY.
| - invoice_items.business_unit is ignored because one invoice belongs to one business unit.
| - Personal opening = device stock IN before startDate - approved invoice items before startDate where invoices.business_unit = PERSONAL.
| - Lesotech opening = device stock IN before startDate - approved invoice items before startDate where invoices.business_unit = LESOTECH.
| - Collection row = positive stock_activity additions in the selected date range.
| - Sales/Used row = approved invoice item qty in the selected date range by invoice business_unit.
| - Closing = Opening + Collection - Sales.
| This prevents duplicated stock_activity OUT rows from making Personal/Lesotech larger than simcard sold.
*/

function businessUnitStockInWhere(string $unit): string {
    $unit = strtoupper($unit);

    if ($unit === 'PERSONAL') {
        return "LOWER(TRIM(stock_type)) NOT IN ('simcard','sim_card','halotel','halotel line','line')
                AND UPPER(TRIM(COALESCE(business_unit,''))) = 'PERSONAL'";
    }

    return "LOWER(TRIM(stock_type)) NOT IN ('simcard','sim_card','halotel','halotel line','line')
            AND UPPER(TRIM(COALESCE(business_unit,''))) IN ('LESOTECH','LESOTEK')";
}

function stockInBefore(PDO $pdo, string $date, string $whereSql): float {
    if (!stockActivityExists($pdo) || !tableHasColumn($pdo, 'stock_activity', 'business_unit')) return 0;

    return sumQuery($pdo, "
        SELECT COALESCE(SUM(quantity_added),0)
        FROM stock_activity
        WHERE {$whereSql}
          AND quantity_added > 0
          AND DATE(activity_date) < ?
    ", [$date]);
}

function stockInBetween(PDO $pdo, string $startDate, string $endDate, string $whereSql): float {
    if (!stockActivityExists($pdo) || !tableHasColumn($pdo, 'stock_activity', 'business_unit')) return 0;

    return sumQuery($pdo, "
        SELECT COALESCE(SUM(quantity_added),0)
        FROM stock_activity
        WHERE {$whereSql}
          AND quantity_added > 0
          AND DATE(activity_date) BETWEEN ? AND ?
    ", [$startDate, $endDate]);
}

function businessUnitCurrentStockTotal(PDO $pdo, string $unit) {
    if (!tableExists($pdo, 'business_unit_stock') || !tableHasColumn($pdo, 'business_unit_stock', 'business_unit') || !tableHasColumn($pdo, 'business_unit_stock', 'total')) {
        return null;
    }

    if (strtoupper($unit) === 'PERSONAL') {
        $s = $pdo->prepare("
            SELECT COALESCE(SUM(total),0)
            FROM business_unit_stock
            WHERE UPPER(TRIM(business_unit)) = 'PERSONAL'
        ");
    } else {
        $s = $pdo->prepare("
            SELECT COALESCE(SUM(total),0)
            FROM business_unit_stock
            WHERE UPPER(TRIM(business_unit)) IN ('LESOTECH','LESOTEK')
        ");
    }

    try {
        $s->execute();
        return (float)$s->fetchColumn();
    } catch(Throwable $e) {
        return null;
    }
}

$personalOpening = 0;
$personalClosing = 0;
$personalStockIn = 0;
$soldQtyPersonal = 0;

$lesotechOpening = 0;
$lesotechClosing = 0;
$lesotechStockIn = 0;
$soldQtyLesotech = 0;

$personalWhere = businessUnitStockInWhere('PERSONAL');
$lesotechWhere = businessUnitStockInWhere('LESOTECH');

/*
 * NEW LOGIC:
 * Always compute stock opening fresh from real history.
 * Do NOT use daily_close_day_totals for PERSONAL/LESOTECH opening,
 * because old saved totals were generated with the wrong approved-unpaid logic.
 */
$personalOpening =
    stockInBefore($pdo, $startDate, $personalWhere)
    - approvedInvoiceItemsQtyBefore($pdo, $startDate, 'PERSONAL');

$lesotechOpening =
    stockInBefore($pdo, $startDate, $lesotechWhere)
    - approvedInvoiceItemsQtyBefore($pdo, $startDate, 'LESOTECH');

$personalStockIn = stockInBetween($pdo, $startDate, $endDate, $personalWhere);
$lesotechStockIn = stockInBetween($pdo, $startDate, $endDate, $lesotechWhere);

/*
 * Device sales must come from invoice.business_unit.
 * Example:
 * Invoice.business_unit = LESOTECH and total invoice_items qty = 3
 * => LESOTECH sales/used = 3
 */
$soldQtyPersonal = approvedInvoiceItemsQty($pdo, $startDate, $endDate, 'PERSONAL');
$soldQtyLesotech = approvedInvoiceItemsQty($pdo, $startDate, $endDate, 'LESOTECH');

/*
 * Final closing for business unit devices:
 * When business_unit_stock table exists, its total is treated as the current real stock balance.
 * This prevents negative/wrong totals caused by old backfilled stock_activity and invoice history.
 * Opening is then derived so the report still balances:
 *      opening + stock_in - paid_sold = current_stock_total
 */
$currentPersonalStock = businessUnitCurrentStockTotal($pdo, 'PERSONAL');
$currentLesotechStock = businessUnitCurrentStockTotal($pdo, 'LESOTECH');

if ($currentPersonalStock !== null) {
    $personalClosing = (float)$currentPersonalStock;
    $personalOpening = $personalClosing - $personalStockIn + $soldQtyPersonal;
} else {
    $personalClosing = $personalOpening + $personalStockIn - $soldQtyPersonal;
}

if ($currentLesotechStock !== null) {
    $lesotechClosing = (float)$currentLesotechStock;
    $lesotechOpening = $lesotechClosing - $lesotechStockIn + $soldQtyLesotech;
} else {
    $lesotechClosing = $lesotechOpening + $lesotechStockIn - $soldQtyLesotech;
}

/* SIMU/VIFAA AS FULL BANK ACCOUNT COLUMNS */
$simuClosing =
    $simuOpening
    + $simuSales
    + $simuCollection
    + $simuCashIn
    - $simuCashOut
    - $simuExpenses;

$vifaaClosing =
    $vifaaOpening
    + $vifaaSales
    + $vifaaCollection
    + $vifaaCashIn
    - $vifaaCashOut
    - $vifaaExpenses;

/* FINAL BALANCES */
foreach ($accountColumns as $label => $aid) {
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

/* SAVE TODAY ACCOUNT CLOSING TOTALS */
if ($isSingleDateRange) {
    saveClosingTotal($pdo, $reportDate, 'SIMU', (float)$simuClosing);
    saveClosingTotal($pdo, $reportDate, 'VIFAA', (float)$vifaaClosing);

    /*
     * Stock totals are intentionally NOT saved here.
     * They are computed fresh every time so old wrong totals cannot affect reports.
     */

    foreach ($accountColumns as $label => $aid) {
        saveClosingTotal($pdo, $reportDate, closeDayKey('ACCOUNT', $label), (float)$totalRow[$label]);
    }
}

/* LOWER EXPENSES */
$expenseRows = [];
if (tableExists($pdo, 'expenses')) {
    $s = $pdo->prepare("
        SELECT title, amount
        FROM expenses
        WHERE expense_date BETWEEN ? AND ? AND approval_status='approved'
        ORDER BY id DESC
    ");
    $s->execute([$startDate, $endDate]);
    $expenseRows = $s->fetchAll(PDO::FETCH_ASSOC);
}

/* LOWER COLLECTION */
$collectionRows = [];
if (tableExists($pdo, 'daily_collections')) {
    $excludeInvoiceSql = collectionExcludeInvoiceSql($pdo);

    $labelCol = 'id';
    foreach (['reference_no','title','remarks','note'] as $c) {
        if (tableHasColumn($pdo, 'daily_collections', $c)) {
            $labelCol = $c;
            break;
        }
    }

    $s = $pdo->prepare("
        SELECT CONCAT('COLLECTION - ', COALESCE(`$labelCol`, '')) AS item_name, amount
        FROM daily_collections
        WHERE collection_date BETWEEN ? AND ?
          $excludeInvoiceSql
        ORDER BY id DESC
    ");
    $s->execute([$startDate, $endDate]);
    $collectionRows = $s->fetchAll(PDO::FETCH_ASSOC);
}

/* LOWER TRANSFERS */
$transferRows = [];
if (tableExists($pdo, 'cash_transfers')) {
    $fromCol = tableHasColumn($pdo, 'cash_transfers', 'from_account_id') ? 'from_account_id' : (tableHasColumn($pdo, 'cash_transfers', 'from_account') ? 'from_account' : 'from_account_id');
    $toCol   = tableHasColumn($pdo, 'cash_transfers', 'to_account_id') ? 'to_account_id' : (tableHasColumn($pdo, 'cash_transfers', 'to_account') ? 'to_account' : 'to_account_id');

    $referenceSelect = tableHasColumn($pdo, 'cash_transfers', 'reference_no') ? "ct.reference_no AS reference_no" : "'' AS reference_no";
    $notesSelect = tableHasColumn($pdo, 'cash_transfers', 'notes') ? "ct.notes AS notes" : "'' AS notes";

    $s = $pdo->prepare("
        SELECT
            $referenceSelect,
            $notesSelect,
            ct.amount,
            COALESCE(fa.account_name, CONCAT('Account #', ct.`$fromCol`)) AS from_account_name,
            COALESCE(ta.account_name, CONCAT('Account #', ct.`$toCol`)) AS to_account_name
        FROM cash_transfers ct
        LEFT JOIN bank_accounts fa ON fa.id = ct.`$fromCol`
        LEFT JOIN bank_accounts ta ON ta.id = ct.`$toCol`
        WHERE ct.transfer_date BETWEEN ? AND ?
          AND ct.approval_status='approved'
        ORDER BY ct.id DESC
    ");
    $s->execute([$startDate, $endDate]);
    $transferRows = $s->fetchAll(PDO::FETCH_ASSOC);
}

include "../includes/header.php";
include "../includes/sidebar.php";
?>

<style>
:root{--m-bg:#f4f6fb;--m-card:#fff;--m-primary:#0f3d2e;--m-primary-2:#146c43;--m-accent:#f59e0b;--m-border:#e5e7eb;--m-text:#111827;--m-muted:#6b7280;--m-shadow:0 10px 30px rgba(15,23,42,.08);}
.close-day-page{background:var(--m-bg);padding:18px;font-family:"Segoe UI",Arial,Helvetica,sans-serif;color:var(--m-text);}
.report-shell{max-width:100%;margin:0 auto;}
.report-toolbar{background:var(--m-card);border:1px solid var(--m-border);border-radius:14px;padding:14px 16px;margin-bottom:14px;box-shadow:var(--m-shadow);display:flex;justify-content:space-between;gap:12px;align-items:flex-end;flex-wrap:wrap;}
.report-title h2{margin:0;font-size:22px;font-weight:800;color:var(--m-primary);letter-spacing:.2px;}
.report-title p{margin:4px 0 0;color:var(--m-muted);font-size:12px;}
.filter-area{display:flex;gap:8px;align-items:end;flex-wrap:wrap;}
.filter-area label{font-size:11px;color:var(--m-muted);margin-bottom:3px;font-weight:700;text-transform:uppercase;}
.filter-area .form-control{border-radius:9px;border:1px solid var(--m-border);height:34px;box-shadow:none;}
.filter-area .btn{border-radius:9px;height:34px;font-weight:700;border:none;padding:6px 12px;}
.btn-material-primary{background:var(--m-primary-2);color:#fff;}.btn-material-print{background:var(--m-accent);color:#111827;}
.excel-wrap{background:var(--m-card);border:1px solid var(--m-border);border-radius:16px;padding:14px;overflow-x:auto;box-shadow:var(--m-shadow);}
.report-meta{display:flex;justify-content:space-between;gap:12px;align-items:center;margin-bottom:12px;flex-wrap:wrap;}
.report-badge{display:inline-flex;align-items:center;gap:8px;background:#ecfdf5;color:var(--m-primary);border:1px solid #bbf7d0;border-radius:999px;padding:7px 12px;font-weight:800;font-size:12px;}
.report-period{color:var(--m-muted);font-weight:700;font-size:12px;}
.excel-table{width:100%;min-width:1180px;border-collapse:separate;border-spacing:0;table-layout:fixed;font-size:11px;color:var(--m-text);overflow:hidden;border:1px solid var(--m-border);border-radius:12px;}
.excel-table th,.excel-table td{border-right:1px solid var(--m-border);border-bottom:1px solid var(--m-border);padding:8px 9px;height:34px;line-height:1.25;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
.excel-table th:last-child,.excel-table td:last-child{border-right:none;}.excel-table tbody tr:last-child td{border-bottom:none;}
.excel-table thead th{background:linear-gradient(135deg,var(--m-primary),var(--m-primary-2));color:#fff;font-weight:800;text-align:center;text-transform:uppercase;letter-spacing:.25px;}
.excel-table thead .date-head{background:#111827;color:#fff;font-size:13px;}
.excel-table tbody tr:nth-child(even){background:#fbfdff;}.excel-table tbody tr:hover{background:#f0fdf4;}
.sn-col{width:55px;text-align:center;font-weight:800;color:var(--m-muted);}.details-col{width:160px;font-weight:900;color:var(--m-primary);background:#f8fafc;}
.money{text-align:right;font-variant-numeric:tabular-nums;font-weight:700;}.center{text-align:center;}.value-positive{color:#166534;}.value-negative{color:#b91c1c;}.value-total{font-weight:900;color:#0f172a;background:#fef3c7!important;}
.row-stock td{background:#f7fee7;}.row-phone td{background:#eff6ff;}.row-bank td{background:#fff;}
.bottom-grid{min-width:1180px;display:grid;grid-template-columns:1fr 1.45fr .8fr;gap:14px;margin-top:14px;}
.material-card{background:#fff;border:1px solid var(--m-border);border-radius:14px;overflow:hidden;box-shadow:0 6px 18px rgba(15,23,42,.06);}
.section-title{text-align:left;font-weight:900;min-height:38px;line-height:38px;padding:0 12px;background:linear-gradient(135deg,var(--m-primary),var(--m-primary-2));color:#fff;text-transform:uppercase;letter-spacing:.25px;font-size:12px;}
.mini{border-collapse:collapse;width:100%;table-layout:fixed;font-size:11px;}.mini td,.mini th{border-bottom:1px solid var(--m-border);padding:8px 10px;height:30px;vertical-align:top;}.mini tr:last-child td{border-bottom:none;}.mini tr:nth-child(even){background:#f9fafb;}.note-green td{background:#ecfdf5;height:32px;}.expense-row td:first-child{color:#991b1b;font-weight:700;}.collection-row td:first-child,.transfer-row td:first-child{font-weight:700;color:#374151;}
@media print{.no-print,.main-sidebar,.main-header{display:none!important;}.content-wrapper{margin-left:0!important;}.close-day-page{background:#fff!important;padding:0!important;}.excel-wrap,.report-toolbar,.material-card{box-shadow:none!important;border-radius:0!important;}.excel-wrap{padding:0!important;}.bottom-grid{gap:0;}.excel-table th,.excel-table td{padding:4px;font-size:9px;height:22px;}}
</style>

<div class="content-wrapper close-day-page">
<section class="content">
<div class="report-shell">

<div class="report-toolbar no-print">
    <div class="report-title">
        <h2>Close Day Report</h2>
        <p>Materialized daily summary with stock, phone, bank and cash movements.</p>
    </div>
    <div class="filter-area">
    <form method="get" style="display:flex;gap:8px;align-items:end;flex-wrap:wrap;">
        <div>
            <label>From Date</label>
            <input type="date" name="from_date" value="<?= h($startDate); ?>" class="form-control">
        </div>
        <div>
            <label>To Date</label>
            <input type="date" name="to_date" value="<?= h($endDate); ?>" class="form-control">
        </div>
        <button class="btn btn-material-primary btn-sm"><i class="fa fa-filter"></i> Filter</button>
        <button type="button" onclick="window.print()" class="btn btn-material-print btn-sm"><i class="fa fa-print"></i> Print</button>
    </form>
</div>
</div>

<div class="excel-wrap">

<div class="report-meta">
    <span class="report-badge"><i class="fa fa-table"></i> Close Day Summary</span>
    <span class="report-period">Period: <?= h($rangeTitle); ?></span>
</div>

<table class="excel-table">
    <thead>
        <tr><th colspan="10" class="date-head">CLOSE DAY REPORT - <?= h($rangeTitle); ?></th></tr>
        <tr>
            <th style="width:55px;">S/N</th>
            <th style="width:160px;">DETAILS</th>
            <th>OPENING BALANCE</th>
            <th>SALES</th>
            <th>COLLECTION</th>
            <th>CASH FROM OTHERS</th>
            <th>PURCHASING</th>
            <th>CASH TO / EXCHANGE</th>
            <th>EXPENSES / SALES</th>
            <th>TOTAL</th>
        </tr>
    </thead>
    <tbody>
        <tr class="row-stock"><td class="sn-col">1</td><td class="details-col">HALOTEL LINE</td><td class="money"><?= nf($halotelOpening); ?></td><td class="money">0.00</td><td class="money value-positive"><?= nf($halotelStockIn); ?></td><td class="money">0.00</td><td class="money">0.00</td><td class="money">0.00</td><td class="money value-negative"><?= nf($soldQtyTotal); ?></td><td class="money value-total"><?= nf($halotelClosing); ?></td></tr>
        <tr class="row-stock"><td class="sn-col">2</td><td class="details-col">PERSONAL</td><td class="money"><?= nf($personalOpening); ?></td><td class="money">0.00</td><td class="money value-positive"><?= nf($personalStockIn); ?></td><td class="money">0.00</td><td class="money">0.00</td><td class="money">0.00</td><td class="money value-negative"><?= nf($soldQtyPersonal); ?></td><td class="money value-total"><?= nf($personalClosing); ?></td></tr>
        <tr class="row-stock"><td class="sn-col">3</td><td class="details-col">LESOTECH</td><td class="money"><?= nf($lesotechOpening); ?></td><td class="money">0.00</td><td class="money value-positive"><?= nf($lesotechStockIn); ?></td><td class="money">0.00</td><td class="money">0.00</td><td class="money">0.00</td><td class="money value-negative"><?= nf($soldQtyLesotech); ?></td><td class="money value-total"><?= nf($lesotechClosing); ?></td></tr>
        <tr class="row-phone"><td class="sn-col">4</td><td class="details-col">SIMU</td><td class="money"><?= nf($simuOpening); ?></td><td class="money value-positive"><?= nf($simuSales); ?></td><td class="money value-positive"><?= nf($simuCollection); ?></td><td class="money value-positive"><?= nf($simuCashIn); ?></td><td class="money">0.00</td><td class="money value-negative"><?= nf($simuCashOut); ?></td><td class="money value-negative"><?= nf($simuExpenses); ?></td><td class="money value-total"><?= nf($simuClosing); ?></td></tr>
        <tr class="row-phone"><td class="sn-col">5</td><td class="details-col">VIFAA</td><td class="money"><?= nf($vifaaOpening); ?></td><td class="money value-positive"><?= nf($vifaaSales); ?></td><td class="money value-positive"><?= nf($vifaaCollection); ?></td><td class="money value-positive"><?= nf($vifaaCashIn); ?></td><td class="money">0.00</td><td class="money value-negative"><?= nf($vifaaCashOut); ?></td><td class="money value-negative"><?= nf($vifaaExpenses); ?></td><td class="money value-total"><?= nf($vifaaClosing); ?></td></tr>
        <?php $sn = 6; foreach ($accountColumns as $label => $aid): ?>
            <tr class="row-bank">
                <td class="sn-col"><?= $sn++; ?></td><td class="details-col"><?= h($label); ?></td>
                <td class="money"><?= nf($opening[$label]); ?></td><td class="money value-positive"><?= nf($sales[$label]); ?></td><td class="money value-positive"><?= nf($collection[$label]); ?></td><td class="money value-positive"><?= nf($cashFromOthers[$label]); ?></td><td class="money value-negative"><?= nf($purchasing[$label]); ?></td><td class="money value-negative"><?= nf($cashToExchange[$label]); ?></td><td class="money value-negative"><?= nf($expenses[$label]); ?></td><td class="money value-total"><?= nf($totalRow[$label]); ?></td>
            </tr>
        <?php endforeach; ?>
    </tbody>
</table>

<div class="bottom-grid">
    <div class="material-card">
        <div class="section-title">EXPENSES</div>
        <table class="mini">
            <tbody>
                <?php foreach($expenseRows as $e): ?>
                    <tr class="expense-row">
                        <td><?= h($e['title']); ?></td>
                        <td class="money"><?= nf($e['amount']); ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if(empty($expenseRows)): ?>
                    <tr class="expense-row"><td>&nbsp;</td><td>&nbsp;</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <div class="material-card">
        <div class="section-title">COLLECTION</div>
        <table class="mini">
            <tbody>
                <?php foreach($collectionRows as $c): ?>
                    <tr class="collection-row">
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
                    <tr class="transfer-row">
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

    <div class="material-card">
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
</div>
</section>
</div>

<?php include "../includes/footer.php"; ?>