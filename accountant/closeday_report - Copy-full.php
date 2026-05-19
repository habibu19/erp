<?php
require_once "../includes/auth.php";
requireRole(['accountant', 'admin', 'manager']);
require_once "../config/db.php";

$pageTitle = "Close Day Report";
$reportDate = $_GET['date'] ?? date('Y-m-d');

function h($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function nf($v){ return number_format((float)$v, 2); }

function ensureDailyBalanceTable(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS daily_account_balances (
            id INT AUTO_INCREMENT PRIMARY KEY,
            balance_date DATE NOT NULL,
            account_id INT NOT NULL,
            opening_balance DECIMAL(15,2) NOT NULL DEFAULT 0.00,
            total_in DECIMAL(15,2) NOT NULL DEFAULT 0.00,
            total_out DECIMAL(15,2) NOT NULL DEFAULT 0.00,
            closing_balance DECIMAL(15,2) NOT NULL DEFAULT 0.00,
            status ENUM('open','closed') NOT NULL DEFAULT 'open',
            opened_by INT DEFAULT NULL,
            closed_by INT DEFAULT NULL,
            opened_at DATETIME DEFAULT NULL,
            closed_at DATETIME DEFAULT NULL,
            notes TEXT DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_balance_date_account (balance_date, account_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

function getOpeningForDay(PDO $pdo, int $accountId, string $date): float {
    $stmt = $pdo->prepare("
        SELECT closing_balance 
        FROM daily_account_balances 
        WHERE account_id = ? AND balance_date < ?
        ORDER BY balance_date DESC 
        LIMIT 1
    ");
    $stmt->execute([$accountId, $date]);
    $prevClosing = $stmt->fetchColumn();

    if ($prevClosing !== false) {
        return (float)$prevClosing;
    }

    $stmt = $pdo->prepare("
        SELECT COALESCE(opening_balance, 0)
        FROM bank_accounts
        WHERE id = ?
        LIMIT 1
    ");
    $stmt->execute([$accountId]);
    return (float)($stmt->fetchColumn() ?? 0);
}

function saveDailyBalance(PDO $pdo, int $accountId, string $date, float $opening, float $totalIn, float $totalOut, float $closing): void {
    $stmt = $pdo->prepare("
        INSERT INTO daily_account_balances
            (balance_date, account_id, opening_balance, total_in, total_out, closing_balance, status, opened_at)
        VALUES
            (?, ?, ?, ?, ?, ?, 'open', NOW())
        ON DUPLICATE KEY UPDATE
            opening_balance = VALUES(opening_balance),
            total_in = VALUES(total_in),
            total_out = VALUES(total_out),
            closing_balance = VALUES(closing_balance),
            updated_at = NOW()
    ");
    $stmt->execute([$date, $accountId, $opening, $totalIn, $totalOut, $closing]);
}

ensureDailyBalanceTable($pdo);

$accounts = $pdo->query("
    SELECT id, account_name, bank_name, opening_balance, current_balance
    FROM bank_accounts
    WHERE status='active' OR status IS NULL
    ORDER BY id ASC
")->fetchAll(PDO::FETCH_ASSOC);

$opening = [];
$sales = [];
$collection = [];
$cashFromOthers = [];
$purchasing = [];
$cashToExchange = [];
$expenses = [];
$bankBalance = [];
$totalRow = [];

foreach ($accounts as $acc) {
    $aid = (int)$acc['id'];
    $opening[$aid] = getOpeningForDay($pdo, $aid, $reportDate);
    $sales[$aid] = 0;
    $collection[$aid] = 0;
    $cashFromOthers[$aid] = 0;
    $purchasing[$aid] = 0;
    $cashToExchange[$aid] = 0;
    $expenses[$aid] = 0;
    $bankBalance[$aid] = 0;
    $totalRow[$aid] = 0;
}

/*
|--------------------------------------------------------------------------
| SALES
|--------------------------------------------------------------------------
*/
$stmt = $pdo->prepare("
    SELECT bank_account_id AS account_id, COALESCE(SUM(paid_amount),0) AS total
    FROM invoices
    WHERE invoice_date = ?
      AND bank_account_id IS NOT NULL
      AND invoice_status = 'approved'
    GROUP BY bank_account_id
");
$stmt->execute([$reportDate]);
foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $aid = (int)$r['account_id'];
    if (isset($sales[$aid])) {
        $sales[$aid] = (float)$r['total'];
    }
}

/*
|--------------------------------------------------------------------------
| COLLECTION
|--------------------------------------------------------------------------
*/
$stmt = $pdo->prepare("
    SELECT account_id, COALESCE(SUM(amount),0) AS total
    FROM daily_collections
    WHERE collection_date = ?
    GROUP BY account_id
");
$stmt->execute([$reportDate]);
foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $aid = (int)$r['account_id'];
    if (isset($collection[$aid])) {
        $collection[$aid] = (float)$r['total'];
    }
}

/*
|--------------------------------------------------------------------------
| CASH FROM OTHERS
|--------------------------------------------------------------------------
*/
$stmt = $pdo->prepare("
    SELECT COALESCE(NULLIF(to_account_id,0), NULLIF(to_account,0)) AS account_id,
           COALESCE(SUM(amount),0) AS total
    FROM cash_transfers
    WHERE transfer_date = ?
      AND approval_status = 'approved'
    GROUP BY COALESCE(NULLIF(to_account_id,0), NULLIF(to_account,0))
");
$stmt->execute([$reportDate]);
foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $aid = (int)$r['account_id'];
    if (isset($cashFromOthers[$aid])) {
        $cashFromOthers[$aid] = (float)$r['total'];
    }
}

/*
|--------------------------------------------------------------------------
| CASH TO / EXCHANGE
|--------------------------------------------------------------------------
*/
$stmt = $pdo->prepare("
    SELECT COALESCE(NULLIF(from_account_id,0), NULLIF(from_account,0)) AS account_id,
           COALESCE(SUM(amount),0) AS total
    FROM cash_transfers
    WHERE transfer_date = ?
      AND approval_status = 'approved'
    GROUP BY COALESCE(NULLIF(from_account_id,0), NULLIF(from_account,0))
");
$stmt->execute([$reportDate]);
foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $aid = (int)$r['account_id'];
    if (isset($cashToExchange[$aid])) {
        $cashToExchange[$aid] = (float)$r['total'];
    }
}

/*
|--------------------------------------------------------------------------
| EXPENSES
|--------------------------------------------------------------------------
*/
$stmt = $pdo->prepare("
    SELECT account_id, COALESCE(SUM(amount),0) AS total
    FROM expenses
    WHERE expense_date = ?
      AND approval_status = 'approved'
    GROUP BY account_id
");
$stmt->execute([$reportDate]);
foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $aid = (int)$r['account_id'];
    if (isset($expenses[$aid])) {
        $expenses[$aid] = (float)$r['total'];
    }
}

/*
|--------------------------------------------------------------------------
| BANK BALANCE / AUTO SAVE DAILY BALANCE
|--------------------------------------------------------------------------
*/
foreach ($accounts as $acc) {
    $aid = (int)$acc['id'];

    $totalIn =
        $sales[$aid]
        + $collection[$aid]
        + $cashFromOthers[$aid];

    $totalOut =
        $purchasing[$aid]
        + $cashToExchange[$aid]
        + $expenses[$aid];

    $bankBalance[$aid] = $opening[$aid] + $totalIn - $totalOut;
    $totalRow[$aid] = $bankBalance[$aid];

    saveDailyBalance(
        $pdo,
        $aid,
        $reportDate,
        $opening[$aid],
        $totalIn,
        $totalOut,
        $bankBalance[$aid]
    );
}

/*
|--------------------------------------------------------------------------
| LOWER BOXES
|--------------------------------------------------------------------------
*/
$stmt = $pdo->prepare("
    SELECT title, amount
    FROM expenses
    WHERE expense_date = ?
      AND approval_status = 'approved'
    ORDER BY id DESC
    LIMIT 12
");
$stmt->execute([$reportDate]);
$expenseRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

$stmt = $pdo->prepare("
    SELECT 
        CONCAT(
            COALESCE(reference_no, 'TRANSFER'),
            CASE 
                WHEN notes IS NOT NULL AND notes <> '' THEN CONCAT(' - ', notes)
                ELSE ''
            END
        ) AS item_name,
        amount
    FROM cash_transfers
    WHERE transfer_date = ?
      AND approval_status = 'approved'
    ORDER BY id DESC
    LIMIT 10
");
$stmt->execute([$reportDate]);
$transferRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

include "../includes/header.php";
include "../includes/sidebar.php";
?>

<style>
.close-day-wrapper .report-date-title{
    text-align:center;font-weight:700;font-size:18px;margin:0 0 8px;
    border:1px solid #222;padding:6px 0;background:#f3f3f3;
}
.close-day-wrapper .sheet-table,.close-day-wrapper .mini-table{
    width:100%;border-collapse:collapse;table-layout:fixed;background:#fff;font-size:12px;
}
.close-day-wrapper .sheet-table th,.close-day-wrapper .sheet-table td,
.close-day-wrapper .mini-table th,.close-day-wrapper .mini-table td{
    border:1px solid #222;padding:4px 6px;
}
.close-day-wrapper .sheet-table thead th{background:#d9d9d9;text-align:center;font-weight:700;}
.close-day-wrapper .sn-col{width:50px;text-align:center;}
.close-day-wrapper .detail-col{width:240px;font-weight:700;}
.close-day-wrapper .money{text-align:right;}
.close-day-wrapper .row-opening td{background:#f8f8f8;font-weight:700;}
.close-day-wrapper .row-cashothers td{background:#00b0f0;}
.close-day-wrapper .row-expenses td{background:#00b050;font-weight:700;}
.close-day-wrapper .row-bankbalance td{background:#e2f0d9;font-weight:700;}
.close-day-wrapper .row-total td{background:#e7e6e6;font-weight:700;}
.close-day-wrapper .section-title{
    border:1px solid #222;border-bottom:none;text-align:center;
    font-weight:700;padding:6px;background:#f0f0f0;margin-top:14px;
}
.close-day-wrapper .green-block td{background:#00b050;}
.close-day-wrapper .yellow-block td{background:#ffff00;}
.close-day-wrapper .notes-block td{background:#70ad47;height:38px;}
.close-day-wrapper .bottom-grid{
    display:grid;grid-template-columns:1.2fr 1.4fr 1.2fr;gap:12px;margin-top:14px;
}
@media (max-width:991px){ .close-day-wrapper .bottom-grid{grid-template-columns:1fr;} }
</style>

<div class="content-wrapper close-day-wrapper">
    <section class="content-header">
        <h1>Close Day Report</h1>
    </section>

    <section class="content">
        <form method="get" style="margin-bottom:12px;display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
            <input type="date" name="date" value="<?php echo h($reportDate); ?>" class="form-control" style="width:180px;">
            <button type="submit" class="btn btn-primary btn-sm"><i class="fa fa-filter"></i> Filter</button>
            <button type="button" class="btn btn-success btn-sm" onclick="window.print();"><i class="fa fa-print"></i> Print</button>
        </form>

        <div class="report-date-title"><?php echo date('d/m/Y', strtotime($reportDate)); ?></div>

        <div class="table-responsive">
            <table class="sheet-table">
                <thead>
                    <tr>
                        <th class="sn-col">S/N</th>
                        <th class="detail-col">DETAILS</th>
                        <?php foreach ($accounts as $acc): ?>
                            <th><?php echo h($acc['account_name']); ?></th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody>
                    <tr class="row-opening">
                        <td>1</td><td>OPENING BALANCE</td>
                        <?php foreach ($accounts as $acc): $aid=(int)$acc['id']; ?>
                            <td class="money"><?php echo nf($opening[$aid]); ?></td>
                        <?php endforeach; ?>
                    </tr>
                    <tr>
                        <td>2</td><td>SALES</td>
                        <?php foreach ($accounts as $acc): $aid=(int)$acc['id']; ?>
                            <td class="money"><?php echo nf($sales[$aid]); ?></td>
                        <?php endforeach; ?>
                    </tr>
                    <tr>
                        <td>3</td><td>COLLECTION</td>
                        <?php foreach ($accounts as $acc): $aid=(int)$acc['id']; ?>
                            <td class="money"><?php echo nf($collection[$aid]); ?></td>
                        <?php endforeach; ?>
                    </tr>
                    <tr class="row-cashothers">
                        <td>4</td><td>CASH FROM OTHERS</td>
                        <?php foreach ($accounts as $acc): $aid=(int)$acc['id']; ?>
                            <td class="money"><?php echo nf($cashFromOthers[$aid]); ?></td>
                        <?php endforeach; ?>
                    </tr>
                    <tr>
                        <td>5</td><td>PURCHASING</td>
                        <?php foreach ($accounts as $acc): $aid=(int)$acc['id']; ?>
                            <td class="money"><?php echo nf($purchasing[$aid]); ?></td>
                        <?php endforeach; ?>
                    </tr>
                    <tr>
                        <td>6</td><td>CASH TO / EXCHANGE</td>
                        <?php foreach ($accounts as $acc): $aid=(int)$acc['id']; ?>
                            <td class="money"><?php echo nf($cashToExchange[$aid]); ?></td>
                        <?php endforeach; ?>
                    </tr>
                    <tr class="row-expenses">
                        <td>7</td><td>EXPENSES / SALES</td>
                        <?php foreach ($accounts as $acc): $aid=(int)$acc['id']; ?>
                            <td class="money"><?php echo nf($expenses[$aid]); ?></td>
                        <?php endforeach; ?>
                    </tr>
                    <tr class="row-bankbalance">
                        <td>8</td><td>BANK BALANCE</td>
                        <?php foreach ($accounts as $acc): $aid=(int)$acc['id']; ?>
                            <td class="money"><?php echo nf($bankBalance[$aid]); ?></td>
                        <?php endforeach; ?>
                    </tr>
                    <tr class="row-total">
                        <td>9</td><td>TOTAL</td>
                        <?php foreach ($accounts as $acc): $aid=(int)$acc['id']; ?>
                            <td class="money"><?php echo nf($totalRow[$aid]); ?></td>
                        <?php endforeach; ?>
                    </tr>
                </tbody>
            </table>
        </div>

        <div class="bottom-grid">
            <div>
                <div class="section-title">EXPENSES</div>
                <table class="mini-table">
                    <tbody>
                    <?php if ($expenseRows): foreach ($expenseRows as $r): ?>
                        <tr class="green-block">
                            <td><?php echo h($r['title']); ?></td>
                            <td style="text-align:right;"><?php echo nf($r['amount']); ?></td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>

            <div>
                <div class="section-title">CASH FROM / TO</div>
                <table class="mini-table">
                    <tbody>
                    <?php if ($transferRows): foreach ($transferRows as $r): ?>
                        <tr>
                            <td><?php echo h($r['item_name']); ?></td>
                            <td style="text-align:right;"><?php echo nf($r['amount']); ?></td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>

                <div class="section-title">PLAN EXPENSES</div>
                <table class="mini-table">
                    <tbody>
                        <?php for($i=0;$i<6;$i++): ?>
                            <tr class="yellow-block"><td>&nbsp;</td><td>&nbsp;</td></tr>
                        <?php endfor; ?>
                    </tbody>
                </table>
            </div>

            <div>
                <div class="section-title">NOTES</div>
                <table class="mini-table">
                    <tbody>
                        <?php for($i=0;$i<6;$i++): ?>
                            <tr class="notes-block"><td>&nbsp;</td></tr>
                        <?php endfor; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>
</div>

<?php include "../includes/footer.php"; ?>