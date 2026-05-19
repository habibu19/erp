<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant', 'manager']);
require_once "../config/db.php";

$pageTitle = "Edit Subscription";
$error = '';

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($id <= 0) {
    $_SESSION['error'] = "Invalid subscription ID.";
    header("Location: subscriptions.php");
    exit;
}

$stmt = $pdo->prepare("SELECT * FROM subscriptions WHERE id = ? LIMIT 1");
$stmt->execute([$id]);
$row = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$row) {
    $_SESSION['error'] = "Subscription not found.";
    header("Location: subscriptions.php");
    exit;
}

$plans = [];
$incomeAccounts = [];
$bankAccounts = [];

try {
    $stmt = $pdo->query("
        SELECT id, plan_name, duration_months, amount, status
        FROM subscription_plans
        WHERE status = 'active'
        ORDER BY id DESC
    ");
    $plans = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
}

try {
    $stmt = $pdo->query("
        SELECT id, account_name
        FROM chart_of_accounts
        WHERE statement_section = 'income'
        ORDER BY account_name ASC
    ");
    $incomeAccounts = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
}

try {
    $stmt = $pdo->query("
        SELECT id, account_name, bank_name, account_number
        FROM bank_accounts
        WHERE status='active'
        ORDER BY account_name ASC
    ");
    $bankAccounts = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
}

$form = $_POST ?: $row;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_subscription'])) {
    $customer_id = (int)($_POST['customer_id'] ?? 0);
    $customer_name = trim($_POST['customer_name'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $device_id = (int)($_POST['device_id'] ?? 0);
    $plate_no = trim($_POST['plate_no'] ?? '');
    $simcard_no = trim($_POST['simcard_no'] ?? '');
    $imei_no = trim($_POST['imei_no'] ?? '');
    $device_name = trim($_POST['device_name'] ?? '');
    $device_model = trim($_POST['device_model'] ?? '');
    $plan_id = (int)($_POST['plan_id'] ?? 0);
    $amount = (float)($_POST['amount'] ?? 0);
    $business_unit = trim($_POST['business_unit'] ?? '');
    $income_account_id = (int)($_POST['income_account_id'] ?? 0);
    $bank_account_id = (int)($_POST['bank_account_id'] ?? 0);
    $start_date = trim($_POST['start_date'] ?? date('Y-m-d'));
    $end_date = trim($_POST['end_date'] ?? '');
    $status = trim($_POST['status'] ?? 'active');
    $notes = trim($_POST['notes'] ?? '');

    $form = $_POST;

    if (
        $customer_id <= 0 ||
        $device_id <= 0 ||
        $plate_no === '' ||
        $plan_id <= 0 ||
        $amount <= 0 ||
        $business_unit === '' ||
        $income_account_id <= 0 ||
        $start_date === '' ||
        $end_date === ''
    ) {
        $error = "Jaza taarifa zote muhimu vizuri.";
    } else {
        try {
            $pdo->beginTransaction();

            $contractNo = 'SUB-' . $bank_account_id . '-' . $device_id;

            $stmt = $pdo->prepare("
                UPDATE subscriptions SET
                    customer_id = ?,
                    customer_name = ?,
                    phone = ?,
                    device_id = ?,
                    plate_no = ?,
                    simcard_no = ?,
                    imei_no = ?,
                    device_name = ?,
                    device_model = ?,
                    plan_id = ?,
                    start_date = ?,
                    end_date = ?,
                    amount = ?,
                    business_unit = ?,
                    income_account_id = ?,
                    bank_account_id = ?,
                    status = ?,
                    contract_no = ?,
                    contract_details = ?,
                    notes = ?,
                    updated_at = NOW()
                WHERE id = ?
            ");
            $stmt->execute([
                $customer_id,
                $customer_name !== '' ? $customer_name : null,
                $phone !== '' ? $phone : null,
                $device_id,
                $plate_no,
                $simcard_no !== '' ? $simcard_no : null,
                $imei_no !== '' ? $imei_no : null,
                $device_name !== '' ? $device_name : null,
                $device_model !== '' ? $device_model : null,
                $plan_id,
                $start_date,
                $end_date,
                $amount,
                $business_unit,
                $income_account_id,
                $bank_account_id > 0 ? $bank_account_id : null,
                $status,
                $contractNo,
                "Plate: {$plate_no} | Device: {$device_name} | IMEI: {$imei_no}",
                $notes !== '' ? $notes : null,
                $id
            ]);

            try {
                $stmt = $pdo->prepare("
                    INSERT INTO activity_logs (
                        module_name, action_name, record_type, record_id, user_id, description, created_at
                    ) VALUES (
                        'subscription', 'update', 'subscription', ?, ?, ?, NOW()
                    )
                ");
                $stmt->execute([
                    $id,
                    $_SESSION['user_id'] ?? null,
                    "Subscription for plate {$plate_no} updated."
                ]);
            } catch (Exception $e) {
            }

            $pdo->commit();
            $_SESSION['success'] = "Subscription updated successfully.";
            header("Location: subscriptions.php");
            exit;
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = $e->getMessage();
        }
    }
}

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper">
    <section class="content-header">
        <h1>Edit Subscription</h1>
    </section>

    <section class="content">
        <?php if ($error): ?>
            <div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>

        <div class="box box-primary">
            <div class="box-header with-border">
                <h3 class="box-title">Subscription Form</h3>
            </div>

            <form method="post">
                <div class="box-body">
                    <div class="row">
                        <input type="hidden" name="customer_id" id="customer_id" value="<?php echo htmlspecialchars((string)($form['customer_id'] ?? '')); ?>">
                        <input type="hidden" name="device_id" id="device_id" value="<?php echo htmlspecialchars((string)($form['device_id'] ?? '')); ?>">
                        <input type="hidden" name="device_name" id="device_name" value="<?php echo htmlspecialchars($form['device_name'] ?? ''); ?>">
                        <input type="hidden" name="device_model" id="device_model" value="<?php echo htmlspecialchars($form['device_model'] ?? ''); ?>">

                        <div class="col-md-3">
                            <label>Plate No</label>
                            <input type="text" name="plate_no" id="plate_no" class="form-control" value="<?php echo htmlspecialchars($form['plate_no'] ?? ''); ?>" required>
                        </div>

                        <div class="col-md-3">
                            <label>Customer Name</label>
                            <input type="text" name="customer_name" id="customer_name" class="form-control" value="<?php echo htmlspecialchars($form['customer_name'] ?? ''); ?>" readonly>
                        </div>

                        <div class="col-md-3">
                            <label>Phone</label>
                            <input type="text" name="phone" id="phone" class="form-control" value="<?php echo htmlspecialchars($form['phone'] ?? ''); ?>" readonly>
                        </div>

                        <div class="col-md-3">
                            <label>IMEI</label>
                            <input type="text" name="imei_no" id="imei_no" class="form-control" value="<?php echo htmlspecialchars($form['imei_no'] ?? ''); ?>" readonly>
                        </div>

                        <div class="col-md-3">
                            <label>SIM Card</label>
                            <input type="text" name="simcard_no" id="simcard_no" class="form-control" value="<?php echo htmlspecialchars($form['simcard_no'] ?? ''); ?>" readonly>
                        </div>

                        <div class="col-md-3">
                            <label>Subscription Plan</label>
                            <select name="plan_id" id="plan_id" class="form-control" required>
                                <option value="">Select Plan</option>
                                <?php foreach ($plans as $plan): ?>
                                    <option value="<?php echo (int)$plan['id']; ?>" <?php echo ((int)($form['plan_id'] ?? 0) === (int)$plan['id']) ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($plan['plan_name'] . ' - ' . number_format((float)$plan['amount'], 2)); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-md-3">
                            <label>Price</label>
                            <input type="number" step="0.01" min="0.01" name="amount" id="amount" class="form-control" value="<?php echo htmlspecialchars((string)($form['amount'] ?? '')); ?>" readonly required>
                        </div>

                        <div class="col-md-3">
                            <label>Business Unit</label>
                            <select name="business_unit" class="form-control" required>
                                <option value="">Select</option>
                                <option value="Lesotech" <?php echo (($form['business_unit'] ?? '') === 'Lesotech') ? 'selected' : ''; ?>>Lesotech</option>
                                <option value="Personal" <?php echo (($form['business_unit'] ?? '') === 'Personal') ? 'selected' : ''; ?>>Personal</option>
                            </select>
                        </div>

                        <div class="col-md-3">
                            <label>Income Account</label>
                            <select name="income_account_id" class="form-control" required>
                                <option value="">Select Income Account</option>
                                <?php foreach ($incomeAccounts as $acc): ?>
                                    <option value="<?php echo (int)$acc['id']; ?>" <?php echo ((int)($form['income_account_id'] ?? 0) === (int)$acc['id']) ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($acc['account_name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-md-3">
                            <label>Bank Account</label>
                            <select name="bank_account_id" class="form-control">
                                <option value="">Optional</option>
                                <?php foreach ($bankAccounts as $acc): ?>
                                    <option value="<?php echo (int)$acc['id']; ?>" <?php echo ((int)($form['bank_account_id'] ?? 0) === (int)$acc['id']) ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($acc['account_name'] . ' - ' . $acc['bank_name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-md-3">
                            <label>Start Date</label>
                            <input type="date" name="start_date" id="start_date" class="form-control" value="<?php echo htmlspecialchars($form['start_date'] ?? ''); ?>" required>
                        </div>

                        <div class="col-md-3">
                            <label>End Date</label>
                            <input type="date" name="end_date" id="end_date" class="form-control" value="<?php echo htmlspecialchars($form['end_date'] ?? ''); ?>" readonly required>
                        </div>

                        <div class="col-md-3">
                            <label>Status</label>
                            <select name="status" class="form-control">
                                <option value="active" <?php echo (($form['status'] ?? '') === 'active') ? 'selected' : ''; ?>>Active</option>
                                <option value="expired" <?php echo (($form['status'] ?? '') === 'expired') ? 'selected' : ''; ?>>Expired</option>
                                <option value="renewed" <?php echo (($form['status'] ?? '') === 'renewed') ? 'selected' : ''; ?>>Renewed</option>
                                <option value="cancelled" <?php echo (($form['status'] ?? '') === 'cancelled') ? 'selected' : ''; ?>>Cancelled</option>
                            </select>
                        </div>

                        <div class="col-md-12">
                            <label>Notes</label>
                            <textarea name="notes" class="form-control" rows="4"><?php echo htmlspecialchars($form['notes'] ?? ''); ?></textarea>
                        </div>
                    </div>
                </div>

                <div class="box-footer">
                    <button type="submit" name="update_subscription" class="btn btn-primary"><i class="fa fa-save"></i> Update Subscription</button>
                    <a href="subscriptions.php" class="btn btn-default">Back</a>
                </div>
            </form>
        </div>
    </section>
</div>

<?php include "../includes/footer.php"; ?>
<script>
jQuery(function ($) {
    function fillCustomerByPlate() {
        var plateNo = $('#plate_no').val().trim();
        if (plateNo === '') {
            $('#customer_id, #device_id').val('');
            $('#customer_name, #phone, #imei_no, #simcard_no, #device_name, #device_model').val('');
            return;
        }

        $.ajax({
            url: 'get_customer_by_plate.php',
            type: 'GET',
            dataType: 'json',
            data: { plate_no: plateNo },
            success: function (res) {
                if (res.success && res.data) {
                    $('#customer_id').val(res.data.customer_id || '');
                    $('#device_id').val(res.data.device_id || '');
                    $('#customer_name').val(res.data.customer_name || '');
                    $('#phone').val(res.data.phone || '');
                    $('#imei_no').val(res.data.imei_no || '');
                    $('#simcard_no').val(res.data.simcard_no || '');
                    $('#device_name').val(res.data.device_name || '');
                    $('#device_model').val(res.data.device_model || '');
                }
            }
        });
    }

    function calculateEndDate(months) {
        var startDate = $('#start_date').val();
        if (!startDate) return;

        var d = new Date(startDate + 'T00:00:00');
        d.setMonth(d.getMonth() + parseInt(months || 0, 10));

        var yyyy = d.getFullYear();
        var mm = String(d.getMonth() + 1).padStart(2, '0');
        var dd = String(d.getDate()).padStart(2, '0');
        $('#end_date').val(yyyy + '-' + mm + '-' + dd);
    }

    function fillPlan() {
        var planId = $('#plan_id').val();
        if (!planId) {
            $('#amount').val('');
            $('#end_date').val('');
            return;
        }

        $.ajax({
            url: 'get_subscription_plan.php',
            type: 'GET',
            dataType: 'json',
            data: { id: planId },
            success: function (res) {
                if (res.success && res.data) {
                    $('#amount').val(res.data.amount || 0);
                    calculateEndDate(res.data.duration_months || 0);
                }
            }
        });
    }

    $('#plate_no').on('change blur', fillCustomerByPlate);
    $('#plan_id').on('change', fillPlan);
    $('#start_date').on('change', fillPlan);

    if ($('#plan_id').val()) {
        fillPlan();
    }
});
</script>