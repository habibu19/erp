<?php
require_once "../includes/auth.php";
requireRole(['accountant', 'admin', 'manager']);
require_once "../config/db.php";

$pageTitle = "Close Day Report";

function h($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function nf($v){ return number_format((float)$v, 2); }
function validDateValue($date): bool {
    return is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && strtotime($date) !== false;
}
function tableExists(PDO $pdo, string $table): bool {
    try { $s=$pdo->prepare("SHOW TABLES LIKE ?"); $s->execute([$table]); return (bool)$s->fetchColumn(); }
    catch(Throwable $e){ return false; }
}
function tableHasColumn(PDO $pdo, string $table, string $column): bool {
    try { $s=$pdo->prepare("SHOW COLUMNS FROM `$table` LIKE ?"); $s->execute([$column]); return (bool)$s->fetch(PDO::FETCH_ASSOC); }
    catch(Throwable $e){ return false; }
}
function sumQuery(PDO $pdo, string $sql, array $params=[]): float {
    try { $s=$pdo->prepare($sql); $s->execute($params); return (float)$s->fetchColumn(); }
    catch(Throwable $e){ return 0; }
}
function getAccountIdByKeywords(array $accounts, array $keys): int {
    foreach ($accounts as $a) {
        $name = strtoupper(($a['account_name'] ?? '') . ' ' . ($a['bank_name'] ?? ''));
        foreach ($keys as $k) {
            if (strpos($name, strtoupper($k)) !== false) return (int)$a['id'];
        }
    }
    return 0;
}
function getAccountById(array $accounts, int $id): ?array {
    foreach ($accounts as $a) if ((int)$a['id'] === $id) return $a;
    return null;
}
function zeroTotals(): array {
    return [
        'in'=>0,'out'=>0,'net'=>0,
        'sales'=>0,'collection'=>0,
        'cash_in'=>0,'cash_out'=>0,
        'expense'=>0,'other_in'=>0,'other_out'=>0
    ];
}
function normalizeText($v): string {
    return strtolower(trim((string)$v));
}
function isApprovedStatus($status): bool {
    $s = strtolower(trim((string)$status));
    return in_array($s, ['approved','paid','fully paid','complete','completed'], true);
}
function detectBusinessUnit($v): string {
    $u = strtoupper(trim((string)$v));
    if (strpos($u, 'PERSONAL') !== false) return 'PERSONAL';
    if (strpos($u, 'LESOTECH') !== false || strpos($u, 'LESOTEK') !== false) return 'LESOTECH';
    return 'LESOTECH';
}

/*
|--------------------------------------------------------------------------
| DATE RANGE
|--------------------------------------------------------------------------
*/
$today = date('Y-m-d');
$legacyDate = $_GET['date'] ?? $today;
$dateFrom = $_GET['date_from'] ?? $legacyDate;
$dateTo   = $_GET['date_to'] ?? $dateFrom;
$dateFrom = validDateValue($dateFrom) ? $dateFrom : $today;
$dateTo   = validDateValue($dateTo) ? $dateTo : $dateFrom;
if (strtotime($dateFrom) > strtotime($dateTo)) { [$dateFrom, $dateTo] = [$dateTo, $dateFrom]; }
$dateTitle = ($dateFrom === $dateTo) ? date('d/m/Y', strtotime($dateFrom)) : date('d/m/Y', strtotime($dateFrom)).' - '.date('d/m/Y', strtotime($dateTo));

/*
|--------------------------------------------------------------------------
| ACCOUNTS
|--------------------------------------------------------------------------
*/
$accounts = [];
if (tableExists($pdo, 'bank_accounts')) {
    $selectOpeningDate = tableHasColumn($pdo, 'bank_accounts', 'opening_balance_date') ? 'opening_balance_date' : "NULL AS opening_balance_date";
    $accounts = $pdo->query("SELECT id, account_name, bank_name, opening_balance, $selectOpeningDate, current_balance FROM bank_accounts WHERE status='active' OR status IS NULL ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
}

$accountColumns = [
    'CASH'        => getAccountIdByKeywords($accounts, ['CASH']),
    'CREDIT'      => getAccountIdByKeywords($accounts, ['CREDIT']),
    'EQUITY BANK' => getAccountIdByKeywords($accounts, ['EQUITY']),
    'NMB'         => getAccountIdByKeywords($accounts, ['NMB']),
    'UTT'         => getAccountIdByKeywords($accounts, ['UTT']),
    'CRDB'        => getAccountIdByKeywords($accounts, ['CRDB']),
    'ADVANCE'     => getAccountIdByKeywords($accounts, ['ADVANCE']),
];

// Simu na Vifaa zinasoma kutoka bank_accounts.
$simuAccountId  = getAccountIdByKeywords($accounts, ['LESOTECH MOBILE']);
$vifaaAccountId = getAccountIdByKeywords($accounts, ['LESOTECH VIFAA']);

/*
|--------------------------------------------------------------------------
| LEDGER HELPERS
|--------------------------------------------------------------------------
*/
function ledgerOpening(PDO $pdo, array $accounts, int $accountId, string $dateFrom): float {
    if (!$accountId || !tableExists($pdo, 'bank_ledger')) return 0;
    $a = getAccountById($accounts, $accountId);
    if (!$a) return 0;

    $base = (float)($a['opening_balance'] ?? 0);
    $openingDate = $a['opening_balance_date'] ?? null;

    $params = [$accountId, $dateFrom];
    $dateSql = " AND DATE(entry_date) < ? ";

    if (!empty($openingDate) && validDateValue($openingDate)) {
        $dateSql .= " AND DATE(entry_date) >= ? ";
        $params[] = $openingDate;
    }

    $net = sumQuery($pdo, "
        SELECT COALESCE(SUM(CASE WHEN direction='in' THEN amount ELSE -amount END),0)
        FROM bank_ledger
        WHERE account_id = ?
          $dateSql
    ", $params);

    return $base + $net;
}

function ledgerRangeTotals(PDO $pdo, int $accountId, string $dateFrom, string $dateTo): array {
    $out = zeroTotals();
    if (!$accountId || !tableExists($pdo, 'bank_ledger')) return $out;

    $s = $pdo->prepare("
        SELECT id, entry_type, direction, amount, source_table, source_id, reference_no, description
        FROM bank_ledger
        WHERE account_id=?
          AND DATE(entry_date) BETWEEN ? AND ?
        ORDER BY entry_date ASC, id ASC
    ");
    $s->execute([$accountId, $dateFrom, $dateTo]);
    $rows = $s->fetchAll(PDO::FETCH_ASSOC);

    $collectionSource = [];
    if (tableExists($pdo, 'daily_collections') && tableHasColumn($pdo, 'daily_collections', 'source_table')) {
        $ids = [];
        foreach ($rows as $r) {
            if (strtolower((string)($r['source_table'] ?? '')) === 'daily_collections' && !empty($r['source_id'])) {
                $ids[] = (int)$r['source_id'];
            }
        }
        $ids = array_values(array_unique($ids));
        if ($ids) {
            $in = implode(',', array_fill(0, count($ids), '?'));
            $q = $pdo->prepare("SELECT id, source_table FROM daily_collections WHERE id IN ($in)");
            $q->execute($ids);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $collectionSource[(int)$r['id']] = strtolower((string)$r['source_table']);
            }
        }
    }

    foreach ($rows as $r) {
        $amt = (float)$r['amount'];
        $direction = normalizeText($r['direction'] ?? '');
        $type = normalizeText($r['entry_type'] ?? '');
        $src = normalizeText($r['source_table'] ?? '');
        $desc = normalizeText($r['description'] ?? '');
        $ref = strtoupper((string)($r['reference_no'] ?? ''));
        $sid = (int)($r['source_id'] ?? 0);
        $dcSource = $collectionSource[$sid] ?? '';

        if ($direction === 'in') { $out['in'] += $amt; }
        elseif ($direction === 'out') { $out['out'] += $amt; }
        else { continue; }

        $isTransferIn = ($direction === 'in') && (
            $type === 'cash_transfer_in' || $type === 'transfer_in' ||
            strpos($type, 'transfer') !== false || strpos($desc, 'transfer') !== false || strpos($desc, 'cash from') !== false
        );
        $isTransferOut = ($direction === 'out') && (
            $type === 'cash_transfer_out' || $type === 'transfer_out' ||
            strpos($type, 'transfer') !== false || strpos($desc, 'transfer') !== false || strpos($desc, 'cash to') !== false || strpos($desc, 'exchange') !== false
        );
        $isExpense = ($direction === 'out') && (
            $type === 'expense' || strpos($type, 'expense') !== false || strpos($desc, 'expense') !== false
        );
        $isInvoice = ($direction === 'in') && (
            $src === 'invoices' || $src === 'invoice' || $src === 'invoice_payments' ||
            $dcSource === 'invoice' || $dcSource === 'invoices' || $dcSource === 'invoice_payments' ||
            strpos($desc, 'invoice') !== false || strpos($desc, 'invoice payment') !== false ||
            strpos($ref, 'INV') !== false
        );

        if ($isTransferIn) {
            $out['cash_in'] += $amt;
        } elseif ($isTransferOut) {
            $out['cash_out'] += $amt;
        } elseif ($isExpense) {
            $out['expense'] += $amt;
        } elseif ($direction === 'in' && $isInvoice) {
            $out['sales'] += $amt;
        } elseif ($direction === 'in') {
            $out['collection'] += $amt;
        } else {
            $out['other_out'] += $amt;
        }
    }

    $out['net'] = $out['in'] - $out['out'];
    return $out;
}

$opening = $sales = $collection = $cashFromOthers = $purchasing = $cashToExchange = $expenses = $bankBalance = $totalRow = [];
foreach ($accountColumns as $label => $aid) {
    $opening[$label] = $aid ? ledgerOpening($pdo, $accounts, $aid, $dateFrom) : 0;
    $t = $aid ? ledgerRangeTotals($pdo, $aid, $dateFrom, $dateTo) : zeroTotals();
    $sales[$label] = $t['sales'];
    $collection[$label] = $t['collection'] + $t['other_in'];
    $cashFromOthers[$label] = $t['cash_in'];
    $purchasing[$label] = 0;
    $cashToExchange[$label] = $t['cash_out'];
    $expenses[$label] = $t['expense'] + $t['other_out'];
    $bankBalance[$label] = $opening[$label] + $t['net'];
    $totalRow[$label] = $bankBalance[$label];
}

$simuOpening = $simuAccountId ? ledgerOpening($pdo, $accounts, $simuAccountId, $dateFrom) : 0;
$simuT = $simuAccountId ? ledgerRangeTotals($pdo, $simuAccountId, $dateFrom, $dateTo) : zeroTotals();
$simuSales = $simuT['sales'];
$simuCollection = $simuT['collection'] + $simuT['other_in'];
$simuCashIn = $simuT['cash_in'];
$simuCashOut = $simuT['cash_out'];
$simuExpenses = $simuT['expense'] + $simuT['other_out'];
$simuClosing = $simuOpening + $simuT['net'];

$vifaaOpening = $vifaaAccountId ? ledgerOpening($pdo, $accounts, $vifaaAccountId, $dateFrom) : 0;
$vifaaT = $vifaaAccountId ? ledgerRangeTotals($pdo, $vifaaAccountId, $dateFrom, $dateTo) : zeroTotals();
$vifaaSales = $vifaaT['sales'];
$vifaaCollection = $vifaaT['collection'] + $vifaaT['other_in'];
$vifaaCashIn = $vifaaT['cash_in'];
$vifaaCashOut = $vifaaT['cash_out'];
$vifaaExpenses = $vifaaT['expense'] + $vifaaT['other_out'];
$vifaaClosing = $vifaaOpening + $vifaaT['net'];

/*
|--------------------------------------------------------------------------
| STOCK / HALOTEL LINE
|--------------------------------------------------------------------------
| User requirement:
| - HALOTEL LINE opening must come from simcard_stock.total.
| - PERSONAL/LESOTECH opening must come from business_unit_stock.total.
| - Approved invoice items for the selected date range reduce the related stock.
| - If invoice/item business_unit is Personal, reduce Personal stock.
| - If invoice/item business_unit is Lesotech, reduce Lesotech stock.
| Formula: closing = current stock in DB - approved sold quantity in selected range.
*/
$simcardCurrent = 0;
if (tableExists($pdo, 'simcard_stock')) {
    if (tableHasColumn($pdo, 'simcard_stock', 'total')) {
        $simcardCurrent = (float)$pdo->query("SELECT COALESCE(SUM(total),0) FROM simcard_stock")->fetchColumn();
    } elseif (tableHasColumn($pdo, 'simcard_stock', 'quantity')) {
        $simcardCurrent = (float)$pdo->query("SELECT COALESCE(SUM(quantity),0) FROM simcard_stock")->fetchColumn();
    }
}

$personalCurrent = 0;
$lesotechCurrent = 0;
if (tableExists($pdo, 'business_unit_stock')) {
    $qtyCol = tableHasColumn($pdo, 'business_unit_stock', 'total') ? 'total' : (tableHasColumn($pdo, 'business_unit_stock', 'quantity') ? 'quantity' : '0');
    $q = $pdo->query("SELECT business_unit, $qtyCol AS total FROM business_unit_stock");
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $unit = detectBusinessUnit($r['business_unit'] ?? '');
        if ($unit === 'PERSONAL') $personalCurrent += (float)$r['total'];
        else $lesotechCurrent += (float)$r['total'];
    }
}

$soldQtyTotal = 0;
$soldQtyPersonal = 0;
$soldQtyLesotech = 0;

if (tableExists($pdo, 'invoices') && tableExists($pdo, 'invoice_items')) {
    $invoiceDateCol = tableHasColumn($pdo, 'invoices', 'invoice_date') ? 'invoice_date' : (tableHasColumn($pdo, 'invoices', 'invoicedate') ? 'invoicedate' : 'created_at');
    $invoiceStatusCol = tableHasColumn($pdo, 'invoices', 'invoice_status') ? 'invoice_status' : (tableHasColumn($pdo, 'invoices', 'status') ? 'status' : '');
    $itemQtyCol = tableHasColumn($pdo, 'invoice_items', 'qty') ? 'qty' : (tableHasColumn($pdo, 'invoice_items', 'quantity') ? 'quantity' : '1');

    $businessUnitSql = "''";
    if (tableHasColumn($pdo, 'invoice_items', 'business_unit') && tableHasColumn($pdo, 'invoices', 'business_unit')) {
        $businessUnitSql = "COALESCE(NULLIF(ii.business_unit,''), NULLIF(i.business_unit,''), '')";
    } elseif (tableHasColumn($pdo, 'invoice_items', 'business_unit')) {
        $businessUnitSql = "COALESCE(ii.business_unit, '')";
    } elseif (tableHasColumn($pdo, 'invoices', 'business_unit')) {
        $businessUnitSql = "COALESCE(i.business_unit, '')";
    }

    $whereStatus = "";
    if ($invoiceStatusCol) {
        $whereStatus = " AND LOWER(i.`$invoiceStatusCol`) IN ('approved','paid','fully paid','complete','completed') ";
    }

    $stmt = $pdo->prepare("
        SELECT $businessUnitSql AS business_unit, COALESCE(SUM(ii.`$itemQtyCol`),0) AS sold_qty
        FROM invoice_items ii
        INNER JOIN invoices i ON i.id = ii.invoice_id
        WHERE DATE(i.`$invoiceDateCol`) BETWEEN ? AND ?
          $whereStatus
        GROUP BY $businessUnitSql
    ");
    $stmt->execute([$dateFrom, $dateTo]);

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $unit = detectBusinessUnit($r['business_unit'] ?? '');
        $qty = (float)$r['sold_qty'];
        $soldQtyTotal += $qty;
        if ($unit === 'PERSONAL') $soldQtyPersonal += $qty;
        else $soldQtyLesotech += $qty;
    }
}

$halotelOpening = $simcardCurrent;
$personalOpening = $personalCurrent;
$lesotechOpening = $lesotechCurrent;

$halotelClosing = $halotelOpening - $soldQtyTotal;
$personalClosing = $personalOpening - $soldQtyPersonal;
$lesotechClosing = $lesotechOpening - $soldQtyLesotech;

/*
|--------------------------------------------------------------------------
| LOWER DETAILS
|--------------------------------------------------------------------------
*/
$expenseRows = [];
if (tableExists($pdo, 'expenses')) {
    $titleCol = tableHasColumn($pdo, 'expenses', 'title') ? 'title' : (tableHasColumn($pdo, 'expenses', 'description') ? 'description' : 'id');
    $dateCol = tableHasColumn($pdo, 'expenses', 'expense_date') ? 'expense_date' : (tableHasColumn($pdo, 'expenses', 'created_at') ? 'created_at' : 'id');
    $approvalSql = tableHasColumn($pdo, 'expenses', 'approval_status') ? " AND approval_status='approved' " : "";
    $s = $pdo->prepare("SELECT `$dateCol` AS expense_date, `$titleCol` AS title, amount FROM expenses WHERE DATE(`$dateCol`) BETWEEN ? AND ? $approvalSql ORDER BY `$dateCol` DESC, id DESC");
    $s->execute([$dateFrom, $dateTo]);
    $expenseRows = $s->fetchAll(PDO::FETCH_ASSOC);
}

$collectionRows = [];
if (tableExists($pdo, 'bank_ledger')) {
    $s = $pdo->prepare("
        SELECT entry_date AS collection_date,
               CONCAT(UPPER(COALESCE(entry_type,'')), ' - ', COALESCE(description, reference_no, '')) AS item_name,
               amount
        FROM bank_ledger
        WHERE direction='in'
          AND DATE(entry_date) BETWEEN ? AND ?
        ORDER BY entry_date DESC, id DESC
    ");
    $s->execute([$dateFrom, $dateTo]);
    $collectionRows = $s->fetchAll(PDO::FETCH_ASSOC);
}

$transferRows = [];
if (tableExists($pdo, 'cash_transfers')) {
    $fromCol = tableHasColumn($pdo, 'cash_transfers', 'from_account_id') ? 'from_account_id' : (tableHasColumn($pdo, 'cash_transfers', 'from_account') ? 'from_account' : 'id');
    $toCol = tableHasColumn($pdo, 'cash_transfers', 'to_account_id') ? 'to_account_id' : (tableHasColumn($pdo, 'cash_transfers', 'to_account') ? 'to_account' : 'id');
    $dateCol = tableHasColumn($pdo, 'cash_transfers', 'transfer_date') ? 'transfer_date' : (tableHasColumn($pdo, 'cash_transfers', 'created_at') ? 'created_at' : 'id');
    $refSelect = tableHasColumn($pdo, 'cash_transfers', 'reference_no') ? "COALESCE(ct.reference_no,'') AS reference_no" : "'' AS reference_no";
    $notesSelect = tableHasColumn($pdo, 'cash_transfers', 'notes') ? "COALESCE(ct.notes,'') AS notes" : "'' AS notes";
    $approvalSql = tableHasColumn($pdo, 'cash_transfers', 'approval_status') ? " AND ct.approval_status='approved' " : "";

    $s = $pdo->prepare("
        SELECT ct.`$dateCol` AS transfer_date,
               $refSelect,
               $notesSelect,
               ct.amount,
               COALESCE(fa.account_name, CONCAT('Account #', ct.`$fromCol`)) AS from_account_name,
               COALESCE(ta.account_name, CONCAT('Account #', ct.`$toCol`)) AS to_account_name
        FROM cash_transfers ct
        LEFT JOIN bank_accounts fa ON fa.id = ct.`$fromCol`
        LEFT JOIN bank_accounts ta ON ta.id = ct.`$toCol`
        WHERE DATE(ct.`$dateCol`) BETWEEN ? AND ?
          $approvalSql
        ORDER BY ct.`$dateCol` DESC, ct.id DESC
    ");
    $s->execute([$dateFrom, $dateTo]);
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
.excel-table th{font-weight:bold;text-align:center;background:#fff;}.date-head{font-weight:bold;text-align:center;background:#fff;}
.details{width:210px;font-weight:bold;}.money{text-align:right;}.center{text-align:center;}.blue{background:#00b0f0!important;}.orange{background:#ed7d31!important;}.green{background:#00b050!important;font-weight:bold;}.lightgreen{background:#e2f0d9!important;font-weight:bold;}.gray{background:#e7e6e6!important;font-weight:bold;}.yellow{background:#ffff00!important;}.note-green{background:#70ad47!important;}.bottom-grid{min-width:1260px;display:grid;grid-template-columns:385px 590px 285px;gap:0;margin-top:0;}.mini{border-collapse:collapse;width:100%;table-layout:fixed;font-size:10px;}.mini td,.mini th{border:1px solid #000;padding:3px 4px;height:20px;vertical-align:top;}.section-title{border:1px solid #000;border-bottom:none;text-align:center;font-weight:bold;height:20px;line-height:20px;background:#fff;}.filter-area{margin-bottom:8px;display:flex;gap:8px;align-items:end;flex-wrap:wrap;}.filter-area label{font-size:12px;margin-bottom:2px;}
@media print{.no-print,.main-sidebar,.main-header{display:none!important;}.content-wrapper{margin-left:0!important;}.excel-report{background:#fff!important;padding:0!important;}.excel-wrap{padding:0!important;}}
</style>

<div class="content-wrapper excel-report">
<section class="content">
<div class="filter-area no-print">
    <form method="get" style="display:flex;gap:8px;align-items:end;flex-wrap:wrap;">
        <div><label>From Date</label><input type="date" name="date_from" value="<?= h($dateFrom); ?>" class="form-control"></div>
        <div><label>To Date</label><input type="date" name="date_to" value="<?= h($dateTo); ?>" class="form-control"></div>
        <button class="btn btn-primary btn-sm"><i class="fa fa-filter"></i> Filter</button>
        <a href="<?= h(basename($_SERVER['PHP_SELF'])); ?>" class="btn btn-default btn-sm"><i class="fa fa-refresh"></i> Today</a>
        <button type="button" onclick="window.print()" class="btn btn-success btn-sm"><i class="fa fa-print"></i> Print</button>
        <button type="button" onclick="exportReportToExcel()" class="btn btn-warning btn-sm"><i class="fa fa-file-excel-o"></i> Export Excel</button>
    </form>
</div>

<div class="excel-wrap" id="closeDayExcelArea">
<table class="excel-table">
<thead>
<tr><th colspan="7" class="date-head"><?= h($dateTitle); ?></th><th colspan="7" class="date-head"><?= h($dateTitle); ?></th></tr>
<tr><th>S/N</th><th>DETAILS</th><th>HALOTEL LINE</th><th colspan="2">STOCK</th><th colspan="2">PHONE</th><th colspan="7">LESOTECH</th></tr>
<tr><th>S/N</th><th>DETAILS</th><th>HALOTEL LINE</th><th>PERSONAL</th><th>LESOTECH</th><th>SIMU</th><th>VIFAA</th><th>CASH</th><th>CREDIT</th><th>EQUITY BANK</th><th>NMB</th><th>UTT</th><th>CRDB</th><th>ADVANCE</th></tr>
</thead>
<tbody>
<tr><td class="center">1</td><td class="details">OPENING BALANCE</td><td class="money"><?= nf($halotelOpening); ?></td><td class="money"><?= nf($personalOpening); ?></td><td class="money"><?= nf($lesotechOpening); ?></td><td class="money"><?= nf($simuOpening); ?></td><td class="money"><?= nf($vifaaOpening); ?></td><td class="money"><?= nf($opening['CASH']); ?></td><td class="money"><?= nf($opening['CREDIT']); ?></td><td class="money"><?= nf($opening['EQUITY BANK']); ?></td><td class="money"><?= nf($opening['NMB']); ?></td><td class="money"><?= nf($opening['UTT']); ?></td><td class="money"><?= nf($opening['CRDB']); ?></td><td class="money"><?= nf($opening['ADVANCE']); ?></td></tr>
<tr><td class="center">2</td><td>SALES</td><td></td><td></td><td></td><td class="money"><?= nf($simuSales); ?></td><td class="money"><?= nf($vifaaSales); ?></td><td class="money"><?= nf($sales['CASH']); ?></td><td class="money"><?= nf($sales['CREDIT']); ?></td><td class="money"><?= nf($sales['EQUITY BANK']); ?></td><td class="money"><?= nf($sales['NMB']); ?></td><td class="money"><?= nf($sales['UTT']); ?></td><td class="money"><?= nf($sales['CRDB']); ?></td><td class="money"><?= nf($sales['ADVANCE']); ?></td></tr>
<tr><td class="center">3</td><td>COLLECTION</td><td></td><td></td><td></td><td class="money"><?= nf($simuCollection); ?></td><td class="money"><?= nf($vifaaCollection); ?></td><td class="money"><?= nf($collection['CASH']); ?></td><td class="money"><?= nf($collection['CREDIT']); ?></td><td class="money"><?= nf($collection['EQUITY BANK']); ?></td><td class="money"><?= nf($collection['NMB']); ?></td><td class="money"><?= nf($collection['UTT']); ?></td><td class="money"><?= nf($collection['CRDB']); ?></td><td class="money"><?= nf($collection['ADVANCE']); ?></td></tr>
<tr><td class="center">4</td><td>CASH FROM OTHERS</td><td></td><td></td><td></td><td class="money"><?= nf($simuCashIn); ?></td><td class="money"><?= nf($vifaaCashIn); ?></td><td class="orange money"><?= nf($cashFromOthers['CASH']); ?></td><td class="money"><?= nf($cashFromOthers['CREDIT']); ?></td><td class="money"><?= nf($cashFromOthers['EQUITY BANK']); ?></td><td class="money"><?= nf($cashFromOthers['NMB']); ?></td><td class="money"><?= nf($cashFromOthers['UTT']); ?></td><td class="money"><?= nf($cashFromOthers['CRDB']); ?></td><td class="money"><?= nf($cashFromOthers['ADVANCE']); ?></td></tr>
<tr><td class="center">5</td><td>PURCHASING</td><td></td><td></td><td></td><td></td><td></td><td class="money"><?= nf($purchasing['CASH']); ?></td><td class="money"><?= nf($purchasing['CREDIT']); ?></td><td class="money"><?= nf($purchasing['EQUITY BANK']); ?></td><td class="money"><?= nf($purchasing['NMB']); ?></td><td class="money"><?= nf($purchasing['UTT']); ?></td><td class="money"><?= nf($purchasing['CRDB']); ?></td><td class="money"><?= nf($purchasing['ADVANCE']); ?></td></tr>
<tr><td class="center">6</td><td>CASH TO / EXCHANGE</td><td></td><td></td><td></td><td class="money"><?= nf($simuCashOut); ?></td><td class="money"><?= nf($vifaaCashOut); ?></td><td class="blue money"><?= nf($cashToExchange['CASH']); ?></td><td class="money"><?= nf($cashToExchange['CREDIT']); ?></td><td class="money"><?= nf($cashToExchange['EQUITY BANK']); ?></td><td class="money"><?= nf($cashToExchange['NMB']); ?></td><td class="money"><?= nf($cashToExchange['UTT']); ?></td><td class="money"><?= nf($cashToExchange['CRDB']); ?></td><td class="money"><?= nf($cashToExchange['ADVANCE']); ?></td></tr>
<tr class="green"><td class="center">7</td><td>EXPENSES / SALES</td><td class="money"><?= nf($soldQtyTotal); ?></td><td class="money"><?= nf($soldQtyPersonal); ?></td><td class="money"><?= nf($soldQtyLesotech); ?></td><td class="money"><?= nf($simuExpenses); ?></td><td class="money"><?= nf($vifaaExpenses); ?></td><td class="money"><?= nf($expenses['CASH']); ?></td><td class="money"><?= nf($expenses['CREDIT']); ?></td><td class="money"><?= nf($expenses['EQUITY BANK']); ?></td><td class="money"><?= nf($expenses['NMB']); ?></td><td class="money"><?= nf($expenses['UTT']); ?></td><td class="money"><?= nf($expenses['CRDB']); ?></td><td class="money"><?= nf($expenses['ADVANCE']); ?></td></tr>
<tr class="lightgreen"><td class="center">8</td><td>PHONE/CASH</td><td class="money"><?= nf($halotelClosing); ?></td><td class="money"><?= nf($personalClosing); ?></td><td class="money"><?= nf($lesotechClosing); ?></td><td class="money"><?= nf($simuClosing); ?></td><td class="money"><?= nf($vifaaClosing); ?></td><td class="money"><?= nf($bankBalance['CASH']); ?></td><td class="money"><?= nf($bankBalance['CREDIT']); ?></td><td class="money"><?= nf($bankBalance['EQUITY BANK']); ?></td><td class="money"><?= nf($bankBalance['NMB']); ?></td><td class="money"><?= nf($bankBalance['UTT']); ?></td><td class="money"><?= nf($bankBalance['CRDB']); ?></td><td class="money"><?= nf($bankBalance['ADVANCE']); ?></td></tr>
<tr class="gray"><td class="center">9</td><td>TOTAL</td><td class="money"><?= nf($halotelClosing); ?></td><td class="money"><?= nf($personalClosing); ?></td><td class="money"><?= nf($lesotechClosing); ?></td><td class="money"><?= nf($simuClosing); ?></td><td class="money"><?= nf($vifaaClosing); ?></td><td class="money"><?= nf($totalRow['CASH']); ?></td><td class="money"><?= nf($totalRow['CREDIT']); ?></td><td class="money"><?= nf($totalRow['EQUITY BANK']); ?></td><td class="money"><?= nf($totalRow['NMB']); ?></td><td class="money"><?= nf($totalRow['UTT']); ?></td><td class="money"><?= nf($totalRow['CRDB']); ?></td><td class="money"><?= nf($totalRow['ADVANCE']); ?></td></tr>
</tbody>
</table>

<div class="bottom-grid">
<div><div class="section-title">EXPENSES</div><table class="mini"><tbody><?php foreach($expenseRows as $e): ?><tr class="green"><td><?= !empty($e['expense_date']) ? h(date('d/m/Y', strtotime($e['expense_date']))).' - ' : ''; ?><?= h($e['title']); ?></td><td class="money"><?= nf($e['amount']); ?></td></tr><?php endforeach; ?><?php if(empty($expenseRows)): ?><tr class="green"><td>&nbsp;</td><td>&nbsp;</td></tr><?php endif; ?></tbody></table></div>
<div><div class="section-title">COLLECTION</div><table class="mini"><tbody><?php foreach($collectionRows as $c): ?><tr><td><?= !empty($c['collection_date']) ? h(date('d/m/Y', strtotime($c['collection_date']))).' - ' : ''; ?><?= h($c['item_name']); ?></td><td class="money"><?= nf($c['amount']); ?></td></tr><?php endforeach; ?><?php if(empty($collectionRows)): ?><tr><td>&nbsp;</td><td>&nbsp;</td></tr><?php endif; ?></tbody></table><div class="section-title">CASH FROM / TO</div><table class="mini"><tbody><?php foreach($transferRows as $t): ?><tr><td><?= !empty($t['transfer_date']) ? h(date('d/m/Y', strtotime($t['transfer_date']))).' - ' : ''; ?><?= h($t['from_account_name']); ?> → <?= h($t['to_account_name']); ?><?= !empty($t['notes']) ? ' | '.h($t['notes']) : ''; ?></td><td class="money"><?= nf($t['amount']); ?></td></tr><?php endforeach; ?><?php if(empty($transferRows)): ?><tr><td>&nbsp;</td><td>&nbsp;</td></tr><?php endif; ?></tbody></table></div>
<div><div class="section-title">NOTES</div><table class="mini"><tbody><?php for($i=0;$i<14;$i++): ?><tr class="note-green"><td>&nbsp;</td></tr><?php endfor; ?></tbody></table></div>
</div>
</div>
</section>
</div>

<script>
function exportReportToExcel(){var area=document.getElementById('closeDayExcelArea');if(!area)return;var html=`<html><head><meta charset="UTF-8"><style>table{border-collapse:collapse;}th,td{border:1px solid #000;padding:4px;font-size:11px;}.money{text-align:right;}.center{text-align:center;}.green{background:#00b050;font-weight:bold;}.lightgreen{background:#e2f0d9;font-weight:bold;}.gray{background:#e7e6e6;font-weight:bold;}.blue{background:#00b0f0;}.orange{background:#ed7d31;}.note-green{background:#70ad47;}</style></head><body>${area.innerHTML}</body></html>`;var blob=new Blob(['\ufeff'+html],{type:'application/vnd.ms-excel;charset=utf-8;'});var link=document.createElement('a');link.href=URL.createObjectURL(blob);link.download=<?= json_encode("close_day_report_{$dateFrom}_to_{$dateTo}.xls"); ?>;document.body.appendChild(link);link.click();document.body.removeChild(link);}
</script>
<?php include "../includes/footer.php"; ?>
