<?php
require_once "../config/db.php";
header('Content-Type: application/json');

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($id <= 0) {
    echo json_encode(['success' => false, 'message' => 'Invalid package ID']);
    exit;
}

try {
    $queries = [
        "
        SELECT 
            id,
            package_name,
            price,
            duration_months,
            duration_days,
            status
        FROM subscription_packages
        WHERE id = ?
        LIMIT 1
        ",
        "
        SELECT 
            id,
            package_name,
            amount AS price,
            duration_months,
            duration_days,
            status
        FROM subscription_packages
        WHERE id = ?
        LIMIT 1
        ",
        "
        SELECT 
            id,
            name AS package_name,
            price,
            duration_months,
            duration_days,
            status
        FROM subscription_packages
        WHERE id = ?
        LIMIT 1
        "
    ];

    foreach ($queries as $sql) {
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                echo json_encode(['success' => true, 'data' => $row]);
                exit;
            }
        } catch (Exception $e) {
            // continue
        }
    }

    echo json_encode(['success' => false, 'message' => 'Package not found']);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}