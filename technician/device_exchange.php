<?php
require_once "../includes/auth.php";
requireRole(['technician']);
require_once "../config/db.php";

$pageTitle = "Device Exchange";
$userId = (int)($_SESSION['user_id'] ?? 0);

function h($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

function flash_set($type, $msg){ $_SESSION[$type] = $msg; }
function flash_get($type){ $m = $_SESSION[$type] ?? ''; unset($_SESSION[$type]); return $m; }

// Ensure table exists if SQL was not imported yet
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

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_exchange'])) {
    $oldDeviceId = (int)($_POST['old_device_id'] ?? 0);
    $newDeviceId = (int)($_POST['new_device_id'] ?? 0);
    $reason      = trim($_POST['request_reason'] ?? '');
    $notes       = trim($_POST['request_notes'] ?? '');

    try {
        if ($oldDeviceId <= 0 || $newDeviceId <= 0) {
            throw new Exception("Chagua device iliyoharibika na device mpya ya kubadilisha.");
        }
        if ($oldDeviceId === $newDeviceId) {
            throw new Exception("Device ya zamani na mpya haziwezi kuwa sawa.");
        }
        if ($reason === '') {
            throw new Exception("Andika sababu ya exchange.");
        }

        // Verify old device belongs to an approved/paid invoice handled by this technician
        $oldStmt = $pdo->prepare("SELECT ii.device_id, i.id AS invoice_id, i.customer_id
                                  FROM invoice_items ii
                                  JOIN invoices i ON i.id = ii.invoice_id
                                  WHERE ii.device_id = ?
                                    AND i.technician_id = ?
                                    AND LOWER(COALESCE(i.invoice_status,'')) IN ('approved','paid')
                                  ORDER BY i.id DESC
                                  LIMIT 1");
        $oldStmt->execute([$oldDeviceId, $userId]);
        $oldRow = $oldStmt->fetch(PDO::FETCH_ASSOC);
        if (!$oldRow) {
            throw new Exception("Device ya zamani haijapatikana kwenye invoice zako zilizo approved/paid.");
        }

        // Verify replacement device is held by this technician and has never been used in any invoice
        // IMPORTANT: tunatumia devices.current_holder_* kama source of truth, kwa sababu baadhi ya old allocations
        // kwenye database zina allocation_status tupu ('') badala ya 'allocated'. Hii ndiyo ilikuwa inasababisha
        // device inayoonekana kwenye list kukataliwa wakati wa save.
        $newStmt = $pdo->prepare("SELECT d.id
                                  FROM devices d
                                  WHERE d.id = ?
                                    AND d.status = 'assigned'
                                    AND d.current_holder_type = 'technician'
                                    AND d.current_holder_id = ?
                                    AND NOT EXISTS (
                                        SELECT 1 FROM invoice_items x
                                        WHERE x.device_id = d.id
                                    )
                                  LIMIT 1");
        $newStmt->execute([$newDeviceId, $userId]);
        if (!$newStmt->fetchColumn()) {
            throw new Exception("Device mpya lazima iwe kwenye stock yako, unaihold wewe, status yake iwe assigned, na isiwe imetumika kwenye invoice yoyote.");
        }

        // Prevent duplicate pending request for same old/new device
        $dup = $pdo->prepare("SELECT id FROM device_exchange_requests
                              WHERE approval_status = 'pending'
                                AND (old_device_id = ? OR new_device_id = ?)
                              LIMIT 1");
        $dup->execute([$oldDeviceId, $newDeviceId]);
        if ($dup->fetchColumn()) {
            throw new Exception("Kuna pending exchange request ya device hii tayari.");
        }

        $ins = $pdo->prepare("INSERT INTO device_exchange_requests
            (old_device_id, new_device_id, customer_id, invoice_id, technician_id, request_reason, request_notes, request_date, approval_status)
            VALUES (?, ?, ?, ?, ?, ?, ?, CURDATE(), 'pending')");
        $ins->execute([
            $oldDeviceId,
            $newDeviceId,
            (int)$oldRow['customer_id'],
            (int)$oldRow['invoice_id'],
            $userId,
            $reason,
            $notes
        ]);

        flash_set('success', 'Exchange request imetumwa. Inasubiri approval ya accountant/admin.');
        header("Location: device_exchange.php");
        exit;
    } catch (Throwable $e) {
        flash_set('error', $e->getMessage());
        header("Location: device_exchange.php");
        exit;
    }
}

$oldDevices = $pdo->prepare("SELECT d.id, d.device_name, d.imei_no, d.simcard_no, d.plate_no,
                                    c.customer_name, i.invoice_no, i.id AS invoice_id
                             FROM invoice_items ii
                             JOIN invoices i ON i.id = ii.invoice_id
                             JOIN devices d ON d.id = ii.device_id
                             LEFT JOIN customers c ON c.id = i.customer_id
                             WHERE i.technician_id = ?
                               AND ii.item_type = 'device'
                               AND ii.device_id IS NOT NULL
                               AND LOWER(COALESCE(i.invoice_status,'')) IN ('approved','paid')
                             GROUP BY d.id, i.id
                             ORDER BY i.id DESC, d.id DESC");
$oldDevices->execute([$userId]);
$oldDevices = $oldDevices->fetchAll(PDO::FETCH_ASSOC);

$newDevices = $pdo->prepare("SELECT d.id, d.device_name, d.imei_no, d.simcard_no, d.plate_no,
                                    MAX(da.assigned_at) AS assigned_at
                             FROM devices d
                             LEFT JOIN device_allocations da
                                    ON da.device_id = d.id AND da.technician_id = ?
                             WHERE d.status = 'assigned'
                               AND d.current_holder_type = 'technician'
                               AND d.current_holder_id = ?
                               AND NOT EXISTS (
                                   SELECT 1 FROM invoice_items x
                                   WHERE x.device_id = d.id
                               )
                             GROUP BY d.id, d.device_name, d.imei_no, d.simcard_no, d.plate_no
                             ORDER BY d.id DESC");
$newDevices->execute([$userId, $userId]);
$newDevices = $newDevices->fetchAll(PDO::FETCH_ASSOC);

$requests = $pdo->prepare("SELECT er.*, 
                                  od.device_name AS old_name, od.imei_no AS old_imei,
                                  nd.device_name AS new_name, nd.imei_no AS new_imei,
                                  c.customer_name, i.invoice_no, u.full_name AS approved_by_name
                           FROM device_exchange_requests er
                           LEFT JOIN devices od ON od.id = er.old_device_id
                           LEFT JOIN devices nd ON nd.id = er.new_device_id
                           LEFT JOIN customers c ON c.id = er.customer_id
                           LEFT JOIN invoices i ON i.id = er.invoice_id
                           LEFT JOIN users u ON u.id = er.approved_by
                           WHERE er.technician_id = ?
                           ORDER BY er.id DESC");
$requests->execute([$userId]);
$requests = $requests->fetchAll(PDO::FETCH_ASSOC);

$success = flash_get('success');
$error = flash_get('error');

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<link rel="stylesheet" href="../bower_components/datatables.net-bs/css/dataTables.bootstrap.min.css">

<div class="content-wrapper">
  <section class="content-header">
    <h1>Device Exchange <small>Badilisha device iliyoharibika</small></h1>
  </section>

  <section class="content">
    <?php if ($success): ?><div class="alert alert-success"><?= h($success) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-danger"><?= h($error) ?></div><?php endif; ?>

    <div class="box box-primary">
      <div class="box-header with-border"><h3 class="box-title">Create Exchange Request</h3></div>
      <form method="post">
        <div class="box-body">
          <div class="row">
            <div class="col-md-6">
              <div class="form-group">
                <label>Device iliyoharibika / ya mteja</label>
                <input type="text" class="form-control device-search-input" data-target="#old_device_id" placeholder="Search kwa IMEI, device, invoice, customer, plate..." style="margin-bottom:8px;">
                <select name="old_device_id" id="old_device_id" class="form-control device-search-select" size="8" required>
                  <option value="">-- Chagua device ya zamani --</option>
                  <?php foreach ($oldDevices as $d): ?>
                    <?php
                      $oldLabel = ($d['imei_no'] ?: 'NO IMEI') . ' | ' . $d['device_name'] . ' | Invoice: ' . ($d['invoice_no'] ?? '-') . ' | Customer: ' . ($d['customer_name'] ?? '-') . ' | Plate: ' . ($d['plate_no'] ?? '-');
                    ?>
                    <option value="<?= (int)$d['id'] ?>" data-search="<?= h(strtolower($oldLabel)) ?>">
                      <?= h($oldLabel) ?>
                    </option>
                  <?php endforeach; ?>
                </select>
                <small class="text-muted">List inaonyesha device ambazo zipo kwenye stock yako tu na hazijatumika.</small>
              </div>
            </div>
            <div class="col-md-6">
              <div class="form-group">
                <label>Device mpya unayohold wewe (unused)</label>
                <input type="text" class="form-control device-search-input" data-target="#new_device_id" placeholder="Search kwa IMEI, device, serial, SIM, plate..." style="margin-bottom:8px;">
                <select name="new_device_id" id="new_device_id" class="form-control device-search-select" size="8" required>
                  <option value="">-- Chagua device mpya --</option>
                  <?php foreach ($newDevices as $d): ?>
                    <?php
                      $newLabel = ($d['imei_no'] ?: 'NO IMEI') . ' | ' . $d['device_name'] . ' | SIM: ' . ($d['simcard_no'] ?? '-') . ' | Plate: ' . ($d['plate_no'] ?? '-') . ' | Held by: You';
                    ?>
                    <option value="<?= (int)$d['id'] ?>" data-search="<?= h(strtolower($newLabel)) ?>">
                      <?= h($newLabel) ?>
                    </option>
                  <?php endforeach; ?>
                </select>
                <small class="text-muted">List inaonyesha device unazohold wewe tu, status assigned, na hazijatumika kwenye invoice yoyote.</small>
              </div>
            </div>
          </div>

          <div class="form-group">
            <label>Sababu ya exchange</label>
            <textarea name="request_reason" class="form-control" rows="3" required placeholder="Mfano: Device haipokei network / imeungua / haireport location"></textarea>
          </div>
          <div class="form-group">
            <label>Maelezo ya ziada</label>
            <textarea name="request_notes" class="form-control" rows="2" placeholder="Maelezo yoyote ya ziada"></textarea>
          </div>
        </div>
        <div class="box-footer">
          <button type="submit" name="submit_exchange" class="btn btn-primary"><i class="fa fa-send"></i> Submit for Approval</button>
        </div>
      </form>
    </div>

    <div class="box">
      <div class="box-header with-border"><h3 class="box-title">My Exchange Requests</h3></div>
      <div class="box-body table-responsive">
        <table id="exchangeTable" class="table table-bordered table-striped">
          <thead>
            <tr>
              <th>#</th><th>Date</th><th>Invoice</th><th>Customer</th><th>Old IMEI</th><th>New IMEI</th><th>Status</th><th>Approved By</th><th>Reason</th>
            </tr>
          </thead>
          <tbody>
            <?php $n=1; foreach ($requests as $r): ?>
              <tr>
                <td><?= $n++ ?></td>
                <td><?= h($r['request_date']) ?></td>
                <td><?= h($r['invoice_no'] ?? '-') ?></td>
                <td><?= h($r['customer_name'] ?? '-') ?></td>
                <td><?= h(($r['old_imei'] ?? '-') . ' / ' . ($r['old_name'] ?? '-')) ?></td>
                <td><?= h(($r['new_imei'] ?? '-') . ' / ' . ($r['new_name'] ?? '-')) ?></td>
                <td>
                  <?php if ($r['approval_status'] === 'approved'): ?><span class="label label-success">Approved</span>
                  <?php elseif ($r['approval_status'] === 'rejected'): ?><span class="label label-danger">Rejected</span>
                  <?php else: ?><span class="label label-warning">Pending</span><?php endif; ?>
                </td>
                <td><?= h($r['approved_by_name'] ?? '-') ?></td>
                <td><?= h($r['request_reason'] ?? '-') ?></td>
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
$(function(){
  $('#exchangeTable').DataTable({pageLength:25, order:[[0,'desc']]});

  $('.device-search-input').on('keyup', function(){
    var q = $(this).val().toLowerCase().trim();
    var target = $(this).data('target');
    var $select = $(target);

    $select.find('option').each(function(){
      var value = $(this).attr('value');
      if (!value) { $(this).show(); return; }

      var text = ($(this).data('search') || $(this).text()).toString().toLowerCase();
      if (text.indexOf(q) !== -1) {
        $(this).show();
      } else {
        $(this).hide();
      }
    });

    // Auto select first matching option only when user narrows to one visible device
    var $visible = $select.find('option[value!=""]').filter(function(){ return $(this).css('display') !== 'none'; });
    if ($visible.length === 1) {
      $select.val($visible.first().val());
    } else if ($select.find('option:selected').css('display') === 'none') {
      $select.val('');
    }
  });
});
</script>
