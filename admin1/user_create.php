<?php
require_once "../includes/auth.php";
requireRole(['admin']);
require_once "../config/db.php";

$pageTitle = "Add User";
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $full_name = trim($_POST['full_name'] ?? '');
    $username = trim($_POST['username'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $role_id = trim($_POST['role_id'] ?? '');
    $password = trim($_POST['password'] ?? '');
    $status = trim($_POST['status'] ?? 'active');

    if ($full_name === '' || $username === '' || $role_id === '' || $password === '') {
        $error = 'Full name, username, role and password are required.';
    } else {
        $hashed = password_hash($password, PASSWORD_BCRYPT);
        $stmt = $pdo->prepare("INSERT INTO users (full_name, username, email, phone, role_id, password, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), NOW())");
        $stmt->execute([$full_name, $username, $email ?: null, $phone ?: null, $role_id, $hashed, $status]);
        flash('success', 'User added successfully.');
        header("Location: users.php");
        exit;
    }
}

$roles = $pdo->query("SELECT id, role_name FROM roles ORDER BY role_name")->fetchAll(PDO::FETCH_ASSOC);

include "../includes/header.php";
include "../includes/sidebar.php";
?>
<div class="content-wrapper">
<section class="content-header"><h1>Add User</h1></section>
<section class="content">
<?php if ($error): ?><div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div><?php endif; ?>
<div class="box box-primary">
<form method="post">
<div class="box-body">
  <div class="row">
    <div class="col-md-6"><div class="form-group"><label>Full Name</label><input type="text" name="full_name" class="form-control" required></div></div>
    <div class="col-md-6"><div class="form-group"><label>Username</label><input type="text" name="username" class="form-control" required></div></div>
    <div class="col-md-6"><div class="form-group"><label>Email</label><input type="email" name="email" class="form-control"></div></div>
    <div class="col-md-6"><div class="form-group"><label>Phone</label><input type="text" name="phone" class="form-control"></div></div>
    <div class="col-md-6"><div class="form-group"><label>Role</label><select name="role_id" class="form-control" required><option value="">Select</option><?php foreach ($roles as $r): ?><option value="<?php echo $r['id']; ?>"><?php echo htmlspecialchars($r['role_name']); ?></option><?php endforeach; ?></select></div></div>
    <div class="col-md-6"><div class="form-group"><label>Status</label><select name="status" class="form-control"><option value="active">Active</option><option value="inactive">Inactive</option></select></div></div>
    <div class="col-md-6"><div class="form-group"><label>Password</label><input type="password" name="password" class="form-control" required></div></div>
  </div>
</div>
<div class="box-footer"><button type="submit" class="btn btn-primary">Save User</button> <a href="users.php" class="btn btn-default">Back</a></div>
</form>
</div>
</section>
</div>
<?php include "../includes/footer.php"; ?>
