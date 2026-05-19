<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";

$pageTitle = "Bank Accounts";
$stmt = $pdo->query('SELECT * FROM bank_accounts ORDER BY id DESC');
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

include "../includes/header.php";
include "../includes/sidebar.php";
$success = flash('success');
?>

<div class="content-wrapper">
  <section class="content-header">
    <h1>Bank Accounts</h1>
  </section>

  <section class="content">
    <?php if ($success): ?>
      <div class="alert alert-success"><?php echo htmlspecialchars($success); ?></div>
    <?php endif; ?>

    <div class="box">
      <div class="box-header with-border">
        <h3 class="box-title">Accounts List</h3>
        <div class="box-tools pull-right">
          <a href="account_create.php" class="btn btn-primary btn-sm"><i class="fa fa-plus"></i> Add New</a>
        </div>
      </div>
      <div class="box-body table-responsive">
        <table class="table table-bordered table-striped">
          <thead>
            <tr>
              <th>#</th><th>Account Name</th><th>Bank</th><th>Account Number</th><th>Business Unit</th><th>Balance</th><th>Status</th>
            </tr>
          </thead>
          <tbody>
            <?php if ($rows): ?>
              <?php foreach ($rows as $row): ?>
                <tr>
                  <td><?php echo $row['id']; ?></td>
                  <td><?php echo htmlspecialchars($row['account_name']); ?></td>
                  <td><?php echo htmlspecialchars($row['bank_name']); ?></td>
                  <td><?php echo htmlspecialchars($row['account_number']); ?></td>
                  <td><?php echo htmlspecialchars($row['business_unit'] ?? '-'); ?></td>
                  <td><?php echo number_format($row['current_balance'], 2); ?></td>
                  <td><?php echo htmlspecialchars($row['status']); ?></td>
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
