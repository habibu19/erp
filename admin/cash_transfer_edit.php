<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";

$pageTitle = "Edit Cash Transfer";
$success = flash('success');
$error = flash('error');

$id = isset($_GET['id']) ? (int)$_GET['id'] : (isset($_POST['id']) ? (int)$_POST['id'] : 0);
if ($id <= 0) {
    flash('error', 'Invalid cash transfer selected.');
    header('Location: cash_transfers.php');
    exit;
}

$stmt = $pdo->prepare("SELECT * FROM cash_transfers WHERE id = ? LIMIT 1");
$stmt->execute([$id]);
$row = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$row) {
    flash('error', 'Cash transfer record not found.');
    header('Location: cash_transfers.php');
    exit;
}

$accounts = $pdo->query("SELECT id, account_name, bank_name FROM bank_accounts ORDER BY account_name ASC, bank_name ASC")->fetchAll(PDO::FETCH_ASSOC);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $transfer_date   = trim($_POST['transfer_date'] ?? '');
    $reference_no    = trim($_POST['reference_no'] ?? '');
    $from_account_id = isset($_POST['from_account_id']) && $_POST['from_account_id'] !== '' ? (int)$_POST['from_account_id'] : null;
    $to_account_id   = isset($_POST['to_account_id']) && $_POST['to_account_id'] !== '' ? (int)$_POST['to_account_id'] : null;
    $business_unit   = trim($_POST['business_unit'] ?? '');
    $amount          = (float)($_POST['amount'] ?? 0);
    $approval_status = trim($_POST['approval_status'] ?? 'pending');
    $notes           = trim($_POST['notes'] ?? '');

    if ($transfer_date === '' || $from_account_id === null || $to_account_id === null || $amount <= 0) {
        $error = 'Please fill all required fields correctly.';
    } elseif ($from_account_id === $to_account_id) {
        $error = 'From account and To account cannot be the same.';
    } else {
        $sql = "UPDATE cash_transfers SET 
                    transfer_date = ?,
                    reference_no = ?,
                    from_account_id = ?,
                    to_account_id = ?,
                    from_account = ?,
                    to_account = ?,
                    business_unit = ?,
                    amount = ?,
                    approval_status = ?,
                    notes = ?
                WHERE id = ?";
        $upd = $pdo->prepare($sql);
        $upd->execute([
            $transfer_date,
            $reference_no,
            $from_account_id,
            $to_account_id,
            $from_account_id,
            $to_account_id,
            $business_unit,
            $amount,
            $approval_status,
            $notes,
            $id
        ]);

        flash('success', 'Cash transfer updated successfully.');
        header('Location: cash_transfers.php');
        exit;
    }

    $row = array_merge($row, [
        'transfer_date' => $transfer_date,
        'reference_no' => $reference_no,
        'from_account_id' => $from_account_id,
        'to_account_id' => $to_account_id,
        'from_account' => $from_account_id,
        'to_account' => $to_account_id,
        'business_unit' => $business_unit,
        'amount' => $amount,
        'approval_status' => $approval_status,
        'notes' => $notes,
    ]);
}

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper">
  <section class="content-header">
    <h1>Edit Cash Transfer</h1>
  </section>

  <section class="content">
    <?php if ($success): ?>
      <div class="alert alert-success"><?php echo htmlspecialchars($success); ?></div>
    <?php endif; ?>
    <?php if ($error): ?>
      <div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div>
    <?php endif; ?>

    <div class="box box-primary">
      <form method="post" action="cash_transfer_edit.php?id=<?php echo (int)$id; ?>">
        <input type="hidden" name="id" value="<?php echo (int)$id; ?>">
        <div class="box-body">
          <div class="row">
            <div class="col-md-4">
              <div class="form-group">
                <label>Date <span class="text-danger">*</span></label>
                <input type="date" name="transfer_date" class="form-control" value="<?php echo htmlspecialchars((string)($row['transfer_date'] ?? '')); ?>" required>
              </div>
            </div>
            <div class="col-md-4">
              <div class="form-group">
                <label>Reference No</label>
                <input type="text" name="reference_no" class="form-control" value="<?php echo htmlspecialchars((string)($row['reference_no'] ?? '')); ?>">
              </div>
            </div>
            <div class="col-md-4">
              <div class="form-group">
                <label>Business Unit</label>
                <input type="text" name="business_unit" class="form-control" value="<?php echo htmlspecialchars((string)($row['business_unit'] ?? '')); ?>">
              </div>
            </div>

            <div class="col-md-6">
              <div class="form-group">
                <label>From Account <span class="text-danger">*</span></label>
                <select name="from_account_id" class="form-control" required>
                  <option value="">-- Select From Account --</option>
                  <?php foreach ($accounts as $acc): ?>
                    <?php $selectedFrom = (int)($row['from_account_id'] ?: $row['from_account'] ?: 0) === (int)$acc['id']; ?>
                    <option value="<?php echo (int)$acc['id']; ?>" <?php echo $selectedFrom ? 'selected' : ''; ?>>
                      <?php echo htmlspecialchars($acc['account_name'] . (!empty($acc['bank_name']) ? ' - ' . $acc['bank_name'] : '')); ?>
                    </option>
                  <?php endforeach; ?>
                </select>
              </div>
            </div>

            <div class="col-md-6">
              <div class="form-group">
                <label>To Account <span class="text-danger">*</span></label>
                <select name="to_account_id" class="form-control" required>
                  <option value="">-- Select To Account --</option>
                  <?php foreach ($accounts as $acc): ?>
                    <?php $selectedTo = (int)($row['to_account_id'] ?: $row['to_account'] ?: 0) === (int)$acc['id']; ?>
                    <option value="<?php echo (int)$acc['id']; ?>" <?php echo $selectedTo ? 'selected' : ''; ?>>
                      <?php echo htmlspecialchars($acc['account_name'] . (!empty($acc['bank_name']) ? ' - ' . $acc['bank_name'] : '')); ?>
                    </option>
                  <?php endforeach; ?>
                </select>
              </div>
            </div>

            <div class="col-md-4">
              <div class="form-group">
                <label>Amount <span class="text-danger">*</span></label>
                <input type="number" step="0.01" min="0" name="amount" class="form-control" value="<?php echo htmlspecialchars((string)($row['amount'] ?? '0')); ?>" required>
              </div>
            </div>
            <div class="col-md-4">
              <div class="form-group">
                <label>Status</label>
                <select name="approval_status" class="form-control">
                  <?php $status = strtolower((string)($row['approval_status'] ?? 'pending')); ?>
                  <option value="pending" <?php echo $status === 'pending' ? 'selected' : ''; ?>>Pending</option>
                  <option value="approved" <?php echo $status === 'approved' ? 'selected' : ''; ?>>Approved</option>
                  <option value="rejected" <?php echo $status === 'rejected' ? 'selected' : ''; ?>>Rejected</option>
                </select>
              </div>
            </div>
            <div class="col-md-12">
              <div class="form-group">
                <label>Notes</label>
                <textarea name="notes" class="form-control" rows="4"><?php echo htmlspecialchars((string)($row['notes'] ?? '')); ?></textarea>
              </div>
            </div>
          </div>
        </div>

        <div class="box-footer">
          <a href="cash_transfers.php" class="btn btn-default">Back</a>
          <button type="submit" class="btn btn-primary"><i class="fa fa-save"></i> Update Transfer</button>
        </div>
      </form>
    </div>
  </section>
</div>
<?php include "../includes/footer.php"; ?>
