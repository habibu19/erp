<?php
require_once "../includes/auth.php";
requireRole(['accountant', 'admin', 'manager']);
require_once "../config/db.php";

$pageTitle = "Stock Overview";
$statuses = ['all', 'in_store', 'assigned', 'sold', 'installed', 'exchange'];
$totals = [];

/*
|--------------------------------------------------------------------------
| Summary totals
|--------------------------------------------------------------------------
*/
foreach ($statuses as $status) {
    if ($status === 'all') {
        $totals[$status] = (int) $pdo->query("SELECT COUNT(*) FROM devices")->fetchColumn();
    } else {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM devices WHERE status = ?");
        $stmt->execute([$status]);
        $totals[$status] = (int) $stmt->fetchColumn();
    }
}

/*
|--------------------------------------------------------------------------
| Technician stock (real remaining stock)
|--------------------------------------------------------------------------
| Logic:
| - device current holder must be technician
| - current holder id must match users.id
| - device status must be assigned
| - device must NOT exist in invoice_items (not sold on any invoice)
|--------------------------------------------------------------------------
*/
$techSql = "
    SELECT 
        u.id,
        u.full_name,
        COUNT(d.id) AS total_devices
    FROM users u
    INNER JOIN devices d
        ON d.current_holder_type = 'technician'
        AND d.current_holder_id = u.id
        AND d.status = 'assigned'
    WHERE NOT EXISTS (
        SELECT 1
        FROM invoice_items ii
        WHERE ii.device_id = d.id
    )
    GROUP BY u.id, u.full_name
    ORDER BY u.full_name ASC
";
$techRows = $pdo->query($techSql)->fetchAll(PDO::FETCH_ASSOC);

include "../includes/header.php";
include "../includes/sidebar.php";
?>

<div class="content-wrapper">
    <section class="content-header">
        <h1>Stock Overview</h1>
    </section>

    <section class="content">
        <div class="row">
            <div class="col-lg-2 col-xs-6">
                <div class="small-box bg-aqua">
                    <div class="inner">
                        <h3><?php echo number_format($totals['all']); ?></h3>
                        <p>All</p>
                    </div>
                </div>
            </div>

            <div class="col-lg-2 col-xs-6">
                <div class="small-box bg-green">
                    <div class="inner">
                        <h3><?php echo number_format($totals['in_store']); ?></h3>
                        <p>In Store</p>
                    </div>
                </div>
            </div>

            <div class="col-lg-2 col-xs-6">
                <div class="small-box bg-yellow">
                    <div class="inner">
                        <h3><?php echo number_format($totals['assigned']); ?></h3>
                        <p>Assigned</p>
                    </div>
                </div>
            </div>

            <div class="col-lg-2 col-xs-6">
                <div class="small-box bg-red">
                    <div class="inner">
                        <h3><?php echo number_format($totals['sold']); ?></h3>
                        <p>Sold</p>
                    </div>
                </div>
            </div>

            <div class="col-lg-2 col-xs-6">
                <div class="small-box bg-purple">
                    <div class="inner">
                        <h3><?php echo number_format($totals['installed']); ?></h3>
                        <p>Installed</p>
                    </div>
                </div>
            </div>

            <div class="col-lg-2 col-xs-6">
                <div class="small-box bg-maroon">
                    <div class="inner">
                        <h3><?php echo number_format($totals['exchange']); ?></h3>
                        <p>Exchange</p>
                    </div>
                </div>
            </div>
        </div>

        <div class="box">
            <div class="box-header with-border">
                <h3 class="box-title">Technician Remaining Stock</h3>
                <p class="text-muted" style="margin-top:8px; margin-bottom:0;">
                    Hapa inaonyesha device ambazo bado ziko kwa technician kwa sasa, zenye status <strong>assigned</strong>, na ambazo hazijauzwa kwenye invoice yoyote.
                </p>
            </div>

            <div class="box-body table-responsive">
                <table class="table table-bordered table-striped">
                    <thead>
                        <tr>
                            <th style="width:60px;">#</th>
                            <th>Technician</th>
                            <th style="width:180px;">Remaining Devices</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!empty($techRows)): ?>
                            <?php $i = 1; ?>
                            <?php foreach ($techRows as $row): ?>
                                <tr>
                                    <td><?php echo $i++; ?></td>
                                    <td><?php echo htmlspecialchars($row['full_name']); ?></td>
                                    <td><?php echo number_format((int) $row['total_devices']); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="3" class="text-center">No technician stock found</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>
</div>

<?php include "../includes/footer.php"; ?>