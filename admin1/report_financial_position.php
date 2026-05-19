<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";

$pageTitle = "Statement of Financial Position";

function sumQuery($pdo, $sql) {
    try {
        return (float)($pdo->query($sql)->fetchColumn() ?: 0);
    } catch (Exception $e) {
        return 0;
    }
}

$ppe = sumQuery($pdo, "SELECT COALESCE(SUM(purchase_cost),0) FROM assets WHERE status='active'");
$cash = sumQuery($pdo, "SELECT COALESCE(SUM(current_balance),0) FROM bank_accounts WHERE status='active'");
$tradeReceivables = sumQuery($pdo, "SELECT COALESCE(SUM(balance_amount),0) FROM invoices WHERE payment_status IN ('unpaid','partial') AND invoice_status='approved'");
$inventory = sumQuery($pdo, "SELECT COALESCE(SUM(purchase_price),0) FROM devices WHERE status IN ('in_store','assigned')");
$taxReceivable = 0;

$totalNonCurrentAssets = $ppe;
$totalCurrentAssets = $tradeReceivables + $cash + $inventory + $taxReceivable;
$totalAssets = $totalNonCurrentAssets + $totalCurrentAssets;

$shareCapital = 8500000;
$retainedEarnings = sumQuery($pdo, "SELECT COALESCE(SUM(total_amount),0) FROM invoices WHERE invoice_status='approved'")
                  - sumQuery($pdo, "SELECT COALESCE(SUM(amount),0) FROM expenses");
$totalEquity = $shareCapital + $retainedEarnings;

$loan = sumQuery($pdo, "SELECT COALESCE(SUM(balance_amount),0) FROM loans WHERE status IN ('active','pending')");
$totalNonCurrentLiabilities = $loan;

$tradePayables = sumQuery($pdo, "SELECT COALESCE(SUM(amount),0) FROM expenses WHERE payment_status='unpaid'");
$taxPayable = 0;
$totalCurrentLiabilities = $tradePayables + $taxPayable;

$totalLiabilities = $totalNonCurrentLiabilities + $totalCurrentLiabilities;

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper">
<section class="content-header">
  <h1>Statement of Financial Position</h1>
</section>
<section class="content">
  <div class="box">
    <div class="box-body table-responsive">
      <table class="table table-bordered">
        <thead>
          <tr>
            <th>Description</th>
            <th style="width:220px;">TZS</th>
          </tr>
        </thead>
        <tbody>
          <tr><th colspan="2">Non-Current Assets</th></tr>
          <tr><td>Property, Plant and Equipment (PPE)</td><td><?php echo number_format($ppe, 2); ?></td></tr>
          <tr><th>Total Non-Current Assets</th><th><?php echo number_format($totalNonCurrentAssets, 2); ?></th></tr>

          <tr><th colspan="2">Current Assets</th></tr>
          <tr><td>Trade & Other Receivables</td><td><?php echo number_format($tradeReceivables, 2); ?></td></tr>
          <tr><td>Cash & Cash Equivalents</td><td><?php echo number_format($cash, 2); ?></td></tr>
          <tr><td>Inventory</td><td><?php echo number_format($inventory, 2); ?></td></tr>
          <tr><td>Tax Receivable</td><td><?php echo number_format($taxReceivable, 2); ?></td></tr>
          <tr><th>Total Current Assets</th><th><?php echo number_format($totalCurrentAssets, 2); ?></th></tr>

          <tr><th>TOTAL ASSETS</th><th><?php echo number_format($totalAssets, 2); ?></th></tr>

          <tr><th colspan="2">Shareholders' Equity</th></tr>
          <tr><td>Share Capital</td><td><?php echo number_format($shareCapital, 2); ?></td></tr>
          <tr><td>Retained Earnings</td><td><?php echo number_format($retainedEarnings, 2); ?></td></tr>
          <tr><th>Total Equity</th><th><?php echo number_format($totalEquity, 2); ?></th></tr>

          <tr><th colspan="2">Non-Current Liabilities</th></tr>
          <tr><td>Loan</td><td><?php echo number_format($loan, 2); ?></td></tr>
          <tr><th>Total Non-Current Liabilities</th><th><?php echo number_format($totalNonCurrentLiabilities, 2); ?></th></tr>

          <tr><th colspan="2">Current Liabilities</th></tr>
          <tr><td>Trade & Other Payables</td><td><?php echo number_format($tradePayables, 2); ?></td></tr>
          <tr><td>Tax Payable</td><td><?php echo number_format($taxPayable, 2); ?></td></tr>
          <tr><th>Total Current Liabilities</th><th><?php echo number_format($totalCurrentLiabilities, 2); ?></th></tr>

          <tr><th>Total Liabilities</th><th><?php echo number_format($totalLiabilities, 2); ?></th></tr>
          <tr><th>TOTAL EQUITY & LIABILITIES</th><th><?php echo number_format($totalEquity + $totalLiabilities, 2); ?></th></tr>
        </tbody>
      </table>
    </div>
  </div>
</section>
</div>
<?php include "../includes/footer.php"; ?>
