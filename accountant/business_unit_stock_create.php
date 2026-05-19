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

$pdo->exec("CREATE TABLE IF NOT EXISTS stock_activity (
    id INT AUTO_INCREMENT PRIMARY KEY,
    stock_type VARCHAR(50) NOT NULL DEFAULT 'business_unit',
    stock_id INT NULL,
    business_unit VARCHAR(50) NULL,
    quantity_added INT NOT NULL DEFAULT 0,
    old_total INT NOT NULL DEFAULT 0,
    new_total INT NOT NULL DEFAULT 0,
    activity_date DATETIME NOT NULL,
    created_by INT NULL,
    note VARCHAR(255) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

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

$activityDateValue = date('Y-m-d\TH:i');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $updates = $_POST['quantities'] ?? [];
    $activityDateInput = trim($_POST['activity_date'] ?? '');

    if ($activityDateInput === '') {
        $error = 'Chagua tarehe ya stock activity.';
    } else {
        $timestamp = strtotime($activityDateInput);
        if ($timestamp === false) {
            $error = 'Tarehe uliyochagua sio sahihi.';
        } else {
            $activityDateValue = date('Y-m-d\TH:i', $timestamp);
            $activityDate = date('Y-m-d H:i:s', $timestamp);
        }
    }

    if ($error === '') {
        foreach ($rows as $row) {
            $value = trim($updates[$row['id']] ?? '');

            if ($value === '' || !ctype_digit($value) || (int)$value < 1) {
                $error = 'Weka idadi sahihi ya stock unayotaka kuongeza kwa kila business unit.';
                break;
            }

            $form[$row['id']] = $value;
        }
    }

    if ($error === '') {
        try {
            $pdo->beginTransaction();

            $selectStock = $pdo->prepare("SELECT * FROM business_unit_stock WHERE id = ? FOR UPDATE");
            $updateStock = $pdo->prepare("UPDATE business_unit_stock SET total = ? WHERE id = ?");

            $insertActivity = $pdo->prepare("
                INSERT INTO stock_activity 
                (stock_type, stock_id, business_unit, quantity_added, old_total, new_total, activity_date, created_by, note)
                VALUES 
                ('business_unit', ?, ?, ?, ?, ?, ?, ?, ?)
            ");

            foreach ($rows as $row) {
                $selectStock->execute([(int)$row['id']]);
                $currentStock = $selectStock->fetch(PDO::FETCH_ASSOC);

                if (!$currentStock) {
                    throw new Exception("Stock record not found.");
                }

                $qtyAdded = (int)$form[$row['id']];
                $oldTotal = (int)$currentStock['total'];
                $newTotal = $oldTotal + $qtyAdded;
                $businessUnit = $currentStock['business_unit'];

                $updateStock->execute([
                    $newTotal,
                    (int)$currentStock['id']
                ]);

                $insertActivity->execute([
                    (int)$currentStock['id'],
                    $businessUnit,
                    $qtyAdded,
                    $oldTotal,
                    $newTotal,
                    $activityDate,
                    $_SESSION['user_id'] ?? null,
                    'Stock added manually'
                ]);
            }

            $pdo->commit();

            flash('success', 'Business unit stock added successfully and activity saved.');
            header('Location: business_unit_stock.php');
            exit;

        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            $error = 'Failed to add stock: ' . $e->getMessage();
        }
    }
}

$activities = $pdo->query("
    SELECT * 
    FROM stock_activity 
    WHERE stock_type = 'business_unit'
    ORDER BY activity_date DESC, id DESC 
    LIMIT 20
")->fetchAll(PDO::FETCH_ASSOC);

include "../includes/header.php";
include "../includes/sidebar.php";
?>

<div class="content-wrapper">
  <section class="content-header">
    <h1>Add Business Unit Stock</h1>
  </section>

  <section class="content">
    <?php if ($error): ?>
      <div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div>
    <?php endif; ?>

    <div class="box box-primary">
      <form method="post">
        <div class="box-body">

          <div class="form-group">
            <label>Select Stock Activity Date</label>
            <input 
              type="datetime-local" 
              name="activity_date" 
              class="form-control" 
              value="<?php echo htmlspecialchars($activityDateValue); ?>" 
              required
            >
          </div>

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
                  <input 
                    type="number" 
                    name="quantities[<?php echo (int)$row['id']; ?>]" 
                    min="1" 
                    class="form-control" 
                    value="<?php echo htmlspecialchars($form[$row['id']] ?? ''); ?>" 
                    required
                  >
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        </div>

        <div class="box-footer">
          <button type="submit" class="btn btn-success">
            <i class="fa fa-plus"></i> Add Stock
          </button>
          <a href="business_unit_stock.php" class="btn btn-default">Back</a>
        </div>
      </form>
    </div>

    <div class="box box-info">
      <div class="box-header with-border">
        <h3 class="box-title">Recent Stock Activity</h3>
      </div>

      <div class="box-body table-responsive">
        <table class="table table-bordered table-striped">
          <thead>
            <tr>
              <th>#</th>
              <th>Date</th>
              <th>Business Unit</th>
              <th>Qty Added</th>
              <th>Old Total</th>
              <th>New Total</th>
              <th>Note</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!empty($activities)): ?>
              <?php foreach ($activities as $index => $activity): ?>
                <tr>
                  <td><?php echo $index + 1; ?></td>
                  <td><?php echo htmlspecialchars($activity['activity_date']); ?></td>
                  <td><?php echo htmlspecialchars($activity['business_unit']); ?></td>
                  <td><?php echo number_format((int)$activity['quantity_added']); ?></td>
                  <td><?php echo number_format((int)$activity['old_total']); ?></td>
                  <td><?php echo number_format((int)$activity['new_total']); ?></td>
                  <td><?php echo htmlspecialchars($activity['note']); ?></td>
                </tr>
              <?php endforeach; ?>
            <?php else: ?>
              <tr>
                <td colspan="7" class="text-center">No stock activity found.</td>
              </tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

  </section>
</div>

<?php include "../includes/footer.php"; ?>