<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";

$pageTitle = "Finance Report";

$totalIncome = $pdo->query("SELECT COALESCE(SUM(amount),0) FROM daily_collections")->fetchColumn();
$totalExpenses = $pdo->query("SELECT COALESCE(SUM(amount),0) FROM expenses")->fetchColumn();
$totalBankBalance = $pdo->query("SELECT COALESCE(SUM(current_balance),0) FROM bank_accounts WHERE status='active'")->fetchColumn();

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper">
<section class="content-header"><h1>Finance Report</h1></section>
<section class="content">
<div class="row">
  <div class="col-md-4"><div class="small-box bg-green"><div class="inner"><h3><?php echo number_format((float)$totalIncome, 2); ?></h3><p>Total Income</p></div></div></div>
  <div class="col-md-4"><div class="small-box bg-red"><div class="inner"><h3><?php echo number_format((float)$totalExpenses, 2); ?></h3><p>Total Expenses</p></div></div></div>
  <div class="col-md-4"><div class="small-box bg-aqua"><div class="inner"><h3><?php echo number_format((float)$totalBankBalance, 2); ?></h3><p>Bank Balance</p></div></div></div>
</div>
</section>
</div>
<?php include "../includes/footer.php"; ?>
