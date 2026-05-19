<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant', 'manager']);
require_once "../config/db.php";
require_once "../includes/bank_ledger.php";

$pageTitle = "Add Asset";
$error = '';

$form = [
    'asset_category_id'  => $_POST['asset_category_id'] ?? '',
    'asset_code'         => $_POST['asset_code'] ?? '',
    'asset_name'         => $_POST['asset_name'] ?? '',
    'purchase_price'     => $_POST['purchase_price'] ?? '',
    'asset_account_id'   => $_POST['asset_account_id'] ?? '',
    'expense_account_id' => $_POST['expense_account_id'] ?? '',
    'payment_account_id' => $_POST['payment_account_id'] ?? '',
    'business_unit'      => $_POST['business_unit'] ?? '',
    'purchase_date'      => $_POST['purchase_date'] ?? date('Y-m-d'),
    'supplier_name'      => $_POST['supplier_name'] ?? '',
    'serial_no'          => $_POST['serial_no'] ?? '',
    'useful_life_years'  => $_POST['useful_life_years'] ?? '',
    'salvage_value'      => $_POST['salvage_value'] ?? '0',
    'status'             => $_POST['status'] ?? 'active',
    'location'           => $_POST['location'] ?? '',
    'notes'              => $_POST['notes'] ?? '',
    'approval_status'    => $_POST['approval_status'] ?? 'pending'
];

$assetCategories = [];
$assetAccounts = [];
$expenseAccounts = [];
$paymentAccounts = [];

try {
    $stmt = $pdo->query("SELECT id, category_name FROM asset_categories ORDER BY category_name ASC");
    $assetCategories = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

try {
    $stmt = $pdo->query("
        SELECT id, account_name
        FROM chart_of_accounts
        WHERE statement_section = 'asset'
        ORDER BY account_name ASC
    ");
    $assetAccounts = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

try {
    $stmt = $pdo->query("
        SELECT id, account_name
        FROM chart_of_accounts
        WHERE statement_section = 'expense'
        ORDER BY account_name ASC
    ");
    $expenseAccounts = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

try {
    $stmt = $pdo->query("
        SELECT id, account_name, bank_name, account_number, current_balance
        FROM bank_accounts
        WHERE status='active'
        ORDER BY account_name ASC
    ");
    $paymentAccounts = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_asset'])) {
    $asset_category_id  = (int)($_POST['asset_category_id'] ?? 0);
    $asset_code         = trim($_POST['asset_code'] ?? '');
    $asset_name         = trim($_POST['asset_name'] ?? '');
    $purchase_price     = (float)($_POST['purchase_price'] ?? 0);
    $asset_account_id   = (int)($_POST['asset_account_id'] ?? 0);
    $expense_account_id = (int)($_POST['expense_account_id'] ?? 0);
    $payment_account_id = (int)($_POST['payment_account_id'] ?? 0);
    $business_unit      = trim($_POST['business_unit'] ?? '');
    $purchase_date      = trim($_POST['purchase_date'] ?? date('Y-m-d'));
    $supplier_name      = trim($_POST['supplier_name'] ?? '');
    $serial_no          = trim($_POST['serial_no'] ?? '');
    $useful_life_years  = (int)($_POST['useful_life_years'] ?? 0);
    $salvage_value      = (float)($_POST['salvage_value'] ?? 0);
    $status             = trim($_POST['status'] ?? 'active');
    $location           = trim($_POST['location'] ?? '');
    $notes              = trim($_POST['notes'] ?? '');
    $approval_status    = trim($_POST['approval_status'] ?? 'pending');

    $form = $_POST;

    if (
        $asset_category_id <= 0 ||
        $asset_code === '' ||
        $asset_name === '' ||
        $purchase_price <= 0 ||
        $asset_account_id <= 0 ||
        $payment_account_id <= 0 ||
        $business_unit === '' ||
        $purchase_date === ''
    ) {
        $error = "Jaza taarifa zote muhimu vizuri.";
    } elseif (!in_array($approval_status, ['pending', 'approved', 'rejected'], true)) {
        $error = "Invalid approval status.";
    } else {
        try {
            $pdo->beginTransaction();

            $approvedBy = null;
            $approvedAt = null;

            if ($approval_status === 'approved') {
                $availableBalance = ledger_get_account_balance($pdo, $payment_account_id);
                if ($availableBalance < $purchase_price) {
                    throw new Exception("Insufficient account balance. Available balance is " . number_format($availableBalance, 2));
                }
                $approvedBy = $_SESSION['user_id'] ?? null;
                $approvedAt = date('Y-m-d H:i:s');
            }

            $stmt = $pdo->prepare("
                INSERT INTO assets (
                    asset_category_id,
                    asset_code,
                    asset_name,
                    purchase_price,
                    asset_account_id,
                    expense_account_id,
                    payment_account_id,
                    business_unit,
                    purchase_date,
                    supplier_name,
                    serial_no,
                    useful_life_years,
                    salvage_value,
                    status,
                    location,
                    notes,
                    approval_status,
                    approved_by,
                    approved_at,
                    created_by,
                    created_at,
                    updated_at
                ) VALUES (
                    ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW()
                )
            ");
            $stmt->execute([
                $asset_category_id,
                $asset_code,
                $asset_name,
                $purchase_price,
                $asset_account_id,
                $expense_account_id > 0 ? $expense_account_id : null,
                $payment_account_id,
                $business_unit,
                $purchase_date,
                $supplier_name !== '' ? $supplier_name : null,
                $serial_no !== '' ? $serial_no : null,
                $useful_life_years > 0 ? $useful_life_years : null,
                $salvage_value,
                $status,
                $location !== '' ? $location : null,
                $notes !== '' ? $notes : null,
                $approval_status,
                $approvedBy,
                $approvedAt,
                $_SESSION['user_id'] ?? null
            ]);

            $assetId = (int)$pdo->lastInsertId();

            if ($approval_status === 'approved') {
                ledger_add_entry($pdo, [
                    'account_id'   => $payment_account_id,
                    'entry_type'   => 'adjustment',
                    'direction'    => 'out',
                    'amount'       => $purchase_price,
                    'reference_no' => 'AST-' . $assetId,
                    'source_table' => 'assets',
                    'source_id'    => $assetId,
                    'description'  => "Asset purchase: {$asset_name}",
                    'created_by'   => $_SESSION['user_id'] ?? null
                ]);
            }

            try {
                $stmt = $pdo->prepare("
                    INSERT INTO activity_logs (
                        module_name, action_name, record_type, record_id, user_id, description, created_at
                    ) VALUES (
                        'asset', 'create', 'asset', ?, ?, ?, NOW()
                    )
                ");
                $stmt->execute([
                    $assetId,
                    $_SESSION['user_id'] ?? null,
                    "Asset '{$asset_name}' created with status {$approval_status}. Purchase price: " . number_format($purchase_price, 2)
                ]);
            } catch (Exception $e) {}

            $pdo->commit();
            $_SESSION['success'] = "Asset saved successfully.";
            header("Location: assets.php");
            exit;
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = $e->getMessage();
        }
    }
}

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<link rel="stylesheet" href="../bower_components/select2/dist/css/select2.min.css">

<div class="content-wrapper">
    <section class="content-header">
        <h1>Add Asset</h1>
    </section>

    <section class="content">
        <?php if ($error): ?>
            <div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>

        <div class="box box-primary">
            <div class="box-header with-border">
                <h3 class="box-title">Asset Form</h3>
            </div>

            <form method="post">
                <div class="box-body">
                    <div class="row">
                        <div class="col-md-4">
                            <div class="form-group">
                                <label>Category</label>
                                <select name="asset_category_id" class="form-control" required>
                                    <option value="">Select Category</option>
                                    <?php foreach ($assetCategories as $row): ?>
                                        <option value="<?php echo (int)$row['id']; ?>" <?php echo ((int)$form['asset_category_id'] === (int)$row['id']) ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($row['category_name']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="form-group">
                                <label>Asset Code</label>
                                <input type="text" name="asset_code" class="form-control" value="<?php echo htmlspecialchars($form['asset_code']); ?>" required>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="form-group">
                                <label>Asset Name</label>
                                <input type="text" name="asset_name" class="form-control" value="<?php echo htmlspecialchars($form['asset_name']); ?>" required>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="form-group">
                                <label>Purchase Price</label>
                                <input type="number" step="0.01" min="0.01" name="purchase_price" class="form-control" value="<?php echo htmlspecialchars((string)$form['purchase_price']); ?>" required>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="form-group">
                                <label>Asset Account</label>
                                <select name="asset_account_id" class="form-control" required>
                                    <option value="">Select Asset Account</option>
                                    <?php foreach ($assetAccounts as $row): ?>
                                        <option value="<?php echo (int)$row['id']; ?>" <?php echo ((int)$form['asset_account_id'] === (int)$row['id']) ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($row['account_name']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="form-group">
                                <label>Expense Account</label>
                                <select name="expense_account_id" class="form-control">
                                    <option value="">Select Expense Account</option>
                                    <?php foreach ($expenseAccounts as $row): ?>
                                        <option value="<?php echo (int)$row['id']; ?>" <?php echo ((int)$form['expense_account_id'] === (int)$row['id']) ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($row['account_name']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="form-group">
                                <label>Payment Account</label>
                                <select name="payment_account_id" class="form-control" required>
                                    <option value="">Select Payment Account</option>
                                    <?php foreach ($paymentAccounts as $acc): ?>
                                        <option value="<?php echo (int)$acc['id']; ?>" <?php echo ((int)$form['payment_account_id'] === (int)$acc['id']) ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($acc['account_name'] . ' - ' . $acc['bank_name'] . ' - ' . $acc['account_number'] . ' | Balance: ' . number_format((float)$acc['current_balance'], 2)); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="form-group">
                                <label>Business Unit</label>
                                <select name="business_unit" class="form-control" required>
                                    <option value="">Select Business Unit</option>
                                    <option value="Lesotech" <?php echo ($form['business_unit'] === 'Lesotech') ? 'selected' : ''; ?>>Lesotech</option>
                                    <option value="Personal" <?php echo ($form['business_unit'] === 'Personal') ? 'selected' : ''; ?>>Personal</option>
                                </select>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="form-group">
                                <label>Purchase Date</label>
                                <input type="date" name="purchase_date" class="form-control" value="<?php echo htmlspecialchars($form['purchase_date']); ?>" required>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="form-group">
                                <label>Supplier Name</label>
                                <input type="text" name="supplier_name" class="form-control" value="<?php echo htmlspecialchars($form['supplier_name']); ?>">
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="form-group">
                                <label>Serial No</label>
                                <input type="text" name="serial_no" class="form-control" value="<?php echo htmlspecialchars($form['serial_no']); ?>">
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="form-group">
                                <label>Useful Life (Years)</label>
                                <input type="number" min="0" name="useful_life_years" class="form-control" value="<?php echo htmlspecialchars((string)$form['useful_life_years']); ?>">
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="form-group">
                                <label>Salvage Value</label>
                                <input type="number" step="0.01" min="0" name="salvage_value" class="form-control" value="<?php echo htmlspecialchars((string)$form['salvage_value']); ?>">
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="form-group">
                                <label>Asset Status</label>
                                <select name="status" class="form-control">
                                    <option value="active" <?php echo ($form['status'] === 'active') ? 'selected' : ''; ?>>Active</option>
                                    <option value="damaged" <?php echo ($form['status'] === 'damaged') ? 'selected' : ''; ?>>Damaged</option>
                                    <option value="disposed" <?php echo ($form['status'] === 'disposed') ? 'selected' : ''; ?>>Disposed</option>
                                </select>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="form-group">
                                <label>Approval Status</label>
                                <select name="approval_status" class="form-control" required>
                                    <option value="pending" <?php echo ($form['approval_status'] === 'pending') ? 'selected' : ''; ?>>Pending</option>
                                    <option value="approved" <?php echo ($form['approval_status'] === 'approved') ? 'selected' : ''; ?>>Approved</option>
                                    <option value="rejected" <?php echo ($form['approval_status'] === 'rejected') ? 'selected' : ''; ?>>Rejected</option>
                                </select>
                            </div>
                        </div>

                        <div class="col-md-8">
                            <div class="form-group">
                                <label>Location</label>
                                <input type="text" name="location" class="form-control" value="<?php echo htmlspecialchars($form['location']); ?>">
                            </div>
                        </div>

                        <div class="col-md-12">
                            <div class="form-group">
                                <label>Notes</label>
                                <textarea name="notes" class="form-control" rows="4"><?php echo htmlspecialchars($form['notes']); ?></textarea>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="box-footer">
                    <button type="submit" name="save_asset" class="btn btn-primary">
                        <i class="fa fa-save"></i> Save Asset
                    </button>
                    <a href="assets.php" class="btn btn-default">Back</a>
                </div>
            </form>
        </div>
    </section>
</div>

<?php include "../includes/footer.php"; ?>