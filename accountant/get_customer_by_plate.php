<?php
require_once "../config/db.php";
header('Content-Type: application/json');

$plate_no = trim($_GET['plate_no'] ?? '');

if ($plate_no === '') {
    echo json_encode(['success' => false, 'message' => 'Plate no required']);
    exit;
}

try {
    $queries = [
        "
        SELECT
            d.id AS device_id,
            d.plate_no,
            d.simcard_no,
            d.imei_no,
            d.device_name,
            d.device_model,
            c.id AS customer_id,
            c.customer_name,
            c.phone
        FROM devices d
        LEFT JOIN customers c ON c.id = d.customer_id
        WHERE d.plate_no = ?
        LIMIT 1
        ",
        "
        SELECT
            s.device_id,
            s.plate_no,
            s.simcard_no,
            s.imei_no,
            s.device_name,
            s.device_model,
            s.customer_id,
            s.customer_name,
            s.phone
        FROM subscriptions s
        WHERE s.plate_no = ?
        ORDER BY s.id DESC
        LIMIT 1
        "
    ];

    foreach ($queries as $sql) {
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$plate_no]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                echo json_encode(['success' => true, 'data' => $row]);
                exit;
            }
        } catch (Exception $e) {
        }
    }

    echo json_encode(['success' => false, 'message' => 'No record found for this plate number']);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
