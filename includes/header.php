<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$fullName = $_SESSION['full_name'] ?? 'Guest User';
$roleName = $_SESSION['role_name'] ?? 'Guest';
$pageTitle = $pageTitle ?? 'Dashboard';
?>
<!DOCTYPE html>
<html>
<head>
  <meta charset="utf-8">
  <meta http-equiv="X-UA-Compatible" content="IE=edge">
  <title>Lesotech | <?php echo htmlspecialchars($pageTitle); ?></title>
  <meta content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no" name="viewport">

  <!-- Bootstrap -->
  <link rel="stylesheet" href="/erp/bower_components/bootstrap/dist/css/bootstrap.min.css">

  <!-- Font Awesome -->
  <link rel="stylesheet" href="/erp/bower_components/font-awesome/css/font-awesome.min.css">

  <!-- Ionicons -->
  <link rel="stylesheet" href="/erp/bower_components/Ionicons/css/ionicons.min.css">

  <!-- DataTables -->
  <link rel="stylesheet" href="/erp/bower_components/datatables.net-bs/css/dataTables.bootstrap.min.css">
  <link rel="stylesheet" href="/erp/bower_components/datatables.net-buttons-bs/css/buttons.bootstrap.min.css">
  <link rel="stylesheet" href="/erp/bower_components/datatables.net-responsive-bs/css/responsive.bootstrap.min.css">

  <!-- AdminLTE -->
  <link rel="stylesheet" href="/erp/dist/css/AdminLTE.min.css">
  <link rel="stylesheet" href="/erp/dist/css/skins/_all-skins.min.css">

  <!-- Google Font -->
  <link rel="stylesheet" href="https://fonts.googleapis.com/css?family=Source+Sans+Pro:300,400,600,700,300italic,400italic,600italic">
</head>
<body class="hold-transition skin-blue sidebar-mini">
<div class="wrapper">
  <header class="main-header">
    <a href="/erp/index.php" class="logo">
      <span class="logo-mini"><b>L</b>S</span>
      <span class="logo-lg"><b>Lesotech</b></span>
    </a>

    <nav class="navbar navbar-static-top">
      <a href="#" class="sidebar-toggle" data-toggle="push-menu" role="button">
        <span class="sr-only">Toggle navigation</span>
      </a>

      <div class="navbar-custom-menu">
        <ul class="nav navbar-nav">
          <li class="dropdown user user-menu">
            <a href="#" class="dropdown-toggle" data-toggle="dropdown">
              <img src="/erp/dist/img/user2-160x160.jpg" class="user-image" alt="User Image">
              <span class="hidden-xs"><?php echo htmlspecialchars($fullName); ?></span>
            </a>
            <ul class="dropdown-menu">
              <li class="user-header">
                <img src="/erp/dist/img/user2-160x160.jpg" class="img-circle" alt="User Image">
                <p>
                  <?php echo htmlspecialchars($fullName); ?>
                  <small><?php echo htmlspecialchars($roleName); ?></small>
                </p>
              </li>
              <li class="user-footer">
                <div class="pull-right">
                  <a href="/erp/logout.php" class="btn btn-default btn-flat">Sign out</a>
                </div>
              </li>
            </ul>
          </li>
        </ul>
      </div>
    </nav>
  </header>