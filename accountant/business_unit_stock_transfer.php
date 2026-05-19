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
    note VARCHAR(255) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$pageTitle = "Transfer Business Unit Stock";
$error = '';

$units = $pdo->query("SELECT * FROM business_unit_stock ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);

$form = [
    'from_stock_id' => '',
    'to_stock_id' => '',
    'quantity' => '',
    'activity_date' => date('Y-m-d\TH:i'),
    'note' => ''
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $form['from_stock_id'] = trim($_POST['from_stock_id'] ?? '');
    $form['to_stock_id'] = trim($_POST['to_stock_id'] ?? '');
    $form['quantity'] = trim($_POST['quantity'] ?? '');
    $form['activity_date'] = trim($_POST['activity_date'] ?? '');
    $form['note'] = trim($_POST['note'] ?? '');

    if ($form['from_stock_id'] === '' || $form['to_stock_id'] === '') {
        $error = "Chagua unit ya kutoa na unit ya kupeleka.";
    } elseif ((int)$form['from_stock_id'] === (int)$form['to_stock_id']) {
        $error = "Huwezi ku-transfer kwenda unit hiyo hiyo.";
    } elseif ($form['quantity'] === '' || !ctype_digit($form['quantity']) || (int)$form['quantity'] < 1) {
        $error = "Weka quantity sahihi.";
    } elseif ($form['activity_date'] === '' || strtotime($form['activity_date']) === false) {
        $error = "Chagua tarehe sahihi.";
    } else {
        try {
            $pdo->beginTransaction();

            $qty = (int)$form['quantity'];
            $activityDate = date('Y-m-d H:i:s', strtotime($form['activity_date']));
            $userId = $_SESSION['user_id'] ?? null;

            $select = $pdo->prepare("SELECT * FROM business_unit_stock WHERE id = ? FOR UPDATE");

            $select->execute([(int)$form['from_stock_id']]);
            $from = $select->fetch(PDO::FETCH_ASSOC);

            $select->execute([(int)$form['to_stock_id']]);
            $to = $select->fetch(PDO::FETCH_ASSOC);

            if (!$from || !$to) {
                throw new Exception("Business unit stock record not found.");
            }

            $fromOld = (int)$from['total'];
            $toOld = (int)$to['total'];

            if ($fromOld < $qty) {
                throw new Exception("Stock haitoshi kwenye " . $from['business_unit'] . ". Available: " . number_format($fromOld));
            }

            $fromNew = $fromOld - $qty;
            $toNew = $toOld + $qty;

            $update = $pdo->prepare("UPDATE business_unit_stock SET total = ? WHERE id = ?");
            $update->execute([$fromNew, (int)$from['id']]);
            $update->execute([$toNew, (int)$to['id']]);

            $insertActivity = $pdo->prepare("
                INSERT INTO stock_activity
                (stock_type, stock_id, business_unit, quantity_added, old_total, new_total, activity_date, created_by, note)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");

            $note = $form['note'] !== '' ? $form['note'] : 'Business unit stock transfer';

            $insertActivity->execute([
                'business_unit',
                (int)$from['id'],
                $from['business_unit'],
                -$qty,
                $fromOld,
                $fromNew,
                $activityDate,
                $userId,
                'Transfer OUT to ' . $to['business_unit'] . ' - ' . $note
            ]);

            $insertActivity->execute([
                'business_unit',
                (int)$to['id'],
                $to['business_unit'],
                $qty,
                $toOld,
                $toNew,
                $activityDate,
                $userId,
                'Transfer IN from ' . $from['business_unit'] . ' - ' . $note
            ]);

            $pdo->commit();

            flash('success', 'Stock transferred successfully and activity saved.');
            header("Location: business_unit_stock_transfer.php");
            exit;

        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            $error = $e->getMessage();
        }
    }
}

$activities = $pdo->query("
    SELECT *
    FROM stock_activity
    WHERE stock_type IN (
        'business_unit',
        'business_unit',
        'business_unit'
    )
    ORDER BY activity_date DESC, id DESC
    LIMIT 100
")->fetchAll(PDO::FETCH_ASSOC);

include "../includes/header.php";
include "../includes/sidebar.php";
?>

<div class="content-wrapper">
  <section class="content-header">
    <h1>Transfer Business Unit Stock</h1>
  </section>

  <section class="content">

    <?php if ($error): ?>
      <div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div>
    <?php endif; ?>

    <div class="box box-primary">
      <form method="post">
        <div class="box-body">

          <div class="row">
            <div class="col-md-6">
              <div class="form-group">
                <label>Transfer From</label>
                <select name="from_stock_id" class="form-control" required>
                  <option value="">-- Select From Unit --</option>
                  <?php foreach ($units as $unit): ?>
                    <option value="<?php echo (int)$unit['id']; ?>" <?php echo ((string)$form['from_stock_id'] === (string)$unit['id']) ? 'selected' : ''; ?>>
                      <?php echo htmlspecialchars($unit['business_unit']); ?> - Current: <?php echo number_format((int)$unit['total']); ?>
                    </option>
                  <?php endforeach; ?>
                </select>
              </div>
            </div>

            <div class="col-md-6">
              <div class="form-group">
                <label>Transfer To</label>
                <select name="to_stock_id" class="form-control" required>
                  <option value="">-- Select To Unit --</option>
                  <?php foreach ($units as $unit): ?>
                    <option value="<?php echo (int)$unit['id']; ?>" <?php echo ((string)$form['to_stock_id'] === (string)$unit['id']) ? 'selected' : ''; ?>>
                      <?php echo htmlspecialchars($unit['business_unit']); ?> - Current: <?php echo number_format((int)$unit['total']); ?>
                    </option>
                  <?php endforeach; ?>
                </select>
              </div>
            </div>
          </div>

          <div class="form-group">
            <label>Quantity to Transfer</label>
            <input type="number" name="quantity" min="1" class="form-control" value="<?php echo htmlspecialchars($form['quantity']); ?>" required>
          </div>

          <div class="form-group">
            <label>Transfer Date</label>
            <input type="datetime-local" name="activity_date" class="form-control" value="<?php echo htmlspecialchars($form['activity_date']); ?>" required>
          </div>

          <div class="form-group">
            <label>Note</label>
            <textarea name="note" class="form-control" rows="3"><?php echo htmlspecialchars($form['note']); ?></textarea>
          </div>

        </div>

        <div class="box-footer">
          <button type="submit" class="btn btn-warning">
            <i class="fa fa-exchange"></i> Transfer Stock
          </button>

          <a href="business_unit_stock.php" class="btn btn-default">
            Back
          </a>
        </div>
      </form>
    </div>

    <div class="box box-info">
      <div class="box-header with-border">
        <h3 class="box-title">Business Unit Stock Activity</h3>
      </div>

      <div class="box-body table-responsive">
        <table class="table table-bordered table-striped">
          <thead>
            <tr>
              <th>#</th>
              <th>Date</th>
              <th>Type</th>
              <th>Business Unit</th>
              <th>Quantity</th>
              <th>Old Total</th>
              <th>New Total</th>
              <th>Note</th>
            </tr>
          </thead>
          <tbody>
            <?php if ($activities): ?>
              <?php foreach ($activities as $index => $activity): ?>
                <tr>
                  <td><?php echo $index + 1; ?></td>
                  <td><?php echo htmlspecialchars($activity['activity_date']); ?></td>

                  <td>
                    <?php if ($activity['stock_type'] === 'business_unit'): ?>
                      <span class="label label-danger">TRANSFER OUT</span>
                    <?php elseif ($activity['stock_type'] === 'business_unit'): ?>
                      <span class="label label-success">TRANSFER IN</span>
                    <?php else: ?>
                      <span class="label label-primary">ADD STOCK</span>
                    <?php endif; ?>
                  </td>

                  <td><?php echo htmlspecialchars($activity['business_unit']); ?></td>

                  <td>
                    <?php
                      $qty = (int)$activity['quantity_added'];
                      echo $qty > 0 ? '+' . number_format($qty) : number_format($qty);
                    ?>
                  </td>

                  <td><?php echo number_format((int)$activity['old_total']); ?></td>
                  <td><?php echo number_format((int)$activity['new_total']); ?></td>
                  <td><?php echo htmlspecialchars($activity['note']); ?></td>
                </tr>
              <?php endforeach; ?>
            <?php else: ?>
              <tr>
                <td colspan="8" class="text-center">No stock activity found.</td>
              </tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

  </section>
</div>

<?php include "../includes/footer.php"; ?>