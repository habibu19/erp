<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($id <= 0) {
    flash('error', 'Invalid account selected.');
    header('Location: accounts.php');
    exit;
}

$stmt = $pdo->prepare("DELETE FROM bank_accounts WHERE id = ?");
$stmt->execute([$id]);
flash('success', 'Account deleted successfully.');
header('Location: accounts.php');
exit;
