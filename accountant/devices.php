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
    } catch (Throwable $e) {
        return false;
    }
}

function columnExists(PDO $pdo, $tableName, $columnName)
{
    try {
        $stmt = $pdo->prepare("SHOW COLUMNS FROM `$tableName` LIKE ?");
        $stmt->execute([$columnName]);
        return (bool)$stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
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

function h($v)
{
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

/*
|--------------------------------------------------------------------------
| Detect tables
|--------------------------------------------------------------------------
*/
$devicesTableExists           = tableExists($pdo, 'devices');
$customersTableExists         = tableExists($pdo, 'customers');
$usersTableExists             = tableExists($pdo, 'users');
$invoiceItemsTableExists      = tableExists($pdo, 'invoice_items');
$invoicesTableExists          = tableExists($pdo, 'invoices');
$deviceAllocationsTableExists = tableExists($pdo, 'device_allocations');

$currentHolderTypeExists  = $devicesTableExists && columnExists($pdo, 'devices', 'current_holder_type');
$currentHolderIdExists    = $devicesTableExists && columnExists($pdo, 'devices', 'current_holder_id');
$assignedCustomerIdExists = $devicesTableExists && columnExists($pdo, 'devices', 'assigned_customer_id');

$deviceImeiCol = $devicesTableExists
    ? firstExistingColumn($pdo, 'devices', ['imei_no', 'imei', 'device_imei', 'serial_number', 'serial_no'])
    : null;

$itemImeiCol = $invoiceItemsTableExists
    ? firstExistingColumn($pdo, 'invoice_items', ['imei_no', 'imei', 'device_imei', 'serial_number', 'serial_no'])
    : null;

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

$invoiceStatusCol = $invoicesTableExists
    ? firstExistingColumn($pdo, 'invoices', ['invoice_status', 'status'])
    : null;

$invoiceNoCol = $invoicesTableExists
    ? firstExistingColumn($pdo, 'invoices', ['invoice_no', 'tid', 'id'])
    : null;

$customerIdCol = $invoicesTableExists
    ? firstExistingColumn($pdo, 'invoices', ['customer_id', 'customer'])
    : null;

$itemTypeCol = $invoiceItemsTableExists && columnExists($pdo, 'invoice_items', 'item_type')
    ? 'item_type'
    : null;

$deviceSimCol = $devicesTableExists
    ? firstExistingColumn($pdo, 'devices', ['simcard_no', 'sim_no', 'sim', 'simcard', 'line_no', 'phone_no'])
    : null;

$devicePlateCol = $devicesTableExists
    ? firstExistingColumn($pdo, 'devices', ['plate_no', 'plate_number', 'car_plate_no', 'vehicle_plate', 'registration_no'])
    : null;

$itemSimCol = $invoiceItemsTableExists
    ? firstExistingColumn($pdo, 'invoice_items', ['simcard_no', 'sim_no', 'sim', 'simcard', 'line_no', 'phone_no'])
    : null;

$itemPlateCol = $invoiceItemsTableExists
    ? firstExistingColumn($pdo, 'invoice_items', ['plate_no', 'plate_number', 'car_plate_no', 'vehicle_plate', 'registration_no'])
    : null;

/*
|--------------------------------------------------------------------------
| Valid invoice condition
|--------------------------------------------------------------------------
| Device yoyote ikiwa kwenye invoice halali:
| - status iwe sold
| - holder awe customer
| Cancelled / rejected / void hazihesabiwi.
|--------------------------------------------------------------------------
*/
$validInvoiceCondition = "1=1";

if ($invoiceStatusCol) {
    $validInvoiceCondition = "
        (
            i.`$invoiceStatusCol` IS NULL
            OR TRIM(i.`$invoiceStatusCol`) = ''
            OR LOWER(TRIM(i.`$invoiceStatusCol`)) NOT IN ('cancelled','canceled','rejected','void')
        )
    ";
}

$itemTypeSql = $itemTypeCol ? " AND ii.`$itemTypeCol` = 'device' " : "";

/*
|--------------------------------------------------------------------------
| Auto sync sold devices
|--------------------------------------------------------------------------
*/
if (
    $devicesTableExists &&
    $invoiceItemsTableExists &&
    $invoicesTableExists &&
    $deviceImeiCol &&
    $itemImeiCol &&
    $customerIdCol
) {
    try {
        $syncSql = "
            UPDATE devices d
            INNER JOIN invoice_items ii 
                ON TRIM(ii.`$itemImeiCol`) = TRIM(d.`$deviceImeiCol`)
            INNER JOIN invoices i 
                ON i.id = ii.invoice_id
            SET
                d.status = 'sold'
                " . ($currentHolderTypeExists ? ", d.current_holder_type = 'customer'" : "") . "
                " . ($currentHolderIdExists ? ", d.current_holder_id = i.`$customerIdCol`" : "") . "
                " . ($assignedCustomerIdExists ? ", d.assigned_customer_id = i.`$customerIdCol`" : "") . "
            WHERE ii.`$itemImeiCol` IS NOT NULL
              AND TRIM(ii.`$itemImeiCol`) <> ''
              AND i.`$customerIdCol` IS NOT NULL
              AND i.`$customerIdCol` > 0
              AND $validInvoiceCondition
              $itemTypeSql
        ";
        $pdo->exec($syncSql);
    } catch (Throwable $e) {
        // Do not break page if sync fails
    }

    if (
        $deviceAllocationsTableExists &&
        columnExists($pdo, 'device_allocations', 'device_id') &&
        columnExists($pdo, 'device_allocations', 'closed_at')
    ) {
        try {
            $closeSql = "
                UPDATE device_allocations da
                INNER JOIN devices d ON d.id = da.device_id
                SET da.closed_at = COALESCE(da.closed_at, NOW())
                WHERE d.status = 'sold'
                  AND da.closed_at IS NULL
            ";
            $pdo->exec($closeSql);
        } catch (Throwable $e) {
            // Ignore safely
        }
    }
}

/*
|--------------------------------------------------------------------------
| Holder joins
|--------------------------------------------------------------------------
*/
$joins = [];

if ($customersTableExists && $customerNameColumn) {
    if ($assignedCustomerIdExists) {
        $joins[] = "LEFT JOIN customers c_assigned ON d.assigned_customer_id = c_assigned.id";
    }

    if ($currentHolderTypeExists && $currentHolderIdExists) {
        $joins[] = "
            LEFT JOIN customers c_holder
                ON d.current_holder_type = 'customer'
               AND d.current_holder_id = c_holder.id
        ";
    }
}

if ($usersTableExists && $currentHolderTypeExists && $currentHolderIdExists) {
    $joins[] = "
        LEFT JOIN users u_holder
            ON d.current_holder_type IN ('technician','user','staff','store','accountant','manager','admin')
           AND d.current_holder_id = u_holder.id
    ";
}

$customerAssignedExpr = ($customersTableExists && $customerNameColumn && $assignedCustomerIdExists)
    ? "NULLIF(c_assigned.`$customerNameColumn`, '')"
    : "NULL";

$customerHolderExpr = ($customersTableExists && $customerNameColumn && $currentHolderTypeExists && $currentHolderIdExists)
    ? "NULLIF(c_holder.`$customerNameColumn`, '')"
    : "NULL";

if ($usersTableExists) {
    if ($userDisplayColumn) {
        $userHolderExpr = "NULLIF(u_holder.`$userDisplayColumn`, '')";
    } elseif ($userFirstNameColumn && $userLastNameColumn) {
        $userHolderExpr = "NULLIF(TRIM(CONCAT(COALESCE(u_holder.`$userFirstNameColumn`, ''), ' ', COALESCE(u_holder.`$userLastNameColumn`, ''))), '')";
    } elseif ($userFirstNameColumn) {
        $userHolderExpr = "NULLIF(u_holder.`$userFirstNameColumn`, '')";
    } elseif ($userLastNameColumn) {
        $userHolderExpr = "NULLIF(u_holder.`$userLastNameColumn`, '')";
    } else {
        $userHolderExpr = "NULL";
    }
} else {
    $userHolderExpr = "NULL";
}

$holderSelect = "COALESCE($customerHolderExpr, $userHolderExpr, $customerAssignedExpr, '-') AS holder_name";

/*
|--------------------------------------------------------------------------
| Invoice info for display override
|--------------------------------------------------------------------------
*/
$invoiceJoin = "";
$invoiceStatusSelect = "
    NULL AS invoice_id,
    NULL AS invoice_no,
    NULL AS invoice_customer_name,
    NULL AS invoice_simcard_no,
    NULL AS invoice_plate_no
";

if (
    $devicesTableExists &&
    $invoiceItemsTableExists &&
    $invoicesTableExists &&
    $deviceImeiCol &&
    $itemImeiCol &&
    $invoiceNoCol &&
    $customerIdCol
) {
    $customerNameJoin = "";
    $customerNameSelect = "NULL AS invoice_customer_name";

    $invoiceSimSelect = $itemSimCol
        ? "MAX(NULLIF(TRIM(ii.`$itemSimCol`), '')) AS invoice_simcard_no"
        : "NULL AS invoice_simcard_no";

    $invoicePlateSelect = $itemPlateCol
        ? "MAX(NULLIF(TRIM(ii.`$itemPlateCol`), '')) AS invoice_plate_no"
        : "NULL AS invoice_plate_no";

    if ($customersTableExists && $customerNameColumn) {
        $customerNameJoin = "LEFT JOIN customers pc ON pc.id = pi.`$customerIdCol`";
        $customerNameSelect = "pc.`$customerNameColumn` AS invoice_customer_name";
    }

    $invoiceJoin = "
        LEFT JOIN (
            SELECT
                TRIM(ii.`$itemImeiCol`) AS imei_key,
                MAX(i.id) AS invoice_id,
                $invoiceSimSelect,
                $invoicePlateSelect
            FROM invoice_items ii
            INNER JOIN invoices i ON i.id = ii.invoice_id
            WHERE ii.`$itemImeiCol` IS NOT NULL
              AND TRIM(ii.`$itemImeiCol`) <> ''
              AND $validInvoiceCondition
              $itemTypeSql
            GROUP BY TRIM(ii.`$itemImeiCol`)
        ) invx ON invx.imei_key = TRIM(d.`$deviceImeiCol`)
        LEFT JOIN invoices pi ON pi.id = invx.invoice_id
        $customerNameJoin
    ";

    $invoiceStatusSelect = "
        invx.invoice_id AS invoice_id,
        pi.`$invoiceNoCol` AS invoice_no,
        $customerNameSelect,
        invx.invoice_simcard_no AS invoice_simcard_no,
        invx.invoice_plate_no AS invoice_plate_no
    ";
}

/*
|--------------------------------------------------------------------------
| Main query
|--------------------------------------------------------------------------
*/
$sql = "
    SELECT
        d.*,
        dc.category_name,
        b.brand_name,
        $holderSelect,
        $invoiceStatusSelect
    FROM devices d
    LEFT JOIN device_categories dc ON d.category_id = dc.id
    LEFT JOIN brands b ON d.brand_id = b.id
    " . implode("\n", $joins) . "
    $invoiceJoin
    GROUP BY d.id
    ORDER BY d.id DESC
";

$stmt = $pdo->query($sql);
$rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

/*
|--------------------------------------------------------------------------
| CSV export
|--------------------------------------------------------------------------
*/
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=devices_export_' . date('Ymd_His') . '.csv');

    $output = fopen('php://output', 'w');
    fputcsv($output, ['#', 'Device', 'Category', 'Brand', 'IMEI', 'SIM', 'Plate', 'Holder', 'Status', 'Invoice']);

    $sn = 1;
    foreach ($rows as $row) {
        $isSoldByInvoice = !empty($row['invoice_id']);

        $displayStatus = $isSoldByInvoice ? 'sold' : strtolower(trim($row['status'] ?? '-'));
        $displayHolder = $isSoldByInvoice
            ? ($row['invoice_customer_name'] ?: ($row['holder_name'] ?? '-'))
            : ($row['holder_name'] ?? '-');

        $displaySim = '-';
        if ($deviceSimCol && !empty($row[$deviceSimCol])) {
            $displaySim = $row[$deviceSimCol];
        } elseif (!empty($row['simcard_no'])) {
            $displaySim = $row['simcard_no'];
        } elseif (!empty($row['invoice_simcard_no'])) {
            $displaySim = $row['invoice_simcard_no'];
        }

        $displayPlate = '-';
        if ($devicePlateCol && !empty($row[$devicePlateCol])) {
            $displayPlate = $row[$devicePlateCol];
        } elseif (!empty($row['plate_no'])) {
            $displayPlate = $row['plate_no'];
        } elseif (!empty($row['invoice_plate_no'])) {
            $displayPlate = $row['invoice_plate_no'];
        }

        fputcsv($output, [
            $sn++,
            $row['device_name'] ?? '',
            $row['category_name'] ?? '',
            $row['brand_name'] ?? '',
            $deviceImeiCol ? ($row[$deviceImeiCol] ?? '') : ($row['imei_no'] ?? ''),
            $displaySim,
            $displayPlate,
            $displayHolder,
            $displayStatus,
            $row['invoice_no'] ?? ''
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
                <?php echo h($success); ?>
            </div>
        <?php endif; ?>

        <div class="alert alert-info">
            <i class="fa fa-info-circle"></i>
            Devices zilizopo kwenye invoice halali zitaonekana kama <b>Sold</b> na holder atakuwa customer wa invoice.
        </div>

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
                            <option value="exchange">Exchange</option>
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
                                    $isSoldByInvoice = !empty($row['invoice_id']);

                                    $statusRaw = $isSoldByInvoice
                                        ? 'sold'
                                        : strtolower(trim($row['status'] ?? '-'));

                                    $holderName = $isSoldByInvoice
                                        ? ($row['invoice_customer_name'] ?: ($row['holder_name'] ?? '-'))
                                        : ($row['holder_name'] ?? '-');

                                    $statusLabel = ucwords(str_replace('_', ' ', $statusRaw));
                                    $labelClass = 'label-default';

                                    if (in_array($statusRaw, ['available', 'active', 'in_store'])) {
                                        $labelClass = 'label-success';
                                    } elseif (in_array($statusRaw, ['assigned', 'pending'])) {
                                        $labelClass = 'label-warning';
                                    } elseif (in_array($statusRaw, ['sold', 'inactive', 'damaged'])) {
                                        $labelClass = 'label-danger';
                                    } elseif ($statusRaw === 'exchange') {
                                        $labelClass = 'label-primary';
                                    }

                                    $imeiValue = $deviceImeiCol && isset($row[$deviceImeiCol])
                                        ? $row[$deviceImeiCol]
                                        : ($row['imei_no'] ?? '-');

                                    $simValue = '-';
                                    if ($deviceSimCol && !empty($row[$deviceSimCol])) {
                                        $simValue = $row[$deviceSimCol];
                                    } elseif (!empty($row['simcard_no'])) {
                                        $simValue = $row['simcard_no'];
                                    } elseif (!empty($row['invoice_simcard_no'])) {
                                        $simValue = $row['invoice_simcard_no'];
                                    }

                                    $plateValue = '-';
                                    if ($devicePlateCol && !empty($row[$devicePlateCol])) {
                                        $plateValue = $row[$devicePlateCol];
                                    } elseif (!empty($row['plate_no'])) {
                                        $plateValue = $row['plate_no'];
                                    } elseif (!empty($row['invoice_plate_no'])) {
                                        $plateValue = $row['invoice_plate_no'];
                                    }
                                ?>
                                <tr>
                                    <td><?php echo $rowNumber++; ?></td>
                                    <td><?php echo h($row['device_name'] ?? '-'); ?></td>
                                    <td><?php echo h($row['category_name'] ?? '-'); ?></td>
                                    <td><?php echo h($row['brand_name'] ?? '-'); ?></td>
                                    <td><?php echo h($imeiValue); ?></td>
                                    <td><?php echo h($simValue); ?></td>
                                    <td><?php echo h($plateValue); ?></td>
                                    <td><?php echo h($holderName); ?></td>
                                    <td>
                                        <span class="label <?php echo h($labelClass); ?>">
                                            <?php echo h($statusLabel); ?>
                                        </span>
                                        <?php if ($isSoldByInvoice && !empty($row['invoice_no'])): ?>
                                            <small class="text-muted">
                                                <?php echo h($row['invoice_no']); ?>
                                            </small>
                                        <?php endif; ?>
                                        <span style="display:none;"><?php echo h($statusRaw); ?></span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="9" class="text-center">No devices found</td>
                            </tr>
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