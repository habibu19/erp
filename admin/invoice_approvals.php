<?php
require_once "../includes/auth.php";
require_once "../includes/functions.php";
flash('error', 'Invoice approval is handled by accountant only.');
header('Location: ../admin/index.php');
exit;
