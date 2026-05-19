<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant', 'manager']);
require_once "../config/db.php";

$pageTitle = "Bank Ledger Report";

$success = $_SESSION['success'] ?? '';
$error   = $_SESSION['error'] ?? '';
unset($_SESSION['success'], $_SESSION['error']);

$account_id    = isset($_GET['account_id']) ? (int)$_GET['account_id'] : 0;
$date_from     = trim($_GET['date_from'] ?? '');
$date_to       = trim($_GET['date_to'] ?? '');
$business_unit = trim($_GET['business_unit'] ?? '');

$summaryRows = [];
$detailRows  = [];
$accountInfo = null;

function ledger_bu_case_sql()
{
    return "
        CASE
            WHEN bl.source_table = 'expenses'          THEN e.business_unit
            WHEN bl.source_table = 'daily_collections' THEN dc.business_unit
            WHEN bl.source_table = 'cash_transfers'    THEN ct.business_unit
            WHEN bl.source_table = 'assets'            THEN a.business_unit
            WHEN bl.source_table = 'loans'             THEN l.business_unit
            ELSE NULL
        END
    ";
}

/* ====================== Fetch Active Bank Accounts ====================== */
try {
    $stmt = $pdo->query("
        SELECT id, account_name, bank_name, account_number, opening_balance
        FROM bank_accounts
        WHERE status = 'active'
        ORDER BY account_name ASC
    ");
    $accounts = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $error = "Error fetching accounts: " . $e->getMessage();
}

/* ====================== SUMMARY TABLE (No account selected) ====================== */
if ($account_id <= 0) {
    try {
        $buExpr = ledger_bu_case_sql();

        $sql = "
            SELECT
                ba.id AS account_id,
                ba.account_name,
                ba.bank_name,
                ba.account_number,
                ba.opening_balance,
                COALESCE(SUM(CASE WHEN bl.direction = 'in' THEN bl.amount ELSE 0 END), 0) AS total_in,
                COALESCE(SUM(CASE WHEN bl.direction = 'out' THEN bl.amount ELSE 0 END), 0) AS total_out,
                (
                    COALESCE(ba.opening_balance, 0)
                    + COALESCE(SUM(CASE WHEN bl.direction = 'in' THEN bl.amount ELSE 0 END), 0)
                    - COALESCE(SUM(CASE WHEN bl.direction = 'out' THEN bl.amount ELSE 0 END), 0)
                ) AS balance
            FROM bank_accounts ba
            LEFT JOIN bank_ledger bl ON bl.account_id = ba.id
            LEFT JOIN expenses e          ON bl.source_table = 'expenses' AND e.id = bl.source_id
            LEFT JOIN daily_collections dc ON bl.source_table = 'daily_collections' AND dc.id = bl.source_id
            LEFT JOIN cash_transfers ct   ON bl.source_table = 'cash_transfers' AND ct.id = bl.source_id
            LEFT JOIN assets a            ON bl.source_table = 'assets' AND a.id = bl.source_id
            LEFT JOIN loans l             ON bl.source_table = 'loans' AND l.id = bl.source_id
            WHERE ba.status = 'active'
        ";

        $params = [];

        if ($date_from !== '') {
            $sql .= " AND (bl.entry_date IS NULL OR DATE(bl.entry_date) >= ?) ";
            $params[] = $date_from;
        }
        if ($date_to !== '') {
            $sql .= " AND (bl.entry_date IS NULL OR DATE(bl.entry_date) <= ?) ";
            $params[] = $date_to;
        }
        if ($business_unit !== '') {
            $sql .= " AND (bl.id IS NULL OR {$buExpr} = ?) ";
            $params[] = $business_unit;
        }

        $sql .= " GROUP BY ba.id, ba.account_name, ba.bank_name, ba.account_number, ba.opening_balance 
                  ORDER BY ba.account_name ASC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $summaryRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        $error = "Summary error: " . $e->getMessage();
    }
}

/* ====================== DETAIL LEDGER (When account is selected) ====================== */
if ($account_id > 0) {
    try {
        $buExpr = ledger_bu_case_sql();

        // Get account info
        $stmt = $pdo->prepare("SELECT id, account_name, bank_name, account_number, opening_balance 
                               FROM bank_accounts WHERE id = ? LIMIT 1");
        $stmt->execute([$account_id]);
        $accountInfo = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$accountInfo) {
            throw new Exception("Selected bank account not found.");
        }

        // ====================== Calculate Carried Forward ======================
        $carriedForward = (float)$accountInfo['opening_balance'];

        if ($date_from !== '') {
            $sqlOpening = "
                SELECT
                    COALESCE(SUM(CASE WHEN bl.direction = 'in'  THEN bl.amount ELSE 0 END), 0) AS total_in,
                    COALESCE(SUM(CASE WHEN bl.direction = 'out' THEN bl.amount ELSE 0 END), 0) AS total_out
                FROM bank_ledger bl
                LEFT JOIN expenses e          ON bl.source_table = 'expenses' AND e.id = bl.source_id
                LEFT JOIN daily_collections dc ON bl.source_table = 'daily_collections' AND dc.id = bl.source_id
                LEFT JOIN cash_transfers ct   ON bl.source_table = 'cash_transfers' AND ct.id = bl.source_id
                LEFT JOIN assets a            ON bl.source_table = 'assets' AND a.id = bl.source_id
                LEFT JOIN loans l             ON bl.source_table = 'loans' AND l.id = bl.source_id
                WHERE bl.account_id = ?
                  AND DATE(bl.entry_date) < ?
            ";

            $paramsOpening = [$account_id, $date_from];

            if ($business_unit !== '') {
                $sqlOpening .= " AND {$buExpr} = ? ";
                $paramsOpening[] = $business_unit;
            }

            $stmt = $pdo->prepare($sqlOpening);
            $stmt->execute($paramsOpening);
            $opening = $stmt->fetch(PDO::FETCH_ASSOC);

            $carriedForward += (float)$opening['total_in'] - (float)$opening['total_out'];
        }

        // ====================== Fetch transactions in selected period ======================
        $sql = "
            SELECT bl.*, u.full_name AS created_by_name, {$buExpr} AS business_unit
            FROM bank_ledger bl
            LEFT JOIN users u ON u.id = bl.created_by
            LEFT JOIN expenses e          ON bl.source_table = 'expenses' AND e.id = bl.source_id
            LEFT JOIN daily_collections dc ON bl.source_table = 'daily_collections' AND dc.id = bl.source_id
            LEFT JOIN cash_transfers ct   ON bl.source_table = 'cash_transfers' AND ct.id = bl.source_id
            LEFT JOIN assets a            ON bl.source_table = 'assets' AND a.id = bl.source_id
            LEFT JOIN loans l             ON bl.source_table = 'loans' AND l.id = bl.source_id
            WHERE bl.account_id = ?
        ";

        $params = [$account_id];

        if ($date_from !== '') {
            $sql .= " AND DATE(bl.entry_date) >= ? ";
            $params[] = $date_from;
        }
        if ($date_to !== '') {
            $sql .= " AND DATE(bl.entry_date) <= ? ";
            $params[] = $date_to;
        }
        if ($business_unit !== '') {
            $sql .= " AND {$buExpr} = ? ";
            $params[] = $business_unit;
        }

        $sql .= " ORDER BY bl.entry_date ASC, bl.id ASC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rawRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // ====================== Build rows with Running Balance ======================
        $running = round($carriedForward, 2);

        $detailRows = [];

        // Opening Balance Row
        $detailRows[] = [
            'id'              => '',
            'entry_date'      => $date_from ?: '-',
            'business_unit'   => $business_unit ?: 'All Units',
            'reference_no'    => '-',
            'entry_type'      => 'Opening Balance',
            'source_table'    => '-',
            'source_id'       => '',
            'description'     => 'Balance Brought Forward',
            'money_out'       => 0,
            'money_in'        => 0,
            'running_balance' => $running,
            'created_by_name' => '-'
        ];

        foreach ($rawRows as $row) {
            $amount = (float)$row['amount'];

            if (($row['direction'] ?? '') === 'in') {
                $money_in  = $amount;
                $money_out = 0;
                $running += $amount;
            } else {
                $money_in  = 0;
                $money_out = $amount;
                $running -= $amount;
            }

            $row['money_in']        = $money_in;
            $row['money_out']       = $money_out;
            $row['running_balance'] = round($running, 2);

            $detailRows[] = $row;
        }

        // Calculate Grand Totals for footer
        $totalIn   = array_sum(array_column($detailRows, 'money_in'));
        $totalOut  = array_sum(array_column($detailRows, 'money_out'));
        $closingBalance = end($detailRows)['running_balance'] ?? 0;

    } catch (Exception $e) {
        $error = "Ledger error: " . $e->getMessage();
    }
}

include "../includes/header.php";
include "../includes/sidebar.php";
?>

<link rel="stylesheet" href="../bower_components/datatables.net-bs/css/dataTables.bootstrap.min.css">

<div class="content-wrapper">
    <section class="content-header">
        <h1>Bank Ledger Report</h1>
    </section>

    <section class="content">

        <?php if ($success): ?>
            <div class="alert alert-success alert-dismissible"><?php echo htmlspecialchars($success); ?></div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="alert alert-danger alert-dismissible"><?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>

        <!-- Filters -->
        <div class="box box-primary">
            <div class="box-header with-border"><h3 class="box-title">Filters</h3></div>
            <div class="box-body">
                <form method="get">
                    <div class="row">
                        <?php if ($account_id > 0): ?>
                            <input type="hidden" name="account_id" value="<?php echo $account_id; ?>">
                        <?php endif; ?>

                        <div class="col-md-3">
                            <label>Business Unit</label>
                            <select name="business_unit" class="form-control">
                                <option value="">All Units</option>
                                <option value="Lesotech" <?php echo $business_unit === 'Lesotech' ? 'selected' : ''; ?>>Lesotech</option>
                                <option value="Personal" <?php echo $business_unit === 'Personal' ? 'selected' : ''; ?>>Personal</option>
                            </select>
                        </div>

                        <div class="col-md-3">
                            <label>Date From</label>
                            <input type="date" name="date_from" class="form-control" value="<?php echo htmlspecialchars($date_from); ?>">
                        </div>

                        <div class="col-md-3">
                            <label>Date To</label>
                            <input type="date" name="date_to" class="form-control" value="<?php echo htmlspecialchars($date_to); ?>">
                        </div>

                        <div class="col-md-3">
                            <label>&nbsp;</label><br>
                            <button type="submit" class="btn btn-primary">Apply Filter</button>
                            <a href="bank_ledger_report.php" class="btn btn-default">Reset</a>
                            <?php if ($account_id > 0): ?>
                                <a href="bank_ledger_report.php?date_from=<?php echo urlencode($date_from); ?>&date_to=<?php echo urlencode($date_to); ?>&business_unit=<?php echo urlencode($business_unit); ?>" class="btn btn-info">Back to Summary</a>
                            <?php endif; ?>
                        </div>
                    </div>
                </form>
            </div>
        </div>

        <!-- SUMMARY -->
        <?php if ($account_id <= 0): ?>
            <div class="box box-success">
                <div class="box-header"><h3 class="box-title">Accounts Summary</h3></div>
                <div class="box-body table-responsive">
                    <table id="ledgerSummaryTable" class="table table-bordered table-striped">
                        <thead>
                            <tr>
                                <th>Account Name</th>
                                <th>Account Number</th>
                                <th>Bank</th>
                                <th class="text-right">Opening</th>
                                <th class="text-right">Total In</th>
                                <th class="text-right">Total Out</th>
                                <th class="text-right">Balance</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($summaryRows as $row): ?>
                            <tr>
                                <td><?php echo htmlspecialchars($row['account_name']); ?></td>
                                <td><?php echo htmlspecialchars($row['account_number']); ?></td>
                                <td><?php echo htmlspecialchars($row['bank_name']); ?></td>
                                <td class="text-right"><?php echo number_format($row['opening_balance'], 2); ?></td>
                                <td class="text-right"><?php echo number_format($row['total_in'], 2); ?></td>
                                <td class="text-right"><?php echo number_format($row['total_out'], 2); ?></td>
                                <td class="text-right"><strong><?php echo number_format($row['balance'], 2); ?></strong></td>
                                <td>
                                    <a href="?account_id=<?php echo $row['account_id']; ?>&date_from=<?php echo urlencode($date_from); ?>&date_to=<?php echo urlencode($date_to); ?>&business_unit=<?php echo urlencode($business_unit); ?>" 
                                       class="btn btn-primary btn-xs">View Ledger</a>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php endif; ?>

        <!-- DETAIL LEDGER -->
        <?php if ($account_id > 0 && $accountInfo): ?>
            <div class="box box-info">
                <div class="box-header with-border">
                    <h3 class="box-title">
                        <?php echo htmlspecialchars($accountInfo['account_name'] . " - " . $accountInfo['bank_name']); ?>
                    </h3>
                </div>
                <div class="box-body table-responsive">
                    <table id="ledgerDetailTable" class="table table-bordered table-striped">
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Business Unit</th>
                                <th>Reference</th>
                                <th>Description</th>
                                <th class="text-right">Debit (Out)</th>
                                <th class="text-right">Credit (In)</th>
                                <th class="text-right">Running Balance</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($detailRows as $row): ?>
                            <tr>
                                <td><?php echo htmlspecialchars($row['entry_date']); ?></td>
                                <td><?php echo htmlspecialchars($row['business_unit'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['reference_no'] ?? '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['description'] ?? '-'); ?></td>
                                <td class="text-right text-red-600 font-medium"><?php echo number_format($row['money_out'] ?? 0, 2); ?></td>
                                <td class="text-right text-green-600 font-medium"><?php echo number_format($row['money_in'] ?? 0, 2); ?></td>
                                <td class="text-right"><strong><?php echo number_format($row['running_balance'], 2); ?></strong></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                        <tfoot>
                            <tr class="bg-gray-100">
                                <th colspan="4" class="text-right"><strong>GRAND TOTAL</strong></th>
                                <th class="text-right text-red-600"><strong><?php echo number_format($totalOut ?? 0, 2); ?></strong></th>
                                <th class="text-right text-green-600"><strong><?php echo number_format($totalIn ?? 0, 2); ?></strong></th>
                                <th class="text-right"><strong><?php echo number_format($closingBalance ?? 0, 2); ?></strong></th>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        <?php endif; ?>

    </section>
</div>

<?php include "../includes/footer.php"; ?>

<script src="../bower_components/datatables.net/js/jquery.dataTables.min.js"></script>
<script src="../bower_components/datatables.net-bs/js/dataTables.bootstrap.min.js"></script>

<script>
$(function() {
    $('#ledgerSummaryTable, #ledgerDetailTable').DataTable({
        paging: true,
        lengthChange: true,
        searching: true,
        ordering: true,
        info: true,
        autoWidth: false,
        pageLength: 20,
        order: [[0, 'asc']]
    });
});
</script>