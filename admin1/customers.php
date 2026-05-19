<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";

$pageTitle = "Customers";
$success = flash('success');
$rows = $pdo->query("SELECT * FROM customers ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper">
<section class="content-header"><h1>Customers</h1></section>
<section class="content">
<?php if ($success): ?><div class="alert alert-success"><?php echo htmlspecialchars($success); ?></div><?php endif; ?>
<p><a href="customer_create.php" class="btn btn-primary"><i class="fa fa-plus"></i> Add Customer</a></p>
<div class="box">
  <div class="box-header with-border"><h3 class="box-title">Customer List</h3></div>
  <div class="box-body table-responsive">
    <table class="table table-bordered table-striped">
      <thead><tr><th>#</th><th>Name</th><th>Phone</th><th>Email</th><th>Address</th><th>Status</th></tr></thead>
      <tbody>
        <?php if ($rows): foreach ($rows as $row): ?>
        <tr>
          <td><?php echo $row['id']; ?></td>
          <td><?php echo htmlspecialchars($row['customer_name']); ?></td>
          <td><?php echo htmlspecialchars($row['phone'] ?? '-'); ?></td>
          <td><?php echo htmlspecialchars($row['email'] ?? '-'); ?></td>
          <td><?php echo htmlspecialchars($row['address'] ?? '-'); ?></td>
          <td><?php echo htmlspecialchars($row['status']); ?></td>
        </tr>
        <?php endforeach; else: ?>
        <tr><td colspan="6" class="text-center">No customers found</td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
</section>
</div>
<?php include "../includes/footer.php"; ?>
