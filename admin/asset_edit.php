<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";
require_once "../includes/functions.php";

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($id <= 0) {
    die("Invalid asset ID");
}

$stmt = $pdo->prepare("SELECT * FROM assets WHERE id = ?");
$stmt->execute([$id]);
$row = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$row) {
    die("Asset not found");
}

$pageTitle = "Edit Asset";
$success = function_exists('flash') ? flash('success') : null;
$error   = function_exists('flash') ? flash('error') : null;

$categories = [];
try {
    $categories = $pdo->query("SELECT id, category_name FROM asset_categories ORDER BY category_name ASC")->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $categories = [];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $asset_code = trim($_POST['asset_code'] ?? '');
    $asset_name = trim($_POST['asset_name'] ?? '');
    $asset_category_id = !empty($_POST['asset_category_id']) ? (int)$_POST['asset_category_id'] : null;
    $business_unit = trim($_POST['business_unit'] ?? '');
    $purchase_price = (float)($_POST['purchase_price'] ?? 0);
    $status = trim($_POST['status'] ?? 'active');
    $description = trim($_POST['description'] ?? '');
    $purchase_date = trim($_POST['purchase_date'] ?? '');
    $serial_no = trim($_POST['serial_no'] ?? '');

    if ($asset_code === '' || $asset_name === '') {
        $error = "Asset code and asset name are required.";
    } else {
        $update = $pdo->prepare("
            UPDATE assets SET
                asset_code = ?,
                asset_name = ?,
                asset_category_id = ?,
                business_unit = ?,
                purchase_price = ?,
                status = ?,
                description = ?,
                purchase_date = ?,
                serial_no = ?
            WHERE id = ?
        ");

        $update->execute([
            $asset_code,
            $asset_name,
            $asset_category_id,
            $business_unit,
            $purchase_price,
            $status,
            $description !== '' ? $description : null,
            $purchase_date !== '' ? $purchase_date : null,
            $serial_no !== '' ? $serial_no : null,
            $id
        ]);

        if (function_exists('logActivity')) {
            $uid = $_SESSION['user']['id'] ?? ($_SESSION['user_id'] ?? null);
            logActivity($pdo, $uid, 'update', 'Updated asset: ' . $asset_name . ' (ID: ' . $id . ')');
        }

        if (function_exists('flash')) {
            flash('success', 'Asset updated successfully.');
        }
        header("Location: assets.php");
        exit;
    }
}

include "../includes/header.php";
include "../includes/sidebar.php";
?>

<div class="content-wrapper">
  <section class="content-header">
    <h1>Edit Asset</h1>
    <ol class="breadcrumb">
      <li><a href="../dashboard.php"><i class="fa fa-dashboard"></i> Home</a></li>
      <li><a href="assets.php">Assets</a></li>
      <li class="active">Edit</li>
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

    <div class="box box-warning">
      <div class="box-header with-border">
        <h3 class="box-title">Update Asset Information</h3>
      </div>

      <form method="POST">
        <div class="box-body">
          <div class="row">
            <div class="col-md-6">
              <div class="form-group">
                <label>Asset Code <span class="text-danger">*</span></label>
                <input type="text" name="asset_code" class="form-control"
                  value="<?php echo htmlspecialchars($row['asset_code'] ?? ''); ?>" required>
              </div>
            </div>

            <div class="col-md-6">
              <div class="form-group">
                <label>Asset Name <span class="text-danger">*</span></label>
                <input type="text" name="asset_name" class="form-control"
                  value="<?php echo htmlspecialchars($row['asset_name'] ?? ''); ?>" required>
              </div>
            </div>

            <div class="col-md-6">
              <div class="form-group">
                <label>Category</label>
                <select name="asset_category_id" class="form-control">
                  <option value="">Select category</option>
                  <?php foreach ($categories as $cat): ?>
                    <option value="<?php echo (int)$cat['id']; ?>"
                      <?php echo ((int)($row['asset_category_id'] ?? 0) === (int)$cat['id']) ? 'selected' : ''; ?>>
                      <?php echo htmlspecialchars($cat['category_name']); ?>
                    </option>
                  <?php endforeach; ?>
                </select>
              </div>
            </div>

            <div class="col-md-6">
              <div class="form-group">
                <label>Business Unit</label>
                <input type="text" name="business_unit" class="form-control"
                  value="<?php echo htmlspecialchars($row['business_unit'] ?? ''); ?>">
              </div>
            </div>

            <div class="col-md-6">
              <div class="form-group">
                <label>Purchase Price</label>
                <input type="number" step="0.01" min="0" name="purchase_price" class="form-control"
                  value="<?php echo htmlspecialchars((string)($row['purchase_price'] ?? 0)); ?>">
              </div>
            </div>

            <div class="col-md-6">
              <div class="form-group">
                <label>Status</label>
                <select name="status" class="form-control">
                  <?php
                  $statuses = ['active', 'available', 'good', 'pending', 'repair', 'inactive', 'damaged', 'disposed'];
                  $currentStatus = strtolower((string)($row['status'] ?? 'active'));
                  foreach ($statuses as $st):
                  ?>
                    <option value="<?php echo $st; ?>" <?php echo $currentStatus === $st ? 'selected' : ''; ?>>
                      <?php echo ucfirst($st); ?>
                    </option>
                  <?php endforeach; ?>
                </select>
              </div>
            </div>

            <div class="col-md-6">
              <div class="form-group">
                <label>Purchase Date</label>
                <input type="date" name="purchase_date" class="form-control"
                  value="<?php echo htmlspecialchars($row['purchase_date'] ?? ''); ?>">
              </div>
            </div>

            <div class="col-md-6">
              <div class="form-group">
                <label>Serial Number</label>
                <input type="text" name="serial_no" class="form-control"
                  value="<?php echo htmlspecialchars($row['serial_no'] ?? ''); ?>">
              </div>
            </div>

            <div class="col-md-12">
              <div class="form-group">
                <label>Description</label>
                <textarea name="description" class="form-control" rows="4"><?php echo htmlspecialchars($row['description'] ?? ''); ?></textarea>
              </div>
            </div>
          </div>
        </div>

        <div class="box-footer">
          <button type="submit" class="btn btn-success">
            <i class="fa fa-save"></i> Update Asset
          </button>
          <a href="asset_view.php?id=<?php echo (int)$id; ?>" class="btn btn-info">
            <i class="fa fa-eye"></i> View
          </a>
          <a href="assets.php" class="btn btn-default">
            <i class="fa fa-arrow-left"></i> Back
          </a>
        </div>
      </form>
    </div>
  </section>
</div>

<?php include "../includes/footer.php"; ?>
