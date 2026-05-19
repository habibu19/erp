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

    // Prefer last saved balance (new_total) before date, because it avoids double counting duplicate activity rows.
    if (tableHasColumn($pdo, 'stock_activity', 'new_total')) {
        $s = $pdo->prepare("\n            SELECT new_total\n            FROM stock_activity\n            WHERE {$stockTypeSql}\n              AND DATE(activity_date) < ?\n            ORDER BY DATE(activity_date) DESC, id DESC\n            LIMIT 1\n        ");
        $s->execute([$date]);
        $v = $s->fetchColumn();
        if ($v !== false && $v !== null && $v !== '') return (float)$v;
    }

    return sumQuery($pdo, "\n        SELECT COALESCE(SUM(quantity_added),0)\n        FROM stock_activity\n        WHERE {$stockTypeSql}\n          AND DATE(activity_date) < ?\n    ", [$date]);
}

function stockBalanceUntil(PDO $pdo, string $date, string $stockTypeSql): float {
    if (!stockActivityExists($pdo)) return 0;

    // Prefer last saved balance (new_total) up to date, because it avoids double counting duplicate activity rows.
    if (tableHasColumn($pdo, 'stock_activity', 'new_total')) {
        $s = $pdo->prepare("\n            SELECT new_total\n            FROM stock_activity\n            WHERE {$stockTypeSql}\n              AND DATE(activity_date) <= ?\n            ORDER BY DATE(activity_date) DESC, id DESC\n            LIMIT 1\n        ");
        $s->execute([$date]);
        $v = $s->fetchColumn();
        if ($v !== false && $v !== null && $v !== '') return (float)$v;
    }

    return sumQuery($pdo, "\n        SELECT COALESCE(SUM(quantity_added),0)\n        FROM stock_activity\n        WHERE {$stockTypeSql}\n          AND DATE(activity_date) <= ?\n    ", [$date]);
}

function approvedInvoiceItemsQty(PDO $pdo, string $startDate, string $endDate, ?string $businessUnit = null): float {
    if (!tableExists($pdo, 'invoices') || !tableExists($pdo, 'invoice_items')) return 0;

    $invoiceDateCol = tableHasColumn($pdo, 'invoices', 'invoice_date') ? 'invoice_date' : 'created_at';
    $invoiceStatusCol = tableHasColumn($pdo, 'invoices', 'invoice_status') ? 'invoice_status' : (tableHasColumn($pdo, 'invoices', 'status') ? 'status' : '');
    $statusSql = $invoiceStatusCol ? " AND i.`$invoiceStatusCol` IN ('approved','paid','Paid','APPROVED')" : "";
    $qtyExpr = tableHasColumn($pdo, 'invoice_items', 'qty') ? 'COALESCE(ii.qty,0)' : (tableHasColumn($pdo, 'invoice_items', 'quantity') ? 'COALESCE(ii.quantity,0)' : '1');

    $businessUnitSql = "COALESCE(i.business_unit, '')";
    if (tableHasColumn($pdo, 'invoice_items', 'business_unit') && tableHasColumn($pdo, 'invoices', 'business_unit')) {
        $businessUnitSql = "COALESCE(NULLIF(ii.business_unit,''), i.business_unit, '')";
    } elseif (tableHasColumn($pdo, 'invoice_items', 'business_unit')) {
        $businessUnitSql = "COALESCE(ii.business_unit, '')";
    } elseif (tableHasColumn($pdo, 'invoices', 'business_unit')) {
        $businessUnitSql = "COALESCE(i.business_unit, '')";
    }

    $unitFilter = '';
    $params = [$startDate, $endDate];
    if ($businessUnit === 'PERSONAL') {
        $unitFilter = " AND UPPER($businessUnitSql) LIKE '%PERSONAL%'";
    } elseif ($businessUnit === 'LESOTECH') {
        $unitFilter = " AND (UPPER($businessUnitSql) LIKE '%LESOTECH%' OR UPPER($businessUnitSql) LIKE '%LESOTEK%' OR UPPER($businessUnitSql) NOT LIKE '%PERSONAL%')";
    }

    return sumQuery($pdo, "\n        SELECT COALESCE(SUM($qtyExpr),0)\n        FROM invoice_items ii\n        INNER JOIN invoices i ON i.id = ii.invoice_id\n        WHERE DATE(i.`$invoiceDateCol`) BETWEEN ? AND ?\n          $statusSql\n          $unitFilter\n    ", $params);
}

$halotelOpening = 0;
$halotelClosing = 0;
$soldQtyTotal = 0;
$halotelStockIn = 0;

if (stockActivityExists($pdo)) {
    $simcardWhere = stockTypeWhere();

    $halotelOpening = stockBalanceBefore($pdo, $startDate, $simcardWhere);

    $halotelStockIn = sumQuery($pdo, "\n        SELECT COALESCE(SUM(quantity_added),0)\n        FROM stock_activity\n        WHERE {$simcardWhere}\n          AND quantity_added > 0\n          AND DATE(activity_date) BETWEEN ? AND ?\n    ", [$startDate, $endDate]);

    $activityOut = abs(sumQuery($pdo, "\n        SELECT COALESCE(SUM(quantity_added),0)\n        FROM stock_activity\n        WHERE {$simcardWhere}\n          AND quantity_added < 0\n          AND DATE(activity_date) BETWEEN ? AND ?\n    ", [$startDate, $endDate]));

    if ($activityOut > 0) {
        $soldQtyTotal = $activityOut;
        $halotelClosing = stockBalanceUntil($pdo, $endDate, $simcardWhere);
    } else {
        // Fallback: if OUT activities were not posted, use approved invoice items.
        $soldQtyTotal = approvedInvoiceItemsQty($pdo, $startDate, $endDate, null);
        $halotelClosing = $halotelOpening + $halotelStockIn - $soldQtyTotal;
    }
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
| Personal/Lesotech sasa nazo zinatumia stock_activity kama HALOTEL LINE.
| Rule:
| - Opening = balance iliyobaki kabla ya startDate.
| - Collection = stock positive iliyoongezwa ndani ya date range.
| - Sales/Used = stock negative iliyotoka ndani ya date range.
| - Kama OUT haijapost kwenye stock_activity, fallback ni approved invoice_items.
| - Closing inaweza kuwa negative kama invoice items zimezidi stock.
*/
function businessUnitStockWhere(string $unit): string {
    $unit = strtoupper($unit);

    if ($unit === 'PERSONAL') {
        return "LOWER(TRIM(stock_type)) NOT IN ('simcard','sim_card','halotel','halotel line','line')
                AND UPPER(COALESCE(business_unit,'')) LIKE '%PERSONAL%'";
    }

    return "LOWER(TRIM(stock_type)) NOT IN ('simcard','sim_card','halotel','halotel line','line')
            AND (UPPER(COALESCE(business_unit,'')) LIKE '%LESOTECH%'
                 OR UPPER(COALESCE(business_unit,'')) LIKE '%LESOTEK%')";
}

$personalOpening = 0;
$personalClosing = 0;
$personalStockIn = 0;
$soldQtyPersonal = 0;

$lesotechOpening = 0;
$lesotechClosing = 0;
$lesotechStockIn = 0;
$soldQtyLesotech = 0;

if (stockActivityExists($pdo) && tableHasColumn($pdo, 'stock_activity', 'business_unit')) {
    $personalWhere = businessUnitStockWhere('PERSONAL');
    $lesotechWhere = businessUnitStockWhere('LESOTECH');

    $personalOpening = stockBalanceBefore($pdo, $startDate, $personalWhere);
    $lesotechOpening = stockBalanceBefore($pdo, $startDate, $lesotechWhere);

    $personalStockIn = sumQuery($pdo, "
        SELECT COALESCE(SUM(quantity_added),0)
        FROM stock_activity
        WHERE {$personalWhere}
          AND quantity_added > 0
          AND DATE(activity_date) BETWEEN ? AND ?
    ", [$startDate, $endDate]);

    $lesotechStockIn = sumQuery($pdo, "
        SELECT COALESCE(SUM(quantity_added),0)
        FROM stock_activity
        WHERE {$lesotechWhere}
          AND quantity_added > 0
          AND DATE(activity_date) BETWEEN ? AND ?
    ", [$startDate, $endDate]);

    $personalActivityOut = abs(sumQuery($pdo, "
        SELECT COALESCE(SUM(quantity_added),0)
        FROM stock_activity
        WHERE {$personalWhere}
          AND quantity_added < 0
          AND DATE(activity_date) BETWEEN ? AND ?
    ", [$startDate, $endDate]));

    $lesotechActivityOut = abs(sumQuery($pdo, "
        SELECT COALESCE(SUM(quantity_added),0)
        FROM stock_activity
        WHERE {$lesotechWhere}
          AND quantity_added < 0
          AND DATE(activity_date) BETWEEN ? AND ?
    ", [$startDate, $endDate]));

    if ($personalActivityOut > 0) {
        $soldQtyPersonal = $personalActivityOut;
        $personalClosing = stockBalanceUntil($pdo, $endDate, $personalWhere);
    } else {
        $soldQtyPersonal = approvedInvoiceItemsQty($pdo, $startDate, $endDate, 'PERSONAL');
        $personalClosing = $personalOpening + $personalStockIn - $soldQtyPersonal;
    }

    if ($lesotechActivityOut > 0) {
        $soldQtyLesotech = $lesotechActivityOut;
        $lesotechClosing = stockBalanceUntil($pdo, $endDate, $lesotechWhere);
    } else {
        $soldQtyLesotech = approvedInvoiceItemsQty($pdo, $startDate, $endDate, 'LESOTECH');
        $lesotechClosing = $lesotechOpening + $lesotechStockIn - $soldQtyLesotech;
    }
} else {
    // Fallback when stock_activity has no business_unit records.
    $personalCurrent = 0;
    $lesotechCurrent = 0;

    if (tableExists($pdo, 'business_unit_stock')) {
        $s = $pdo->query("SELECT business_unit, total FROM business_unit_stock");
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $unit = strtoupper(trim($r['business_unit'] ?? ''));
            $total = (float)($r['total'] ?? 0);

            if (strpos($unit, 'PERSONAL') !== false) {
                $personalCurrent += $total;
            }

            if (strpos($unit, 'LESOTECH') !== false || strpos($unit, 'LESOTEK') !== false) {
                $lesotechCurrent += $total;
            }
        }
    }

    $soldQtyPersonal = approvedInvoiceItemsQty($pdo, $startDate, $endDate, 'PERSONAL');
    $soldQtyLesotech = approvedInvoiceItemsQty($pdo, $startDate, $endDate, 'LESOTECH');

    $personalClosing = $personalCurrent;
    $lesotechClosing = $lesotechCurrent;
    $personalOpening = $personalClosing + $soldQtyPersonal;
    $lesotechOpening = $lesotechClosing + $soldQtyLesotech;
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
            <td></td><td></td><td></td>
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