<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";

$pageTitle = "Edit Daily Collection";

$id = 0;
if (isset($_GET['id']) && is_numeric($_GET['id'])) {
    $id = (int) $_GET['id'];
} elseif (isset($_POST['id']) && is_numeric($_POST['id'])) {
    $id = (int) $_POST['id'];
}

if ($id <= 0) {
    die("No valid ID received.");
}

/*
 |-----------------------------------------------------------
 | Detect primary key column automatically
 |-----------------------------------------------------------
*/
$pk = 'id';
try {
    $cols = $pdo->query("SHOW COLUMNS FROM daily_collections")->fetchAll(PDO::FETCH_ASSOC);
    $colNames = array_column($cols, 'Field');

    if (in_array('id', $colNames, true)) {
        $pk = 'id';
    } elseif (in_array('daily_collection_id', $colNames, true)) {
        $pk = 'daily_collection_id';
    } else {
        die("Primary key column not found in daily_collections table.");
    }
} catch (Exception $e) {
    die("Failed to inspect table structure: " . $e->getMessage());
}

/*
 |-----------------------------------------------------------
 | Update record
 |-----------------------------------------------------------
*/
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $collection_date = $_POST['collection_date'] ?? '';
    $source_type     = trim($_POST['source_type'] ?? '');
    $account_id      = ($_POST['account_id'] ?? '') !== '' ? (int)$_POST['account_id'] : null;
    $business_unit   = trim($_POST['business_unit'] ?? '');
    $amount          = (float)($_POST['amount'] ?? 0);
    $notes           = trim($_POST['notes'] ?? '');

    $stmt = $pdo->prepare("
        UPDATE daily_collections
        SET collection_date = ?,
            source_type = ?,
            account_id = ?,
            business_unit = ?,
            amount = ?,
            notes = ?
        WHERE {$pk} = ?
    ");

    $stmt->execute([
        $collection_date,
        $source_type,
        $account_id,
        $business_unit,
        $amount,
        $notes,
        $id
    ]);

    header("Location: daily_collection.php?updated=1");
    exit;
}

/*
 |-----------------------------------------------------------
 | Load record
 |-----------------------------------------------------------
*/
$stmt = $pdo->prepare("
    SELECT dc.*, ba.account_name
    FROM daily_collections dc
    LEFT JOIN bank_accounts ba ON dc.account_id = ba.id
    WHERE dc.{$pk} = ?
    LIMIT 1
");
$stmt->execute([$id]);
$row = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$row) {
    die("Record not found. ID received: " . htmlspecialchars((string)$id));
}

/*
 |-----------------------------------------------------------
 | Load bank accounts
 |-----------------------------------------------------------
*/
$accounts = [];
try {
    $accounts = $pdo->query("SELECT id, account_name FROM bank_accounts ORDER BY account_name ASC")
                    ->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $accounts = [];
}

include "../includes/header.php";
include "../includes/sidebar.php";
?>

<div class="content-wrapper">
    <section class="content-header">
        <h1>Edit Daily Collection</h1>
    </section>

    <section class="content">
        <div class="box box-primary">
            <form method="post" action="daily_collection_edit.php?id=<?php echo (int)$id; ?>">
                <input type="hidden" name="id" value="<?php echo (int)$id; ?>">

                <div class="box-body">
                    <div class="row">
                        <div class="col-md-4">
                            <div class="form-group">
                                <label>Date</label>
                                <input type="date" name="collection_date" class="form-control"
                                       value="<?php echo htmlspecialchars($row['collection_date'] ?? ''); ?>" required>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="form-group">
                                <label>Source Type</label>
                                <input type="text" name="source_type" class="form-control"
                                       value="<?php echo htmlspecialchars($row['source_type'] ?? ''); ?>" required>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="form-group">
                                <label>Bank Account</label>
                                <select name="account_id" class="form-control">
                                    <option value="">-- Select Account --</option>
                                    <?php foreach ($accounts as $acc): ?>
                                        <option value="<?php echo (int)$acc['id']; ?>"
                                            <?php echo ((string)$row['account_id'] === (string)$acc['id']) ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($acc['account_name']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="form-group">
                                <label>Business Unit</label>
                                <input type="text" name="business_unit" class="form-control"
                                       value="<?php echo htmlspecialchars($row['business_unit'] ?? ''); ?>">
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="form-group">
                                <label>Amount</label>
                                <input type="number" step="0.01" name="amount" class="form-control"
                                       value="<?php echo htmlspecialchars($row['amount'] ?? '0'); ?>" required>
                            </div>
                        </div>

                        <div class="col-md-12">
                            <div class="form-group">
                                <label>Notes</label>
                                <textarea name="notes" class="form-control" rows="4"><?php echo htmlspecialchars($row['notes'] ?? ''); ?></textarea>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="box-footer">
                    <a href="daily_collection.php" class="btn btn-default">Back</a>
                    <button type="submit" class="btn btn-primary">
                        <i class="fa fa-save"></i> Update Record
                    </button>
                </div>
            </form>
        </div>
    </section>
</div>

<?php include "../includes/footer.php"; ?>