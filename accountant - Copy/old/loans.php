<?php
require_once "../includes/auth.php";
requireRole(['accountant']);
require_once "../config/db.php";

$pageTitle = "Loans & Debts";
$stmt = $pdo->query("SELECT l.*, b.account_name, b.bank_name FROM loans l LEFT JOIN bank_accounts b ON b.id = l.account_id ORDER BY l.id DESC");
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

include "../includes/header.php";
include "../includes/sidebar.php";
$success = flash('success');
?>

<div class="content-wrapper">
  <section class="content-header">
    <h1>Loans & Debts</h1>
  </section>

  <section class="content">
    <?php if ($success): ?>
      <div class="alert alert-success"><?php echo htmlspecialchars($success); ?></div>
    <?php endif; ?>

    <div class="box">
      <div class="box-header with-border">
        <h3 class="box-title">Loan Records</h3>
        <div class="box-tools pull-right">
          <a href="loan_payments.php" class="btn btn-default btn-sm"><i class="fa fa-credit-card"></i> Payments</a>
          <a href="loan_create.php" class="btn btn-primary btn-sm"><i class="fa fa-plus"></i> Add New</a>
        </div>
      </div>
      <div class="box-body table-responsive">
        <table class="table table-bordered table-striped">
          <thead>
            <tr>
              <th>#</th><th>Borrower</th><th>Phone</th><th>Business Unit</th><th>Account</th><th>Amount</th><th>Paid</th><th>Balance</th><th>Issue Date</th><th>Due Date</th><th>Status</th><th>Approval</th>
            </tr>
          </thead>
          <tbody>
            <?php if ($rows): ?>
              <?php foreach ($rows as $row): ?>
                <tr>
                  <td><?php echo $row['id']; ?></td>
                  <td><?php echo htmlspecialchars($row['borrower_name']); ?></td>
                  <td><?php echo htmlspecialchars($row['borrower_phone'] ?? '-'); ?></td>
                  <td><?php echo htmlspecialchars($row['business_unit']); ?></td>
                  <td><?php echo htmlspecialchars(($row['account_name'] ?? '-') . ((!empty($row['bank_name'])) ? ' - ' . $row['bank_name'] : '')); ?></td>
                  <td><?php echo number_format((float)$row['amount'], 2); ?></td>
                  <td><?php echo number_format((float)($row['paid_amount'] ?? 0), 2); ?></td>
                  <td><?php echo number_format((float)$row['amount'] - (float)($row['paid_amount'] ?? 0), 2); ?></td>
                  <td><?php echo htmlspecialchars($row['issue_date']); ?></td>
                  <td><?php echo htmlspecialchars($row['due_date'] ?? '-'); ?></td>
                  <td><?php echo htmlspecialchars($row['status']); ?></td>
                  <td><?php echo htmlspecialchars($row['approval_status'] ?? '-'); ?></td>
                </tr>
              <?php endforeach; ?>
            <?php else: ?>
              <tr><td colspan="12" class="text-center">No records found</td></tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </section>
</div>

<?php include "../includes/footer.php"; ?>
