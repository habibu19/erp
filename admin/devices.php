<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";

$pageTitle = "Devices";
$success = flash('success');

/*
|--------------------------------------------------------------------------
| Devices listing with correct live holder / ownership / sold status
|--------------------------------------------------------------------------
| Logic:
| - Use devices.status as the primary device state
| - Resolve current holder from:
|     store            => Store
|     technician       => users.full_name
|     customer         => customers.customer_name
| - Also check invoice_items to know whether device is already sold in invoice
|--------------------------------------------------------------------------
*/
$sql = "
    SELECT
        d.*,
        dc.category_name,
        b.brand_name,
        tech.full_name AS technician_name,
        cust.customer_name AS current_customer_name,
        assigned_cust.customer_name AS assigned_customer_name,
        ii.id AS invoice_item_id,
        i.invoice_no,
        i.invoice_status,
        sale_customer.customer_name AS sale_customer_name
    FROM devices d
    LEFT JOIN device_categories dc ON d.category_id = dc.id
    LEFT JOIN brands b ON d.brand_id = b.id

    LEFT JOIN users tech
        ON d.current_holder_type = 'technician'
        AND d.current_holder_id = tech.id

    LEFT JOIN customers cust
        ON d.current_holder_type = 'customer'
        AND d.current_holder_id = cust.id

    LEFT JOIN customers assigned_cust
        ON d.assigned_customer_id = assigned_cust.id

    LEFT JOIN invoice_items ii
        ON ii.device_id = d.id

    LEFT JOIN invoices i
        ON ii.invoice_id = i.id

    LEFT JOIN customers sale_customer
        ON i.customer_id = sale_customer.id

    ORDER BY d.id DESC
";
$rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

function getHolderLabel(array $row): string
{
    if ($row['status'] === 'sold' || $row['current_holder_type'] === 'customer') {
        if (!empty($row['current_customer_name'])) {
            return $row['current_customer_name'] . ' (Customer)';
        }
        if (!empty($row['assigned_customer_name'])) {
            return $row['assigned_customer_name'] . ' (Customer)';
        }
        if (!empty($row['sale_customer_name'])) {
            return $row['sale_customer_name'] . ' (Customer)';
        }
        return 'Customer';
    }

    if ($row['current_holder_type'] === 'technician') {
        return !empty($row['technician_name'])
            ? $row['technician_name'] . ' (Technician)'
            : 'Technician';
    }

    if ($row['current_holder_type'] === 'store') {
        return 'Store';
    }

    if (!empty($row['assigned_customer_name'])) {
        return $row['assigned_customer_name'] . ' (Assigned Customer)';
    }

    return 'Unknown';
}

function getDisplayStatus(array $row): string
{
    $status = strtolower((string)($row['status'] ?? ''));

    // If already explicitly sold in devices table
    if ($status === 'sold') {
        return 'Sold';
    }

    // If in invoice_items and customer holder, treat as sold
    if (!empty($row['invoice_item_id']) && $row['current_holder_type'] === 'customer') {
        return 'Sold';
    }

    if ($status === 'assigned' && $row['current_holder_type'] === 'technician') {
        return 'Assigned to Technician';
    }

    if ($status === 'assigned' && $row['current_holder_type'] === 'customer') {
        return 'Assigned to Customer';
    }

    if ($status === 'installed') {
        return 'Installed';
    }

    if ($status === 'exchange') {
        return 'Exchange';
    }

    if ($status === 'returned') {
        return 'Returned';
    }

    if ($status === 'damaged') {
        return 'Damaged';
    }

    if ($status === 'in_store' || $row['current_holder_type'] === 'store') {
        return 'In Store';
    }

    return ucfirst($status ?: 'Unknown');
}

function getStatusClass(array $row): string
{
    $display = getDisplayStatus($row);

    if ($display === 'Sold' || $display === 'Installed') {
        return 'label label-success';
    }

    if ($display === 'Assigned to Technician' || $display === 'Assigned to Customer' || $display === 'Exchange') {
        return 'label label-warning';
    }

    if ($display === 'Damaged' || $display === 'Returned') {
        return 'label label-danger';
    }

    if ($display === 'In Store') {
        return 'label label-primary';
    }

    return 'label label-default';
}

include "../includes/header.php";
include "../includes/sidebar.php";
?>

<div class="content-wrapper">
    <section class="content-header">
        <h1>Devices</h1>
    </section>

    <section class="content">
        <?php if ($success): ?>
            <div class="alert alert-success">
                <?php echo htmlspecialchars($success); ?>
            </div>
        <?php endif; ?>

        <p>
            <a href="device_create.php" class="btn btn-primary">
                <i class="fa fa-plus"></i> Add Device
            </a>
        </p>

        <div class="box">
            <div class="box-header with-border">
                <h3 class="box-title">Device List</h3>
            </div>
            <div class="box-body table-responsive">
                <table id="devicesTable" class="table table-bordered table-striped">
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
                            <th>Invoice</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($rows as $row): ?>
                        <?php
                            $holderLabel = getHolderLabel($row);
                            $displayStatus = getDisplayStatus($row);
                            $statusClass = getStatusClass($row);
                            $invoiceText = !empty($row['invoice_no'])
                                ? $row['invoice_no'] . (!empty($row['invoice_status']) ? ' (' . $row['invoice_status'] . ')' : '')
                                : '-';
                        ?>
                        <tr>
                            <td><?php echo (int)$row['id']; ?></td>
                            <td>
                                <strong><?php echo htmlspecialchars($row['device_name']); ?></strong>
                                <?php if (!empty($row['model'])): ?>
                                    <br><small class="text-muted"><?php echo htmlspecialchars($row['model']); ?></small>
                                <?php endif; ?>
                            </td>
                            <td><?php echo htmlspecialchars($row['category_name'] ?? '-'); ?></td>
                            <td><?php echo htmlspecialchars($row['brand_name'] ?? '-'); ?></td>
                            <td><?php echo htmlspecialchars($row['imei_no'] ?? '-'); ?></td>
                            <td><?php echo htmlspecialchars($row['simcard_no'] ?? '-'); ?></td>
                            <td><?php echo htmlspecialchars($row['plate_no'] ?? '-'); ?></td>
                            <td><?php echo htmlspecialchars($holderLabel); ?></td>
                            <td><span class="<?php echo $statusClass; ?>"><?php echo htmlspecialchars($displayStatus); ?></span></td>
                            <td><?php echo htmlspecialchars($invoiceText); ?></td>
                            <td style="white-space: nowrap;">
                                <a href="device_view.php?id=<?php echo (int)$row['id']; ?>" class="btn btn-info btn-xs">
                                    <i class="fa fa-eye"></i> View
                                </a>
                                <a href="device_edit.php?id=<?php echo (int)$row['id']; ?>" class="btn btn-warning btn-xs">
                                    <i class="fa fa-pencil"></i> Edit
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>
</div>

<?php include "../includes/footer.php"; ?>

<script>
$(function () {
    if ($.fn.DataTable) {
        $('#devicesTable').DataTable({
            responsive: true,
            autoWidth: false,
            pageLength: 25,
            order: [[0, 'desc']]
        });
    }
});
</script>