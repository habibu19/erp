<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";

$id = $_GET['id'] ?? 0;
$stmt = $pdo->prepare("SELECT * FROM devices WHERE id=?");
$stmt->execute([$id]);
$row = $stmt->fetch(PDO::FETCH_ASSOC);

include "../includes/header.php";
include "../includes/sidebar.php";
?>

<div class="content-wrapper">
<section class="content-header"><h1>View Device</h1></section>

<section class="content">
<table class="table table-bordered">
<tr><th>Device</th><td><?= $row['device_name'] ?></td></tr>
<tr><th>IMEI</th><td><?= $row['imei_no'] ?></td></tr>
<tr><th>SIM</th><td><?= $row['simcard_no'] ?></td></tr>
<tr><th>Plate</th><td><?= $row['plate_no'] ?></td></tr>
</table>
</section>
</div>
