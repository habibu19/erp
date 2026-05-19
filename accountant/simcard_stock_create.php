<?php
require_once "../includes/auth.php";
requireRole(['accountant']);
require_once "../config/db.php";
require_once __DIR__ . "/includes/stock_helpers.php";

ensureAccountantStockTables($pdo);

$pdo->exec("CREATE TABLE IF NOT EXISTS stock_activity (
    id INT AUTO_INCREMENT PRIMARY KEY,
    stock_type VARCHAR(50) NOT NULL,
    stock_id INT NULL,
    business_unit VARCHAR(50) NULL,
    quantity_added INT NOT NULL DEFAULT 0,
    old_total INT NOT NULL DEFAULT 0,
    new_total INT NOT NULL DEFAULT 0,
    activity_date DATETIME NOT NULL,
    created_by INT NULL,
    note VARCHAR(255) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$pageTitle = "Add SIM Card Stock";
$error = '';

$row = $pdo->query("SELECT * FROM simcard_stock ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);

if (!$row) {
    $pdo->exec("INSERT INTO simcard_stock (total) VALUES (0)");
    $row = $pdo->query("SELECT * FROM simcard_stock ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
}

$currentTotal = (int)($row['total'] ?? 0);

$form = [
    'quantity' => '',
    'activity_date' => date('Y-m-d\TH:i')
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $form['quantity'] = trim($_POST['quantity'] ?? '');
    $form['activity_date'] = trim($_POST['activity_date'] ?? '');

    if ($form['activity_date'] === '') {
        $error = 'Chagua tarehe ya stock activity.';
    } elseif (strtotime($form['activity_date']) === false) {
        $error = 'Tarehe uliyochagua sio sahihi.';
    } elseif ($form['quantity'] === '' || !ctype_digit($form['quantity']) || (int)$form['quantity'] < 1) {
        $error = 'Weka idadi sahihi ya SIM card unazoongeza.';
    } else {
        try {
            $pdo->beginTransaction();

            $selectStock = $pdo->prepare("SELECT * FROM simcard_stock WHERE id = ? FOR UPDATE");
            $selectStock->execute([(int)$row['id']]);
            $currentRow = $selectStock->fetch(PDO::FETCH_ASSOC);

            if (!$currentRow) {
                throw new Exception("SIM card stock record not found.");
            }

            $addQty = (int)$form['quantity'];
            $oldTotal = (int)$currentRow['total'];
            $newTotal = $oldTotal + $addQty;
            $activityDate = date('Y-m-d H:i:s', strtotime($form['activity_date']));

            $stmt = $pdo->prepare("UPDATE simcard_stock SET total = ? WHERE id = ?");
            $stmt->execute([
                $newTotal,
                (int)$currentRow['id']
            ]);

            $insertActivity = $pdo->prepare("
                INSERT INTO stock_activity 
                (stock_type, stock_id, business_unit, quantity_added, old_total, new_total, activity_date, created_by, note)
                VALUES 
                ('simcard', ?, NULL, ?, ?, ?, ?, ?, ?)
            ");

            $insertActivity->execute([
                (int)$currentRow['id'],
                $addQty,
                $oldTotal,
                $newTotal,
                $activityDate,
                $_SESSION['user_id'] ?? null,
                'SIM card stock added manually'
            ]);

            $pdo->commit();

            flash('success', 'SIM card stock added successfully. New total: ' . number_format($newTotal));
            header('Location: simcard_stock.php');
            exit;

        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            $error = 'Failed to add SIM card stock: ' . $e->getMessage();
        }
    }
}

$activities = $pdo->query("
    SELECT *
    FROM stock_activity
    WHERE stock_type = 'simcard'
    ORDER BY activity_date DESC, id DESC
    LIMIT 20
")->fetchAll(PDO::FETCH_ASSOC);

include "../includes/header.php";
include "../includes/sidebar.php";
?>

<div class="content-wrapper">
  <section class="content-header">
    <h1>Add SIM Card Stock</h1>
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
              value="<?php echo htmlspecialchars($form['activity_date']); ?>"
              required
            >
          </div>

          <div class="row">
            <div class="col-md-6">
              <div class="form-group">
                <label>Current Total</label>
                <input type="text" class="form-control" value="<?php echo number_format($currentTotal); ?>" readonly>
              </div>
            </div>

            <div class="col-md-6">
              <div class="form-group">
                <label>Quantity to Add</label>
                <input 
                  type="number" 
                  name="quantity" 
                  min="1" 
                  class="form-control" 
                  value="<?php echo htmlspecialchars($form['quantity']); ?>" 
                  required
                >
              </div>
            </div>
          </div>
        </div>

        <div class="box-footer">
          <button type="submit" class="btn btn-success">
            <i class="fa fa-plus"></i> Add Stock
          </button>
          <a href="simcard_stock.php" class="btn btn-default">Back</a>
        </div>
      </form>
    </div>

    <div class="box box-info">
      <div class="box-header with-border">
        <h3 class="box-title">Recent SIM Card Stock Activity</h3>
      </div>

      <div class="box-body table-responsive">
        <table class="table table-bordered table-striped">
          <thead>
            <tr>
              <th>#</th>
              <th>Date</th>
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
                  <td><?php echo number_format((int)$activity['quantity_added']); ?></td>
                  <td><?php echo number_format((int)$activity['old_total']); ?></td>
                  <td><?php echo number_format((int)$activity['new_total']); ?></td>
                  <td><?php echo htmlspecialchars($activity['note']); ?></td>
                </tr>
              <?php endforeach; ?>
            <?php else: ?>
              <tr>
                <td colspan="6" class="text-center">No SIM card stock activity found.</td>
              </tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

  </section>
</div>

<?php include "../includes/footer.php"; ?>