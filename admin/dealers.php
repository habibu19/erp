<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";

$pageTitle = "Dealers";
$success = flash('success');
$rows = $pdo->query("SELECT * FROM dealers ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper">
<section class="content-header"><h1>Dealers</h1></section>
<section class="content">
<?php if ($success): ?><div class="alert alert-success"><?php echo htmlspecialchars($success); ?></div><?php endif; ?>
<p><a href="dealer_create.php" class="btn btn-primary"><i class="fa fa-plus"></i> Add Dealer</a></p>
<div class="box">
  <div class="box-header with-border"><h3 class="box-title">Dealer List</h3></div>
  <div class="box-body table-responsive">
    <table class="table table-bordered table-striped">
      <thead><tr><th>#</th><th>Dealer Name</th><th>Phone</th><th>Email</th><th>Location</th><th>Status</th></tr></thead>
      <tbody>
        <?php if ($rows): foreach ($rows as $row): ?>
        <tr>
          <td><?php echo $row['id']; ?></td>
          <td><?php echo htmlspecialchars($row['dealer_name']); ?></td>
          <td><?php echo htmlspecialchars($row['phone'] ?? '-'); ?></td>
          <td><?php echo htmlspecialchars($row['email'] ?? '-'); ?></td>
          <td><?php echo htmlspecialchars($row['location'] ?? '-'); ?></td>
          <td><?php echo htmlspecialchars($row['status']); ?></td>
        </tr>
        <?php endforeach; else: ?>
        <tr><td colspan="6" class="text-center">No dealers found</td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
</section>
</div>
<?php include "../includes/footer.php"; ?>
