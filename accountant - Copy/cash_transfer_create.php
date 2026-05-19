<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant', 'manager']);
require_once "../config/db.php";

$pageTitle = "Add Cash Transfer";
$error = '';
$success = '';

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
    $accounts = [];
    $error = $e->getMessage();
}

$form = [
    'transfer_date' => $_POST['transfer_date'] ?? date('Y-m-d'),
    'from_account_id' => $_POST['from_account_id'] ?? '',
    'to_account_id' => $_POST['to_account_id'] ?? '',
    'business_unit' => $_POST['business_unit'] ?? '',
    'amount' => $_POST['amount'] ?? '',
    'notes' => $_POST['notes'] ?? ''
];

function generateTransferReference(PDO $pdo): string
{
    $prefix = 'TRF-' . date('Ymd') . '-';

    $stmt = $pdo->prepare("
        SELECT reference_no
        FROM cash_transfers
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
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_transfer'])) {
    $transferDate   = trim($_POST['transfer_date'] ?? date('Y-m-d'));
    $fromAccountId  = (int)($_POST['from_account_id'] ?? 0);
    $toAccountId    = (int)($_POST['to_account_id'] ?? 0);
    $businessUnit   = trim($_POST['business_unit'] ?? '');
    $amount         = (float)($_POST['amount'] ?? 0);
    $notes          = trim($_POST['notes'] ?? '');

    $form = [
        'transfer_date' => $transferDate,
        'from_account_id' => $fromAccountId,
        'to_account_id' => $toAccountId,
        'business_unit' => $businessUnit,
        'amount' => $amount,
        'notes' => $notes
    ];

    if (
        $transferDate === '' ||
        $fromAccountId <= 0 ||
        $toAccountId <= 0 ||
        $businessUnit === '' ||
        $amount <= 0
    ) {
        $error = "All required fields must be filled correctly.";
    } elseif ($fromAccountId === $toAccountId) {
        $error = "From Account and To Account cannot be the same.";
    } elseif (empty($_SESSION['user_id'])) {
        $error = "User session not found. Please login again.";
    } else {
        try {
            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                SELECT id, account_name, current_balance, status
                FROM bank_accounts
                WHERE id = ?
                LIMIT 1
            ");
            $stmt->execute([$fromAccountId]);
            $fromAccount = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$fromAccount || $fromAccount['status'] !== 'active') {
                throw new Exception("Source account is invalid or inactive.");
            }

            $stmt = $pdo->prepare("
                SELECT id, account_name, status
                FROM bank_accounts
                WHERE id = ?
                LIMIT 1
            ");
            $stmt->execute([$toAccountId]);
            $toAccount = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$toAccount || $toAccount['status'] !== 'active') {
                throw new Exception("Destination account is invalid or inactive.");
            }

            if ((float)$fromAccount['current_balance'] < $amount) {
                throw new Exception("Insufficient balance in source account.");
            }

            $referenceNo = generateTransferReference($pdo);

            $stmt = $pdo->prepare("
                INSERT INTO cash_transfers (
                    from_account_id,
                    to_account_id,
                    business_unit,
                    reference_no,
                    amount,
                    transfer_date,
                    done_by,
                    approval_status,
                    notes,
                    created_by,
                    created_at,
                    updated_at
                ) VALUES (
                    ?, ?, ?, ?, ?, ?, ?, 'pending', ?, ?, NOW(), NOW()
                )
            ");
            $stmt->execute([
                $fromAccountId,
                $toAccountId,
                $businessUnit,
                $referenceNo,
                $amount,
                $transferDate,
                $_SESSION['user_id'],
                $notes !== '' ? $notes : null,
                $_SESSION['user_id']
            ]);

            $transferId = (int)$pdo->lastInsertId();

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
                        'cash_transfer',
                        'create',
                        'cash_transfer',
                        ?,
                        ?,
                        ?,
                        NOW()
                    )
                ");
                $stmt->execute([
                    $transferId,
                    $_SESSION['user_id'],
                    "Cash transfer {$referenceNo} created from account ID {$fromAccountId} to account ID {$toAccountId}, amount " . number_format($amount, 2) . "."
                ]);
            } catch (Exception $e) {
                // ignore activity log failure
            }

            $pdo->commit();
            $_SESSION['success'] = "Cash transfer created successfully. Reference No: {$referenceNo}";
            header("Location: cash_transfers.php");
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
        <h1>Add Cash Transfer</h1>
        <ol class="breadcrumb">
            <li><a href="index.php"><i class="fa fa-dashboard"></i> Home</a></li>
            <li><a href="cash_transfers.php">Cash Transfers</a></li>
            <li class="active">Add</li>
        </ol>
    </section>

    <section class="content">
        <?php if ($error): ?>
            <div class="alert alert-danger alert-dismissible">
                <button type="button" class="close" data-dismiss="alert">&times;</button>
                <?php echo htmlspecialchars($error); ?>
            </div>
        <?php endif; ?>

        <?php if ($success): ?>
            <div class="alert alert-success alert-dismissible">
                <button type="button" class="close" data-dismiss="alert">&times;</button>
                <?php echo htmlspecialchars($success); ?>
            </div>
        <?php endif; ?>

        <div class="box box-primary">
            <div class="box-header with-border">
                <h3 class="box-title">Transfer Form</h3>
            </div>

            <form method="post">
                <div class="box-body">
                    <div class="row">
                        <div class="col-md-4">
                            <div class="form-group">
                                <label>Transfer Date</label>
                                <input type="date" name="transfer_date" class="form-control" value="<?php echo htmlspecialchars($form['transfer_date']); ?>" required>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="form-group">
                                <label>From Account</label>
                                <select name="from_account_id" class="form-control" required>
                                    <option value="">Select Source Account</option>
                                    <?php foreach ($accounts as $acc): ?>
                                        <option value="<?php echo (int)$acc['id']; ?>" <?php echo ((int)$form['from_account_id'] === (int)$acc['id']) ? 'selected' : ''; ?>>
                                            <?php
                                            echo htmlspecialchars(
                                                $acc['account_name'] . ' - ' .
                                                $acc['bank_name'] . ' - ' .
                                                $acc['account_number'] . ' | Balance: ' .
                                                number_format((float)$acc['current_balance'], 2)
                                            );
                                            ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="form-group">
                                <label>To Account</label>
                                <select name="to_account_id" class="form-control" required>
                                    <option value="">Select Destination Account</option>
                                    <?php foreach ($accounts as $acc): ?>
                                        <option value="<?php echo (int)$acc['id']; ?>" <?php echo ((int)$form['to_account_id'] === (int)$acc['id']) ? 'selected' : ''; ?>>
                                            <?php
                                            echo htmlspecialchars(
                                                $acc['account_name'] . ' - ' .
                                                $acc['bank_name'] . ' - ' .
                                                $acc['account_number'] . ' | Balance: ' .
                                                number_format((float)$acc['current_balance'], 2)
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
                                <label>Amount</label>
                                <input type="number" step="0.01" min="0.01" name="amount" class="form-control" value="<?php echo htmlspecialchars((string)$form['amount']); ?>" required>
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
                    <button type="submit" name="save_transfer" class="btn btn-primary">
                        <i class="fa fa-save"></i> Save Transfer
                    </button>
                    <a href="cash_transfers.php" class="btn btn-default">Back</a>
                </div>
            </form>
        </div>
    </section>
</div>

<?php include "../includes/footer.php"; ?>