<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";

$id = $_POST['id'];
$stmt = $pdo->prepare("DELETE FROM devices WHERE id=?");
$stmt->execute([$id]);

header("Location: devices.php");
