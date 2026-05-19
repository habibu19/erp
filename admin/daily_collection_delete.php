<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($id <= 0) {
    flash('error', 'Invalid record selected.');
    header('Location: daily_collection.php');
    exit;
}

$stmt = $pdo->prepare("SELECT id FROM daily_collections WHERE id = ? LIMIT 1");
$stmt->execute([$id]);
$exists = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$exists) {
    flash('error', 'Record not found.');
    header('Location: daily_collection.php');
    exit;
}

$delete = $pdo->prepare("DELETE FROM daily_collections WHERE id = ?");
$delete->execute([$id]);

flash('success', 'Daily collection deleted successfully.');
header('Location: daily_collection.php');
exit;
