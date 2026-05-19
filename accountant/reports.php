<?php
require_once "../includes/auth.php";
requireRole(['accountant']);
$pageTitle = "Reports";
include "../includes/header.php"; include "../includes/sidebar.php"; ?>
<div class="content-wrapper"><section class="content-header"><h1>Reports</h1></section><section class="content"><div class="row">
<div class="col-md-3"><a href="daily_collection.php" class="btn btn-primary btn-block margin-bottom">Daily Collection</a></div>
<div class="col-md-3"><a href="expenses.php" class="btn btn-success btn-block margin-bottom">Expense Report</a></div>
<div class="col-md-3"><a href="sales_monitoring.php" class="btn btn-warning btn-block margin-bottom">Sales Report</a></div>
<div class="col-md-3"><a href="accounts.php" class="btn btn-info btn-block margin-bottom">Bank Accounts</a></div>
<div class="col-md-3"><a href="subscriptions.php" class="btn btn-default btn-block margin-bottom">Subscription Contracts</a></div>
<div class="col-md-3"><a href="report_financial_position.php" class="btn btn-danger btn-block margin-bottom">Balance Sheet</a></div>
<div class="col-md-3"><a href="report_comprehensive_income.php" class="btn btn-danger btn-block margin-bottom">Income Statement</a></div>
<div class="col-md-3"><a href="device_exchange_requests.php" class="btn btn-default btn-block margin-bottom">Device Exchange</a></div>
</div></section></div><?php include "../includes/footer.php"; ?>