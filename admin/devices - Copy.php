<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";

$pageTitle = "Devices";
$success = flash('success');

$sql = "SELECT d.*, dc.category_name, b.brand_name
        FROM devices d
        LEFT JOIN device_categories dc ON d.category_id = dc.id
        LEFT JOIN brands b ON d.brand_id = b.id
        ORDER BY d.id DESC";
$rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

include "../includes/header.php";
include "../includes/sidebar.php";
?>

<div class="content-wrapper">
<section class="content-header"><h1>Devices</h1></section>
<section class="content">
<p><a href="device_create.php" class="btn btn-primary"><i class="fa fa-plus"></i> Add Device</a></p>

<table class="table table-bordered table-striped">
<thead>
<tr>
<th>#</th><th>Device</th><th>IMEI</th><th>SIM</th><th>Plate</th><th>Actions</th>
</tr>
</thead>
<tbody>
<?php foreach ($rows as $row): ?>
<tr>
<td><?= $row['id'] ?></td>
<td><?= $row['device_name'] ?></td>
<td><?= $row['imei_no'] ?></td>
<td><?= $row['simcard_no'] ?></td>
<td><?= $row['plate_no'] ?></td>
<td>
<a href="device_view.php?id=<?= $row['id'] ?>" class="btn btn-info btn-xs">View</a>
<a href="device_edit.php?id=<?= $row['id'] ?>" class="btn btn-warning btn-xs">Edit</a>
</td>
</tr>
<?php endforeach; ?>
</tbody>
</table>

</section>
</div>
