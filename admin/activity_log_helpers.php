<?php
if (!function_exists('ensureActivityLogsTable')) {
    function ensureActivityLogsTable($pdo)
    {
        $sql = "
            CREATE TABLE IF NOT EXISTS activity_logs (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NULL,
                action VARCHAR(50) NOT NULL,
                description TEXT NOT NULL,
                ip_address VARCHAR(100) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ";
        $pdo->exec($sql);
    }
}

if (!function_exists('logActivity')) {
    function logActivity($pdo, $userId, $action, $description)
    {
        try {
            ensureActivityLogsTable($pdo);
            $stmt = $pdo->prepare("
                INSERT INTO activity_logs (user_id, action, description, ip_address)
                VALUES (?, ?, ?, ?)
            ");
            $stmt->execute([
                $userId,
                $action,
                $description,
                $_SERVER['REMOTE_ADDR'] ?? null
            ]);
        } catch (Exception $e) {
        }
    }
}
