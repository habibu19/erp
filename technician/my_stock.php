<?php
require_once "../includes/auth.php";
requireRole(['technician']);
require_once "../config/db.php";

$pageTitle = "My Stock";
$userId = $_SESSION['user_id'];

$sql = "
    SELECT 
        d.*,
        da.assigned_at
    FROM device_allocations da
    INNER JOIN devices d 
        ON da.device_id = d.id

    WHERE da.technician_id = ?
    AND da.allocation_status = 'allocated'
    AND da.closed_at IS NULL
    AND d.status = 'assigned'
    AND d.current_holder_type = 'technician'
    AND d.current_holder_id = ?

    AND NOT EXISTS (
        SELECT 1
        FROM invoice_items ii
        INNER JOIN invoices i 
            ON i.id = ii.invoice_id
        WHERE TRIM(ii.imei_no) = TRIM(d.imei_no)
        AND ii.imei_no IS NOT NULL
        AND TRIM(ii.imei_no) <> ''
        AND (
            i.invoice_status IS NULL
            OR TRIM(i.invoice_status) = ''
            OR LOWER(TRIM(i.invoice_status)) NOT IN ('cancelled','canceled','rejected','void')
        )
    )

    ORDER BY da.id DESC
";

$stmt = $pdo->prepare($sql);
$stmt->execute([$userId, $userId]);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

include "../includes/header.php";
include "../includes/sidebar.php";
?>

<link rel="stylesheet" href="../bower_components/datatables.net-bs/css/dataTables.bootstrap.min.css">
<link rel="stylesheet" href="https://cdn.datatables.net/buttons/2.4.2/css/buttons.bootstrap.min.css">

<div class="content-wrapper">
    <section class="content-header">
        <h1>My Stock</h1>
    </section>
    
    <section class="content">
        <div class="box">
            <div class="box-header with-border">
                <h3 class="box-title">Assigned Devices</h3>
            </div>

            <div class="box-body table-responsive">
                <table id="myStockTable" class="table table-bordered table-striped">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Device</th>
                            <th>IMEI</th>
                            <th>SIM</th>
                            <th>Plate</th>
                            <th>Selling Price</th>
                            <th>Assigned At</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($rows): ?>
                            <?php $i = 1; ?>
                            <?php foreach ($rows as $row): ?>
                                <tr>
                                    <td><?= $i++ ?></td>
                                    <td><?= htmlspecialchars($row['device_name'] ?? '-') ?></td>
                                    <td><?= htmlspecialchars($row['imei_no'] ?? '-') ?></td>
                                    <td><?= htmlspecialchars($row['simcard_no'] ?? '-') ?></td>
                                    <td><?= htmlspecialchars($row['plate_no'] ?? '-') ?></td>
                                    <td><?= number_format((float)($row['selling_price'] ?? 0), 2) ?></td>
                                    <td><?= htmlspecialchars($row['assigned_at'] ?? '-') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="7" class="text-center">No stock found</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>
</div>

<?php include "../includes/footer.php"; ?>

<script src="../bower_components/datatables.net/js/jquery.dataTables.min.js"></script>
<script src="../bower_components/datatables.net-bs/js/dataTables.bootstrap.min.js"></script>

<script src="https://cdn.datatables.net/buttons/2.4.2/js/dataTables.buttons.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.2/js/buttons.bootstrap.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/pdfmake.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/vfs_fonts.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.2/js/buttons.html5.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.2/js/buttons.print.min.js"></script>

<script>
$(function () {
    $('#myStockTable').DataTable({
        dom: 'Bfrtip',
        buttons: ['copy', 'csv', 'excel', 'pdf', 'print'],
        paging: true,
        lengthChange: true,
        searching: true,
        ordering: true,
        info: true,
        autoWidth: false,
        pageLength: 25,
        order: [[0, 'asc']],
        language: {
            search: "Search Device:",
            lengthMenu: "Show _MENU_ entries",
            info: "Showing _START_ to _END_ of _TOTAL_ devices"
        }
    });
});
</script>