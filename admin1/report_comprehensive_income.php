<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";

$pageTitle = "Statement of Comprehensive Income";

function sumQuery($pdo, $sql) {
    try {
        return (float)($pdo->query($sql)->fetchColumn() ?: 0);
    } catch (Exception $e) {
        return 0;
    }
}

$sales = sumQuery($pdo, "SELECT COALESCE(SUM(total_amount),0) FROM invoices WHERE invoice_status='approved'");
$costOfSale = sumQuery($pdo, "SELECT COALESCE(SUM(d.purchase_price),0)
                              FROM invoice_items ii
                              JOIN devices d ON ii.device_id = d.id
                              JOIN invoices i ON ii.invoice_id = i.id
                              WHERE i.invoice_status='approved'");
$grossProfit = $sales - $costOfSale;

$operatingExpenses = sumQuery($pdo, "SELECT COALESCE(SUM(amount),0) FROM expenses WHERE expense_type IN ('operating','general') OR expense_type IS NULL");
$financeCosts = sumQuery($pdo, "SELECT COALESCE(SUM(interest_amount),0) FROM loans");
$depreciation = sumQuery($pdo, "SELECT COALESCE(SUM(depreciation_amount),0) FROM assets");

$totalExpenses = $operatingExpenses + $financeCosts + $depreciation;
$profitBeforeTax = $grossProfit - $totalExpenses;
$corporateTax = 0;
$profitAfterTax = $profitBeforeTax - $corporateTax;

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper">
<section class="content-header">
  <h1>Statement of Comprehensive Income</h1>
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
          <tr><td>Sales</td><td><?php echo number_format($sales, 2); ?></td></tr>
          <tr><td>Cost Of Sale</td><td><?php echo number_format($costOfSale, 2); ?></td></tr>
          <tr><th>Gross Profit</th><th><?php echo number_format($grossProfit, 2); ?></th></tr>

          <tr><th colspan="2">Expenses</th></tr>
          <tr><td>Operating Expenses</td><td><?php echo number_format($operatingExpenses, 2); ?></td></tr>
          <tr><td>Finance Costs</td><td><?php echo number_format($financeCosts, 2); ?></td></tr>
          <tr><td>Depreciation</td><td><?php echo number_format($depreciation, 2); ?></td></tr>
          <tr><th>Total Expenses</th><th><?php echo number_format($totalExpenses, 2); ?></th></tr>

          <tr><th>Profit / (Loss) Before Tax</th><th><?php echo number_format($profitBeforeTax, 2); ?></th></tr>
          <tr><td>Corporate Tax</td><td><?php echo number_format($corporateTax, 2); ?></td></tr>
          <tr><th>Profit / (Loss) After Tax</th><th><?php echo number_format($profitAfterTax, 2); ?></th></tr>
        </tbody>
      </table>
    </div>
  </div>
</section>
</div>
<?php include "../includes/footer.php"; ?>
