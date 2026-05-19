<?php
session_start();
require_once "config/db.php";
require_once "includes/functions.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: login.php");
    exit;
}

$username = trim($_POST['username'] ?? '');
$password = trim($_POST['password'] ?? '');

if ($username === '' || $password === '') {
    $_SESSION['error'] = "Username and password are required.";
    header("Location: login.php");
    exit;
}

try {
    $stmt = $pdo->prepare("
        SELECT u.*, r.role_name
        FROM users u
        LEFT JOIN roles r ON u.role_id = r.id
        WHERE u.username = ?
        LIMIT 1
    ");
    $stmt->execute([$username]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        $_SESSION['error'] = "Invalid username or password.";
        header("Location: login.php");
        exit;
    }

    if (($user['status'] ?? '') !== 'active') {
        $_SESSION['error'] = "Your account is inactive.";
        header("Location: login.php");
        exit;
    }

    $dbPassword = $user['password'] ?? '';

    // support both hashed and plain text passwords
    $passwordOk = false;

    if (!empty($dbPassword)) {
        if (password_verify($password, $dbPassword)) {
            $passwordOk = true;
        } elseif ($password === $dbPassword) {
            $passwordOk = true;
        }
    }

    if (!$passwordOk) {
        $_SESSION['error'] = "Invalid username or password.";
        header("Location: login.php");
        exit;
    }

    $_SESSION['user_id'] = $user['id'];
    $_SESSION['full_name'] = $user['full_name'] ?? '';
    $_SESSION['username'] = $user['username'] ?? '';
    $_SESSION['role_name'] = strtolower(trim($user['role_name'] ?? ''));

    redirectByRole($_SESSION['role_name']);

} catch (Exception $e) {
    $_SESSION['error'] = "Login failed: " . $e->getMessage();
    header("Location: login.php");
    exit;
}