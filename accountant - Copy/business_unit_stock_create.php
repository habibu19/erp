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

$pageTitle = "Add Business Unit Stock";
$error = '';
$stockId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($stockId > 0) {
    $stmt = $pdo->prepare("SELECT * FROM business_unit_stock WHERE id = ? LIMIT 1");
    $stmt->execute([$stockId]);
    $selectedRow = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$selectedRow) {
        flash('error', 'Business unit stock record not found.');
        header('Location: business_unit_stock.php');
        exit;
    }
    $rows = [$selectedRow];
} else {
    $rows = $pdo->query("SELECT * FROM business_unit_stock ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
}

$form = [];
foreach ($rows as $row) {
    $form[$row['id']] = '';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $updates = $_POST['quantities'] ?? [];

    foreach ($rows as $row) {
        $value = trim($updates[$row['id']] ?? '');
        if ($value === '' || !ctype_digit($value) || (int)$value < 1) {
            $error = 'Weka idadi sahihi ya stock unayotaka kuongeza kwa kila business unit.';
            break;
        }
        $form[$row['id']] = $value;
    }

    if ($error === '') {
        $stmt = $pdo->prepare("UPDATE business_unit_stock SET total = total + ? WHERE id = ?");
        foreach ($rows as $row) {
            $stmt->execute([
                (int)$form[$row['id']],
                (int)$row['id']
            ]);
        }

        flash('success', 'Business unit stock added successfully.');
        header('Location: business_unit_stock.php');
        exit;
    }
}

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper">
  <section class="content-header"><h1>Add Business Unit Stock</h1></section>
  <section class="content">
    <?php if ($error): ?><div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div><?php endif; ?>
    <div class="box box-primary">
      <form method="post">
        <div class="box-body">
          <div class="row">
            <?php foreach ($rows as $row): ?>
              <div class="col-md-6">
                <div class="form-group">
                  <label><?php echo htmlspecialchars($row['business_unit']); ?> Current Total</label>
                  <input type="text" class="form-control" value="<?php echo number_format((int)$row['total']); ?>" readonly>
                </div>
              </div>
              <div class="col-md-6">
                <div class="form-group">
                  <label><?php echo htmlspecialchars($row['business_unit']); ?> Quantity to Add</label>
                  <input type="number" name="quantities[<?php echo (int)$row['id']; ?>]" min="1" class="form-control" value="<?php echo htmlspecialchars($form[$row['id']] ?? ''); ?>" required>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
        <div class="box-footer">
          <button type="submit" class="btn btn-success"><i class="fa fa-plus"></i> Add Stock</button>
          <a href="business_unit_stock.php" class="btn btn-default">Back</a>
        </div>
      </form>
    </div>
  </section>
</div>
<?php include "../includes/footer.php"; ?>
