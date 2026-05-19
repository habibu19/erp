<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant', 'manager']);
require_once "../config/db.php";

$pageTitle = "Funds";

$success = $_SESSION['success'] ?? '';
$error   = $_SESSION['error'] ?? '';
unset($_SESSION['success'], $_SESSION['error']);

$rows = [];
$canApproveFunds = false;

function tableExists(PDO $pdo, string $table): bool {
    try {
        $stmt = $pdo->prepare("SHOW TABLES LIKE ?");
        $stmt->execute([$table]);
        return (bool) $stmt->fetchColumn();
    } catch (Exception $e) {
        return false;
    }
}

function getColumns(PDO $pdo, string $table): array {
    $cols = [];
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM `{$table}`");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $col) {
            $cols[] = $col['Field'];
        }
    } catch (Exception $e) {
        // ignore
    }
    return $cols;
}

function pickFirstExisting(array $preferred, array $existing): ?string {
    foreach ($preferred as $name) {
        if (in_array($name, $existing, true)) {
            return $name;
        }
    }
    return null;
}

function normalizeFundStatus(?string $status): string {
    $status = strtolower(trim((string)$status));
    if ($status === '' || $status === 'active') {
        return 'wait_for_approval';
    }

    $map = [
        'pending' => 'wait_for_approval',
        'pending_approval' => 'wait_for_approval',
        'waiting' => 'wait_for_approval',
        'waiting_approval' => 'wait_for_approval',
        'wait for approval' => 'wait_for_approval',
        'approved' => 'approved',
        'approve' => 'approved',
        'sent' => 'sent',
        'transferred' => 'sent',
        'used' => 'sent',
        'completed' => 'sent',
        'closed' => 'sent',
        'rejected' => 'rejected',
        'declined' => 'rejected',
        'cancelled' => 'rejected',
        'canceled' => 'rejected',
    ];

    return $map[$status] ?? $status;
}

function statusBadgeClass(string $status): string {
    switch ($status) {
        case 'approved':
            return 'label label-success';
        case 'sent':
            return 'label label-primary';
        case 'rejected':
            return 'label label-danger';
        case 'wait_for_approval':
        default:
            return 'label label-warning';
    }
}


function currentUserRole(): string {
    $possible = [
        $_SESSION['role'] ?? null,
        $_SESSION['user_role'] ?? null,
        $_SESSION['role_name'] ?? null,
        $_SESSION['user']['role'] ?? null,
        $_SESSION['auth_user']['role'] ?? null,
    ];
    foreach ($possible as $role) {
        if (is_string($role) && trim($role) !== '') {
            return strtolower(trim($role));
        }
    }
    return '';
}

function canApproveFunds(): bool {
    return in_array(currentUserRole(), ['admin', 'accountant'], true);
}
function statusLabel(string $status): string {
    switch ($status) {
        case 'approved':
            return 'Approved';
        case 'sent':
            return 'Sent';
        case 'rejected':
            return 'Rejected';
        case 'wait_for_approval':
        default:
            return 'Wait for Approval';
    }
}

try {
    $canApproveFunds = canApproveFunds();
    $fundCols = getColumns($pdo, 'funds');

    $hasEntryMode         = in_array('entry_mode', $fundCols, true);
    $hasAccountId         = in_array('account_id', $fundCols, true);
    $hasReceiverAccountId = in_array('receiver_account_id', $fundCols, true);
    $hasReceiverName      = in_array('receiver_name', $fundCols, true);
    $hasStatus            = in_array('status', $fundCols, true);
    $hasNotes             = in_array('notes', $fundCols, true) || in_array('note', $fundCols, true);
    $customerRefCol       = pickFirstExisting(['receiver_customer_id', 'customer_id'], $fundCols);

    $accountTable = null;
    if (tableExists($pdo, 'accounts')) {
        $accountTable = 'accounts';
    } elseif (tableExists($pdo, 'bank_accounts')) {
        $accountTable = 'bank_accounts';
    }

    $accountCols = $accountTable ? getColumns($pdo, $accountTable) : [];
    $accountNameCol = $accountTable ? pickFirstExisting(
        ['account_name', 'name', 'bank_name', 'account_title', 'title'],
        $accountCols
    ) : null;

    $customerTable = tableExists($pdo, 'customers') ? 'customers' : null;
    $customerCols  = $customerTable ? getColumns($pdo, $customerTable) : [];
    $customerNameCol = $customerTable ? pickFirstExisting(
        ['customer_name', 'name', 'full_name', 'company_name'],
        $customerCols
    ) : null;
    $customerPhoneCol = $customerTable ? pickFirstExisting(
        ['phone', 'mobile', 'phone_number', 'contact_no'],
        $customerCols
    ) : null;

    $selects = [
        "f.id",
        "f.user_id",
        "f.amount",
        "f.update_date",
        "u.username",
        "u.full_name AS technician_name",
        "COALESCE(total.total_received, 0) AS total_received"
    ];

    $joins = [
        "LEFT JOIN users u ON u.id = f.user_id",
        "LEFT JOIN (SELECT user_id, SUM(amount) AS total_received FROM funds GROUP BY user_id) total ON total.user_id = f.user_id"
    ];

    $selects[] = $hasEntryMode ? "f.entry_mode" : "'' AS entry_mode";
    $selects[] = $hasAccountId ? "f.account_id" : "NULL AS account_id";
    $selects[] = $hasReceiverAccountId ? "f.receiver_account_id" : "NULL AS receiver_account_id";
    $selects[] = $hasReceiverName ? "f.receiver_name" : "'' AS receiver_name";
    $selects[] = $hasStatus ? "f.status" : "'wait_for_approval' AS status";

    if ($hasNotes) {
        $noteCol = in_array('notes', $fundCols, true) ? 'notes' : 'note';
        $selects[] = "f.`{$noteCol}` AS notes";
    } else {
        $selects[] = "'' AS notes";
    }

    if ($customerRefCol) {
        $selects[] = "f.`{$customerRefCol}` AS receiver_customer_id";
    } else {
        $selects[] = "NULL AS receiver_customer_id";
    }

    if ($accountTable && $hasAccountId && $accountNameCol) {
        $selects[] = "fa.`{$accountNameCol}` AS fund_account_name";
        $joins[] = "LEFT JOIN `{$accountTable}` fa ON fa.id = f.account_id";
    } else {
        $selects[] = "'' AS fund_account_name";
    }

    if ($accountTable && $hasReceiverAccountId && $accountNameCol) {
        $selects[] = "ra.`{$accountNameCol}` AS receiver_account_name";
        $joins[] = "LEFT JOIN `{$accountTable}` ra ON ra.id = f.receiver_account_id";
    } else {
        $selects[] = "'' AS receiver_account_name";
    }

    if ($customerTable && $customerRefCol && $customerNameCol) {
        $selects[] = "c.`{$customerNameCol}` AS customer_name";
        $selects[] = $customerPhoneCol ? "c.`{$customerPhoneCol}` AS customer_phone" : "'' AS customer_phone";
        $joins[] = "LEFT JOIN `{$customerTable}` c ON c.id = f.`{$customerRefCol}`";
    } else {
        $selects[] = "'' AS customer_name";
        $selects[] = "'' AS customer_phone";
    }

    $sql = "SELECT\n        " . implode(",\n        ", $selects) . "\n    FROM funds f\n    " . implode("\n    ", $joins) . "\n    ORDER BY f.id DESC";

    $stmt = $pdo->query($sql);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as &$row) {
        $row['status_normalized'] = normalizeFundStatus($row['status'] ?? '');
    }
    unset($row);
} catch (Exception $e) {
    $error = $e->getMessage();
}

$totalAmount = array_sum(array_map(function ($r) {
    return (float) ($r['amount'] ?? 0);
}, $rows));

$waitCount = 0;
$approvedCount = 0;
$sentCount = 0;
$rejectedCount = 0;

foreach ($rows as $r) {
    $status = $r['status_normalized'] ?? 'wait_for_approval';
    if ($status === 'approved') {
        $approvedCount++;
    } elseif ($status === 'sent') {
        $sentCount++;
    } elseif ($status === 'rejected') {
        $rejectedCount++;
    } else {
        $waitCount++;
    }
}
?>

<?php include "../includes/header.php"; ?>
<?php include "../includes/sidebar.php"; ?>

<link rel="stylesheet" href="../bower_components/datatables.net-bs/css/dataTables.bootstrap.min.css">

<div class="content-wrapper">
    <section class="content-header">
        <h1>Funds Management</h1>
        <small>Track every fund entry with customer receiver and approval status</small>
    </section>

    <section class="content">
        <?php if ($success): ?>
            <div class="alert alert-success alert-dismissible">
                <button type="button" class="close" data-dismiss="alert">&times;</button>
                <?= htmlspecialchars($success); ?>
            </div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="alert alert-danger alert-dismissible">
                <button type="button" class="close" data-dismiss="alert">&times;</button>
                <?= htmlspecialchars($error); ?>
            </div>
        <?php endif; ?>

        <div class="row">
            <div class="col-md-3 col-sm-6 col-xs-12">
                <div class="info-box">
                    <span class="info-box-icon bg-aqua"><i class="fa fa-list"></i></span>
                    <div class="info-box-content">
                        <span class="info-box-text">Total Entries</span>
                        <span class="info-box-number"><?= number_format(count($rows)) ?></span>
                    </div>
                </div>
            </div>
            <div class="col-md-3 col-sm-6 col-xs-12">
                <div class="info-box">
                    <span class="info-box-icon bg-green"><i class="fa fa-money"></i></span>
                    <div class="info-box-content">
                        <span class="info-box-text">Total Amount</span>
                        <span class="info-box-number"><?= number_format($totalAmount, 2) ?></span>
                    </div>
                </div>
            </div>
            <div class="col-md-2 col-sm-6 col-xs-12">
                <div class="info-box">
                    <span class="info-box-icon bg-yellow"><i class="fa fa-clock-o"></i></span>
                    <div class="info-box-content">
                        <span class="info-box-text">Waiting</span>
                        <span class="info-box-number"><?= number_format($waitCount) ?></span>
                    </div>
                </div>
            </div>
            <div class="col-md-2 col-sm-6 col-xs-12">
                <div class="info-box">
                    <span class="info-box-icon bg-blue"><i class="fa fa-check"></i></span>
                    <div class="info-box-content">
                        <span class="info-box-text">Approved</span>
                        <span class="info-box-number"><?= number_format($approvedCount) ?></span>
                    </div>
                </div>
            </div>
            <div class="col-md-2 col-sm-6 col-xs-12">
                <div class="info-box">
                    <span class="info-box-icon bg-red"><i class="fa fa-send"></i></span>
                    <div class="info-box-content">
                        <span class="info-box-text">Sent</span>
                        <span class="info-box-number"><?= number_format($sentCount) ?></span>
                    </div>
                </div>
            </div>
        </div>

        <div class="box box-primary">
            <div class="box-header with-border">
                <h3 class="box-title">All Fund Entries</h3>
                <div class="box-tools pull-right">
                    <a href="fund_create.php" class="btn btn-primary btn-sm">
                        <i class="fa fa-plus"></i> Add New Fund
                    </a>
                </div>
            </div>

            <div class="box-body table-responsive">
                <table id="fundsTable" class="table table-bordered table-striped">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Technician</th>
                            <th>Receiver Customer</th>
                            <th>Amount (TZS)</th>
                            <th>Total / Technician</th>
                            <th>Mode</th>
                            <th>Fund Account</th>
                            <th>Receiver Account</th>
                            <th>Status</th>
                            <th>Date</th>
                            <th>Notes</th>
                            <th style="width: 180px;">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rows as $row): ?>
                            <?php
                                $status = $row['status_normalized'] ?? 'wait_for_approval';
                                $badgeClass = statusBadgeClass($status);
                                $receiverCustomer = trim((string)($row['customer_name'] ?? ''));
                                if ($receiverCustomer === '') {
                                    $receiverCustomer = trim((string)($row['receiver_name'] ?? ''));
                                }
                                if ($receiverCustomer === '') {
                                    $receiverCustomer = 'N/A';
                                }
                                $mode = strtolower(trim((string)($row['entry_mode'] ?? '')));
                                $modeLabel = $mode === 'cash' ? 'Cash' : ($mode === 'bank' ? 'Bank' : 'N/A');
                            ?>
                            <tr>
                                <td><?= (int)$row['id'] ?></td>
                                <td>
                                    <strong><?= htmlspecialchars($row['technician_name'] ?? $row['username'] ?? 'Unknown') ?></strong><br>
                                    <small class="text-muted"><?= htmlspecialchars($row['username'] ?? '') ?></small>
                                </td>
                                <td>
                                    <strong><?= htmlspecialchars($receiverCustomer) ?></strong>
                                    <?php if (!empty($row['customer_phone'])): ?>
                                        <br><small class="text-muted"><?= htmlspecialchars($row['customer_phone']) ?></small>
                                    <?php endif; ?>
                                </td>
                                <td class="text-right"><strong><?= number_format((float)$row['amount'], 2) ?></strong></td>
                                <td class="text-right text-primary"><strong><?= number_format((float)$row['total_received'], 2) ?></strong></td>
                                <td><?= htmlspecialchars($modeLabel) ?></td>
                                <td><?= htmlspecialchars($row['fund_account_name'] ?? 'N/A') ?></td>
                                <td><?= htmlspecialchars($row['receiver_account_name'] ?? 'N/A') ?></td>
                                <td><span class="<?= $badgeClass ?>"><?= htmlspecialchars(statusLabel($status)) ?></span></td>
                                <td><?= htmlspecialchars($row['update_date'] ?? '') ?></td>
                                <td><?= nl2br(htmlspecialchars($row['notes'] ?? '')) ?></td>
                                <td>
                                    <?php if ($canApproveFunds && $status === 'wait_for_approval'): ?>
                                        <a href="fund_approve.php?id=<?= (int)$row['id'] ?>" class="btn btn-success btn-xs" onclick="return confirm('Unataka ku-approve fund hii?');">
                                            <i class="fa fa-check"></i> Approve
                                        </a>
                                    <?php endif; ?>
                                    <a href="fund_edit.php?id=<?= (int)$row['id'] ?>" class="btn btn-primary btn-xs">
                                        <i class="fa fa-pencil"></i> Edit
                                    </a>
                                    <a href="fund_delete.php?id=<?= (int)$row['id'] ?>" class="btn btn-danger btn-xs" onclick="return confirm('Unataka kufuta record hii?');">
                                        <i class="fa fa-trash"></i> Delete
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr>
                            <th>ID</th>
                            <th>Technician</th>
                            <th>Receiver Customer</th>
                            <th>Amount (TZS)</th>
                            <th>Total / Technician</th>
                            <th>Mode</th>
                            <th>Fund Account</th>
                            <th>Receiver Account</th>
                            <th>Status</th>
                            <th>Date</th>
                            <th>Notes</th>
                            <th>Action</th>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>
    </section>
</div>

<script src="../bower_components/datatables.net/js/jquery.dataTables.min.js"></script>
<script src="../bower_components/datatables.net-bs/js/dataTables.bootstrap.min.js"></script>
<script>
$(function () {
    $('#fundsTable').DataTable({
        paging: true,
        lengthChange: true,
        searching: true,
        ordering: true,
        info: true,
        autoWidth: false,
        pageLength: 15,
        order: [[0, 'desc']],
        columnDefs: [
            { targets: [3, 4], className: 'text-right' }
        ]
    });
});
</script>

<?php include "../includes/footer.php"; ?>
