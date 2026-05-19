<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant', 'manager']);
require_once "../config/db.php";

$pageTitle = "Add New Fund";
$success = '';
$error   = '';

function tableExists(PDO $pdo, string $table): bool
{
    try {
        $stmt = $pdo->prepare("SHOW TABLES LIKE ?");
        $stmt->execute([$table]);
        return (bool) $stmt->fetchColumn();
    } catch (Exception $e) {
        return false;
    }
}

function getTableColumns(PDO $pdo, string $table): array
{
    $columns = [];
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM `{$table}`");
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $columns[$row['Field']] = $row;
        }
    } catch (Exception $e) {
        // ignore
    }
    return $columns;
}

function hasColumn(array $columns, string $column): bool
{
    return isset($columns[$column]);
}

function firstExistingField(array $columns, array $preferred): ?string
{
    foreach ($preferred as $field) {
        if (isset($columns[$field])) {
            return $field;
        }
    }
    return null;
}

function moneyFormat($amount): string
{
    return number_format((float) $amount, 2);
}

function accountLabel(array $account): string
{
    return $account['account_name']
        ?? $account['bank_name']
        ?? $account['name']
        ?? $account['account_title']
        ?? ('Account #' . ($account['id'] ?? ''));
}

function customerLabel(array $customer, ?string $nameCol, ?string $phoneCol): string
{
    $name = $nameCol && isset($customer[$nameCol]) ? trim((string) $customer[$nameCol]) : '';
    $phone = $phoneCol && isset($customer[$phoneCol]) ? trim((string) $customer[$phoneCol]) : '';

    if ($name !== '' && $phone !== '') {
        return $name . ' (' . $phone . ')';
    }
    if ($name !== '') {
        return $name;
    }
    if ($phone !== '') {
        return $phone;
    }
    return 'Customer #' . ($customer['id'] ?? '');
}

$fundsTable     = tableExists($pdo, 'funds') ? 'funds' : '';
$fundsColumns   = $fundsTable ? getTableColumns($pdo, $fundsTable) : [];
$accountsTable  = tableExists($pdo, 'accounts') ? 'accounts' : (tableExists($pdo, 'bank_accounts') ? 'bank_accounts' : '');
$accountColumns = $accountsTable ? getTableColumns($pdo, $accountsTable) : [];
$ledgerTable    = tableExists($pdo, 'account_ledger') ? 'account_ledger' : (tableExists($pdo, 'bank_ledger') ? 'bank_ledger' : '');
$ledgerColumns  = $ledgerTable ? getTableColumns($pdo, $ledgerTable) : [];
$customersTable = tableExists($pdo, 'customers') ? 'customers' : '';
$customerColumns = $customersTable ? getTableColumns($pdo, $customersTable) : [];

$accountBalanceColumn = firstExistingField($accountColumns, ['current_balance', 'balance', 'account_balance', 'available_balance']);
$accountNameOrderBy   = hasColumn($accountColumns, 'account_name') ? 'account_name ASC' : (hasColumn($accountColumns, 'bank_name') ? 'bank_name ASC' : 'id DESC');
$customerNameCol      = firstExistingField($customerColumns, ['customer_name', 'name', 'full_name', 'company_name']);
$customerPhoneCol     = firstExistingField($customerColumns, ['phone', 'mobile', 'phone_number', 'contact_no']);
$customerOrderBy      = $customerNameCol ? "`{$customerNameCol}` ASC" : 'id DESC';
$receiverCustomerCol  = hasColumn($fundsColumns, 'receiver_customer_id') ? 'receiver_customer_id' : (hasColumn($fundsColumns, 'customer_id') ? 'customer_id' : '');
$statusField          = hasColumn($fundsColumns, 'status') ? 'status' : '';
$noteField            = hasColumn($fundsColumns, 'notes') ? 'notes' : (hasColumn($fundsColumns, 'note') ? 'note' : '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $user_id              = (int) ($_POST['user_id'] ?? 0);
    $amount               = (float) ($_POST['amount'] ?? 0);
    $entry_mode           = trim((string) ($_POST['entry_mode'] ?? 'bank'));
    $account_id           = (int) ($_POST['account_id'] ?? 0);
    $receiver_account_id  = (int) ($_POST['receiver_account_id'] ?? 0);
    $receiver_customer_id = (int) ($_POST['receiver_customer_id'] ?? 0);
    $receiver_name        = trim((string) ($_POST['receiver_name'] ?? ''));
    $status               = 'wait_for_approval';
    $update_date          = trim((string) ($_POST['update_date'] ?? date('Y-m-d')));
    $note                 = trim((string) ($_POST['note'] ?? ''));

    $allowedModes = ['bank', 'cash'];
    if (!in_array($entry_mode, $allowedModes, true)) {
        $entry_mode = 'bank';
    }

    $status = 'wait_for_approval';

    if (!$fundsTable) {
        $error = 'Table ya funds haijapatikana.';
    } elseif ($user_id <= 0) {
        $error = 'Tafadhali chagua technician.';
    } elseif ($amount <= 0) {
        $error = 'Kiasi cha pesa kinapaswa kuwa zaidi ya 0.';
    } elseif (!$accountsTable) {
        $error = 'Table ya accounts au bank_accounts haijapatikana.';
    } elseif ($account_id <= 0) {
        $error = 'Tafadhali chagua Fund Account.';
    } elseif ($entry_mode === 'bank' && $receiver_account_id <= 0) {
        $error = 'Kwa entry ya Bank, tafadhali chagua Receiver Account.';
    } elseif (!$receiverCustomerCol) {
        $error = 'Table ya funds haina customer column. Ongeza receiver_customer_id au customer_id.';
    } elseif (!$customersTable) {
        $error = 'Table ya customers haijapatikana.';
    } elseif ($receiver_customer_id <= 0) {
        $error = 'Tafadhali chagua customer receiver.';
    } elseif (!$statusField) {
        $error = 'Table ya funds haina column ya status.';
    } else {
        try {
            $pdo->beginTransaction();

            $fundAccountStmt = $pdo->prepare("SELECT * FROM `{$accountsTable}` WHERE id = ? LIMIT 1");
            $fundAccountStmt->execute([$account_id]);
            $fundAccount = $fundAccountStmt->fetch(PDO::FETCH_ASSOC);
            if (!$fundAccount) {
                throw new Exception('Fund Account uliyochagua haipo.');
            }

            $receiverAccount = null;
            if ($receiver_account_id > 0) {
                $receiverStmt = $pdo->prepare("SELECT * FROM `{$accountsTable}` WHERE id = ? LIMIT 1");
                $receiverStmt->execute([$receiver_account_id]);
                $receiverAccount = $receiverStmt->fetch(PDO::FETCH_ASSOC);
                if (!$receiverAccount) {
                    throw new Exception('Receiver Account uliyochagua haipo.');
                }
            }

            $customerStmt = $pdo->prepare("SELECT * FROM `{$customersTable}` WHERE id = ? LIMIT 1");
            $customerStmt->execute([$receiver_customer_id]);
            $customer = $customerStmt->fetch(PDO::FETCH_ASSOC);
            if (!$customer) {
                throw new Exception('Customer receiver uliyochagua haipo.');
            }

            if ($receiver_name === '') {
                $receiver_name = $customerNameCol && !empty($customer[$customerNameCol])
                    ? (string) $customer[$customerNameCol]
                    : ('Customer #' . $receiver_customer_id);
            }

            $insertData = [];
            $candidateData = [
                'user_id'               => $user_id,
                'amount'                => $amount,
                'entry_mode'            => $entry_mode,
                'payment_channel'       => $entry_mode,
                'fund_source'           => $entry_mode,
                'account_id'            => $account_id,
                'receiver_account_id'   => $receiver_account_id > 0 ? $receiver_account_id : null,
                'receiver_customer_id'  => $receiver_customer_id,
                'customer_id'           => $receiver_customer_id,
                'receiver_name'         => $receiver_name,
                'status'                => $status,
                'update_date'           => $update_date,
                'note'                  => $note,
                'notes'                 => $note,
                'created_at'            => date('Y-m-d H:i:s'),
                'updated_at'            => date('Y-m-d H:i:s'),
            ];

            foreach ($candidateData as $field => $value) {
                if (hasColumn($fundsColumns, $field)) {
                    if (($field === 'customer_id' || $field === 'receiver_customer_id') && $field !== $receiverCustomerCol) {
                        continue;
                    }
                    $insertData[$field] = $value;
                }
            }

            if (!hasColumn($fundsColumns, 'user_id') || !hasColumn($fundsColumns, 'amount')) {
                throw new Exception('Table ya funds haina columns muhimu kama user_id au amount.');
            }

            $fields = array_keys($insertData);
            $placeholders = implode(', ', array_fill(0, count($fields), '?'));
            $sql = "INSERT INTO `{$fundsTable}` (" . implode(', ', $fields) . ") VALUES ({$placeholders})";
            $stmt = $pdo->prepare($sql);
            $stmt->execute(array_values($insertData));
            $fundId = (int) $pdo->lastInsertId();

            // Hakuna kuongeza balance wakati wa create. Hii itafanyika baada ya approval.
            if ($ledgerTable && !empty($ledgerColumns)) {
                $reference = 'FUND-' . str_pad((string) $fundId, 6, '0', STR_PAD_LEFT);
                $ledgerData = [];
                $ledgerCandidateData = [
                    'account_id'           => $account_id,
                    'bank_account_id'      => $account_id,
                    'transaction_date'     => $update_date,
                    'entry_date'           => $update_date,
                    'date'                 => $update_date,
                    'amount'               => $amount,
                    'credit'               => $amount,
                    'debit'                => 0,
                    'type'                 => 'fund',
                    'entry_type'           => 'fund',
                    'transaction_type'     => 'fund',
                    'reference'            => $reference,
                    'description'          => 'Fund entry #' . $fundId . ' for technician ID ' . $user_id . ' and customer ID ' . $receiver_customer_id,
                    'note'                 => $note,
                    'notes'                => $note,
                    'source'               => 'funds',
                    'source_type'          => 'fund',
                    'source_id'            => $fundId,
                    'payment_channel'      => $entry_mode,
                    'entry_mode'           => $entry_mode,
                    'receiver_account_id'  => $receiver_account_id > 0 ? $receiver_account_id : null,
                    'customer_id'          => $receiver_customer_id,
                    'receiver_customer_id' => $receiver_customer_id,
                    'status'               => $status,
                    'user_id'              => $_SESSION['user_id'] ?? null,
                    'created_by'           => $_SESSION['user_id'] ?? null,
                    'technician_id'        => $user_id,
                    'created_at'           => date('Y-m-d H:i:s'),
                    'updated_at'           => date('Y-m-d H:i:s'),
                ];

                foreach ($ledgerCandidateData as $field => $value) {
                    if (hasColumn($ledgerColumns, $field)) {
                        $ledgerData[$field] = $value;
                    }
                }

                if (!empty($ledgerData)) {
                    $ledgerFields = array_keys($ledgerData);
                    $ledgerPlaceholders = implode(', ', array_fill(0, count($ledgerFields), '?'));
                    $ledgerSql = "INSERT INTO `{$ledgerTable}` (" . implode(', ', $ledgerFields) . ") VALUES ({$ledgerPlaceholders})";
                    $ledgerStmt = $pdo->prepare($ledgerSql);
                    $ledgerStmt->execute(array_values($ledgerData));
                }
            }

            $pdo->commit();

            $fundAccountName = accountLabel($fundAccount);
            $customerName = customerLabel($customer, $customerNameCol, $customerPhoneCol);
            $receiverText = $receiverAccount ? (' Receiver Account: ' . accountLabel($receiverAccount) . '.') : '';
            $balanceText = ' Inasubiri approval ya accountant au admin kabla Fund Account haijaongezwa.';

            $_SESSION['success'] = 'Fund entry imehifadhiwa kwa mafanikio. Record ID: #' . $fundId . '. Customer: ' . $customerName . '. Status: Wait for Approval.' . $balanceText . $receiverText . ' Receiver account haiongezewi balance.';
            header('Location: funds.php');
            exit;
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = 'Hitilafu: ' . $e->getMessage();
        }
    }
}

$users = [];
try {
    $stmt = $pdo->query("SELECT id, username, full_name FROM users ORDER BY full_name ASC, username ASC");
    $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $error = 'Could not load users: ' . $e->getMessage();
}

$accounts = [];
if ($accountsTable) {
    try {
        $stmt = $pdo->query("SELECT * FROM `{$accountsTable}` ORDER BY {$accountNameOrderBy}");
        $accounts = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        $error = 'Could not load accounts: ' . $e->getMessage();
    }
}

$customers = [];
if ($customersTable) {
    try {
        $stmt = $pdo->query("SELECT * FROM `{$customersTable}` ORDER BY {$customerOrderBy}");
        $customers = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        $error = 'Could not load customers: ' . $e->getMessage();
    }
}
?>

<?php include "../includes/header.php"; ?>
<?php include "../includes/sidebar.php"; ?>

<div class="content-wrapper">
    <section class="content-header">
        <h1>Add New Fund</h1>
        <small>Kila fund entry iwe record yake, customer receiver wake, na isubiri approval</small>
    </section>

    <section class="content">
        <?php if ($success): ?>
            <div class="alert alert-success alert-dismissible">
                <button type="button" class="close" data-dismiss="alert">&times;</button>
                <?= htmlspecialchars($success) ?>
            </div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="alert alert-danger alert-dismissible">
                <button type="button" class="close" data-dismiss="alert">&times;</button>
                <?= htmlspecialchars($error) ?>
            </div>
        <?php endif; ?>

        <div class="box box-primary">
            <div class="box-header with-border">
                <h3 class="box-title">New Fund Entry</h3>
            </div>

            <form method="POST" id="fundForm">
                <div class="box-body">
                    <div class="row">
                        <div class="col-md-6">
                            <div class="form-group">
                                <label for="user_id">Technician <span class="text-danger">*</span></label>
                                <select name="user_id" id="user_id" class="form-control" required onchange="loadTotal()">
                                    <option value="">-- Chagua Technician --</option>
                                    <?php foreach ($users as $user): ?>
                                        <option value="<?= (int) $user['id'] ?>" <?= (isset($_POST['user_id']) && (int) $_POST['user_id'] === (int) $user['id']) ? 'selected' : '' ?>>
                                            <?= htmlspecialchars(($user['full_name'] ?? $user['username']) . ' (' . $user['username'] . ')') ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="col-md-6">
                            <div class="form-group">
                                <label for="amount">Kiasi cha Pesa (TZS) <span class="text-danger">*</span></label>
                                <input type="number" name="amount" id="amount" class="form-control" step="0.01" min="0.01" value="<?= htmlspecialchars($_POST['amount'] ?? '') ?>" required>
                            </div>
                        </div>
                    </div>

                    <input type="hidden" name="status" value="wait_for_approval">

                    <div class="row">
                        <div class="col-md-4">
                            <div class="form-group">
                                <label for="entry_mode">Imeingia Wapi? <span class="text-danger">*</span></label>
                                <select name="entry_mode" id="entry_mode" class="form-control" required onchange="toggleReceiverField()">
                                    <option value="bank" <?= (($_POST['entry_mode'] ?? 'bank') === 'bank') ? 'selected' : '' ?>>Bank</option>
                                    <option value="cash" <?= (($_POST['entry_mode'] ?? '') === 'cash') ? 'selected' : '' ?>>Cash</option>
                                </select>
                            </div>
                        </div>

                        <div class="col-md-8">
                            <div class="form-group">
                                <label for="account_id">Fund Account <span class="text-danger">*</span></label>
                                <select name="account_id" id="account_id" class="form-control" required>
                                    <option value="">-- Chagua Fund Account --</option>
                                    <?php foreach ($accounts as $account): ?>
                                        <?php
                                            $balanceText = '';
                                            foreach (['current_balance', 'balance', 'account_balance', 'available_balance', 'opening_balance'] as $balField) {
                                                if (isset($account[$balField])) {
                                                    $balanceText = ' - Balance: TZS ' . moneyFormat($account[$balField]);
                                                    break;
                                                }
                                            }
                                        ?>
                                        <option value="<?= (int) $account['id'] ?>" <?= (isset($_POST['account_id']) && (int) $_POST['account_id'] === (int) $account['id']) ? 'selected' : '' ?>>
                                            <?= htmlspecialchars(accountLabel($account) . $balanceText) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <p class="help-block">Hii ndiyo account itakayoongezewa amount baada ya approval ya accountant au admin.</p>
                            </div>
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-4" id="receiver_account_wrap">
                            <div class="form-group">
                                <label for="receiver_account_id">Receiver Account <span class="text-danger receiver-required">*</span></label>
                                <select name="receiver_account_id" id="receiver_account_id" class="form-control">
                                    <option value="">-- Chagua Receiver Account --</option>
                                    <?php foreach ($accounts as $account): ?>
                                        <option value="<?= (int) $account['id'] ?>" <?= (isset($_POST['receiver_account_id']) && (int) $_POST['receiver_account_id'] === (int) $account['id']) ? 'selected' : '' ?>>
                                            <?= htmlspecialchars(accountLabel($account)) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <p class="help-block">Reference only. Hii account haiongezewi amount.</p>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="form-group">
                                <label for="receiver_customer_search">Receiver Customer <span class="text-danger">*</span></label>
                                <input type="text"
                                       id="receiver_customer_search"
                                       class="form-control"
                                       list="receiver_customer_list"
                                       placeholder="Andika herufi chache kutafuta customer..."
                                       value="<?php
                                            $selectedCustomerLabel = '';
                                            if (!empty($_POST['receiver_customer_id'])) {
                                                foreach ($customers as $__customer) {
                                                    if ((int) $__customer['id'] === (int) $_POST['receiver_customer_id']) {
                                                        $selectedCustomerLabel = customerLabel($__customer, $customerNameCol, $customerPhoneCol);
                                                        break;
                                                    }
                                                }
                                            }
                                            echo htmlspecialchars($selectedCustomerLabel);
                                       ?>"
                                       autocomplete="off"
                                       required>
                                <input type="hidden" name="receiver_customer_id" id="receiver_customer_id" value="<?= htmlspecialchars($_POST['receiver_customer_id'] ?? '') ?>">
                                <datalist id="receiver_customer_list">
                                    <?php foreach ($customers as $customer): ?>
                                        <?php $custLabel = customerLabel($customer, $customerNameCol, $customerPhoneCol); ?>
                                        <option value="<?= htmlspecialchars($custLabel) ?>" data-id="<?= (int) $customer['id'] ?>"></option>
                                    <?php endforeach; ?>
                                </datalist>
                                <p class="help-block">Andika jina au namba ya customer, kisha chagua jina linalotokea.</p>
                                <small id="receiver_customer_help" class="text-muted" style="display:block;margin-top:4px;">Huyu ndiye customer anayehusishwa na fund hii.</small>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="form-group">
                                <label for="receiver_name">Receiver / Received By</label>
                                <input type="text" name="receiver_name" id="receiver_name" class="form-control" value="<?= htmlspecialchars($_POST['receiver_name'] ?? '') ?>" placeholder="Mfano: Cashier, Accountant, John Doe">
                            </div>
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-6">
                            <div class="form-group">
                                <label for="update_date">Tarehe ya Kupokea <span class="text-danger">*</span></label>
                                <input type="date" name="update_date" id="update_date" class="form-control" value="<?= htmlspecialchars($_POST['update_date'] ?? date('Y-m-d')) ?>" required>
                            </div>
                        </div>

                        <div class="col-md-6">
                            <div class="form-group">
                                <label for="note">Maelezo / Note</label>
                                <textarea name="note" id="note" class="form-control" rows="3" placeholder="Mfano: advance payment received, deposit reference, maelezo ya fund hii"><?= htmlspecialchars($_POST['note'] ?? '') ?></textarea>
                            </div>
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-6">
                            <div class="form-group">
                                <label>Jumla ya Fund ya Technician Huyu</label>
                                <div id="total_display" class="well" style="font-size:18px;font-weight:bold;color:#0073b7;padding:12px;background:#f8f9fa;">
                                    Chagua technician kuona jumla...
                                </div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-group">
                                <label>System Logic</label>
                                <div id="system_info" class="well" style="min-height:90px;background:#fcfcfc;">
                                    Kila fund entry itakuwa <strong>record mpya yenye ID yake</strong>. Receiver ni <strong>customer</strong>. Default status ni <strong>Wait for Approval</strong> na amount <strong>haitaongezwa</strong> kwenye Fund Account mpaka accountant au admin a-approve. <strong>Receiver Account</strong> ni ya tracking tu na haiongezewi balance.
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="box-footer">
                    <button type="submit" class="btn btn-primary btn-lg">
                        <i class="fa fa-save"></i> Save Fund Entry
                    </button>
                    <a href="funds.php" class="btn btn-default btn-lg">Cancel</a>
                </div>
            </form>
        </div>
    </section>
</div>

<script src="../bower_components/jquery/dist/jquery.min.js"></script>
<script>

const customerMap = {
<?php foreach ($customers as $customer): ?>
    <?= json_encode(customerLabel($customer, $customerNameCol, $customerPhoneCol)) ?>: <?= (int) $customer['id'] ?>,
<?php endforeach; ?>
};

function syncReceiverCustomer() {
    const searchInput = document.getElementById('receiver_customer_search');
    const hiddenInput = document.getElementById('receiver_customer_id');
    const helpText = document.getElementById('receiver_customer_help');
    const typed = (searchInput.value || '').trim();

    if (typed !== '' && Object.prototype.hasOwnProperty.call(customerMap, typed)) {
        hiddenInput.value = customerMap[typed];
        searchInput.setCustomValidity('');
        if (helpText) {
            helpText.textContent = 'Customer selected successfully.';
            helpText.className = 'text-success';
        }
    } else {
        hiddenInput.value = '';
        searchInput.setCustomValidity('Tafadhali chagua customer kutoka kwenye list inayotokea.');
        if (helpText) {
            helpText.textContent = 'Andika herufi chache kisha chagua customer kutoka kwenye list.';
            helpText.className = 'text-danger';
        }
    }

    if (typed === '') {
        searchInput.setCustomValidity('Tafadhali chagua customer.');
        if (helpText) {
            helpText.textContent = 'Huyu ndiye customer anayehusishwa na fund hii.';
            helpText.className = 'text-muted';
        }
    }
}

function loadTotal() {
    const userId = document.getElementById('user_id').value;
    const totalDiv = document.getElementById('total_display');

    if (!userId) {
        totalDiv.innerHTML = 'Chagua technician kuona jumla...';
        return;
    }

    totalDiv.innerHTML = 'Inapakia...';

    fetch('get_fund_total.php?user_id=' + encodeURIComponent(userId))
        .then(response => response.text())
        .then(data => {
            const numericValue = parseFloat(String(data).replace(/[^0-9.-]/g, '')) || 0;
            totalDiv.innerHTML = '<strong>' + numericValue.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2}) + ' TZS</strong>';
        })
        .catch(() => {
            totalDiv.innerHTML = 'Hitilafu katika kupakia jumla';
        });
}

function toggleReceiverField() {
    const entryMode = document.getElementById('entry_mode').value;
    const receiverWrap = document.getElementById('receiver_account_wrap');
    const receiverAccount = document.getElementById('receiver_account_id');

    if (entryMode === 'bank') {
        receiverWrap.style.display = '';
        receiverAccount.required = true;
    } else {
        receiverWrap.style.display = 'none';
        receiverAccount.required = false;
        receiverAccount.value = '';
    }

    updateStatusInfo();
}

function updateStatusInfo() {
    const entryMode = document.getElementById('entry_mode').value;
    const info = document.getElementById('system_info');

    let html = 'Kila fund entry itakuwa <strong>record mpya yenye ID yake</strong>. Receiver ni <strong>customer</strong>. ';
    html += 'Default status ni <strong>Wait for Approval</strong>, kwa hiyo amount <strong>haitaongezwa</strong> kwenye <strong>Fund Account</strong> mpaka accountant au admin a-approve. ';

    if (entryMode === 'bank') {
        html += '<strong>Receiver Account</strong> itaonekana kwa tracking tu na haiongezewi balance.';
    } else {
        html += 'Kwa sababu entry ni <strong>Cash</strong>, Receiver Account imefichwa.';
    }

    info.innerHTML = html;
}

document.getElementById('receiver_customer_search').addEventListener('input', syncReceiverCustomer);
document.getElementById('receiver_customer_search').addEventListener('change', syncReceiverCustomer);
document.getElementById('fundForm').addEventListener('submit', function (e) {
    syncReceiverCustomer();
    if (!document.getElementById('receiver_customer_id').value) {
        e.preventDefault();
        document.getElementById('receiver_customer_search').focus();
    }
});

<?php if (!empty($_POST['user_id'])): ?>
loadTotal();
<?php endif; ?>

syncReceiverCustomer();
toggleReceiverField();
updateStatusInfo();
</script>

<?php include "../includes/footer.php"; ?>
