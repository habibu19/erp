<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";
require_once "../includes/functions.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: assets.php");
    exit;
}

$id = isset($_POST['id']) ? (int)$_POST['id'] : 0;
if ($id <= 0) {
    if (function_exists('flash')) {
        flash('error', 'Invalid asset ID.');
    }
    header("Location: assets.php");
    exit;
}

$stmt = $pdo->prepare("SELECT asset_name FROM assets WHERE id = ?");
$stmt->execute([$id]);
$asset = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$asset) {
    if (function_exists('flash')) {
        flash('error', 'Asset not found.');
    }
    header("Location: assets.php");
    exit;
}

$delete = $pdo->prepare("DELETE FROM assets WHERE id = ?");
$delete->execute([$id]);

if (function_exists('logActivity')) {
    $uid = $_SESSION['user']['id'] ?? ($_SESSION['user_id'] ?? null);
    logActivity($pdo, $uid, 'delete', 'Deleted asset: ' . ($asset['asset_name'] ?? 'Unknown') . ' (ID: ' . $id . ')');
}

if (function_exists('flash')) {
    flash('success', 'Asset deleted successfully.');
}
header("Location: assets.php");
exit;
