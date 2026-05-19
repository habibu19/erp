<?php
require_once "../includes/auth.php";
requireRole(['accountant','admin']);
require_once "../config/db.php";

$pageTitle = "Device Exchange Approvals";
$userId = (int)($_SESSION['user_id'] ?? 0);

function h($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function flash_set($type, $msg){ $_SESSION[$type] = $msg; }
function flash_get($type){ $m = $_SESSION[$type] ?? ''; unset($_SESSION[$type]); return $m; }

$pdo->exec("CREATE TABLE IF NOT EXISTS `device_exchange_requests` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `old_device_id` int(11) NOT NULL,
  `new_device_id` int(11) DEFAULT NULL,
  `customer_id` int(11) DEFAULT NULL,
  `invoice_id` int(11) DEFAULT NULL,
  `technician_id` int(11) NOT NULL,
  `request_reason` text DEFAULT NULL,
  `request_notes` text DEFAULT NULL,
  `request_date` date NOT NULL,
  `approval_status` enum('pending','approved','rejected') DEFAULT 'pending',
  `approved_by` int(11) DEFAULT NULL,
  `approved_at` datetime DEFAULT NULL,
  `rejection_reason` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['exchange_action'])) {
    $requestId = (int)($_POST['request_id'] ?? 0);
    $action = $_POST['exchange_action'] ?? '';
    $rejectionReason = trim($_POST['rejection_reason'] ?? '');

    try {
        if ($requestId <= 0) { throw new Exception("Request ID missing."); }

        $pdo->beginTransaction();

        $stmt = $pdo->prepare("SELECT er.*, 
                                      od.imei_no AS old_imei, od.notes AS old_notes,
                                      nd.imei_no AS new_imei, nd.device_name AS new_device_name, nd.simcard_no AS new_simcard_no, nd.plate_no AS new_plate_no,
                                      i.invoice_no
                               FROM device_exchange_requests er
                               JOIN devices od ON od.id = er.old_device_id
                               JOIN devices nd ON nd.id = er.new_device_id
                               LEFT JOIN invoices i ON i.id = er.invoice_id
                               WHERE er.id = ?
                               LIMIT 1 FOR UPDATE");
        $stmt->execute([$requestId]);
        $req = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$req) { throw new Exception("Exchange request haijapatikana."); }
        if ($req['approval_status'] !== 'pending') { throw new Exception("Request hii tayari imeshafanyiwa action."); }

        if ($action === 'reject') {
            if ($rejectionReason === '') { $rejectionReason = 'Rejected'; }
            $upd = $pdo->prepare("UPDATE device_exchange_requests
                                  SET approval_status='rejected', approved_by=?, approved_at=NOW(), rejection_reason=?
                                  WHERE id=?");
            $upd->execute([$userId, $rejectionReason, $requestId]);
            $pdo->commit();
            flash_set('success', 'Exchange request imekataliwa.');
            header("Location: device_exchanges.php"); exit;
        }

        if ($action !== 'approve') { throw new Exception("Action si sahihi."); }

        $newDeviceId = (int)$req['new_device_id'];
        $oldDeviceId = (int)$req['old_device_id'];
        $technicianId = (int)$req['technician_id'];
        $customerId = (int)$req['customer_id'];
        $invoiceId = (int)$req['invoice_id'];

        // Verify replacement device is still held by that technician and unused
        // Tunatumia devices.current_holder_* kama source of truth ili kuepuka shida ya allocation_status kuwa tupu kwenye data za zamani.
        $checkNew = $pdo->prepare("SELECT id FROM devices
                                   WHERE id = ?
                                     AND status = 'assigned'
                                     AND current_holder_type = 'technician'
                                     AND current_holder_id = ?
                                     AND NOT EXISTS (
                                         SELECT 1 FROM invoice_items x
                                         WHERE x.device_id = devices.id
                                     )
                                   LIMIT 1 FOR UPDATE");
        $checkNew->execute([$newDeviceId, $technicianId]);
        if (!$checkNew->fetchColumn()) {
            throw new Exception("Device mpya haipo tena kwenye stock ya technician au imeshatumika kwenye invoice.");
        }

        // Get latest allocation record if it exists; baadhi ya data za zamani zina status tupu, hivyo hatulazimishi allocation_status='allocated'.
        $alloc = $pdo->prepare("SELECT id FROM device_allocations
                                WHERE device_id = ? AND technician_id = ?
                                ORDER BY assigned_at DESC, id DESC LIMIT 1 FOR UPDATE");
        $alloc->execute([$newDeviceId, $technicianId]);
        $allocationId = (int)$alloc->fetchColumn();

        $noteOld = trim((string)($req['old_notes'] ?? ''));
        $noteOld .= ($noteOld ? "\n" : "") . "Exchanged/Damaged via request #{$requestId} on " . date('Y-m-d H:i:s') . ". Replaced by IMEI: " . ($req['new_imei'] ?? '-');

        // Old device becomes damaged and returned to store record
        $updOld = $pdo->prepare("UPDATE devices
                                 SET status='damaged', condition_status='faulty', current_holder_type='store', current_holder_id=NULL, notes=?, updated_at=NOW()
                                 WHERE id=?");
        $updOld->execute([$noteOld, $oldDeviceId]);

        // New device now belongs to same customer; do not create new invoice/sale amount
        $updNew = $pdo->prepare("UPDATE devices
                                 SET status='sold', current_holder_type='customer', current_holder_id=?, assigned_customer_id=?, updated_at=NOW()
                                 WHERE id=?");
        $updNew->execute([$customerId ?: null, $customerId ?: null, $newDeviceId]);

        // Close technician allocation for replacement device, if allocation record exists
        if ($allocationId > 0) {
            $updAlloc = $pdo->prepare("UPDATE device_allocations
                                       SET allocation_status='used', closed_at=NOW(), invoice_id=?, notes=CONCAT(COALESCE(notes,''), ?), updated_at=NOW()
                                       WHERE id=?");
            $updAlloc->execute([$invoiceId ?: null, " | Used for device exchange request #{$requestId}", $allocationId]);
        }

        // Update invoice item to show current replacement device; sale quantity/value remains unchanged
        if ($invoiceId > 0) {
            $updItem = $pdo->prepare("UPDATE invoice_items
                                      SET device_id=?, description=?, imei_no=?, simcard_no=?, plate_no=?, updated_at=NOW()
                                      WHERE invoice_id=? AND device_id=? LIMIT 1");
            $updItem->execute([
                $newDeviceId,
                $req['new_device_name'] ?: 'GPS Tracker',
                $req['new_imei'],
                $req['new_simcard_no'],
                $req['new_plate_no'],
                $invoiceId,
                $oldDeviceId
            ]);
        }

        $approve = $pdo->prepare("UPDATE device_exchange_requests
                                  SET approval_status='approved', approved_by=?, approved_at=NOW(), rejection_reason=NULL
                                  WHERE id=?");
        $approve->execute([$userId, $requestId]);

        $pdo->commit();
        flash_set('success', 'Exchange ime-approved. Old device imewekwa damaged, new device imeenda kwa customer, na stock ya technician imefungwa.');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        flash_set('error', $e->getMessage());
    }

    header("Location: device_exchanges.php");
    exit;
}

$status = $_GET['status'] ?? 'pending';
$where = "";
$params = [];
if (in_array($status, ['pending','approved','rejected'], true)) {
    $where = "WHERE er.approval_status = ?";
    $params[] = $status;
}

$sql = "SELECT er.*, 
               od.device_name AS old_name, od.imei_no AS old_imei, od.simcard_no AS old_sim,
               nd.device_name AS new_name, nd.imei_no AS new_imei, nd.simcard_no AS new_sim,
               c.customer_name, c.phone AS customer_phone,
               i.invoice_no,
               tech.full_name AS technician_name,
               approver.full_name AS approved_by_name
        FROM device_exchange_requests er
        LEFT JOIN devices od ON od.id = er.old_device_id
        LEFT JOIN devices nd ON nd.id = er.new_device_id
        LEFT JOIN customers c ON c.id = er.customer_id
        LEFT JOIN invoices i ON i.id = er.invoice_id
        LEFT JOIN users tech ON tech.id = er.technician_id
        LEFT JOIN users approver ON approver.id = er.approved_by
        $where
        ORDER BY FIELD(er.approval_status,'pending','approved','rejected'), er.id DESC";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

$success = flash_get('success');
$error = flash_get('error');

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<link rel="stylesheet" href="../bower_components/datatables.net-bs/css/dataTables.bootstrap.min.css">

<div class="content-wrapper">
  <section class="content-header">
    <h1>Device Exchange Approvals</h1>
  </section>

  <section class="content">
    <?php if ($success): ?><div class="alert alert-success"><?= h($success) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-danger"><?= h($error) ?></div><?php endif; ?>

    <div class="box box-primary">
      <div class="box-header with-border">
        <h3 class="box-title">Exchange Requests</h3>
        <div class="box-tools pull-right">
          <a href="?status=pending" class="btn btn-xs btn-warning">Pending</a>
          <a href="?status=approved" class="btn btn-xs btn-success">Approved</a>
          <a href="?status=rejected" class="btn btn-xs btn-danger">Rejected</a>
          <a href="?status=all" class="btn btn-xs btn-default">All</a>
        </div>
      </div>
      <div class="box-body table-responsive">
        <table id="exchangeApprovalTable" class="table table-bordered table-striped">
          <thead>
            <tr>
              <th>#</th><th>Date</th><th>Technician</th><th>Invoice</th><th>Customer</th><th>Old Device</th><th>New Device</th><th>Reason</th><th>Status</th><th>Action</th>
            </tr>
          </thead>
          <tbody>
            <?php $n=1; foreach ($rows as $r): ?>
              <tr>
                <td><?= $n++ ?></td>
                <td><?= h($r['request_date']) ?></td>
                <td><?= h($r['technician_name'] ?? '-') ?></td>
                <td><?= h($r['invoice_no'] ?? '-') ?></td>
                <td><?= h(($r['customer_name'] ?? '-') . ' ' . ($r['customer_phone'] ? '(' . $r['customer_phone'] . ')' : '')) ?></td>
                <td><?= h(($r['old_imei'] ?? '-') . ' / ' . ($r['old_name'] ?? '-') . ' / SIM: ' . ($r['old_sim'] ?? '-')) ?></td>
                <td><?= h(($r['new_imei'] ?? '-') . ' / ' . ($r['new_name'] ?? '-') . ' / SIM: ' . ($r['new_sim'] ?? '-')) ?></td>
                <td><?= h($r['request_reason'] ?? '-') ?></td>
                <td>
                  <?php if ($r['approval_status'] === 'approved'): ?><span class="label label-success">Approved</span>
                  <?php elseif ($r['approval_status'] === 'rejected'): ?><span class="label label-danger">Rejected</span>
                  <?php else: ?><span class="label label-warning">Pending</span><?php endif; ?>
                  <?php if (!empty($r['approved_by_name'])): ?><br><small><?= h($r['approved_by_name']) ?></small><?php endif; ?>
                </td>
                <td style="min-width:210px;">
                  <?php if ($r['approval_status'] === 'pending'): ?>
                    <form method="post" style="display:inline-block" onsubmit="return confirm('Approve exchange hii?');">
                      <input type="hidden" name="request_id" value="<?= (int)$r['id'] ?>">
                      <button type="submit" name="exchange_action" value="approve" class="btn btn-xs btn-success"><i class="fa fa-check"></i> Approve</button>
                    </form>
                    <form method="post" style="display:inline-block; margin-top:5px;" onsubmit="return confirm('Reject exchange hii?');">
                      <input type="hidden" name="request_id" value="<?= (int)$r['id'] ?>">
                      <input type="text" name="rejection_reason" class="form-control input-sm" placeholder="Reason" style="width:120px; display:inline-block;">
                      <button type="submit" name="exchange_action" value="reject" class="btn btn-xs btn-danger"><i class="fa fa-times"></i> Reject</button>
                    </form>
                  <?php else: ?>
                    <small><?= h($r['approved_at'] ?? '-') ?></small>
                    <?php if ($r['approval_status'] === 'rejected'): ?><br><small><?= h($r['rejection_reason'] ?? '') ?></small><?php endif; ?>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </section>
</div>

<?php include "../includes/footer.php"; ?>
<script src="../bower_components/datatables.net/js/jquery.dataTables.min.js"></script>
<script src="../bower_components/datatables.net-bs/js/dataTables.bootstrap.min.js"></script>
<script>
$(function(){ $('#exchangeApprovalTable').DataTable({pageLength:25, order:[[0,'desc']]}); });
</script>
