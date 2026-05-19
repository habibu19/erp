<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";

if (!function_exists('setFlashMsg')) {
    function setFlashMsg($type, $message) {
        if (function_exists('flash')) {
            flash($type, $message);
        } else {
            $_SESSION[$type] = $message;
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    setFlashMsg('error', 'Invalid request method.');
    header('Location: customers.php');
    exit;
}

$id = isset($_POST['id']) ? (int)$_POST['id'] : 0;
if ($id <= 0) {
    setFlashMsg('error', 'Invalid customer selected.');
    header('Location: customers.php');
    exit;
}

$check = $pdo->prepare("SELECT id, customer_name FROM customers WHERE id = ? LIMIT 1");
$check->execute([$id]);
$customer = $check->fetch(PDO::FETCH_ASSOC);

if (!$customer) {
    setFlashMsg('error', 'Customer not found.');
    header('Location: customers.php');
    exit;
}

try {
    $delete = $pdo->prepare("DELETE FROM customers WHERE id = ?");
    $delete->execute([$id]);
    setFlashMsg('success', 'Customer deleted successfully.');
} catch (PDOException $e) {
    setFlashMsg('error', 'Failed to delete customer. This customer may be linked to other records.');
}

header('Location: customers.php');
exit;
