<?php
// ================================================
// FILE: migrate_data.php
// Kusudi: Kuhamisha data zote kutoka middl9e1_lesoerp kwenda lesotech_erp
// ================================================

require_once "../includes/auth.php";
requireRole(['admin']);        // Ni admin pekee anaruhusiwa kufanya hii

require_once "../config/db.php";

echo "<h2 style='color:blue'>Inaanza kuhamisha data kutoka middl9e1_lesoerp → lesotech_erp ...</h2>";
echo "<hr>";

// Zima foreign key checks ili kuepuka errors wakati wa truncate
$pdo->exec("SET FOREIGN_KEY_CHECKS = 0");

$tables = [
    'account_types',
    'activity_logs',
    'assets',
    'asset_categories',
    'bank_accounts',
    'bank_ledger',
    'brands',
    'cash_transfers',
    'chart_of_accounts',
    'customers',
    'daily_collections',
    'dealers',
    'devices',
    'device_categories',
    'device_exchange_requests',
    'expenses',
    'expense_categories',
    'installations',
    'invoices',
    'invoice_approvals',
    'invoice_items',
    'journal_entries',
    'loans',
    'loan_payments',
    'notifications',
    'permissions',
    'roles',
    'stock_movements',
    'subscriptions',
    'subscription_plans',
    'technician_advances',
    'technician_advance_allocations',
    'users'
];

$total = count($tables);
$success = 0;

foreach ($tables as $i => $table) {
    $i++;
    echo "<br><strong>$i/$total</strong> - Inahamisha: <b>$table</b> ... ";

    try {
        // Futa data iliyopo kwenye target database
        $pdo->exec("TRUNCATE TABLE `$table`");

        // Hamisha data kutoka source database
        $pdo->exec("
            INSERT INTO lesotech_erp.`$table`
            SELECT * FROM middl9e1_lesoerp.`$table`
        ");

        $count = $pdo->query("SELECT COUNT(*) FROM lesotech_erp.`$table`")->fetchColumn();
        echo "✅ Imefanikiwa! ($count records)<br>";
        $success++;

    } catch (Exception $e) {
        echo "❌ Imeshindwa: " . $e->getMessage() . "<br>";
    }
}

// Re-enable foreign key checks
$pdo->exec("SET FOREIGN_KEY_CHECKS = 1");

echo "<hr>";
echo "<h3 style='color:green'>✅ Migration imekamilika!</h3>";
echo "<p>Tables zilizofanikiwa: <strong>$success / $total</strong></p>";
echo "<p><strong>Usisahau:</strong> Sasa unaweza kufuta au kuhifadhi file hii kwa usalama.</p>";

?>