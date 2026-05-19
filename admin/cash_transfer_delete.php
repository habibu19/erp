<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($id <= 0) {
    flash('error', 'Invalid cash transfer selected.');
    header('Location: cash_transfers.php');
    exit;
}

$stmt = $pdo->prepare("SELECT id FROM cash_transfers WHERE id = ? LIMIT 1");
$stmt->execute([$id]);
$exists = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$exists) {
    flash('error', 'Cash transfer record not found.');
    header('Location: cash_transfers.php');
    exit;
}

$del = $pdo->prepare("DELETE FROM cash_transfers WHERE id = ?");
$del->execute([$id]);

flash('success', 'Cash transfer deleted successfully.');
header('Location: cash_transfers.php');
exit;
