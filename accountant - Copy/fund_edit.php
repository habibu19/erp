<?php
require_once "../includes/auth.php";
requireRole(['admin', 'accountant', 'manager']);
require_once "../config/db.php";

$pageTitle = "Edit Fund";

$id = intval($_GET['id'] ?? 0);
$success = '';
$error = '';

if ($id <= 0) {
    $_SESSION['error'] = "Invalid Fund ID";
    header("Location: funds.php");
    exit;
}

// Fetch current fund data
try {
    $stmt = $pdo->prepare("
        SELECT f.*, u.full_name, u.username 
        FROM funds f 
        LEFT JOIN users u ON u.id = f.user_id 
        WHERE f.id = ?
    ");
    $stmt->execute([$id]);
    $fund = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$fund) {
        $_SESSION['error'] = "Fund not found";
        header("Location: funds.php");
        exit;
    }
} catch (Exception $e) {
    $_SESSION['error'] = $e->getMessage();
    header("Location: funds.php");
    exit;
}

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $user_id     = intval($_POST['user_id'] ?? 0);
    $amount      = floatval($_POST['amount'] ?? 0);
    $update_date = $_POST['update_date'] ?? date('Y-m-d');

    if ($user_id <= 0 || $amount <= 0) {
        $error = "Tafadhali jaza taarifa zote vizuri.";
    } else {
        try {
            $stmt = $pdo->prepare("
                UPDATE funds 
                SET user_id = ?, amount = ?, update_date = ? 
                WHERE id = ?
            ");
            $stmt->execute([$user_id, $amount, $update_date, $id]);

            $_SESSION['success'] = "Fund imehaririwa kwa mafanikio!";
            header("Location: funds.php");
            exit;

        } catch (Exception $e) {
            $error = "Hitilafu: " . $e->getMessage();
        }
    }
}

// Fetch all users for dropdown
$users = [];
try {
    $stmt = $pdo->query("SELECT id, username, full_name FROM users ORDER BY full_name ASC");
    $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $error = $e->getMessage();
}
?>

<?php include "../includes/header.php"; ?>
<?php include "../includes/sidebar.php"; ?>

<div class="content-wrapper">
    <section class="content-header">
        <h1>Edit Fund</h1>
    </section>

    <section class="content">
        <?php if ($error): ?>
            <div class="alert alert-danger alert-dismissible">
                <button type="button" class="close" data-dismiss="alert">&times;</button>
                <?= htmlspecialchars($error); ?>
            </div>
        <?php endif; ?>

        <div class="box box-primary">
            <div class="box-header with-border">
                <h3 class="box-title">Edit Fund Record</h3>
            </div>

            <form method="POST">
                <div class="box-body">

                    <div class="form-group">
                        <label>Technician <span class="text-danger">*</span></label>
                        <select name="user_id" class="form-control" required>
                            <option value="">-- Chagua Technician --</option>
                            <?php foreach ($users as $user): ?>
                                <option value="<?= $user['id'] ?>" 
                                    <?= ($user['id'] == $fund['user_id']) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($user['full_name'] ?? $user['username']) ?> 
                                    (<?= htmlspecialchars($user['username']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-group">
                        <label>Kiasi cha Pesa (TZS) <span class="text-danger">*</span></label>
                        <input type="number" 
                               name="amount" 
                               class="form-control" 
                               value="<?= number_format((float)$fund['amount'], 2, '.', '') ?>" 
                               step="0.01" 
                               min="0" 
                               required>
                    </div>

                    <div class="form-group">
                        <label>Tarehe ya Kupokea</label>
                        <input type="date" 
                               name="update_date" 
                               class="form-control" 
                               value="<?= htmlspecialchars($fund['update_date']) ?>" 
                               required>
                    </div>

                </div>

                <div class="box-footer">
                    <button type="submit" class="btn btn-primary btn-lg">
                        <i class="fa fa-save"></i> Save Changes
                    </button>
                    <a href="funds.php" class="btn btn-default btn-lg">Cancel</a>
                </div>
            </form>
        </div>
    </section>
</div>

<?php include "../includes/footer.php"; ?>