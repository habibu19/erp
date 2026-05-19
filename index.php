<?php
session_start();
require_once "includes/functions.php";

if (isset($_SESSION['role_name']) && !empty($_SESSION['role_name'])) {
    redirectByRole($_SESSION['role_name']);
} else {
    header("Location: login.php");
    exit;
}