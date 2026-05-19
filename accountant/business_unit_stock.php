<?php
require_once "../includes/auth.php";
requireRole(['accountant']);
require_once "../config/db.php";

$stockHelperPaths = [
    __DIR__ . "/stock_helpers.php",
    __DIR__ . "/includes/stock_helpers.php",
    dirname(__DIR__) . "/accountant/stock_helpers.php",
    dirname(__DIR__) . "/accountant/includes/stock_helpers.php",
];

$stockHelperLoaded = false;
foreach ($stockHelperPaths as $stockHelperPath) {
    if (file_exists($stockHelperPath)) {
        require_once $stockHelperPath;
        $stockHelperLoaded = true;
        break;
    }
}

if (!$stockHelperLoaded) {
    function ensureAccountantStockTables(PDO $pdo)
    {
        $pdo->exec("CREATE TABLE IF NOT EXISTS simcard_stock (
            id INT AUTO_INCREMENT PRIMARY KEY,
            total INT NOT NULL DEFAULT 0
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $pdo->exec("CREATE TABLE IF NOT EXISTS business_unit_stock (
            id INT AUTO_INCREMENT PRIMARY KEY,
            business_unit VARCHAR(50) NOT NULL,
            total INT NOT NULL DEFAULT 0
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $exists = $pdo->query("SELECT COUNT(*) FROM simcard_stock")->fetchColumn();
        if ((int)$exists === 0) {
            $pdo->exec("INSERT INTO simcard_stock (total) VALUES (0)");
        }

        $stmt = $pdo->prepare("SELECT COUNT(*) FROM business_unit_stock WHERE business_unit = ?");
        foreach (["Lesotech", "Personal"] as $unit) {
            $stmt->execute([$unit]);
            if ((int)$stmt->fetchColumn() === 0) {
                $insert = $pdo->prepare("INSERT INTO business_unit_stock (business_unit, total) VALUES (?, 0)");
                $insert->execute([$unit]);
            }
        }
    }
}

ensureAccountantStockTables($pdo);

$pageTitle = "Business Unit Stock";
$success = flash('success');
$error = flash('error');

$rows = $pdo->query("SELECT * FROM business_unit_stock ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);

$totalAll = 0;
foreach ($rows as $r) {
    $totalAll += (int)$r['total'];
}

include "../includes/header.php";
include "../includes/sidebar.php";
?>

<div class="content-wrapper">
  <section class="content-header">
    <h1>Business Unit Stock</h1>
    <ol class="breadcrumb">
      <li>
        <a href="index.php">
          <i class="fa fa-dashboard"></i> Dashboard
        </a>
      </li>
      <li class="active">Business Unit Stock</li>
    </ol>
  </section>

  <section class="content">
    <?php if ($success): ?>
      <div class="alert alert-success">
        <?php echo htmlspecialchars($success); ?>
      </div>
    <?php endif; ?>

    <?php if ($error): ?>
      <div class="alert alert-danger">
        <?php echo htmlspecialchars($error); ?>
      </div>
    <?php endif; ?>

    <div class="row">
      <div class="col-md-4 col-sm-6 col-xs-12">
        <div class="info-box bg-aqua">
          <span class="info-box-icon">
            <i class="fa fa-cubes"></i>
          </span>
          <div class="info-box-content">
            <span class="info-box-text">Total Stock</span>
            <span class="info-box-number">
              <?php echo number_format($totalAll); ?>
            </span>
          </div>
        </div>
      </div>

      <?php foreach ($rows as $row): ?>
        <div class="col-md-4 col-sm-6 col-xs-12">
          <div class="info-box <?php echo $row['business_unit'] === 'Personal' ? 'bg-yellow' : 'bg-green'; ?>">
            <span class="info-box-icon">
              <i class="fa <?php echo $row['business_unit'] === 'Personal' ? 'fa-user' : 'fa-building'; ?>"></i>
            </span>
            <div class="info-box-content">
              <span class="info-box-text">
                <?php echo htmlspecialchars($row['business_unit']); ?>
              </span>
              <span class="info-box-number">
                <?php echo number_format((int)$row['total']); ?>
              </span>
            </div>
          </div>
        </div>
      <?php endforeach; ?>
    </div>

    <div class="box box-primary">
      <div class="box-header with-border">
        <h3 class="box-title">Business Unit Totals</h3>

        <div class="box-tools pull-right">
          <a href="business_unit_stock_create.php" class="btn btn-success btn-sm">
            <i class="fa fa-plus"></i> Add Stock
          </a>

          <a href="business_unit_stock_transfer.php" class="btn btn-warning btn-sm">
            <i class="fa fa-exchange"></i> Transfer Stock
          </a>
        </div>
      </div>

      <div class="box-body table-responsive">
        <table class="table table-bordered table-striped">
          <thead>
            <tr>
              <th>ID</th>
              <th>Business Unit</th>
              <th>Total</th>
              <th>Action</th>
            </tr>
          </thead>

          <tbody>
            <?php if ($rows): ?>
              <?php foreach ($rows as $row): ?>
                <tr>
                  <td><?php echo (int)$row['id']; ?></td>
                  <td><?php echo htmlspecialchars($row['business_unit']); ?></td>
                  <td><?php echo number_format((int)$row['total']); ?></td>
                  <td>
                    <a href="business_unit_stock_create.php?id=<?php echo (int)$row['id']; ?>" class="btn btn-success btn-xs">
                      <i class="fa fa-plus"></i> Add Device Number
                    </a>
                  </td>
                </tr>
              <?php endforeach; ?>
            <?php else: ?>
              <tr>
                <td colspan="4" class="text-center">
                  No business unit stock found.
                </td>
              </tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </section>
</div>

<?php include "../includes/footer.php"; ?>