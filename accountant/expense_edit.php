<?php
require_once "../includes/auth.php";
requireRole(['admin', 'manager', 'accountant']);
require_once "../config/db.php";
require_once "../includes/bank_ledger.php";

$pageTitle = "Edit Expense";
$error = '';
$success = '';

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($id <= 0) {
    $_SESSION['error'] = "Expense ID si sahihi.";
    header("Location: expenses.php");
    exit;
}

$stmt = $pdo->prepare("SELECT * FROM expenses WHERE id = ? LIMIT 1");
$stmt->execute([$id]);
$expense = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$expense) {
    $_SESSION['error'] = "Expense haikupatikana.";
    header("Location: expenses.php");
    exit;
}

$form = [
    'expense_date'       => $_POST['expense_date'] ?? $expense['expense_date'],
    'title'              => $_POST['title'] ?? $expense['title'],
    'category_id'        => $_POST['category_id'] ?? $expense['category_id'],
    'account_id'         => $_POST['account_id'] ?? $expense['account_id'],
    'business_unit'      => $_POST['business_unit'] ?? $expense['business_unit'],
    'expense_account_id' => $_POST['expense_account_id'] ?? $expense['expense_account_id'],
    'description'        => $_POST['description'] ?? $expense['description'],
    'amount'             => $_POST['amount'] ?? $expense['amount'],
    'payment_method'     => $_POST['payment_method'] ?? $expense['payment_method'],
    'reference_no'       => $_POST['reference_no'] ?? $expense['reference_no'],
    'notes'              => $_POST['notes'] ?? $expense['notes'],
    'approval_status'    => $_POST['approval_status'] ?? $expense['approval_status']
];

/*
|--------------------------------------------------------------------------
| Fetch dropdown data
|--------------------------------------------------------------------------
*/
$bankAccounts = [];
$expenseAccounts = [];
$expenseCategories = [];
$categorySourceFound = false;

try {
    $stmt = $pdo->query("
        SELECT id, account_name, account_number, bank_name, current_balance
        FROM bank_accounts
        WHERE status = 'active'
        ORDER BY account_name ASC
    ");
    $bankAccounts = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
}

try {
    $stmt = $pdo->query("
        SELECT id, account_name
        FROM chart_of_accounts
        WHERE statement_section = 'expense'
        ORDER BY account_name ASC
    ");
    $expenseAccounts = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
}

try {
    $stmt = $pdo->query("
        SELECT id, category_name
        FROM expense_categories
        ORDER BY category_name ASC
    ");
    $expenseCategories = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $categorySourceFound = true;
} catch (Exception $e) {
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
    }
}

/*
|--------------------------------------------------------------------------
| Update expense
|--------------------------------------------------------------------------
*/
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_expense'])) {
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
    $approval_status    = trim($_POST['approval_status'] ?? 'approved');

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
        'notes'              => $notes,
        'approval_status'    => $approval_status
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
    } else {
        try {
            $pdo->beginTransaction();

            $oldTitle = trim((string)$expense['title']);
            $oldAmount = (float)$expense['amount'];

            // Validate bank account
            $stmt = $pdo->prepare("
                SELECT id, account_name, current_balance, status
                FROM bank_accounts
                WHERE id = ?
                LIMIT 1
            ");
            $stmt->execute([$account_id]);
            $bankAccount = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$bankAccount || (isset($bankAccount['status']) && $bankAccount['status'] !== 'active')) {
                throw new Exception("Selected bank account is invalid or inactive.");
            }

            // Validate expense account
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

            // Validate category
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

            // Reverse old ledger entries first
            ledger_reverse_entries($pdo, 'expenses', $id, $_SESSION['user_id'] ?? null);

            // After reversal, check balance on chosen account
            $availableBalance = ledger_get_account_balance($pdo, $account_id);
            if ($availableBalance < $amount) {
                throw new Exception("Insufficient account balance. Available balance is " . number_format($availableBalance, 2));
            }

            $approvedBy = null;
            $approvedAt = null;

            if (strtolower($approval_status) === 'approved') {
                $approvedBy = $_SESSION['user_id'] ?? null;
                $approvedAt = date('Y-m-d H:i:s');
            }

            $stmt = $pdo->prepare("
                UPDATE expenses SET
                    expense_date = ?,
                    title = ?,
                    category_id = ?,
                    account_id = ?,
                    business_unit = ?,
                    expense_account_id = ?,
                    description = ?,
                    amount = ?,
                    payment_method = ?,
                    approved_by = ?,
                    approval_status = ?,
                    approved_at = ?,
                    reference_no = ?,
                    notes = ?,
                    updated_at = NOW()
                WHERE id = ?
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
                $approvedBy,
                $approval_status,
                $approvedAt,
                $reference_no !== '' ? $reference_no : null,
                $notes !== '' ? $notes : null,
                $id
            ]);

            // Post new ledger only if approved
            if (strtolower($approval_status) === 'approved') {
                ledger_add_entry($pdo, [
                    'account_id'   => $account_id,
                    'entry_type'   => 'expense',
                    'direction'    => 'out',
                    'amount'       => $amount,
                    'reference_no' => $reference_no !== '' ? $reference_no : ('EXP-' . $id),
                    'source_table' => 'expenses',
                    'source_id'    => $id,
                    'description'  => "Expense updated: {$title}",
                    'created_by'   => $_SESSION['user_id'] ?? null
                ]);
            }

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
                        'update',
                        'expense',
                        ?,
                        ?,
                        ?,
                        NOW()
                    )
                ");
                $stmt->execute([
                    $id,
                    $_SESSION['user_id'] ?? null,
                    "Expense '{$oldTitle}' updated to '{$title}'. Old amount: " . number_format($oldAmount, 2) . ", New amount: " . number_format($amount, 2) . "."
                ]);
            } catch (Exception $e) {
                // ignore log error
            }

            $pdo->commit();
            $_SESSION['success'] = "Expense updated successfully.";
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
        <h1>Edit Expense</h1>
    </section>

    <section class="content">
        <?php if ($error): ?>
            <div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div>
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
                                    <input type="number" name="category_id" class="form-control" value="<?php echo htmlspecialchars((string)$form['category_id']); ?>" required>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="col-md-3">
                            <div class="form-group">
                                <label>Amount</label>
                                <input type="number" step="0.01" min="0.01" name="amount" class="form-control" value="<?php echo htmlspecialchars((string)$form['amount']); ?>" required>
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
                                <input type="text" name="reference_no" class="form-control" value="<?php echo htmlspecialchars($form['reference_no']); ?>">
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="form-group">
                                <label>Status</label>
                                <select name="approval_status" class="form-control" required>
                                    <option value="approved" <?php echo ($form['approval_status'] === 'approved') ? 'selected' : ''; ?>>Approved</option>
                                    <option value="pending" <?php echo ($form['approval_status'] === 'pending') ? 'selected' : ''; ?>>Pending</option>
                                    <option value="rejected" <?php echo ($form['approval_status'] === 'rejected') ? 'selected' : ''; ?>>Rejected</option>
                                </select>
                            </div>
                        </div>

                        <div class="col-md-12">
                            <div class="form-group">
                                <label>Description</label>
                                <input type="text" name="description" class="form-control" value="<?php echo htmlspecialchars($form['description']); ?>" required>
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
                    <button type="submit" name="update_expense" class="btn btn-primary">
                        <i class="fa fa-save"></i> Update Expense
                    </button>
                    <a href="expenses.php" class="btn btn-default">Back</a>
                </div>
            </form>
        </div>
    </section>
</div>

<?php include "../includes/footer.php"; ?>