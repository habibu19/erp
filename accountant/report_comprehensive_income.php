<?php
require_once "../includes/auth.php"; requireRole(['accountant']); require_once "../config/db.php";
$pageTitle = "Income Statement";
function qv(PDO $pdo, string $sql): float { try { return (float)($pdo->query($sql)->fetchColumn() ?: 0); } catch (Throwable $e) { return 0; } }
$deviceSales = qv($pdo, "SELECT COALESCE(SUM(ii.line_total),0) FROM invoice_items ii JOIN invoices i ON i.id=ii.invoice_id WHERE i.invoice_status='approved' AND ii.item_type='device'");
$serviceSales = qv($pdo, "SELECT COALESCE(SUM(ii.line_total),0) FROM invoice_items ii JOIN invoices i ON i.id=ii.invoice_id WHERE i.invoice_status='approved' AND ii.item_type IN ('service','accessory')");
$subscriptionSales = qv($pdo, "SELECT COALESCE(SUM(amount),0) FROM subscriptions WHERE status IN ('active','renewed','expired')");
$totalRevenue = $deviceSales + $serviceSales + $subscriptionSales;
$costOfSales = qv($pdo, "SELECT COALESCE(SUM(d.purchase_price * ii.qty),0) FROM invoice_items ii JOIN invoices i ON i.id=ii.invoice_id LEFT JOIN devices d ON d.id=ii.device_id WHERE i.invoice_status='approved' AND ii.item_type='device'");
$grossProfit = $totalRevenue - $costOfSales;
$operatingExpenses = qv($pdo, "SELECT COALESCE(SUM(amount),0) FROM expenses WHERE approval_status='approved'");
$depreciation = qv($pdo, "SELECT COALESCE(SUM((purchase_price - COALESCE(salvage_value,0)) / NULLIF(useful_life_years,0)),0) FROM assets WHERE status='active' AND useful_life_years IS NOT NULL AND useful_life_years > 0");
$financeCosts = 0;
$profitBeforeTax = $grossProfit - $operatingExpenses - $depreciation - $financeCosts;
$tax = 0; $profitAfterTax = $profitBeforeTax - $tax;
include "../includes/header.php"; include "../includes/sidebar.php"; ?>
<div class="content-wrapper"><section class="content-header"><h1>Income Statement</h1></section><section class="content"><div class="box"><div class="box-body table-responsive"><table class="table table-bordered no-datatable"><tbody>
<tr><th colspan="2">Revenue</th></tr>
<tr><td>Device Sales</td><td><?php echo number_format($deviceSales,2); ?></td></tr>
<tr><td>Service / Installation / Accessory Income</td><td><?php echo number_format($serviceSales,2); ?></td></tr>
<tr><td>Subscription Income</td><td><?php echo number_format($subscriptionSales,2); ?></td></tr>
<tr><th>Total Revenue</th><th><?php echo number_format($totalRevenue,2); ?></th></tr>
<tr><td>Cost of Sales</td><td><?php echo number_format($costOfSales,2); ?></td></tr>
<tr><th>Gross Profit</th><th><?php echo number_format($grossProfit,2); ?></th></tr>
<tr><th colspan="2">Expenses</th></tr>
<tr><td>Approved Operating Expenses</td><td><?php echo number_format($operatingExpenses,2); ?></td></tr>
<tr><td>Estimated Depreciation</td><td><?php echo number_format($depreciation,2); ?></td></tr>
<tr><td>Finance Costs</td><td><?php echo number_format($financeCosts,2); ?></td></tr>
<tr><th>Profit Before Tax</th><th><?php echo number_format($profitBeforeTax,2); ?></th></tr>
<tr><td>Tax</td><td><?php echo number_format($tax,2); ?></td></tr>
<tr><th>Net Profit</th><th><?php echo number_format($profitAfterTax,2); ?></th></tr>
</tbody></table></div></div></section></div><?php include "../includes/footer.php"; ?>