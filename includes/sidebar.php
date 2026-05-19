<?php
$role = strtolower($_SESSION['role_name'] ?? '');
$currentPage = basename($_SERVER['PHP_SELF']);

function active($pages){
    global $currentPage;
    return in_array($currentPage,$pages) ? 'active' : '';
}
function tree($pages){
    global $currentPage;
    return in_array($currentPage,$pages) ? 'active menu-open' : '';
}
function show($pages){
    global $currentPage;
    return in_array($currentPage,$pages) ? 'style="display:block;"' : '';
}
?>

<aside class="main-sidebar">
<section class="sidebar">

<div class="user-panel">
  <div class="pull-left image">
    <img src="../dist/img/user2-160x160.jpg" class="img-circle">
  </div>
  <div class="pull-left info">
    <p><?= $_SESSION['full_name'] ?></p>
    <small><?= ucfirst($role) ?></small>
  </div>
</div>

<ul class="sidebar-menu" data-widget="tree">
<li class="header">SYSTEM MENU</li>

<!-- ================= ADMIN ================= -->
<?php if($role=='admin'): ?>

<li><a href="../admin/index.php"><i class="fa fa-dashboard"></i> Dashboard</a></li>

<li class="treeview <?= tree(['users.php','roles.php']) ?>">
  <a href="#"><i class="fa fa-users"></i> Users Management</a>
  <ul class="treeview-menu" <?= show(['users.php','roles.php']) ?>>
    <li><a href="../admin/users.php">All Users</a></li>
    <li><a href="../admin/user_create.php">Add User</a></li>
    <li><a href="../admin/roles.php">Roles</a></li>
  </ul>
</li>

<li class="treeview <?= tree(['customers.php','dealers.php']) ?>">
  <a href="#"><i class="fa fa-address-book"></i> Customers & Dealers</a>
  <ul class="treeview-menu" <?= show(['customers.php','dealers.php']) ?>>
    <li><a href="../admin/customers.php">Customers</a></li>
    <li><a href="../admin/customer_create.php">Add Customer</a></li>
    <li><a href="../admin/dealers.php">Dealers</a></li>
    <li><a href="../admin/dealer_create.php">Add Dealer</a></li>
  </ul>
</li>

<li class="treeview <?= tree(['devices.php','device_create.php','stock_transfers.php']) ?>">
  <a href="#"><i class="fa fa-cubes"></i> Devices & Stock</a>
  <ul class="treeview-menu" <?= show(['devices.php','device_create.php','stock_transfers.php']) ?>>
    <li><a href="../admin/devices.php">All Devices</a></li>
    <li><a href="../admin/device_create.php">Add Device</a></li>
    <li><a href="../admin/stock_transfers.php">Stock Transfers</a></li>
    <li><a href="../admin/device_import.php">Import Device</a></li>
  </ul>
</li>

<li><a href="../admin/invoices.php"><i class="fa fa-file"></i> Invoices</a></li>

<li><a href="../admin/subscriptions.php"><i class="fa fa-refresh"></i> Subscriptions</a></li>

<li class="treeview <?= tree(['report_sales.php','report_stock.php','report_finance.php','report_subscriptions.php','report_financial_position.php','report_comprehensive_income.php']) ?>">
  <a href="#"><i class="fa fa-bar-chart"></i> Reports</a>
  <ul class="treeview-menu" <?= show(['report_sales.php','report_stock.php','report_finance.php','report_subscriptions.php','report_financial_position.php','report_comprehensive_income.php']) ?>>
    <li><a href="../admin/report_sales.php">Sales Report</a></li>
    <li><a href="../admin/report_stock.php">Stock Report</a></li>
    <li><a href="../admin/report_finance.php">Finance Report</a></li>
    <li><a href="../admin/report_subscriptions.php">Subscription Report</a></li>
    <li><a href="../admin/report_financial_position.php">Financial Position</a></li>
    <li><a href="../admin/report_comprehensive_income.php">Income Statement</a></li>
  </ul>
</li>
<li><a href="../admin/index.php"><i class="fa fa-dashboard"></i> Dashboard</a></li>

<li><a href="../admin/invoice_approvals.php"><i class="fa fa-check"></i> Invoice Approval</a></li>

<li class="treeview <?= tree(['devices.php','stock_transfer.php','stock_overview.php','device_movements.php']) ?>">
  <a href="#"><i class="fa fa-cubes"></i> Stock Management</a>
  <ul class="treeview-menu" <?= show(['devices.php','stock_transfer.php','stock_overview.php','device_movements.php']) ?>>
    <li><a href="../admin/devices.php">Devices</a></li>
    <li><a href="../admin/stock_transfer.php">Transfer</a></li>
    <li><a href="../admin/device_movements.php">Device Movements</a></li>
  </ul>
</li>

<li class="treeview <?= tree(['accounts.php','expenses.php','daily_collection.php','cash_transfers.php','loans.php','assets.php']) ?>">
  <a href="#"><i class="fa fa-money"></i> Finance</a>
  <ul class="treeview-menu" <?= show(['accounts.php','expenses.php','daily_collection.php','cash_transfers.php','loans.php','assets.php']) ?>>
    <li><a href="../admin/accounts.php">Bank Accounts</a></li>
    <li><a href="../admin/daily_collection.php">Daily Collection</a></li>
    <li><a href="../admin/expenses.php">Expenses</a></li>
    <li><a href="../admin/cash_transfers.php">Cash Transfer</a></li>
    <li><a href="../admin/loans.php">Loans</a></li>
    <li><a href="../admin/assets.php">Assets</a></li>
  </ul>
</li>



<li><a href="../admin/reports.php"><i class="fa fa-bar-chart"></i> Reports</a></li>
<?php endif; ?>


<!-- ================= ACCOUNTANT ================= -->
<?php if($role=='accountant'): ?>

<li><a href="../accountant/index.php"><i class="fa fa-dashboard"></i> Dashboard</a></li>

<li class="treeview <?= tree(['invoice_approvals.php','invoice_approval_view.php','invoice_edit.php','print_invoice_pdf.php','sales_monitoring.php']) ?>">
  <a href="#"><i class="fa fa-file-text-o"></i> Invoice Management</a>
  <ul class="treeview-menu" <?= show(['invoice_approvals.php','invoice_approval_view.php','invoice_edit.php','print_invoice_pdf.php','sales_monitoring.php']) ?>>
    <li><a href="../accountant/invoice_approvals.php">Invoice Approval</a></li>
    <li><a href="../accountant/sales_monitoring.php">Sales Monitoring</a></li>
  </ul>
</li>

<li class="treeview <?= tree(['devices.php','stock_transfer.php','stock_overview.php','device_movements.php','technician_advances.php']) ?>">
  <a href="#"><i class="fa fa-cubes"></i> Stock Management</a>
  <ul class="treeview-menu" <?= show(['devices.php','stock_transfer.php','stock_overview.php','device_movements.php','technician_advances.php']) ?>>
    <li><a href="../accountant/devices.php">Devices</a></li>
    <li><a href="../accountant/stock_transfer.php">Transfer</a></li>
    <li><a href="../accountant/stock_overview.php">Stock Overview</a></li>
    <li><a href="../accountant/device_movements.php">Device Movements</a></li>
    <li><a href="../accountant/technician_advances.php">Technician Advances</a></li>
  </ul>
</li>
<li><a href="../accountant/simcard_stock.php"><i class="fa fa-dashboard"></i> Sim Card</a></li>
<li><a href="../accountant/business_unit_stock.php"><i class="fa fa-dashboard"></i> Business Unit Stock</a></li>

<li class="treeview <?= tree(['accounts.php','expenses.php','daily_collection.php','cash_transfers.php','loans.php','assets.php','bank_ledger_report.php']) ?>">
  <a href="#"><i class="fa fa-money"></i> Finance</a>
  <ul class="treeview-menu" <?= show(['accounts.php','expenses.php','daily_collection.php','cash_transfers.php','loans.php','assets.php','bank_ledger_report.php']) ?>>
    <li><a href="../accountant/accounts.php">Bank Accounts</a></li>
    <li><a href="../accountant/daily_collection.php">Daily Collection</a></li>
    <li><a href="../accountant/expenses.php">Expenses</a></li>
    <li><a href="../accountant/cash_transfers.php">Cash Transfer</a></li>
    <li><a href="../accountant/loans.php">Loans</a></li>
    <li><a href="../accountant/assets.php">Assets</a></li>
    <li><a href="../accountant/bank_ledger_report.php">Bank Ledger</a></li>
  </ul>
</li>

<li class="treeview <?= tree(['subscriptions.php','subscription_payment.php']) ?>">
  <a href="#"><i class="fa fa-refresh"></i> Subscription Management</a>
  <ul class="treeview-menu" <?= show(['subscriptions.php','subscription_payment.php']) ?>>
    <li><a href="../accountant/subscriptions.php">Subscriptions</a></li>
  </ul>
</li>

<li class="treeview <?= tree([
  'reports.php',
  'bank_ledger_report.php',
  'collection_reconciliation_report.php',
  'expense_summary_report.php',
  'cash_transfer_report.php',
  'loan_report.php',
  'asset_report.php',
  'sales_monitoring_report.php',
  'invoice_approval_report.php',
  'subscription_report.php',
  'device_movement_report.php',
  'technician_advance_report.php',
  'daily_collection_report.php',
  'closeday_report.php'
]) ?>">
  <a href="#"><i class="fa fa-bar-chart"></i> Reports</a>
  <ul class="treeview-menu" <?= show([
    'reports.php',
    'bank_ledger_report.php',
    'collection_reconciliation_report.php',
    'expense_summary_report.php',
    'cash_transfer_report.php',
    'loan_report.php',
    'asset_report.php',
    'sales_monitoring_report.php',
    'invoice_approval_report.php',
    'subscription_report.php',
    'device_movement_report.php',
    'technician_advance_report.php',
    'daily_collection_report.php',
    'closeday_report.php'
  ]) ?>>
    <li><a href="../accountant/reports.php">All Reports</a></li>
    <li><a href="../accountant/collection_reconciliation_report.php">Collection Reconciliation</a></li>
    <li><a href="../accountant/expense_summary_report.php">Expense Summary</a></li>
    <li><a href="../accountant/cash_transfer_report.php">Cash Transfer Report</a></li>
    <li><a href="../accountant/sales_monitoring_report.php">Sales Monitoring Report</a></li>
    <li><a href="../accountant/daily_collection_report.php">Daily Collection Report</a></li>
    <li><a href="../accountant/closeday_report.php">Close Day Report</a></li>
  </ul>
</li>

<?php endif; ?>


<!-- ================= TECHNICIAN ================= -->
<?php if($role=='technician'): ?>

<li><a href="../technician/index.php"><i class="fa fa-dashboard"></i> Dashboard</a></li>

<li><a href="../technician/my_stock.php"><i class="fa fa-cubes"></i> My Stock</a></li>

<li class="treeview <?= tree(['invoices.php','invoice_create.php']) ?>">
  <a href="#"><i class="fa fa-file"></i> Invoices</a>
  <ul class="treeview-menu" <?= show(['invoices.php','invoice_create.php']) ?>>
    <li><a href="../technician/invoices.php">My Invoices</a></li>
    <li><a href="../technician/invoice_create.php">Create Invoice</a></li>
  </ul>
</li>

<li><a href="../technician/subscriptions.php"><i class="fa fa-refresh"></i> Subscriptions</a></li>
<li>
  <a href="../technician/report_installations.php">
    <i class="fa fa-bar-chart"></i> <span>Report</span>
  </a>
</li>
<?php endif; ?>


<!-- ================= SALES ================= -->
<?php if($role=='sales' || $role=='sales_person'): ?>

<li><a href="../sales/index.php"><i class="fa fa-dashboard"></i> Dashboard</a></li>

<li><a href="../sales/customers.php"><i class="fa fa-users"></i> Customers</a></li>

<li><a href="../sales/leads.php"><i class="fa fa-bullseye"></i> Leads</a></li>

<li><a href="../sales/sales_report.php"><i class="fa fa-line-chart"></i> My Sales</a></li>

<?php endif; ?>


<!-- ================= MANAGER ================= -->
<?php if($role=='manager'): ?>

<li><a href="../manager/index.php"><i class="fa fa-dashboard"></i> Dashboard</a></li>

<li><a href="../manager/invoice_approvals.php"><i class="fa fa-check"></i> Invoice Approval</a></li>

<li><a href="../manager/sales_report.php"><i class="fa fa-line-chart"></i> Sales Report</a></li>

<li><a href="../manager/stock_report.php"><i class="fa fa-cubes"></i> Stock Report</a></li>

<li><a href="../manager/reports.php"><i class="fa fa-bar-chart"></i> Reports</a></li>

<?php endif; ?>


<!-- LOGOUT -->
<li>
  <a href="../logout.php">
    <i class="fa fa-sign-out"></i> Logout
  </a>
</li>

</ul>
</section>
</aside>