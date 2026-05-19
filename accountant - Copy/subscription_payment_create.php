<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant', 'manager']);
require_once "../config/db.php";
require_once "../includes/bank_ledger.php";

$pageTitle = "Subscription Payment";
$error = '';

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($id <= 0) {
    $_SESSION['error'] = "Invalid subscription ID.";
    header("Location: subscriptions.php");
    exit;
}

$stmt = $pdo->prepare("SELECT * FROM subscriptions WHERE id = ? LIMIT 1");
$stmt->execute([$id]);
$subscription = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$subscription) {
    $_SESSION['error'] = "Subscription not found.";
    header("Location: subscriptions.php");
    exit;
}

$accounts = [];
try {
    $stmt = $pdo->query("
        SELECT id, account_name, bank_name, account_number, current_balance
        FROM bank_accounts
        WHERE status = 'active'
        ORDER BY account_name ASC
    ");
    $accounts = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $error = $e->getMessage();
}

function tableColumns(PDO $pdo, string $table): array
{
    $cols = [];
    $stmt = $pdo->query("SHOW COLUMNS FROM `{$table}`");
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $col) {
        $cols[$col['Field']] = true;
    }
    return $cols;
}

$dailyCollectionCols = [];
try {
    $dailyCollectionCols = tableColumns($pdo, 'daily_collections');
} catch (Exception $e) {
    $error = $e->getMessage();
}

function generateSubscriptionPaymentRef(PDO $pdo, array $dailyCollectionCols): string
{
    $prefix = 'SUBP-' . date('Ymd') . '-';

    if (!isset($dailyCollectionCols['reference_no'])) {
        return $prefix . rand(1000, 9999);
    }

    try {
        $stmt = $pdo->prepare("
            SELECT reference_no
            FROM daily_collections
            WHERE reference_no LIKE ?
            ORDER BY id DESC
            LIMIT 1
        ");
        $stmt->execute([$prefix . '%']);
        $lastRef = $stmt->fetchColumn();

        $nextNumber = 1;
        if ($lastRef && preg_match('/(\d+)$/', $lastRef, $matches)) {
            $nextNumber = ((int)$matches[1]) + 1;
        }

        return $prefix . str_pad((string)$nextNumber, 4, '0', STR_PAD_LEFT);
    } catch (Exception $e) {
        return $prefix . rand(1000, 9999);
    }
}

function addMonthsSafe(string $startDate, int $months): string
{
    $dt = new DateTime($startDate);
    $dt->modify('+' . $months . ' month');
    return $dt->format('Y-m-d');
}

function addDaysSafe(string $startDate, int $days): string
{
    $dt = new DateTime($startDate);
    $dt->modify('+' . $days . ' day');
    return $dt->format('Y-m-d');
}

$defaultAmount = 0;
if (isset($subscription['free_invoice_amount']) && (float)$subscription['free_invoice_amount'] > 0) {
    $defaultAmount = (float)$subscription['free_invoice_amount'];
} elseif (isset($subscription['amount']) && (float)$subscription['amount'] > 0) {
    $defaultAmount = (float)$subscription['amount'];
}

$form = [
    'payment_date' => $_POST['payment_date'] ?? date('Y-m-d'),
    'account_id' => $_POST['account_id'] ?? '',
    'amount' => $_POST['amount'] ?? number_format($defaultAmount, 2, '.', ''),
    'renewal_months' => $_POST['renewal_months'] ?? '12',
    'reference_no' => $_POST['reference_no'] ?? '',
    'notes' => $_POST['notes'] ?? ''
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_payment'])) {
    $payment_date = trim($_POST['payment_date'] ?? date('Y-m-d'));
    $account_id = (int)($_POST['account_id'] ?? 0);
    $amount = (float)($_POST['amount'] ?? 0);
    $renewal_months = (int)($_POST['renewal_months'] ?? 0);
    $reference_no = trim($_POST['reference_no'] ?? '');
    $notes = trim($_POST['notes'] ?? '');

    $form = $_POST;

    if ($payment_date === '' || $account_id <= 0 || $amount <= 0 || $renewal_months <= 0) {
        $error = "Please fill all required fields correctly.";
    } else {
        try {
            $pdo->beginTransaction();

            if ($reference_no === '') {
                $reference_no = generateSubscriptionPaymentRef($pdo, $dailyCollectionCols);
            }

            $income_account_id = (int)($subscription['income_account_id'] ?? 0);
            if ($income_account_id <= 0) {
                throw new Exception("Subscription haina income account. Tafadhali edit subscription kwanza na uchague income account.");
            }

            $fields = [
                'collection_date',
                'source_type',
                'reference_id',
                'customer_id',
                'invoice_id',
                'account_id',
                'income_account_id',
                'amount',
                'business_unit',
                'received_by'
            ];

            $values = [
                $payment_date,
                'subscription',
                $id,
                (int)($subscription['customer_id'] ?? 0) > 0 ? (int)$subscription['customer_id'] : null,
                null,
                $account_id,
                $income_account_id,
                $amount,
                $subscription['business_unit'] ?? null,
                $_SESSION['user_id'] ?? null
            ];

            if (isset($dailyCollectionCols['reference_no'])) {
                $fields[] = 'reference_no';
                $values[] = $reference_no;
            }

            if (isset($dailyCollectionCols['notes'])) {
                $fields[] = 'notes';
                $values[] = $notes !== '' ? $notes : ("Subscription renewal payment for plate " . ($subscription['plate_no'] ?? '-'));
            }

            if (isset($dailyCollectionCols['created_by'])) {
                $fields[] = 'created_by';
                $values[] = $_SESSION['user_id'] ?? null;
            }

            if (isset($dailyCollectionCols['created_at'])) {
                $fields[] = 'created_at';
                $values[] = date('Y-m-d H:i:s');
            }

            if (isset($dailyCollectionCols['updated_at'])) {
                $fields[] = 'updated_at';
                $values[] = date('Y-m-d H:i:s');
            }

            $placeholders = implode(', ', array_fill(0, count($fields), '?'));
            $sql = "INSERT INTO daily_collections (" . implode(', ', $fields) . ") VALUES ($placeholders)";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($values);

            $collectionId = (int)$pdo->lastInsertId();

            ledger_add_entry($pdo, [
                'account_id'   => $account_id,
                'entry_type'   => 'collection',
                'direction'    => 'in',
                'amount'       => $amount,
                'reference_no' => $reference_no,
                'source_table' => 'daily_collections',
                'source_id'    => $collectionId,
                'description'  => "Subscription renewal payment for plate " . ($subscription['plate_no'] ?? '-'),
                'created_by'   => $_SESSION['user_id'] ?? null
            ]);

            $renewStartDate = !empty($subscription['end_date']) ? $subscription['end_date'] : date('Y-m-d');
            $today = date('Y-m-d');
            if ($renewStartDate < $today) {
                $renewStartDate = $today;
            }

            $newEndDate = addMonthsSafe($renewStartDate, $renewal_months);

            $updateParts = [
                "amount = ?",
                "start_date = ?",
                "end_date = ?",
                "status = 'active'"
            ];
            $updateValues = [
                $amount,
                $renewStartDate,
                $newEndDate
            ];

            if (array_key_exists('is_first_year_free', $subscription)) {
                $updateParts[] = "is_first_year_free = 0";
            }
            if (array_key_exists('bank_account_id', $subscription)) {
                $updateParts[] = "bank_account_id = ?";
                $updateValues[] = $account_id;
            }
            if (array_key_exists('income_account_id', $subscription)) {
                $updateParts[] = "income_account_id = ?";
                $updateValues[] = $income_account_id;
            }
            if (array_key_exists('notes', $subscription)) {
                $updateParts[] = "notes = ?";
                $updateValues[] = $notes !== '' ? $notes : ("Renewed for {$renewal_months} month(s)");
            }

            $updateValues[] = $id;

            $stmt = $pdo->prepare("
                UPDATE subscriptions
                SET " . implode(", ", $updateParts) . "
                WHERE id = ?
            ");
            $stmt->execute($updateValues);

            try {
                $stmt = $pdo->prepare("
                    INSERT INTO activity_logs (
                        module_name, action_name, record_type, record_id, user_id, description, created_at
                    ) VALUES (
                        'subscription', 'payment', 'subscription', ?, ?, ?, NOW()
                    )
                ");
                $stmt->execute([
                    $id,
                    $_SESSION['user_id'] ?? null,
                    "Subscription renewed for plate " . ($subscription['plate_no'] ?? '-') .
                    ". Amount: " . number_format($amount, 2) .
                    ", Months: " . $renewal_months .
                    ", New End Date: " . $newEndDate
                ]);
            } catch (Exception $e) {}

            $pdo->commit();
            $_SESSION['success'] = "Subscription payment saved and renewal updated successfully.";
            header("Location: subscriptions.php");
            exit;
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error = $e->getMessage();
        }
    }
}

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper">
    <section class="content-header"><h1>Subscription Payment</h1></section>
    <section class="content">
        <?php if ($error): ?><div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div><?php endif; ?>
        <div class="box box-primary">
            <div class="box-header with-border">
                <h3 class="box-title">Payment for Plate: <?php echo htmlspecialchars($subscription['plate_no'] ?? '-'); ?></h3>
            </div>
            <form method="post">
                <div class="box-body">
                    <div class="row">
                        <div class="col-md-3">
                            <label>Payment Date</label>
                            <input type="date" name="payment_date" class="form-control" value="<?php echo htmlspecialchars($form['payment_date']); ?>" required>
                        </div>

                        <div class="col-md-3">
                            <label>Account</label>
                            <select name="account_id" class="form-control" required>
                                <option value="">Select Account</option>
                                <?php foreach ($accounts as $acc): ?>
                                    <option value="<?php echo (int)$acc['id']; ?>" <?php echo ((int)$form['account_id'] === (int)$acc['id']) ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($acc['account_name'] . ' - ' . $acc['bank_name'] . ' - ' . $acc['account_number']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-md-3">
                            <label>Amount</label>
                            <input type="number" step="0.01" min="0.01" name="amount" class="form-control" value="<?php echo htmlspecialchars((string)$form['amount']); ?>" required>
                        </div>

                        <div class="col-md-3">
                            <label>Renewal Period</label>
                            <select name="renewal_months" class="form-control" required>
                                <option value="1" <?php echo ((int)$form['renewal_months'] === 1) ? 'selected' : ''; ?>>1 Month</option>
                                <option value="3" <?php echo ((int)$form['renewal_months'] === 3) ? 'selected' : ''; ?>>3 Months</option>
                                <option value="6" <?php echo ((int)$form['renewal_months'] === 6) ? 'selected' : ''; ?>>6 Months</option>
                                <option value="12" <?php echo ((int)$form['renewal_months'] === 12) ? 'selected' : ''; ?>>12 Months</option>
                                <option value="24" <?php echo ((int)$form['renewal_months'] === 24) ? 'selected' : ''; ?>>24 Months</option>
                            </select>
                        </div>

                        <div class="col-md-3">
                            <label>Reference No</label>
                            <input type="text" name="reference_no" class="form-control" value="<?php echo htmlspecialchars($form['reference_no']); ?>" placeholder="Auto if empty">
                        </div>

                        <div class="col-md-12">
                            <label>Notes</label>
                            <textarea name="notes" class="form-control" rows="4"><?php echo htmlspecialchars($form['notes']); ?></textarea>
                        </div>
                    </div>
                </div>
                <div class="box-footer">
                    <button type="submit" name="save_payment" class="btn btn-primary"><i class="fa fa-save"></i> Save Payment</button>
                    <a href="subscriptions.php" class="btn btn-default">Back</a>
                </div>
            </form>
        </div>
    </section>
</div>

<?php include "../includes/footer.php"; ?>