<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";

$pageTitle = "Cash Transfers";
$sql = "SELECT ct.*, 
        CASE WHEN COALESCE(NULLIF(ct.from_account_id,0), NULLIF(ct.from_account,0)) > 0 
            THEN COALESCE(NULLIF(ct.from_account_id,0), NULLIF(ct.from_account,0)) ELSE NULL END AS resolved_from_id,
        CASE WHEN COALESCE(NULLIF(ct.to_account_id,0), NULLIF(ct.to_account,0)) > 0 
            THEN COALESCE(NULLIF(ct.to_account_id,0), NULLIF(ct.to_account,0)) ELSE NULL END AS resolved_to_id,
        fb.account_name AS from_account_name, fb.bank_name AS from_bank_name,
        tb.account_name AS to_account_name, tb.bank_name AS to_bank_name,
        u1.full_name AS created_by_name, u2.full_name AS approved_by_name
        FROM cash_transfers ct
        LEFT JOIN bank_accounts fb ON fb.id = COALESCE(NULLIF(ct.from_account_id,0), NULLIF(ct.from_account,0))
        LEFT JOIN bank_accounts tb ON tb.id = COALESCE(NULLIF(ct.to_account_id,0), NULLIF(ct.to_account,0))
        LEFT JOIN users u1 ON u1.id = ct.created_by
        LEFT JOIN users u2 ON u2.id = ct.approved_by
        ORDER BY ct.created_at DESC, ct.transfer_date DESC, ct.id DESC";
$rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
$success = flash('success');
$error = flash('error');
include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper">
  <section class="content-header">
    <h1>Cash Transfers</h1>
  </section>

  <section class="content">
    <?php if ($success): ?>
      <div class="alert alert-success"><?php echo htmlspecialchars($success); ?></div>
    <?php endif; ?>
    <?php if ($error): ?>
      <div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div>
    <?php endif; ?>

    <div class="box">
      <div class="box-header with-border">
        <h3 class="box-title">Transfer Records</h3>
      </div>

      <div class="box-body table-responsive">
        <table class="table table-bordered table-striped">
          <thead>
            <tr>
              <th>#</th>
              <th>Date</th>
              <th>Reference</th>
              <th>From</th>
              <th>To</th>
              <th>Business Unit</th>
              <th>Amount</th>
              <th>Status</th>
              <th>Created By</th>
              <th>Approved By</th>
              <th>Notes</th>
              <th width="150">Action</th>
            </tr>
          </thead>
          <tbody>
            <?php if ($rows): ?>
              <?php foreach ($rows as $row): ?>
                <?php
                  $fromLabel = trim(
                    ($row['from_account_name'] ?: ('Account #' . ($row['resolved_from_id'] ?: $row['from_account'] ?: '-'))) .
                    (!empty($row['from_bank_name']) ? ' - ' . $row['from_bank_name'] : '')
                  );
                  $toLabel = trim(
                    ($row['to_account_name'] ?: ('Account #' . ($row['resolved_to_id'] ?: $row['to_account'] ?: '-'))) .
                    (!empty($row['to_bank_name']) ? ' - ' . $row['to_bank_name'] : '')
                  );
                  $status = strtolower((string)($row['approval_status'] ?? 'pending'));
                  $statusClass = $status === 'approved' ? 'success' : ($status === 'rejected' ? 'danger' : 'warning');
                ?>
                <tr>
                  <td><?php echo (int)$row['id']; ?></td>
                  <td><?php echo htmlspecialchars($row['transfer_date']); ?></td>
                  <td><?php echo htmlspecialchars($row['reference_no'] ?: ('CTR-' . $row['id'])); ?></td>
                  <td><?php echo htmlspecialchars($fromLabel); ?></td>
                  <td><?php echo htmlspecialchars($toLabel); ?></td>
                  <td><?php echo htmlspecialchars($row['business_unit'] ?: '-'); ?></td>
                  <td><?php echo number_format((float)$row['amount'], 2); ?></td>
                  <td><span class="label label-<?php echo $statusClass; ?>"><?php echo htmlspecialchars($status ?: 'pending'); ?></span></td>
                  <td><?php echo htmlspecialchars($row['created_by_name'] ?: '-'); ?></td>
                  <td><?php echo htmlspecialchars($row['approved_by_name'] ?: '-'); ?></td>
                  <td><?php echo htmlspecialchars($row['notes'] ?: '-'); ?></td>
                  <td>
                    <a href="cash_transfer_edit.php?id=<?php echo (int)$row['id']; ?>" class="btn btn-warning btn-xs">
                      <i class="fa fa-edit"></i> Edit
                    </a>
                    <a href="cash_transfer_delete.php?id=<?php echo (int)$row['id']; ?>" class="btn btn-danger btn-xs" onclick="return confirm('Una uhakika unataka kufuta transfer hii?');">
                      <i class="fa fa-trash"></i> Delete
                    </a>
                  </td>
                </tr>
              <?php endforeach; ?>
            <?php else: ?>
              <tr><td colspan="12" class="text-center">No records found</td></tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </section>
</div>
<?php include "../includes/footer.php"; ?>
