<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

function isLoggedIn()
{
    return isset($_SESSION['user_id']);
}

function requireLogin()
{
    if (!isLoggedIn()) {
        header("Location: /erp/login.php");
        exit;
    }
}

function getUserRole()
{
    return $_SESSION['role_name'] ?? null;
}

function requireRole($allowedRoles = [])
{
    requireLogin();
    $role = getUserRole();

    if (!in_array($role, $allowedRoles)) {
        header("Location: /erp/index.php");
        exit;
    }
}

function flash($key, $message = null)
{
    if ($message !== null) {
        $_SESSION['_flash'][$key] = $message;
        return;
    }

    if (!empty($_SESSION['_flash'][$key])) {
        $msg = $_SESSION['_flash'][$key];
        unset($_SESSION['_flash'][$key]);
        return $msg;
    }

    return null;
}
?>