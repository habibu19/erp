<?php
if (!function_exists('ensureAccountantStockTables')) {
    function ensureAccountantStockTables(PDO $pdo): void
    {
        static $done = false;
        if ($done) {
            return;
        }

        $pdo->exec("CREATE TABLE IF NOT EXISTS simcard_stock (
            id INT AUTO_INCREMENT PRIMARY KEY,
            total INT NOT NULL DEFAULT 0
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $pdo->exec("CREATE TABLE IF NOT EXISTS business_unit_stock (
            id INT AUTO_INCREMENT PRIMARY KEY,
            business_unit VARCHAR(50) NOT NULL,
            total INT NOT NULL DEFAULT 0,
            UNIQUE KEY uniq_business_unit (business_unit)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $count = (int)$pdo->query("SELECT COUNT(*) FROM simcard_stock")->fetchColumn();
        if ($count === 0) {
            $pdo->exec("INSERT INTO simcard_stock (total) VALUES (0)");
        }

        $defaults = ['Lesotech', 'Personal'];
        $check = $pdo->prepare("SELECT COUNT(*) FROM business_unit_stock WHERE business_unit = ?");
        $insert = $pdo->prepare("INSERT INTO business_unit_stock (business_unit, total) VALUES (?, 0)");
        foreach ($defaults as $unit) {
            $check->execute([$unit]);
            if ((int)$check->fetchColumn() === 0) {
                $insert->execute([$unit]);
            }
        }

        $done = true;
    }
}

if (!function_exists('normalizeBusinessUnit')) {
    function normalizeBusinessUnit(string $value): string
    {
        $value = strtolower(trim($value));
        return $value === 'personal' ? 'Personal' : 'Lesotech';
    }
}
?>
