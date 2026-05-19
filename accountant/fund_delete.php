<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant', 'manager']);
require_once "../config/db.php";

$id = intval($_GET['id'] ?? 0);

if ($id > 0) {
    try {
        $stmt = $pdo->prepare("DELETE FROM funds WHERE id = ?");
        $stmt->execute([$id]);

        $_SESSION['success'] = "Fund imefutwa kwa mafanikio!";
    } catch (Exception $e) {
        $_SESSION['error'] = "Hitilafu: " . $e->getMessage();
    }
} else {
    $_SESSION['error'] = "Invalid Fund ID";
}

header("Location: funds.php");
exit;
?>