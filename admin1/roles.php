<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";

$pageTitle = "Roles";
$rows = $pdo->query("SELECT * FROM roles ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper">
<section class="content-header"><h1>Roles</h1></section>
<section class="content">
<div class="box">
  <div class="box-header with-border"><h3 class="box-title">Role List</h3></div>
  <div class="box-body table-responsive">
    <table class="table table-bordered">
      <thead><tr><th>#</th><th>Role Name</th><th>Description</th></tr></thead>
      <tbody>
        <?php if ($rows): foreach ($rows as $row): ?>
        <tr>
          <td><?php echo $row['id']; ?></td>
          <td><?php echo htmlspecialchars($row['role_name']); ?></td>
          <td><?php echo htmlspecialchars($row['description'] ?? '-'); ?></td>
        </tr>
        <?php endforeach; else: ?>
        <tr><td colspan="3" class="text-center">No roles found</td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
</section>
</div>
<?php include "../includes/footer.php"; ?>
