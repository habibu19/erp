<?php
require_once "../includes/auth.php";
require_once "../includes/functions.php";
flash('error', 'Admin cannot create loans. Please use accountant account to create a loan request.');
header('Location: loans.php');
exit;
