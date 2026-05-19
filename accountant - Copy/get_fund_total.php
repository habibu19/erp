<?php
require_once "../config/db.php";

$user_id = intval($_GET['user_id'] ?? 0);

if ($user_id > 0) {
    try {
        $stmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) AS total FROM funds WHERE user_id = ?");
        $stmt->execute([$user_id]);
        $result = $stmt->fetch();
        echo $result['total'];
    } catch (Exception $e) {
        echo "0";
    }
} else {
    echo "0";
}
?>