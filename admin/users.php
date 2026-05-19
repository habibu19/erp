<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";

$pageTitle = "Users";
$success = flash('success');

$sql = "SELECT u.*, r.role_name FROM users u LEFT JOIN roles r ON u.role_id = r.id ORDER BY u.id DESC";
$rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper">
<section class="content-header"><h1>Users</h1></section>
<section class="content">
<?php if ($success): ?><div class="alert alert-success"><?php echo htmlspecialchars($success); ?></div><?php endif; ?>
<p><a href="user_create.php" class="btn btn-primary"><i class="fa fa-plus"></i> Add User</a></p>
<div class="box">
  <div class="box-header with-border"><h3 class="box-title">User List</h3></div>
  <div class="box-body table-responsive">
    <table class="table table-bordered table-striped">
      <thead><tr><th>#</th><th>Full Name</th><th>Username</th><th>Email</th><th>Phone</th><th>Role</th><th>Status</th></tr></thead>
      <tbody>
        <?php if ($rows): foreach ($rows as $row): ?>
        <tr>
          <td><?php echo $row['id']; ?></td>
          <td><?php echo htmlspecialchars($row['full_name']); ?></td>
          <td><?php echo htmlspecialchars($row['username']); ?></td>
          <td><?php echo htmlspecialchars($row['email'] ?? '-'); ?></td>
          <td><?php echo htmlspecialchars($row['phone'] ?? '-'); ?></td>
          <td><?php echo htmlspecialchars($row['role_name'] ?? '-'); ?></td>
          <td><?php echo htmlspecialchars($row['status']); ?></td>
        </tr>
        <?php endforeach; else: ?>
        <tr><td colspan="7" class="text-center">No users found</td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
</section>
</div>
<?php include "../includes/footer.php"; ?>
