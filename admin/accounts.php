<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";

$pageTitle = "Bank Accounts";
$rows = $pdo->query("SELECT * FROM bank_accounts ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
$stats = $pdo->query("SELECT COUNT(*) AS total_accounts, COALESCE(SUM(current_balance),0) AS total_balance, COALESCE(SUM(CASE WHEN status='active' THEN current_balance ELSE 0 END),0) AS active_balance, COUNT(CASE WHEN status='active' THEN 1 END) AS active_accounts FROM bank_accounts")->fetch(PDO::FETCH_ASSOC);

include "../includes/header.php";
include "../includes/sidebar.php";
$success = flash('success');
$error = flash('error');
?>
<div class="content-wrapper">
  <section class="content-header"><h1>Bank Accounts</h1></section>
  <section class="content">
    <?php if ($success): ?><div class="alert alert-success"><?php echo htmlspecialchars($success); ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div><?php endif; ?>

    <div class="row summary-card">
      <div class="col-lg-4 col-xs-12"><div class="small-box bg-aqua"><div class="inner"><h3><?php echo number_format((float)($stats['total_accounts'] ?? 0)); ?></h3><p>Total Accounts</p></div><div class="icon"><i class="fa fa-bank"></i></div></div></div>
      <div class="col-lg-4 col-xs-12"><div class="small-box bg-green"><div class="inner"><h3><?php echo number_format((float)($stats['total_balance'] ?? 0), 2); ?></h3><p>Total Amount - All Accounts</p></div><div class="icon"><i class="fa fa-money"></i></div></div></div>
      <div class="col-lg-4 col-xs-12"><div class="small-box bg-yellow"><div class="inner"><h3><?php echo number_format((float)($stats['active_balance'] ?? 0), 2); ?></h3><p>Active Accounts Balance</p></div><div class="icon"><i class="fa fa-line-chart"></i></div></div></div>
    </div>

    <div class="box">
      <div class="box-header with-border">
        <h3 class="box-title">Accounts List</h3>
        <div class="box-tools pull-right">
          <a href="account_create.php" class="btn btn-primary btn-sm"><i class="fa fa-plus"></i> Add New</a>
        </div>
      </div>
      <div class="box-body table-responsive">
        <table id="accountsTable" class="table table-bordered table-striped">
          <thead>
            <tr>
              <th>#</th>
              <th>Account Name</th>
              <th>Bank</th>
              <th>Account Number</th>
              <th>Branch</th>
              <th>Business Unit</th>
              <th>Opening Balance</th>
              <th>Current Balance</th>
              <th>Status</th>
              <th width="190">Action</th>
            </tr>
          </thead>
          <tbody>
            <?php if ($rows): foreach ($rows as $row): ?>
              <tr>
                <td><?php echo (int)$row['id']; ?></td>
                <td><?php echo htmlspecialchars($row['account_name']); ?></td>
                <td><?php echo htmlspecialchars($row['bank_name']); ?></td>
                <td><?php echo htmlspecialchars($row['account_number'] ?: '-'); ?></td>
                <td><?php echo htmlspecialchars($row['branch_name'] ?: '-'); ?></td>
                <td><?php echo htmlspecialchars($row['business_unit'] ?: '-'); ?></td>
                <td><?php echo number_format((float)$row['opening_balance'], 2); ?></td>
                <td><?php echo number_format((float)$row['current_balance'], 2); ?></td>
                <td><span class="label label-<?php echo ($row['status'] ?? '') === 'active' ? 'success' : 'default'; ?>"><?php echo htmlspecialchars($row['status']); ?></span></td>
                <td>
                  <a href="account_view.php?id=<?php echo (int)$row['id']; ?>" class="btn btn-info btn-xs"><i class="fa fa-eye"></i> View</a>
                  <a href="account_edit.php?id=<?php echo (int)$row['id']; ?>" class="btn btn-warning btn-xs"><i class="fa fa-pencil"></i> Edit</a>
                  <a href="account_delete.php?id=<?php echo (int)$row['id']; ?>" class="btn btn-danger btn-xs" onclick="return confirm('Una uhakika unataka kufuta account hii?');"><i class="fa fa-trash"></i> Delete</a>
                </td>
              </tr>
            <?php endforeach; else: ?>
              <tr><td colspan="10" class="text-center">No records found</td></tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </section>
</div>
<?php include "../includes/footer.php"; ?>
