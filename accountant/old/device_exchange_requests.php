<?php
require_once "../includes/auth.php";
requireRole(['accountant']);
require_once "../config/db.php";
require_once "../includes/functions.php";
ensureDeviceExchangeTable($pdo);
$pageTitle = "Device Exchange Approval";
$error=''; $success=flash('success');
if ($_SERVER['REQUEST_METHOD']==='POST') {
    $request_id=(int)($_POST['request_id'] ?? 0);
    $action=$_POST['action'] ?? '';
    $new_device_id=(int)($_POST['new_device_id'] ?? 0);
    $reason=trim($_POST['rejection_reason'] ?? '');
    try {
        $pdo->beginTransaction();
        $stmt=$pdo->prepare("SELECT r.*, od.status AS old_status, od.assigned_customer_id, od.current_holder_id, od.device_name AS old_device_name, od.imei_no AS old_imei FROM device_exchange_requests r LEFT JOIN devices od ON od.id=r.old_device_id WHERE r.id=? LIMIT 1");
        $stmt->execute([$request_id]); $req=$stmt->fetch(PDO::FETCH_ASSOC);
        if (!$req) throw new Exception('Request not found.');
        if (($req['approval_status'] ?? '') !== 'pending') throw new Exception('Request already processed.');
        if ($action==='approve') {
            if ($new_device_id<=0) throw new Exception('Select replacement device.');
            $stmt=$pdo->prepare("SELECT * FROM devices WHERE id=? AND status IN ('in_store','exchange','returned') LIMIT 1");
            $stmt->execute([$new_device_id]); $new=$stmt->fetch(PDO::FETCH_ASSOC);
            if (!$new) throw new Exception('Replacement device is not available.');
            $pdo->prepare("UPDATE devices SET status='exchange', current_holder_type='store', current_holder_id=NULL WHERE id=?")->execute([$req['old_device_id']]);
            $pdo->prepare("UPDATE devices SET status='sold', current_holder_type='customer', current_holder_id=?, assigned_customer_id=?, plate_no=COALESCE(?, plate_no), simcard_no=COALESCE(?, simcard_no) WHERE id=?")->execute([$req['customer_id'] ?: $req['current_holder_id'],$req['customer_id'] ?: $req['assigned_customer_id'],$new['plate_no'],$new['simcard_no'],$new_device_id]);
            try { $pdo->prepare("INSERT INTO stock_movements (device_id, movement_type, from_location, to_location, from_status, to_status, technician_id, customer_id, invoice_id, reference_type, reference_id, movement_date, done_by, notes) VALUES (?, 'exchange_out', 'customer', 'store', 'sold', 'exchange', ?, ?, ?, 'exchange', ?, NOW(), ?, ?)")->execute([$req['old_device_id'],$req['technician_id'],$req['customer_id'],$req['invoice_id'],$request_id,$_SESSION['user_id'],'Returned device for exchange']); } catch (Throwable $e) {}
            try { $pdo->prepare("INSERT INTO stock_movements (device_id, movement_type, from_location, to_location, from_status, to_status, technician_id, customer_id, invoice_id, reference_type, reference_id, movement_date, done_by, notes) VALUES (?, 'exchange_in', 'store', 'customer', ?, 'sold', ?, ?, ?, 'exchange', ?, NOW(), ?, ?)")->execute([$new_device_id,$new['status'],$req['technician_id'],$req['customer_id'],$req['invoice_id'],$request_id,$_SESSION['user_id'],'Replacement device delivered']); } catch (Throwable $e) {}
            $pdo->prepare("UPDATE device_exchange_requests SET approval_status='approved', new_device_id=?, approved_by=?, approved_at=NOW(), rejection_reason=NULL WHERE id=?")->execute([$new_device_id,$_SESSION['user_id'],$request_id]);
            $pdo->commit(); flash('success','Device exchange approved successfully.');
        } elseif ($action==='reject') {
            $pdo->prepare("UPDATE device_exchange_requests SET approval_status='rejected', approved_by=?, approved_at=NOW(), rejection_reason=? WHERE id=?")->execute([$_SESSION['user_id'],$reason ?: null,$request_id]);
            $pdo->commit(); flash('success','Exchange request rejected.');
        }
        header('Location: device_exchange_requests.php'); exit;
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); $error=$e->getMessage(); }
}
$available = $pdo->query("SELECT id, device_name, imei_no, status FROM devices WHERE status IN ('in_store','exchange','returned') ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
$rows = $pdo->query("SELECT r.*, c.customer_name, t.full_name AS technician_name, od.device_name AS old_device_name, od.imei_no AS old_imei, nd.device_name AS new_device_name, nd.imei_no AS new_imei, a.full_name AS approved_by_name FROM device_exchange_requests r LEFT JOIN customers c ON c.id=r.customer_id LEFT JOIN users t ON t.id=r.technician_id LEFT JOIN users a ON a.id=r.approved_by LEFT JOIN devices od ON od.id=r.old_device_id LEFT JOIN devices nd ON nd.id=r.new_device_id ORDER BY FIELD(r.approval_status,'pending','approved','rejected'), r.id DESC")->fetchAll(PDO::FETCH_ASSOC);
include "../includes/header.php"; include "../includes/sidebar.php"; ?>
<div class="content-wrapper"><section class="content-header"><h1>Device Exchange Approval</h1></section><section class="content">
<?php if ($success): ?><div class="alert alert-success"><?php echo htmlspecialchars($success); ?></div><?php endif; ?>
<?php if ($error): ?><div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div><?php endif; ?>
<div class="box"><div class="box-header with-border"><h3 class="box-title">Exchange Requests</h3></div><div class="box-body table-responsive"><table class="table table-bordered table-striped"><thead><tr><th>#</th><th>Customer</th><th>Technician</th><th>Old Device</th><th>Reason</th><th>New Device</th><th>Status</th><th>Action</th></tr></thead><tbody><?php if($rows): foreach($rows as $row): ?><tr><td><?php echo (int)$row['id']; ?></td><td><?php echo htmlspecialchars($row['customer_name'] ?: '-'); ?></td><td><?php echo htmlspecialchars($row['technician_name'] ?: '-'); ?></td><td><?php echo htmlspecialchars(($row['old_device_name'] ?: '-') . ' | ' . ($row['old_imei'] ?: '-')); ?></td><td><?php echo htmlspecialchars($row['request_reason']); ?></td><td><?php echo htmlspecialchars(($row['new_device_name'] ?: '-') . ' | ' . ($row['new_imei'] ?: '-')); ?></td><td><?php echo htmlspecialchars($row['approval_status']); ?></td><td><?php if($row['approval_status']==='pending'): ?><form method="post" style="min-width:220px"><input type="hidden" name="request_id" value="<?php echo (int)$row['id']; ?>"><select name="new_device_id" class="form-control input-sm" required><option value="">Replacement device</option><?php foreach($available as $av): ?><option value="<?php echo (int)$av['id']; ?>"><?php echo htmlspecialchars(($av['device_name'] ?: 'Device').' | '.$av['imei_no'].' | '.$av['status']); ?></option><?php endforeach; ?></select><button class="btn btn-success btn-xs" name="action" value="approve" style="margin-top:5px">Approve</button><input type="text" name="rejection_reason" class="form-control input-sm" placeholder="Reason if rejecting" style="margin-top:5px"><button class="btn btn-danger btn-xs" name="action" value="reject" style="margin-top:5px">Reject</button></form><?php else: ?><small><?php echo htmlspecialchars($row['approved_by_name'] ?: '-'); ?></small><?php endif; ?></td></tr><?php endforeach; else: ?><tr><td colspan="8" class="text-center">No requests found</td></tr><?php endif; ?></tbody></table></div></div>
</section></div><?php include "../includes/footer.php"; ?>