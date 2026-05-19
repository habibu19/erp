<?php
require_once "../includes/auth.php";
requireRole(['admin', 'manager', 'accountant']);
require_once "../config/db.php";
require_once "../includes/bank_ledger.php";

$pageTitle = "Add Expense";
$error = '';
$success = '';

$form = [
    'expense_date'       => $_POST['expense_date'] ?? date('Y-m-d'),
    'title'              => $_POST['title'] ?? '',
    'category_id'        => $_POST['category_id'] ?? '',
    'account_id'         => $_POST['account_id'] ?? '',
    'business_unit'      => $_POST['business_unit'] ?? '',
    'expense_account_id' => $_POST['expense_account_id'] ?? '',
    'description'        => $_POST['description'] ?? '',
    'amount'             => $_POST['amount'] ?? '',
    'payment_method'     => $_POST['payment_method'] ?? 'bank',
    'reference_no'       => $_POST['reference_no'] ?? '',
    'notes'              => $_POST['notes'] ?? ''
];

$bankAccounts = [];
try {
    $stmt = $pdo->query("\n        SELECT id, account_name, account_number, bank_name, current_balance\n        FROM bank_accounts\n        WHERE status = 'active'\n        ORDER BY account_name ASC\n    ");
    $bankAccounts = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $bankAccounts = [];
}

$expenseAccounts = [];
try {
    $stmt = $pdo->query("\n        SELECT id, account_name\n        FROM chart_of_accounts\n        WHERE statement_section = 'expense'\n        ORDER BY account_name ASC\n    ");
    $expenseAccounts = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $expenseAccounts = [];
}

$expenseCategories = [];
$categorySourceFound = false;
try {
    $stmt = $pdo->query("SELECT id, category_name FROM expense_categories ORDER BY category_name ASC");
    $expenseCategories = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $categorySourceFound = true;
} catch (Exception $e) {
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_expense'])) {
    $expense_date       = trim($_POST['expense_date'] ?? date('Y-m-d'));
    $title              = trim($_POST['title'] ?? '');
    $category_id        = (int)($_POST['category_id'] ?? 0);
    $account_id         = (int)($_POST['account_id'] ?? 0);
    $business_unit      = trim($_POST['business_unit'] ?? '');
    $expense_account_id = (int)($_POST['expense_account_id'] ?? 0);
    $description        = trim($_POST['description'] ?? '');
    $amount             = (float)($_POST['amount'] ?? 0);
    $payment_method     = trim($_POST['payment_method'] ?? 'bank');
    $reference_no       = trim($_POST['reference_no'] ?? '');
    $notes              = trim($_POST['notes'] ?? '');

    $form = [
        'expense_date'       => $expense_date,
        'title'              => $title,
        'category_id'        => $category_id,
        'account_id'         => $account_id,
        'business_unit'      => $business_unit,
        'expense_account_id' => $expense_account_id,
        'description'        => $description,
        'amount'             => $amount,
        'payment_method'     => $payment_method,
        'reference_no'       => $reference_no,
        'notes'              => $notes
    ];

    if (
        $expense_date === '' ||
        $title === '' ||
        $category_id <= 0 ||
        $account_id <= 0 ||
        $business_unit === '' ||
        $expense_account_id <= 0 ||
        $description === '' ||
        $amount <= 0 ||
        $payment_method === ''
    ) {
        $error = "All required fields must be filled correctly.";
    } elseif (empty($_SESSION['user_id'])) {
        $error = "User session not found. Please login again.";
    } else {
        try {
            $pdo->beginTransaction();

            $stmt = $pdo->prepare("\n                SELECT id, account_name, account_number, bank_name, current_balance\n                FROM bank_accounts\n                WHERE id = ? AND status = 'active'\n                LIMIT 1\n            ");
            $stmt->execute([$account_id]);
            $bankAccount = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$bankAccount) {
                throw new Exception("Selected bank account is invalid or inactive.");
            }

            $currentBalance = (float)($bankAccount['current_balance'] ?? 0);
            if ($currentBalance < $amount) {
                throw new Exception("Insufficient account balance. Available balance is " . number_format($currentBalance, 2));
            }

            $stmt = $pdo->prepare("\n                SELECT id, account_name\n                FROM chart_of_accounts\n                WHERE id = ? AND statement_section = 'expense'\n                LIMIT 1\n            ");
            $stmt->execute([$expense_account_id]);
            $expenseAccount = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$expenseAccount) {
                throw new Exception("Selected expense account is invalid.");
            }

            if ($categorySourceFound) {
                $stmt = $pdo->prepare("SELECT id FROM expense_categories WHERE id = ? LIMIT 1");
                $stmt->execute([$category_id]);
                if (!$stmt->fetch(PDO::FETCH_ASSOC)) {
                    throw new Exception("Selected expense category is invalid.");
                }
            }

            $stmt = $pdo->prepare("\n                INSERT INTO expenses (\n                    expense_date, title, category_id, account_id, business_unit, expense_account_id,\n                    description, amount, payment_method, recorded_by, approved_by, approval_status,\n                    approved_at, reference_no, notes, created_at, updated_at\n                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'approved', NOW(), ?, ?, NOW(), NOW())\n            ");
            $stmt->execute([
                $expense_date,
                $title,
                $category_id,
                $account_id,
                $business_unit,
                $expense_account_id,
                $description,
                $amount,
                $payment_method,
                $_SESSION['user_id'],
                $_SESSION['user_id'],
                $reference_no !== '' ? $reference_no : null,
                $notes !== '' ? $notes : null,
            ]);

            $expense_id = (int)$pdo->lastInsertId();
            $refNo = $reference_no !== '' ? $reference_no : ('EXP-' . $expense_id);

            ledger_add_entry($pdo, [
                'account_id'   => $account_id,
                'entry_type'   => 'expense',
                'direction'    => 'out',
                'amount'       => $amount,
                'reference_no' => $refNo,
                'source_table' => 'expenses',
                'source_id'    => $expense_id,
                'description'  => "Expense: {$title}",
                'created_by'   => $_SESSION['user_id'] ?? null,
                'entry_date'   => $expense_date . ' ' . date('H:i:s')
            ]);

            try {
                $stmt = $pdo->prepare("\n                    INSERT INTO activity_logs (\n                        module_name, action_name, record_type, record_id, user_id, description, created_at\n                    ) VALUES ('expense', 'create', 'expense', ?, ?, ?, NOW())\n                ");
                $stmt->execute([
                    $expense_id,
                    $_SESSION['user_id'] ?? null,
                    "Expense '{$title}' created via ledger. Amount: " . number_format($amount, 2) . ", Account ID: {$account_id}."
                ]);
            } catch (Exception $e) {
            }

            $pdo->commit();
            $_SESSION['success'] = "Expense saved successfully using bank ledger.";
            header("Location: expenses.php");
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

<div class="content-wrapper">
    <section class="content-header">
        <h1>Add Expense</h1>
    </section>

    <section class="content">
        <?php if ($error): ?>
            <div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>

        <?php if ($success): ?>
            <div class="alert alert-success"><?php echo htmlspecialchars($success); ?></div>
        <?php endif; ?>

        <div class="box box-primary">
            <div class="box-header with-border">
                <h3 class="box-title">Expense Form</h3>
            </div>

            <form method="post">
                <div class="box-body">
                    <div class="row">
                        <div class="col-md-3">
                            <div class="form-group">
                                <label>Expense Date</label>
                                <input type="date" name="expense_date" class="form-control" value="<?php echo htmlspecialchars($form['expense_date']); ?>" required>
                            </div>
                        </div>

                        <div class="col-md-3">
                            <div class="form-group">
                                <label>Title</label>
                                <input type="text" name="title" class="form-control" placeholder="Expense title" value="<?php echo htmlspecialchars($form['title']); ?>" required>
                            </div>
                        </div>

                        <div class="col-md-3">
                            <div class="form-group">
                                <label>Category</label>
                                <select name="category_id" class="form-control" required>
                                    <option value="">Select Category</option>
                                    <?php foreach ($expenseCategories as $cat): ?>
                                        <option value="<?php echo (int)$cat['id']; ?>" <?php echo ((int)$form['category_id'] === (int)$cat['id']) ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($cat['category_name']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="col-md-3">
                            <div class="form-group">
                                <label>Amount</label>
                                <input type="number" step="0.01" min="0.01" name="amount" class="form-control" placeholder="0.00" value="<?php echo htmlspecialchars((string)$form['amount']); ?>" required>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="form-group">
                                <label>Bank Account</label>
                                <select name="account_id" class="form-control" required>
                                    <option value="">Select Bank Account</option>
                                    <?php foreach ($bankAccounts as $acc): ?>
                                        <option value="<?php echo (int)$acc['id']; ?>" <?php echo ((int)$form['account_id'] === (int)$acc['id']) ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars(($acc['account_name'] ?? '') . ' - ' . ($acc['bank_name'] ?? '') . ' - ' . ($acc['account_number'] ?? '') . ' | Balance: ' . number_format((float)($acc['current_balance'] ?? 0), 2)); ?>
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
                                <label>Expense Account</label>
                                <select name="expense_account_id" class="form-control" required>
                                    <option value="">Select Expense Account</option>
                                    <?php foreach ($expenseAccounts as $acc): ?>
                                        <option value="<?php echo (int)$acc['id']; ?>" <?php echo ((int)$form['expense_account_id'] === (int)$acc['id']) ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($acc['account_name']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="form-group">
                                <label>Payment Method</label>
                                <select name="payment_method" class="form-control" required>
                                    <option value="">Select Payment Method</option>
                                    <option value="bank" <?php echo ($form['payment_method'] === 'bank') ? 'selected' : ''; ?>>Bank</option>
                                    <option value="cash" <?php echo ($form['payment_method'] === 'cash') ? 'selected' : ''; ?>>Cash</option>
                                    <option value="mobile_money" <?php echo ($form['payment_method'] === 'mobile_money') ? 'selected' : ''; ?>>Mobile Money</option>
                                </select>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="form-group">
                                <label>Reference No</label>
                                <input type="text" name="reference_no" class="form-control" placeholder="Reference No" value="<?php echo htmlspecialchars($form['reference_no']); ?>">
                            </div>
                        </div>

                        <div class="col-md-12">
                            <div class="form-group">
                                <label>Description</label>
                                <input type="text" name="description" class="form-control" placeholder="Expense description" value="<?php echo htmlspecialchars($form['description']); ?>" required>
                            </div>
                        </div>

                        <div class="col-md-12">
                            <div class="form-group">
                                <label>Notes</label>
                                <textarea name="notes" class="form-control" rows="4" placeholder="Optional notes"><?php echo htmlspecialchars($form['notes']); ?></textarea>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="box-footer">
                    <button type="submit" name="save_expense" class="btn btn-primary">
                        <i class="fa fa-save"></i> Save Expense
                    </button>
                    <a href="expenses.php" class="btn btn-default">Back</a>
                </div>
            </form>
        </div>
    </section>
</div>

<?php include "../includes/footer.php"; ?>
