<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";
$pageTitle = "Loans & Debts";
$stmt = $pdo->query("SELECT l.*, b.account_name, b.bank_name, u.full_name AS issued_by_name FROM loans l LEFT JOIN bank_accounts b ON b.id = l.account_id LEFT JOIN users u ON u.id = l.issued_by ORDER BY FIELD(l.approval_status,'pending','approved','rejected'), l.id DESC");
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
include "../includes/header.php";
include "../includes/sidebar.php";
$success = flash('success');
$error = flash('error');
?>
<div class="content-wrapper"><section class="content-header"><h1>Loans & Debts</h1></section><section class="content">
<?php if ($success): ?><div class="alert alert-success"><?php echo htmlspecialchars($success); ?></div><?php endif; ?>
<?php if ($error): ?><div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div><?php endif; ?>
<div class="box"><div class="box-header with-border"><h3 class="box-title">Loan Records</h3><div class="box-tools pull-right"><a href="loan_approvals.php" class="btn btn-warning btn-sm"><i class="fa fa-check"></i> Approvals</a><a href="loan_payments.php" class="btn btn-default btn-sm"><i class="fa fa-credit-card"></i> Payments</a></div></div><div class="box-body table-responsive"><table class="table table-bordered table-striped"><thead><tr><th>#</th><th>Borrower</th><th>Phone</th><th>Business Unit</th><th>Source Account</th><th>Issued By</th><th>Amount</th><th>Paid</th><th>Balance</th><th>Issue Date</th><th>Due Date</th><th>Status</th><th>Approval</th></tr></thead><tbody><?php if ($rows): foreach ($rows as $row): ?><tr><td><?php echo (int)$row['id']; ?></td><td><?php echo htmlspecialchars($row['borrower_name']); ?></td><td><?php echo htmlspecialchars($row['borrower_phone'] ?? '-'); ?></td><td><?php echo htmlspecialchars($row['business_unit']); ?></td><td><?php echo htmlspecialchars(trim(($row['account_name'] ?? '-') . (!empty($row['bank_name']) ? ' - ' . $row['bank_name'] : ''))); ?></td><td><?php echo htmlspecialchars($row['issued_by_name'] ?? '-'); ?></td><td><?php echo number_format((float)$row['amount'], 2); ?></td><td><?php echo number_format((float)($row['paid_amount'] ?? 0), 2); ?></td><td><?php echo number_format((float)$row['amount'] - (float)($row['paid_amount'] ?? 0), 2); ?></td><td><?php echo htmlspecialchars($row['issue_date']); ?></td><td><?php echo htmlspecialchars($row['due_date'] ?? '-'); ?></td><td><?php echo htmlspecialchars($row['status'] ?: '-'); ?></td><td><span class="label label-<?php echo ($row['approval_status'] ?? '') === 'approved' ? 'success' : (($row['approval_status'] ?? '') === 'rejected' ? 'danger' : 'warning'); ?>"><?php echo htmlspecialchars($row['approval_status'] ?? 'pending'); ?></span></td></tr><?php endforeach; else: ?><tr><td colspan="13" class="text-center">No records found</td></tr><?php endif; ?></tbody></table></div></div></section></div><?php include "../includes/footer.php"; ?>
