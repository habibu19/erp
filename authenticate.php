<?php
session_start();
require_once "config/db.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: login.php");
    exit;
}

$username = trim($_POST['username'] ?? '');
$password = trim($_POST['password'] ?? '');

if ($username === '' || $password === '') {
    $_SESSION['login_error'] = "Username and password are required.";
    header("Location: login.php");
    exit;
}

try {
    $stmt = $pdo->prepare("
        SELECT users.*, roles.role_name
        FROM users
        LEFT JOIN roles ON users.role_id = roles.id
        WHERE users.username = :username
        LIMIT 1
    ");
    $stmt->execute(['username' => $username]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        $_SESSION['login_error'] = "Invalid username or password.";
        header("Location: login.php");
        exit;
    }

    if ($user['status'] !== 'active') {
        $_SESSION['login_error'] = "This account is inactive.";
        header("Location: login.php");
        exit;
    }

    $loginSuccess = false;

    if (password_verify($password, $user['password'])) {
        $loginSuccess = true;
    } elseif ($password === $user['password']) {
        $loginSuccess = true;
    }

    if (!$loginSuccess) {
        $_SESSION['login_error'] = "Invalid username or password.";
        header("Location: login.php");
        exit;
    }

    session_regenerate_id(true);

    $_SESSION['user_id'] = $user['id'];
    $_SESSION['full_name'] = $user['full_name'];
    $_SESSION['username'] = $user['username'];
    $_SESSION['role_name'] = $user['role_name'];

    switch ($user['role_name']) {
        case 'admin':
            header("Location: admin/index.php");
            break;
        case 'manager':
            header("Location: manager/index.php");
            break;
        case 'sales_person':
            header("Location: sales/index.php");
            break;
        case 'technician':
            header("Location: technician/index.php");
            break;
        case 'accountant':
            header("Location: accountant/index.php");
            break;
        default:
            session_destroy();
            $_SESSION['login_error'] = "No valid role assigned.";
            header("Location: login.php");
            break;
    }
    exit;

} catch (PDOException $e) {
    $_SESSION['login_error'] = "System error: " . $e->getMessage();
    header("Location: login.php");
    exit;
}