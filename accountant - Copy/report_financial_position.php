<?php
require_once "../includes/auth.php"; requireRole(['accountant']); require_once "../config/db.php";
$pageTitle = "Balance Sheet";
function qv(PDO $pdo, string $sql): float { try { return (float)($pdo->query($sql)->fetchColumn() ?: 0); } catch (Throwable $e) { return 0; } }
$cash = qv($pdo, "SELECT COALESCE(SUM(current_balance),0) FROM bank_accounts WHERE status='active'");
$receivables = qv($pdo, "SELECT COALESCE(SUM(balance_amount),0) FROM invoices WHERE invoice_status='approved' AND payment_status IN ('unpaid','partial')");
$inventory = qv($pdo, "SELECT COALESCE(SUM(purchase_price),0) FROM devices WHERE status IN ('in_store','assigned','exchange','returned')");
$loanReceivable = qv($pdo, "SELECT COALESCE(SUM(amount - paid_amount),0) FROM loans WHERE approval_status='approved' AND status IN ('active','defaulted')");
$currentAssets = $cash + $receivables + $inventory + $loanReceivable;
$fixedAssets = qv($pdo, "SELECT COALESCE(SUM(purchase_price),0) FROM assets WHERE status='active'");
$totalAssets = $currentAssets + $fixedAssets;
$payables = qv($pdo, "SELECT COALESCE(SUM(amount),0) FROM expenses WHERE approval_status='pending'");
$loanPayables = 0;
$totalLiabilities = $payables + $loanPayables;
$retainedEarnings = qv($pdo, "SELECT COALESCE(SUM(total_amount),0) FROM invoices WHERE invoice_status='approved'") + qv($pdo, "SELECT COALESCE(SUM(amount),0) FROM subscriptions") - qv($pdo, "SELECT COALESCE(SUM(amount),0) FROM expenses WHERE approval_status='approved'");
$ownerEquity = $totalAssets - $totalLiabilities;
include "../includes/header.php"; include "../includes/sidebar.php"; ?>
<div class="content-wrapper"><section class="content-header"><h1>Balance Sheet</h1></section><section class="content"><div class="box"><div class="box-body table-responsive"><table class="table table-bordered no-datatable"><tbody>
<tr><th colspan="2">Current Assets</th></tr>
<tr><td>Cash and Bank</td><td><?php echo number_format($cash,2); ?></td></tr>
<tr><td>Trade Receivables</td><td><?php echo number_format($receivables,2); ?></td></tr>
<tr><td>Inventory</td><td><?php echo number_format($inventory,2); ?></td></tr>
<tr><td>Loans Receivable</td><td><?php echo number_format($loanReceivable,2); ?></td></tr>
<tr><th>Total Current Assets</th><th><?php echo number_format($currentAssets,2); ?></th></tr>
<tr><th colspan="2">Non-Current Assets</th></tr>
<tr><td>Fixed Assets</td><td><?php echo number_format($fixedAssets,2); ?></td></tr>
<tr><th>Total Assets</th><th><?php echo number_format($totalAssets,2); ?></th></tr>
<tr><th colspan="2">Liabilities</th></tr>
<tr><td>Pending Payables / Expenses</td><td><?php echo number_format($payables,2); ?></td></tr>
<tr><td>Other Loans Payable</td><td><?php echo number_format($loanPayables,2); ?></td></tr>
<tr><th>Total Liabilities</th><th><?php echo number_format($totalLiabilities,2); ?></th></tr>
<tr><th colspan="2">Equity</th></tr>
<tr><td>Retained Earnings (system computed)</td><td><?php echo number_format($retainedEarnings,2); ?></td></tr>
<tr><td>Owner's Equity (balancing figure)</td><td><?php echo number_format($ownerEquity,2); ?></td></tr>
<tr><th>Total Liabilities + Equity</th><th><?php echo number_format($totalLiabilities + $ownerEquity,2); ?></th></tr>
</tbody></table></div></div></section></div><?php include "../includes/footer.php"; ?>