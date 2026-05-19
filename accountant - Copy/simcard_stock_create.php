<?php
require_once "../includes/auth.php";
requireRole(['accountant']);
require_once "../config/db.php";
require_once __DIR__ . "/includes/stock_helpers.php";

ensureAccountantStockTables($pdo);

$pageTitle = "Add SIM Card Stock";
$error = '';
$row = $pdo->query("SELECT * FROM simcard_stock ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$currentTotal = (int)($row['total'] ?? 0);
$form = [
    'quantity' => ''
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $form['quantity'] = trim($_POST['quantity'] ?? '');

    if ($form['quantity'] === '' || !ctype_digit($form['quantity'])) {
        $error = 'Weka idadi sahihi ya SIM card unazoongeza.';
    } else {
        $addQty = (int)$form['quantity'];
        $newTotal = $currentTotal + $addQty;

        $stmt = $pdo->prepare("UPDATE simcard_stock SET total = ? WHERE id = ?");
        $stmt->execute([
            $newTotal,
            (int)$row['id']
        ]);

        flash('success', 'SIM card stock added successfully. New total: ' . number_format($newTotal));
        header('Location: simcard_stock.php');
        exit;
    }
}

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper">
  <section class="content-header"><h1>Add SIM Card Stock</h1></section>
  <section class="content">
    <?php if ($error): ?><div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div><?php endif; ?>
    <div class="box box-primary">
      <form method="post">
        <div class="box-body">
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
                <input type="number" name="quantity" min="1" class="form-control" value="<?php echo htmlspecialchars($form['quantity']); ?>" required>
              </div>
            </div>
          </div>
        </div>
        <div class="box-footer">
          <button type="submit" class="btn btn-success"><i class="fa fa-plus"></i> Add Stock</button>
          <a href="simcard_stock.php" class="btn btn-default">Back</a>
        </div>
      </form>
    </div>
  </section>
</div>
<?php include "../includes/footer.php"; ?>
