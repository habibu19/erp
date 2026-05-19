<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";

if (!function_exists('setFlashMsg')) {
    function setFlashMsg($type, $message) {
        if (function_exists('flash')) {
            flash($type, $message);
        } else {
            $_SESSION[$type] = $message;
        }
    }
}

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($id <= 0) {
    setFlashMsg('error', 'Invalid customer selected.');
    header('Location: customers.php');
    exit;
}

$stmt = $pdo->prepare("SELECT * FROM customers WHERE id = ? LIMIT 1");
$stmt->execute([$id]);
$customer = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$customer) {
    setFlashMsg('error', 'Customer not found.');
    header('Location: customers.php');
    exit;
}

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $customer_name = trim($_POST['customer_name'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $address = trim($_POST['address'] ?? '');
    $status = trim($_POST['status'] ?? 'active');

    if ($customer_name === '') {
        $errors[] = 'Customer name is required.';
    }

    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Please enter a valid email address.';
    }

    if (!in_array($status, ['active', 'inactive'], true)) {
        $status = 'inactive';
    }

    if (!$errors) {
        $hasUpdatedAt = false;
        try {
            $colCheck = $pdo->query("SHOW COLUMNS FROM customers LIKE 'updated_at'");
            $hasUpdatedAt = (bool)$colCheck->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $hasUpdatedAt = false;
        }

        if ($hasUpdatedAt) {
            $sql = "UPDATE customers SET customer_name = ?, phone = ?, email = ?, address = ?, status = ?, updated_at = NOW() WHERE id = ?";
        } else {
            $sql = "UPDATE customers SET customer_name = ?, phone = ?, email = ?, address = ?, status = ? WHERE id = ?";
        }

        $update = $pdo->prepare($sql);
        $ok = $update->execute([$customer_name, $phone, $email, $address, $status, $id]);

        if ($ok) {
            setFlashMsg('success', 'Customer updated successfully.');
            header('Location: customers.php');
            exit;
        }

        $errors[] = 'Failed to update customer.';
    }

    $customer['customer_name'] = $customer_name;
    $customer['phone'] = $phone;
    $customer['email'] = $email;
    $customer['address'] = $address;
    $customer['status'] = $status;
}

$pageTitle = "Edit Customer";
include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper">
    <section class="content-header">
        <h1>
            Edit Customer
            <small>Update customer information</small>
        </h1>
        <ol class="breadcrumb">
            <li><a href="../dashboard.php"><i class="fa fa-dashboard"></i> Home</a></li>
            <li><a href="customers.php">Customers</a></li>
            <li class="active">Edit</li>
        </ol>
    </section>

    <section class="content">
        <div class="row">
            <div class="col-md-8 col-md-offset-2">
                <?php if ($errors): ?>
                    <div class="alert alert-danger alert-dismissible">
                        <button type="button" class="close" data-dismiss="alert" aria-hidden="true">&times;</button>
                        <ul style="margin:0; padding-left:18px;">
                            <?php foreach ($errors as $err): ?>
                                <li><?php echo htmlspecialchars($err); ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>

                <div class="box box-warning">
                    <div class="box-header with-border">
                        <h3 class="box-title">Edit Customer Form</h3>
                    </div>
                    <form action="" method="POST">
                        <div class="box-body">
                            <div class="form-group">
                                <label for="customer_name">Customer Name <span class="text-danger">*</span></label>
                                <input type="text" name="customer_name" id="customer_name" class="form-control" value="<?php echo htmlspecialchars($customer['customer_name'] ?? ''); ?>" required>
                            </div>

                            <div class="form-group">
                                <label for="phone">Phone</label>
                                <input type="text" name="phone" id="phone" class="form-control" value="<?php echo htmlspecialchars($customer['phone'] ?? ''); ?>">
                            </div>

                            <div class="form-group">
                                <label for="email">Email</label>
                                <input type="email" name="email" id="email" class="form-control" value="<?php echo htmlspecialchars($customer['email'] ?? ''); ?>">
                            </div>

                            <div class="form-group">
                                <label for="address">Address</label>
                                <textarea name="address" id="address" rows="4" class="form-control"><?php echo htmlspecialchars($customer['address'] ?? ''); ?></textarea>
                            </div>

                            <div class="form-group">
                                <label for="status">Status</label>
                                <select name="status" id="status" class="form-control">
                                    <option value="active" <?php echo (($customer['status'] ?? '') === 'active') ? 'selected' : ''; ?>>Active</option>
                                    <option value="inactive" <?php echo (($customer['status'] ?? '') === 'inactive') ? 'selected' : ''; ?>>Inactive</option>
                                </select>
                            </div>
                        </div>
                        <div class="box-footer">
                            <button type="submit" class="btn btn-warning">
                                <i class="fa fa-save"></i> Update Customer
                            </button>
                            <a href="customer_view.php?id=<?php echo (int)$customer['id']; ?>" class="btn btn-info">
                                <i class="fa fa-eye"></i> View
                            </a>
                            <a href="customers.php" class="btn btn-default">
                                <i class="fa fa-times"></i> Cancel
                            </a>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </section>
</div>
<?php include "../includes/footer.php"; ?>
