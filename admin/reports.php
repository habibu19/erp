<?php
require_once "../includes/auth.php";
requireRole(['admin']);
$pageTitle = "Report Center";
include "../includes/header.php"; include "../includes/sidebar.php"; ?>
<div class="content-wrapper"><section class="content-header"><h1>Report Center</h1></section><section class="content"><div class="row">
<div class="col-md-4"><a href="report_sales.php" class="btn btn-primary btn-block margin-bottom">Sales Report</a></div>
<div class="col-md-4"><a href="report_stock.php" class="btn btn-success btn-block margin-bottom">Stock Report</a></div>
<div class="col-md-4"><a href="report_finance.php" class="btn btn-warning btn-block margin-bottom">Finance Report</a></div>
<div class="col-md-4"><a href="report_subscriptions.php" class="btn btn-info btn-block margin-bottom">Subscription Report</a></div>
<div class="col-md-4"><a href="report_financial_position.php" class="btn btn-default btn-block margin-bottom">Balance Sheet</a></div>
<div class="col-md-4"><a href="report_comprehensive_income.php" class="btn btn-danger btn-block margin-bottom">Income Statement</a></div>
<div class="col-md-4"><a href="device_exchange_report.php" class="btn btn-default btn-block margin-bottom">Device Exchange Report</a></div>
</div></section></div><?php include "../includes/footer.php"; ?>