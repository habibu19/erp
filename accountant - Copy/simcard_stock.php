<?php
require_once "../includes/auth.php";
requireRole(['accountant']);
require_once "../config/db.php";
require_once __DIR__ . "/includes/stock_helpers.php";

ensureAccountantStockTables($pdo);

$pageTitle = "SIM Card Stock";
$success = flash('success');
$error = flash('error');

$row = $pdo->query("SELECT * FROM simcard_stock ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$totalQty = (int)($row['total'] ?? 0);

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper">
  <section class="content-header">
    <h1>SIM Card Stock</h1>
    <ol class="breadcrumb">
      <li><a href="index.php"><i class="fa fa-dashboard"></i> Dashboard</a></li>
      <li class="active">SIM Card Stock</li>
    </ol>
  </section>

  <section class="content">
    <?php if ($success): ?><div class="alert alert-success"><?php echo htmlspecialchars($success); ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div><?php endif; ?>

    <div class="row">
      <div class="col-md-6 col-sm-6 col-xs-12">
        <div class="info-box bg-aqua">
          <span class="info-box-icon"><i class="fa fa-signal"></i></span>
          <div class="info-box-content">
            <span class="info-box-text">Total SIM Cards</span>
            <span class="info-box-number"><?php echo number_format($totalQty); ?></span>
          </div>
        </div>
      </div>
    </div>

    <div class="box box-primary">
      <div class="box-header with-border">
        <h3 class="box-title">SIM Card Stock Summary</h3>
        <div class="box-tools pull-right">
          <a href="simcard_stock_create.php" class="btn btn-success btn-sm"><i class="fa fa-plus"></i> Add SIM Cards</a>
        </div>
      </div>
      <div class="box-body table-responsive">
        <table class="table table-bordered table-striped">
          <thead>
            <tr>
              <th>ID</th>
              <th>Total</th>
            </tr>
          </thead>
          <tbody>
            <tr>
              <td><?php echo (int)($row['id'] ?? 1); ?></td>
              <td><?php echo number_format($totalQty); ?></td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>
  </section>
</div>
<?php include "../includes/footer.php"; ?>
