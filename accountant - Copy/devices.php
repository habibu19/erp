<?php
require_once "../includes/auth.php";
requireRole(['accountant']);
require_once "../config/db.php";

$pageTitle = "Devices";
$success = function_exists('flash') ? flash('success') : null;

/*
|--------------------------------------------------------------------------
| Helpers
|--------------------------------------------------------------------------
*/
function tableExists(PDO $pdo, $tableName)
{
    try {
        $stmt = $pdo->prepare("SHOW TABLES LIKE ?");
        $stmt->execute([$tableName]);
        return (bool)$stmt->fetchColumn();
    } catch (Exception $e) {
        return false;
    }
}

function columnExists(PDO $pdo, $tableName, $columnName)
{
    try {
        $stmt = $pdo->prepare("SHOW COLUMNS FROM `$tableName` LIKE ?");
        $stmt->execute([$columnName]);
        return (bool)$stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return false;
    }
}

function firstExistingColumn(PDO $pdo, $tableName, array $columns)
{
    foreach ($columns as $column) {
        if (columnExists($pdo, $tableName, $column)) {
            return $column;
        }
    }
    return null;
}

/*
|--------------------------------------------------------------------------
| Detect holder columns safely
|--------------------------------------------------------------------------
*/
$devicesTableExists = tableExists($pdo, 'devices');
$customersTableExists = tableExists($pdo, 'customers');
$usersTableExists = tableExists($pdo, 'users');

$currentHolderTypeExists  = $devicesTableExists && columnExists($pdo, 'devices', 'current_holder_type');
$currentHolderIdExists    = $devicesTableExists && columnExists($pdo, 'devices', 'current_holder_id');
$assignedCustomerIdExists = $devicesTableExists && columnExists($pdo, 'devices', 'assigned_customer_id');

$customerNameColumn = $customersTableExists
    ? firstExistingColumn($pdo, 'customers', ['customer_name', 'full_name', 'name'])
    : null;

$userDisplayColumn = $usersTableExists
    ? firstExistingColumn($pdo, 'users', ['full_name', 'username', 'name'])
    : null;

$userFirstNameColumn = $usersTableExists
    ? firstExistingColumn($pdo, 'users', ['first_name', 'fname'])
    : null;

$userLastNameColumn = $usersTableExists
    ? firstExistingColumn($pdo, 'users', ['last_name', 'lname'])
    : null;

$joins = [];

if ($customersTableExists && $customerNameColumn) {
    if ($assignedCustomerIdExists) {
        $joins[] = "LEFT JOIN customers c_assigned ON d.assigned_customer_id = c_assigned.id";
    }

    if ($currentHolderTypeExists && $currentHolderIdExists) {
        $joins[] = "LEFT JOIN customers c_holder
                    ON d.current_holder_type = 'customer'
                   AND d.current_holder_id = c_holder.id";
    }
}

if ($usersTableExists && $currentHolderTypeExists && $currentHolderIdExists) {
    $joins[] = "LEFT JOIN users u_holder
                ON d.current_holder_type IN ('technician','user','staff','store','accountant','manager','admin')
               AND d.current_holder_id = u_holder.id";
}

$customerAssignedExpr = ($customersTableExists && $customerNameColumn && $assignedCustomerIdExists)
    ? "NULLIF(c_assigned.`{$customerNameColumn}`, '')"
    : "NULL";

$customerHolderExpr = ($customersTableExists && $customerNameColumn && $currentHolderTypeExists && $currentHolderIdExists)
    ? "NULLIF(c_holder.`{$customerNameColumn}`, '')"
    : "NULL";

if ($usersTableExists) {
    if ($userDisplayColumn) {
        $userHolderExpr = "NULLIF(u_holder.`{$userDisplayColumn}`, '')";
    } elseif ($userFirstNameColumn && $userLastNameColumn) {
        $userHolderExpr = "NULLIF(TRIM(CONCAT(COALESCE(u_holder.`{$userFirstNameColumn}`, ''), ' ', COALESCE(u_holder.`{$userLastNameColumn}`, ''))), '')";
    } elseif ($userFirstNameColumn) {
        $userHolderExpr = "NULLIF(u_holder.`{$userFirstNameColumn}`, '')";
    } elseif ($userLastNameColumn) {
        $userHolderExpr = "NULLIF(u_holder.`{$userLastNameColumn}`, '')";
    } else {
        $userHolderExpr = "NULL";
    }
} else {
    $userHolderExpr = "NULL";
}

$holderSelect = "COALESCE($customerHolderExpr, $userHolderExpr, $customerAssignedExpr, '-') AS holder_name";

/*
|--------------------------------------------------------------------------
| Main query
|--------------------------------------------------------------------------
*/
$sql = "SELECT
            d.*,
            dc.category_name,
            b.brand_name,
            {$holderSelect}
        FROM devices d
        LEFT JOIN device_categories dc ON d.category_id = dc.id
        LEFT JOIN brands b ON d.brand_id = b.id
        " . implode("\n", $joins) . "
        ORDER BY d.id DESC";

$stmt = $pdo->query($sql);
$rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

/*
|--------------------------------------------------------------------------
| Fallback CSV export
|--------------------------------------------------------------------------
*/
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=devices_export_' . date('Ymd_His') . '.csv');

    $output = fopen('php://output', 'w');
    fputcsv($output, ['#', 'Device', 'Category', 'Brand', 'IMEI', 'SIM', 'Plate', 'Holder', 'Status']);

    $sn = 1;
    foreach ($rows as $row) {
        fputcsv($output, [
            $sn++,
            $row['device_name'] ?? '',
            $row['category_name'] ?? '',
            $row['brand_name'] ?? '',
            $row['imei_no'] ?? '',
            $row['simcard_no'] ?? '',
            $row['plate_no'] ?? '',
            $row['holder_name'] ?? '-',
            strtolower(trim($row['status'] ?? '-'))
        ]);
    }

    fclose($output);
    exit;
}

include "../includes/header.php";
include "../includes/sidebar.php";
?>

<div class="content-wrapper">
    <section class="content-header">
        <h1>Devices</h1>
    </section>

    <section class="content">
        <?php if (!empty($success)): ?>
            <div class="alert alert-success">
                <?php echo htmlspecialchars($success); ?>
            </div>
        <?php endif; ?>

        <div class="box">
            <div class="box-header with-border">
                <h3 class="box-title">Device List</h3>
                <div class="box-tools pull-right">
                    <a href="device_create.php" class="btn btn-primary btn-sm">
                        <i class="fa fa-plus"></i> Add Device
                    </a>
                    <a href="stock_overview.php" class="btn btn-success btn-sm">
                        <i class="fa fa-bar-chart"></i> Stock Overview
                    </a>
                    <a href="device_movements.php" class="btn btn-info btn-sm">
                        <i class="fa fa-random"></i> Device Movements
                    </a>
                    <a href="?export=csv" class="btn btn-warning btn-sm">
                        <i class="fa fa-download"></i> Export CSV
                    </a>
                </div>
            </div>

            <div class="box-body table-responsive">

                <div class="row" style="margin-bottom: 15px;">
                    <div class="col-sm-3">
                        <label for="statusFilter">Filter by Status</label>
                        <select id="statusFilter" class="form-control">
                            <option value="">All Status</option>
                            <option value="available">Available</option>
                            <option value="assigned">Assigned</option>
                            <option value="sold">Sold</option>
                            <option value="active">Active</option>
                            <option value="pending">Pending</option>
                            <option value="inactive">Inactive</option>
                            <option value="damaged">Damaged</option>
                            <option value="in_store">In Store</option>
                        </select>
                    </div>
                </div>

                <table id="devicesTable" class="table table-bordered table-striped table-hover">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Device</th>
                            <th>Category</th>
                            <th>Brand</th>
                            <th>IMEI</th>
                            <th>SIM</th>
                            <th>Plate</th>
                            <th>Holder</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!empty($rows)): ?>
                            <?php $rowNumber = 1; ?>
                            <?php foreach ($rows as $row): ?>
                                <?php
                                    $statusRaw = strtolower(trim($row['status'] ?? '-'));
                                    $statusLabel = ucwords(str_replace('_', ' ', $statusRaw));
                                    $labelClass = 'label-default';

                                    if (in_array($statusRaw, ['available', 'active', 'in_store'])) {
                                        $labelClass = 'label-success';
                                    } elseif (in_array($statusRaw, ['assigned', 'pending'])) {
                                        $labelClass = 'label-warning';
                                    } elseif (in_array($statusRaw, ['sold', 'inactive', 'damaged'])) {
                                        $labelClass = 'label-danger';
                                    }
                                ?>
                                <tr>
                                    <td><?php echo $rowNumber++; ?></td>
                                    <td><?php echo htmlspecialchars($row['device_name'] ?? '-'); ?></td>
                                    <td><?php echo htmlspecialchars($row['category_name'] ?? '-'); ?></td>
                                    <td><?php echo htmlspecialchars($row['brand_name'] ?? '-'); ?></td>
                                    <td><?php echo htmlspecialchars($row['imei_no'] ?? '-'); ?></td>
                                    <td><?php echo htmlspecialchars($row['simcard_no'] ?? '-'); ?></td>
                                    <td><?php echo htmlspecialchars($row['plate_no'] ?? '-'); ?></td>
                                    <td><?php echo htmlspecialchars($row['holder_name'] ?? '-'); ?></td>
                                    <td>
                                        <span class="label <?php echo $labelClass; ?>">
                                            <?php echo htmlspecialchars($statusLabel); ?>
                                        </span>
                                        <span style="display:none;"><?php echo htmlspecialchars($statusRaw); ?></span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="9" class="text-center">No devices found</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>
</div>

<?php include "../includes/footer.php"; ?>

<script>
$(document).ready(function () {
    if ($.fn.DataTable) {
        var hasButtons = typeof $.fn.dataTable.Buttons !== 'undefined';

        var options = {
            paging: true,
            searching: true,
            ordering: true,
            info: true,
            lengthChange: true,
            pageLength: 25,
            autoWidth: false,
            responsive: true,
            order: [],
            columnDefs: [
                { orderable: false, targets: 0 }
            ],
            language: {
                search: "Search:",
                lengthMenu: "Show _MENU_ entries",
                info: "Showing _START_ to _END_ of _TOTAL_ devices",
                zeroRecords: "No matching devices found",
                infoEmpty: "No devices available",
                infoFiltered: "(filtered from _MAX_ total devices)"
            }
        };

        if (hasButtons) {
            options.dom = '<"row"<"col-sm-6"B><"col-sm-6"f>>' +
                          '<"row"<"col-sm-12"tr>>' +
                          '<"row"<"col-sm-5"l><"col-sm-7"p>>';

            options.buttons = [
                {
                    extend: 'copyHtml5',
                    text: '<i class="fa fa-copy"></i> Copy',
                    className: 'btn btn-default btn-sm'
                },
                {
                    extend: 'csvHtml5',
                    text: '<i class="fa fa-file-text-o"></i> CSV',
                    className: 'btn btn-success btn-sm'
                },
                {
                    extend: 'excelHtml5',
                    text: '<i class="fa fa-file-excel-o"></i> Excel',
                    className: 'btn btn-primary btn-sm'
                },
                {
                    extend: 'print',
                    text: '<i class="fa fa-print"></i> Print',
                    className: 'btn btn-warning btn-sm'
                }
            ];
        } else {
            options.dom = '<"row"<"col-sm-6"l><"col-sm-6"f>>' +
                          '<"row"<"col-sm-12"tr>>' +
                          '<"row"<"col-sm-5"i><"col-sm-7"p>>';
        }

        var table = $('#devicesTable').DataTable(options);

        table.on('order.dt search.dt draw.dt', function () {
            let i = 1;
            table.column(0, { search: 'applied', order: 'applied', page: 'current' })
                 .nodes()
                 .each(function (cell) {
                     cell.innerHTML = i++;
                 });
        }).draw();

        if (hasButtons) {
            table.buttons().container().appendTo('#devicesTable_wrapper .col-sm-6:eq(0)');
        }

        $('#statusFilter').on('change', function () {
            var value = $(this).val().trim().toLowerCase();
            table.column(8).search(value ? value : '', false, false).draw();
        });
    }
});
</script>