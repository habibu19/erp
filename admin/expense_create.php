<?php
require_once "../includes/auth.php";
requireRole(['admin', 'manager', 'accountant']);
require_once "../config/db.php";

$pageTitle = "Add Expense";
$error = '';
$success = '';

/*
|--------------------------------------------------------------------------
| Keep submitted values
|--------------------------------------------------------------------------
*/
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

/*
|--------------------------------------------------------------------------
| Fetch bank accounts
|--------------------------------------------------------------------------
*/
$bankAccounts = [];
try {
    $stmt = $pdo->query("
        SELECT id, account_name, account_number, bank_name, current_balance
        FROM bank_accounts
        WHERE status = 'active'
        ORDER BY account_name ASC
    ");
    $bankAccounts = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $bankAccounts = [];
}

/*
|--------------------------------------------------------------------------
| Fetch expense accounts only
|--------------------------------------------------------------------------
*/
$expenseAccounts = [];
try {
    $stmt = $pdo->query("
        SELECT id, account_name
        FROM chart_of_accounts
        WHERE statement_section = 'expense'
        ORDER BY account_name ASC
    ");
    $expenseAccounts = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $expenseAccounts = [];
}

/*
|--------------------------------------------------------------------------
| Fetch expense categories
|--------------------------------------------------------------------------
*/
$expenseCategories = [];
$categorySourceFound = false;

try {
    $stmt = $pdo->query("
        SELECT id, category_name
        FROM expense_categories
        ORDER BY category_name ASC
    ");
    $expenseCategories = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $categorySourceFound = true;
} catch (Exception $e) {
    // ignore
}

if (!$categorySourceFound) {
    try {
        $stmt = $pdo->query("
            SELECT id, name AS category_name
            FROM expense_categories
            ORDER BY name ASC
        ");
        $expenseCategories = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $categorySourceFound = true;
    } catch (Exception $e) {
        // ignore
    }
}

/*
|--------------------------------------------------------------------------
| Save expense
|--------------------------------------------------------------------------
*/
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

            /*
            |--------------------------------------------------------------------------
            | Confirm selected bank account exists and has enough balance
            |--------------------------------------------------------------------------
            */
            $stmt = $pdo->prepare("
                SELECT id, account_name, account_number, bank_name, current_balance
                FROM bank_accounts
                WHERE id = ? AND status = 'active'
                LIMIT 1
            ");
            $stmt->execute([$account_id]);
            $bankAccount = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$bankAccount) {
                throw new Exception("Selected bank account is invalid or inactive.");
            }

            $currentBalance = (float)($bankAccount['current_balance'] ?? 0);
            if ($currentBalance < $amount) {
                throw new Exception("Insufficient account balance. Available balance is " . number_format($currentBalance, 2));
            }

            /*
            |--------------------------------------------------------------------------
            | Confirm expense account exists and is expense type
            |--------------------------------------------------------------------------
            */
            $stmt = $pdo->prepare("
                SELECT id, account_name
                FROM chart_of_accounts
                WHERE id = ? AND statement_section = 'expense'
                LIMIT 1
            ");
            $stmt->execute([$expense_account_id]);
            $expenseAccount = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$expenseAccount) {
                throw new Exception("Selected expense account is invalid.");
            }

            /*
            |--------------------------------------------------------------------------
            | Confirm expense category exists
            |--------------------------------------------------------------------------
            */
            if ($categorySourceFound) {
                $stmt = $pdo->prepare("
                    SELECT id
                    FROM expense_categories
                    WHERE id = ?
                    LIMIT 1
                ");
                $stmt->execute([$category_id]);
                $categoryRow = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$categoryRow) {
                    throw new Exception("Selected expense category is invalid.");
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Insert expense
            |--------------------------------------------------------------------------
            */
            $stmt = $pdo->prepare("
                INSERT INTO expenses (
                    expense_date,
                    title,
                    category_id,
                    account_id,
                    business_unit,
                    expense_account_id,
                    description,
                    amount,
                    payment_method,
                    recorded_by,
                    approved_by,
                    approval_status,
                    approved_at,
                    reference_no,
                    notes,
                    created_at,
                    updated_at
                ) VALUES (
                    ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'approved', NOW(), ?, ?, NOW(), NOW()
                )
            ");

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
                $notes !== '' ? $notes : null
            ]);

            $expense_id = (int)$pdo->lastInsertId();

            /*
            |--------------------------------------------------------------------------
            | Deduct bank account balance
            |--------------------------------------------------------------------------
            */
            $stmt = $pdo->prepare("
                UPDATE bank_accounts
                SET current_balance = COALESCE(current_balance, 0) - ?
                WHERE id = ?
            ");
            $stmt->execute([$amount, $account_id]);

            if ($stmt->rowCount() < 1) {
                throw new Exception("Failed to update account balance.");
            }

            /*
            |--------------------------------------------------------------------------
            | Optional bank transaction log
            |--------------------------------------------------------------------------
            */
            try {
                $stmt = $pdo->prepare("
                    INSERT INTO bank_transactions (
                        account_id,
                        transaction_date,
                        transaction_type,
                        amount,
                        reference_no,
                        source,
                        notes,
                        created_by,
                        created_at
                    ) VALUES (
                        ?, NOW(), 'debit', ?, ?, 'expense', ?, ?, NOW()
                    )
                ");
                $stmt->execute([
                    $account_id,
                    $amount,
                    $reference_no !== '' ? $reference_no : ('EXP-' . $expense_id),
                    $title,
                    $_SESSION['user_id']
                ]);
            } catch (Exception $e) {
                // ignore if bank_transactions table does not exist
            }

            /*
            |--------------------------------------------------------------------------
            | Activity log
            |--------------------------------------------------------------------------
            */
            try {
                $stmt = $pdo->prepare("
                    INSERT INTO activity_logs (
                        module_name,
                        action_name,
                        record_type,
                        record_id,
                        user_id,
                        description,
                        created_at
                    ) VALUES (
                        'expense',
                        'create',
                        'expense',
                        ?,
                        ?,
                        ?,
                        NOW()
                    )
                ");
                $stmt->execute([
                    $expense_id,
                    $_SESSION['user_id'],
                    "Expense '{$title}' created. Amount: " . number_format($amount, 2) .
                    ", Account ID: {$account_id}, Expense Account ID: {$expense_account_id}, Status: approved."
                ]);
            } catch (Exception $e) {
                // ignore if activity_logs insert fails
            }

            $pdo->commit();

            $success = "Expense saved successfully and account balance deducted.";

            $form = [
                'expense_date'       => date('Y-m-d'),
                'title'              => '',
                'category_id'        => '',
                'account_id'         => '',
                'business_unit'      => '',
                'expense_account_id' => '',
                'description'        => '',
                'amount'             => '',
                'payment_method'     => 'bank',
                'reference_no'       => '',
                'notes'              => ''
            ];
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
                                <?php if ($categorySourceFound && !empty($expenseCategories)): ?>
                                    <select name="category_id" class="form-control" required>
                                        <option value="">Select Category</option>
                                        <?php foreach ($expenseCategories as $cat): ?>
                                            <option value="<?php echo (int)$cat['id']; ?>" <?php echo ((int)$form['category_id'] === (int)$cat['id']) ? 'selected' : ''; ?>>
                                                <?php echo htmlspecialchars($cat['category_name']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                <?php else: ?>
                                    <input type="number" name="category_id" class="form-control" placeholder="Enter category ID" value="<?php echo htmlspecialchars((string)$form['category_id']); ?>" required>
                                    <p class="help-block">Expense category table not detected. Enter valid category ID manually.</p>
                                <?php endif; ?>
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
                                            <?php
                                            echo htmlspecialchars(
                                                ($acc['account_name'] ?? '') . ' - ' .
                                                ($acc['bank_name'] ?? '') . ' - ' .
                                                ($acc['account_number'] ?? '') . ' | Balance: ' .
                                                number_format((float)($acc['current_balance'] ?? 0), 2)
                                            );
                                            ?>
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