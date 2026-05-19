<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

$stmt = $pdo->prepare("
    SELECT a.*, ac.category_name
    FROM assets a
    LEFT JOIN asset_categories ac ON a.asset_category_id = ac.id
    WHERE a.id = ?
");
$stmt->execute([$id]);
$row = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$row) {
    die("Asset not found");
}

$pageTitle = "View Asset";
include "../includes/header.php";
include "../includes/sidebar.php";
?>

<div class="content-wrapper">
  <section class="content-header">
    <h1>View Asset</h1>
    <ol class="breadcrumb">
      <li><a href="../dashboard.php"><i class="fa fa-dashboard"></i> Home</a></li>
      <li><a href="assets.php">Assets</a></li>
      <li class="active">View</li>
    </ol>
  </section>

  <section class="content">
    <div class="box box-info">
      <div class="box-header with-border">
        <h3 class="box-title">Asset Details</h3>
      </div>
      <div class="box-body">
        <table class="table table-bordered table-striped">
          <tr><th width="220">Asset Code</th><td><?php echo htmlspecialchars($row['asset_code'] ?? '-'); ?></td></tr>
          <tr><th>Asset Name</th><td><?php echo htmlspecialchars($row['asset_name'] ?? '-'); ?></td></tr>
          <tr><th>Category</th><td><?php echo htmlspecialchars($row['category_name'] ?? '-'); ?></td></tr>
          <tr><th>Business Unit</th><td><?php echo htmlspecialchars($row['business_unit'] ?? '-'); ?></td></tr>
          <tr><th>Purchase Price</th><td><?php echo number_format((float)($row['purchase_price'] ?? 0), 2); ?></td></tr>
          <tr><th>Status</th><td><?php echo htmlspecialchars($row['status'] ?? '-'); ?></td></tr>
          <tr><th>Description</th><td><?php echo nl2br(htmlspecialchars($row['description'] ?? '-')); ?></td></tr>
          <tr><th>Purchase Date</th><td><?php echo htmlspecialchars($row['purchase_date'] ?? '-'); ?></td></tr>
          <tr><th>Serial Number</th><td><?php echo htmlspecialchars($row['serial_no'] ?? '-'); ?></td></tr>
        </table>
      </div>
      <div class="box-footer">
        <a href="asset_edit.php?id=<?php echo (int)$row['id']; ?>" class="btn btn-warning">
          <i class="fa fa-edit"></i> Edit
        </a>
        <a href="assets.php" class="btn btn-default">
          <i class="fa fa-arrow-left"></i> Back
        </a>
      </div>
    </div>
  </section>
</div>

<?php include "../includes/footer.php"; ?>
