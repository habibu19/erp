<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";
require_once "../includes/functions.php";

$pageTitle = "Assets";
$success = function_exists('flash') ? flash('success') : null;
$error   = function_exists('flash') ? flash('error') : null;

$stmt = $pdo->query("
    SELECT a.*, ac.category_name
    FROM assets a
    LEFT JOIN asset_categories ac ON a.asset_category_id = ac.id
    ORDER BY a.id DESC
");
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

include "../includes/header.php";
include "../includes/sidebar.php";
?>

<div class="content-wrapper">
  <section class="content-header">
    <h1>
      Assets
      <small>Manage office assets</small>
    </h1>
    <ol class="breadcrumb">
      <li><a href="../dashboard.php"><i class="fa fa-dashboard"></i> Home</a></li>
      <li class="active">Assets</li>
    </ol>
  </section>

  <section class="content">
    <?php if (!empty($success)): ?>
      <div class="alert alert-success alert-dismissible">
        <button type="button" class="close" data-dismiss="alert" aria-hidden="true">&times;</button>
        <?php echo htmlspecialchars($success); ?>
      </div>
    <?php endif; ?>

    <?php if (!empty($error)): ?>
      <div class="alert alert-danger alert-dismissible">
        <button type="button" class="close" data-dismiss="alert" aria-hidden="true">&times;</button>
        <?php echo htmlspecialchars($error); ?>
      </div>
    <?php endif; ?>

    <div class="box box-primary">
      <div class="box-header with-border">
        <h3 class="box-title">Office Assets</h3>
        <div class="box-tools pull-right">
          <a href="asset_create.php" class="btn btn-primary btn-sm">
            <i class="fa fa-plus"></i> Add New
          </a>
        </div>
      </div>

      <div class="box-body table-responsive">
        <table id="assetsTable" class="table table-bordered table-striped">
          <thead>
            <tr>
              <th width="50">#</th>
              <th>Asset Code</th>
              <th>Asset Name</th>
              <th>Category</th>
              <th>Business Unit</th>
              <th>Purchase Price</th>
              <th>Status</th>
              <th width="150">Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php if ($rows): ?>
              <?php foreach ($rows as $row): ?>
                <?php
                  $status = strtolower(trim((string)($row['status'] ?? 'inactive')));
                  $labelClass = 'default';
                  if (in_array($status, ['active', 'available', 'good'])) $labelClass = 'success';
                  elseif (in_array($status, ['pending', 'repair'])) $labelClass = 'warning';
                  elseif (in_array($status, ['inactive', 'damaged', 'disposed'])) $labelClass = 'danger';
                ?>
                <tr>
                  <td><?php echo (int)$row['id']; ?></td>
                  <td><?php echo htmlspecialchars($row['asset_code'] ?? '-'); ?></td>
                  <td><?php echo htmlspecialchars($row['asset_name'] ?? '-'); ?></td>
                  <td><?php echo htmlspecialchars($row['category_name'] ?? '-'); ?></td>
                  <td><?php echo htmlspecialchars($row['business_unit'] ?? '-'); ?></td>
                  <td><?php echo number_format((float)($row['purchase_price'] ?? 0), 2); ?></td>
                  <td>
                    <span class="label label-<?php echo $labelClass; ?>">
                      <?php echo htmlspecialchars(ucfirst($row['status'] ?? 'N/A')); ?>
                    </span>
                  </td>
                  <td>
                    <a href="asset_view.php?id=<?php echo (int)$row['id']; ?>" class="btn btn-info btn-xs" title="View">
                      <i class="fa fa-eye"></i>
                    </a>
                    <a href="asset_edit.php?id=<?php echo (int)$row['id']; ?>" class="btn btn-warning btn-xs" title="Edit">
                      <i class="fa fa-edit"></i>
                    </a>
                    <form action="asset_delete.php" method="POST" style="display:inline-block; margin:0;">
                      <input type="hidden" name="id" value="<?php echo (int)$row['id']; ?>">
                      <button type="submit" class="btn btn-danger btn-xs" title="Delete"
                        onclick="return confirm('Una uhakika unataka kufuta asset hii?');">
                        <i class="fa fa-trash"></i>
                      </button>
                    </form>
                  </td>
                </tr>
              <?php endforeach; ?>
            <?php else: ?>
              <tr><td colspan="8" class="text-center">No records found</td></tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </section>
</div>

<script>
$(function () {
  if ($.fn.DataTable) {
    $('#assetsTable').DataTable({
      responsive: true,
      autoWidth: false
    });
  }
});
</script>

<?php include "../includes/footer.php"; ?>
