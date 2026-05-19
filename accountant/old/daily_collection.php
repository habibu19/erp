<?php
require_once "../includes/auth.php";
requireRole(['accountant']);
require_once "../config/db.php";

$pageTitle = "Daily Collection";
$stmt = $pdo->query('SELECT dc.*, ba.account_name FROM daily_collections dc LEFT JOIN bank_accounts ba ON dc.account_id = ba.id ORDER BY dc.id DESC');
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

include "../includes/header.php";
include "../includes/sidebar.php";
$success = flash('success');
?>

<div class="content-wrapper">
  <section class="content-header">
    <h1>Daily Collection</h1>
  </section>

  <section class="content">
    <?php if ($success): ?>
      <div class="alert alert-success"><?php echo htmlspecialchars($success); ?></div>
    <?php endif; ?>

    <div class="box">
      <div class="box-header with-border">
        <h3 class="box-title">Collections</h3>
        <div class="box-tools pull-right">
          <a href="daily_collection_create.php" class="btn btn-primary btn-sm"><i class="fa fa-plus"></i> Add New</a>
        </div>
      </div>
      <div class="box-body table-responsive">
        <table class="table table-bordered table-striped">
          <thead>
            <tr>
              <th>#</th><th>Date</th><th>Source</th><th>Account</th><th>Business Unit</th><th>Amount</th><th>Notes</th>
            </tr>
          </thead>
          <tbody>
            <?php if ($rows): ?>
              <?php foreach ($rows as $row): ?>
                <tr>
                  <td><?php echo $row['id']; ?></td>
                  <td><?php echo htmlspecialchars($row['collection_date']); ?></td>
                  <td><?php echo htmlspecialchars($row['source_type']); ?></td>
                  <td><?php echo htmlspecialchars($row['account_name'] ?? '-'); ?></td>
                  <td><?php echo htmlspecialchars($row['business_unit']); ?></td>
                  <td><?php echo number_format($row['amount'], 2); ?></td>
                  <td><?php echo htmlspecialchars($row['notes'] ?? ''); ?></td>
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
