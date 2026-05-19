<?php
require_once "../includes/auth.php";
requireRole(['manager']);
include "../includes/header.php";
include "../includes/sidebar.php";
?>

<div class="content-wrapper">
    <section class="content-header">
        <h1>Admin Dashboard</h1>
    </section>

    <section class="content">
        <div class="row">
            <div class="col-lg-3 col-xs-6">
                <div class="small-box bg-aqua">
                    <div class="inner">
                        <h3>Users</h3>
                        <p>Manage system users</p>
                    </div>
                    <div class="icon">
                        <i class="fa fa-users"></i>
                    </div>
                    <a href="#" class="small-box-footer">More info <i class="fa fa-arrow-circle-right"></i></a>
                </div>
            </div>
        </div>
    </section>
</div>

<?php include "../includes/footer.php"; ?>