<?php

function redirectByRole($role)
{
    $role = strtolower(trim($role));

    switch ($role) {
        case 'admin':
            header("Location: admin/index.php");
            break;

        case 'accountant':
            header("Location: accountant/index.php");
            break;

        case 'technician':
            header("Location: technician/index.php");
            break;

        case 'sales_person':
        case 'sales person':
        case 'sales':
            header("Location: sales/index.php");
            break;

        case 'manager':
            header("Location: manager/index.php");
            break;

        default:
            header("Location: login.php");
            break;
    }

    exit;
}