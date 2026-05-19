<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";

$pageTitle = "Cash Transfers";
$stmt = $pdo->query('SELECT ct.*, b1.account_name AS from_account_name, b2.account_name AS to_account_name FROM cash_transfers ct LEFT JOIN bank_accounts b1 ON ct.from_account = b1.id LEFT JOIN bank_accounts b2 ON ct.to_account = b2.id ORDER BY ct.id DESC');
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

include "../includes/header.php";
include "../includes/sidebar.php";
$success = flash('success');
?>

<div class="content-wrapper">
  <section class="content-header">
    <h1>Cash Transfers</h1>
  </section>

  <section class="content">
    <?php if ($success): ?>
      <div class="alert alert-success"><?php echo htmlspecialchars($success); ?></div>
    <?php endif; ?>

    <div class="box">
      <div class="box-header with-border">
        <h3 class="box-title">Transfer Records</h3>
        <div class="box-tools pull-right">
          <a href="cash_transfer_create.php" class="btn btn-primary btn-sm"><i class="fa fa-plus"></i> Add New</a>
        </div>
      </div>
      <div class="box-body table-responsive">
        <table class="table table-bordered table-striped">
          <thead>
            <tr>
              <th>#</th><th>Date</th><th>From</th><th>To</th><th>Business Unit</th><th>Amount</th><th>Status</th>
            </tr>
          </thead>
          <tbody>
            <?php if ($rows): ?>
              <?php foreach ($rows as $row): ?>
                <tr>
                  <td><?php echo $row['id']; ?></td>
                  <td><?php echo htmlspecialchars($row['transfer_date']); ?></td>
                  <td><?php echo htmlspecialchars($row['from_account_name'] ?? '-'); ?></td>
                  <td><?php echo htmlspecialchars($row['to_account_name'] ?? '-'); ?></td>
                  <td><?php echo htmlspecialchars($row['business_unit']); ?></td>
                  <td><?php echo number_format($row['amount'], 2); ?></td>
                  <td><?php echo htmlspecialchars($row['approval_status']); ?></td>
                </tr>
              <?php endforeach; ?>
            <?php else: ?>
              <tr><td colspan="20" class="text-center">No records found</td></tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </section>
</div>

<?php include "../includes/footer.php"; ?>
