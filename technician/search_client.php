<?php
// search_client.php
require_once "../includes/auth.php";
require_once "../config/db.php";

$type  = $_POST['type'] ?? '';
$query = trim($_POST['query'] ?? '');

if (strlen($query) < 2) {
    echo '';
    exit;
}

$userId = $_SESSION['user_id'] ?? 0;

if ($type === 'client') {
    // Tafuta Client
    $stmt = $pdo->prepare("
        SELECT id, customer_name, phone 
        FROM customers 
        WHERE status = 'active' 
          AND (customer_name LIKE ? OR phone LIKE ?)
        ORDER BY customer_name LIMIT 15
    ");
    $stmt->execute(["%$query%", "%$query%"]);
    $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo '<div>';
    foreach ($results as $row) {
        echo '<div class="customer-item" data-id="'.$row['id'].'" 
                    data-name="'.htmlspecialchars($row['customer_name']).'" 
                    data-phone="'.htmlspecialchars($row['phone']).'">
                '.htmlspecialchars($row['customer_name']).' 
                '.($row['phone'] ? ' - '.$row['phone'] : '').'
              </div>';
    }
    echo '</div>';

} 
elseif ($type === 'device') {
    // Tafuta Device — ZILE TU AMBAZO BADO HAZIJAUZWA
    $stmt = $pdo->prepare("
        SELECT d.id, d.device_name, d.imei_no, d.selling_price
        FROM device_allocations da 
        JOIN devices d ON da.device_id = d.id
        LEFT JOIN invoice_items ii ON ii.device_id = d.id
        WHERE da.technician_id = ?
          AND da.allocation_status = 'allocated'
          AND d.status = 'assigned'
          AND ii.id IS NULL                     -- HII NI MUHIMU: haijauzwa bado
          AND (d.imei_no LIKE ? OR d.device_name LIKE ?)
        ORDER BY d.device_name 
        LIMIT 15
    ");
    $stmt->execute([$userId, "%$query%", "%$query%"]);
    $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo '<div>';
    foreach ($results as $row) {
        echo '<div class="device-item" 
                    data-id="'.$row['id'].'" 
                    data-name="'.htmlspecialchars($row['device_name']).'" 
                    data-imei="'.htmlspecialchars($row['imei_no']).'" 
                    data-price="'.(float)$row['selling_price'].'">
                '.($row['imei_no'] ? $row['imei_no'].' - ' : '').htmlspecialchars($row['device_name']).'
              </div>';
    }
    echo '</div>';
}