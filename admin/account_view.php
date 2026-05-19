<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";

function table_exists(PDO $pdo, string $table): bool {
    try {
        $stmt = $pdo->prepare("SHOW TABLES LIKE ?");
        $stmt->execute([$table]);
        return (bool)$stmt->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

function column_exists(PDO $pdo, string $table, string $column): bool {
    try {
        $stmt = $pdo->prepare("SHOW COLUMNS FROM `$table` LIKE ?");
        $stmt->execute([$column]);
        return (bool)$stmt->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

function q_all_safe(PDO $pdo, string $sql, array $params = []): array {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($id <= 0) {
    flash('error', 'Invalid account selected.');
    header('Location: accounts.php');
    exit;
}

$stmt = $pdo->prepare("SELECT * FROM bank_accounts WHERE id = ? LIMIT 1");
$stmt->execute([$id]);
$account = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$account) {
    flash('error', 'Account record not found.');
    header('Location: accounts.php');
    exit;
}

$from = trim($_GET['from'] ?? '');
$to = trim($_GET['to'] ?? '');
$export = isset($_GET['export']) ? trim($_GET['export']) : '';

$ledger = [];

if (table_exists($pdo, 'daily_collections')) {
    $where = ["account_id = ?"]; $params = [$id];
    if ($from !== '') { $where[] = "collection_date >= ?"; $params[] = $from; }
    if ($to !== '') { $where[] = "collection_date <= ?"; $params[] = $to; }
    $sql = "SELECT collection_date AS tx_date, 'Daily Collection' AS source, CONCAT('Collection #', id) AS reference_no, business_unit, notes, amount AS credit, 0 AS debit FROM daily_collections WHERE " . implode(' AND ', $where);
    $ledger = array_merge($ledger, q_all_safe($pdo, $sql, $params));
}

if (table_exists($pdo, 'cash_transfers')) {
    if (column_exists($pdo, 'cash_transfers', 'from_account_id')) {
        $where = ["(from_account_id = ? OR from_account = ?)"]; $params = [$id, $id];
        if ($from !== '') { $where[] = "transfer_date >= ?"; $params[] = $from; }
        if ($to !== '') { $where[] = "transfer_date <= ?"; $params[] = $to; }
        $sql = "SELECT transfer_date AS tx_date, 'Cash Transfer Out' AS source, COALESCE(reference_no, CONCAT('CTR-', id)) AS reference_no, business_unit, notes, 0 AS credit, amount AS debit FROM cash_transfers WHERE " . implode(' AND ', $where);
        $ledger = array_merge($ledger, q_all_safe($pdo, $sql, $params));

        $where = ["(to_account_id = ? OR to_account = ?)"]; $params = [$id, $id];
        if ($from !== '') { $where[] = "transfer_date >= ?"; $params[] = $from; }
        if ($to !== '') { $where[] = "transfer_date <= ?"; $params[] = $to; }
        $sql = "SELECT transfer_date AS tx_date, 'Cash Transfer In' AS source, COALESCE(reference_no, CONCAT('CTR-', id)) AS reference_no, business_unit, notes, amount AS credit, 0 AS debit FROM cash_transfers WHERE " . implode(' AND ', $where);
        $ledger = array_merge($ledger, q_all_safe($pdo, $sql, $params));
    }
}

if (table_exists($pdo, 'expenses') && column_exists($pdo, 'expenses', 'account_id')) {
    $dateCol = column_exists($pdo, 'expenses', 'expense_date') ? 'expense_date' : (column_exists($pdo, 'expenses', 'created_at') ? 'created_at' : null);
    if ($dateCol) {
        $where = ["account_id = ?"]; $params = [$id];
        if ($from !== '') { $where[] = "$dateCol >= ?"; $params[] = $from; }
        if ($to !== '') { $where[] = "$dateCol <= ?"; $params[] = $to; }
        $refExpr = column_exists($pdo, 'expenses', 'reference_no') ? 'COALESCE(reference_no, CONCAT("EXP-", id))' : 'CONCAT("EXP-", id)';
        $buExpr = column_exists($pdo, 'expenses', 'business_unit') ? 'business_unit' : '"-"';
        $notesExpr = column_exists($pdo, 'expenses', 'notes') ? 'notes' : '""';
        $amtExpr = column_exists($pdo, 'expenses', 'amount') ? 'amount' : (column_exists($pdo, 'expenses', 'total_amount') ? 'total_amount' : '0');
        $sql = "SELECT DATE($dateCol) AS tx_date, 'Expense' AS source, $refExpr AS reference_no, $buExpr AS business_unit, $notesExpr AS notes, 0 AS credit, $amtExpr AS debit FROM expenses WHERE " . implode(' AND ', $where);
        $ledger = array_merge($ledger, q_all_safe($pdo, $sql, $params));
    }
}

usort($ledger, static function ($a, $b) {
    return strcmp((string)$a['tx_date'], (string)$b['tx_date']);
});

$totalCredit = 0;
$totalDebit = 0;
foreach ($ledger as $item) {
    $totalCredit += (float)($item['credit'] ?? 0);
    $totalDebit += (float)($item['debit'] ?? 0);
}

if ($export === 'excel') {
    header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
    header('Content-Disposition: attachment; filename=account_statement_' . $id . '_' . date('Ymd_His') . '.xls');
    echo "<table border='1'>";
    echo "<tr><th colspan='7'>Account Statement - " . htmlspecialchars($account['account_name']) . "</th></tr>";
    echo "<tr><th>Date</th><th>Source</th><th>Reference</th><th>Business Unit</th><th>Notes</th><th>Credit</th><th>Debit</th></tr>";
    foreach ($ledger as $item) {
        echo '<tr>';
        echo '<td>' . htmlspecialchars((string)$item['tx_date']) . '</td>';
        echo '<td>' . htmlspecialchars((string)$item['source']) . '</td>';
        echo '<td>' . htmlspecialchars((string)$item['reference_no']) . '</td>';
        echo '<td>' . htmlspecialchars((string)($item['business_unit'] ?? '-')) . '</td>';
        echo '<td>' . htmlspecialchars((string)($item['notes'] ?? '')) . '</td>';
        echo '<td>' . number_format((float)($item['credit'] ?? 0), 2) . '</td>';
        echo '<td>' . number_format((float)($item['debit'] ?? 0), 2) . '</td>';
        echo '</tr>';
    }
    echo '<tr><th colspan="5">Totals</th><th>' . number_format($totalCredit, 2) . '</th><th>' . number_format($totalDebit, 2) . '</th></tr>';
    echo '</table>';
    exit;
}

$pageTitle = 'Account Statement';
include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper">
  <section class="content-header">
    <h1>Account Statement</h1>
    <p><strong>Account:</strong> <?php echo htmlspecialchars($account['account_name']); ?> | <strong>Bank:</strong> <?php echo htmlspecialchars($account['bank_name']); ?></p>
  </section>
  <section class="content">
    <div class="row">
      <div class="col-md-4"><div class="small-box bg-aqua"><div class="inner"><h3><?php echo number_format((float)($account['opening_balance'] ?? 0), 2); ?></h3><p>Opening Balance</p></div><div class="icon"><i class="fa fa-money"></i></div></div></div>
      <div class="col-md-4"><div class="small-box bg-green"><div class="inner"><h3><?php echo number_format($totalCredit, 2); ?></h3><p>Total Credit</p></div><div class="icon"><i class="fa fa-arrow-down"></i></div></div></div>
      <div class="col-md-4"><div class="small-box bg-red"><div class="inner"><h3><?php echo number_format($totalDebit, 2); ?></h3><p>Total Debit</p></div><div class="icon"><i class="fa fa-arrow-up"></i></div></div></div>
    </div>

    <div class="box box-primary">
      <div class="box-header with-border"><h3 class="box-title">Filter Statement</h3></div>
      <div class="box-body">
        <form method="get" class="row">
          <input type="hidden" name="id" value="<?php echo (int)$id; ?>">
          <div class="col-md-3"><div class="form-group"><label>From Date</label><input type="date" name="from" class="form-control" value="<?php echo htmlspecialchars($from); ?>"></div></div>
          <div class="col-md-3"><div class="form-group"><label>To Date</label><input type="date" name="to" class="form-control" value="<?php echo htmlspecialchars($to); ?>"></div></div>
          <div class="col-md-6">
            <label>&nbsp;</label>
            <div>
              <button type="submit" class="btn btn-primary"><i class="fa fa-filter"></i> Filter</button>
              <a href="account_view.php?id=<?php echo (int)$id; ?>" class="btn btn-default">Reset</a>
              <a href="account_view.php?id=<?php echo (int)$id; ?>&from=<?php echo urlencode($from); ?>&to=<?php echo urlencode($to); ?>&export=excel" class="btn btn-success"><i class="fa fa-file-excel-o"></i> Export Excel</a>
              <a href="accounts.php" class="btn btn-info">Back</a>
            </div>
          </div>
        </form>
      </div>
    </div>

    <div class="box">
      <div class="box-header with-border"><h3 class="box-title">Credit / Debit List</h3></div>
      <div class="box-body table-responsive">
        <table class="table table-bordered table-striped" id="statementTable">
          <thead>
            <tr>
              <th>#</th>
              <th>Date</th>
              <th>Source</th>
              <th>Reference</th>
              <th>Business Unit</th>
              <th>Notes</th>
              <th>Credit</th>
              <th>Debit</th>
            </tr>
          </thead>
          <tbody>
            <?php if ($ledger): foreach ($ledger as $index => $item): ?>
              <tr>
                <td><?php echo $index + 1; ?></td>
                <td><?php echo htmlspecialchars((string)$item['tx_date']); ?></td>
                <td><?php echo htmlspecialchars((string)$item['source']); ?></td>
                <td><?php echo htmlspecialchars((string)$item['reference_no']); ?></td>
                <td><?php echo htmlspecialchars((string)($item['business_unit'] ?? '-')); ?></td>
                <td><?php echo htmlspecialchars((string)($item['notes'] ?? '')); ?></td>
                <td><?php echo number_format((float)($item['credit'] ?? 0), 2); ?></td>
                <td><?php echo number_format((float)($item['debit'] ?? 0), 2); ?></td>
              </tr>
            <?php endforeach; else: ?>
              <tr><td colspan="8" class="text-center">No statement records found for this account.</td></tr>
            <?php endif; ?>
          </tbody>
          <tfoot>
            <tr>
              <th colspan="6" class="text-right">Totals</th>
              <th><?php echo number_format($totalCredit, 2); ?></th>
              <th><?php echo number_format($totalDebit, 2); ?></th>
            </tr>
          </tfoot>
        </table>
      </div>
    </div>
  </section>
</div>
<?php include "../includes/footer.php"; ?>
