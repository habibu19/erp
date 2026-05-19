<?php
require_once "../includes/auth.php";
requireRole(['accountant', 'admin', 'manager']);
require_once "../config/db.php";

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$reportDate = $_POST['report_date'] ?? date('Y-m-d');

function ensureDailyBalancesTable(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS daily_account_balances (
            id INT AUTO_INCREMENT PRIMARY KEY,
            balance_date DATE NOT NULL,
            account_id INT NOT NULL,
            opening_balance DECIMAL(15,2) NOT NULL DEFAULT 0.00,
            total_in DECIMAL(15,2) NOT NULL DEFAULT 0.00,
            total_out DECIMAL(15,2) NOT NULL DEFAULT 0.00,
            closing_balance DECIMAL(15,2) NOT NULL DEFAULT 0.00,
            status ENUM('open','closed') NOT NULL DEFAULT 'open',
            opened_by INT DEFAULT NULL,
            closed_by INT DEFAULT NULL,
            opened_at DATETIME DEFAULT NULL,
            closed_at DATETIME DEFAULT NULL,
            notes TEXT DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_balance_date_account (balance_date, account_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

function getOpeningBalanceForDate(PDO $pdo, int $accountId, string $reportDate): float
{
    // 1. closing ya jana
    $stmt = $pdo->prepare("
        SELECT closing_balance
        FROM daily_account_balances
        WHERE account_id = ?
          AND balance_date < ?
        ORDER BY balance_date DESC
        LIMIT 1
    ");
    $stmt->execute([$accountId, $reportDate]);
    $prevClosing = $stmt->fetchColumn();

    if ($prevClosing !== false) {
        return (float)$prevClosing;
    }

    // 2. fallback = opening balance ya account
    $stmt = $pdo->prepare("
        SELECT COALESCE(opening_balance, 0)
        FROM bank_accounts
        WHERE id = ?
        LIMIT 1
    ");
    $stmt->execute([$accountId]);
    return (float)($stmt->fetchColumn() ?? 0);
}

function getLedgerTotals(PDO $pdo, int $accountId, string $reportDate): array
{
    $totalIn = 0.00;
    $totalOut = 0.00;

    $stmt = $pdo->prepare("
        SELECT direction, COALESCE(SUM(amount),0) AS total
        FROM bank_ledger
        WHERE account_id = ?
          AND DATE(entry_date) = ?
        GROUP BY direction
    ");
    $stmt->execute([$accountId, $reportDate]);

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $direction = strtolower((string)$row['direction']);
        $amount = (float)$row['total'];

        if ($direction === 'in') {
            $totalIn += $amount;
        } elseif ($direction === 'out') {
            $totalOut += $amount;
        }
    }

    return [$totalIn, $totalOut];
}

try {
    ensureDailyBalancesTable($pdo);

    $accounts = $pdo->query("
        SELECT id, account_name
        FROM bank_accounts
        WHERE status = 'active' OR status IS NULL
        ORDER BY id ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    if (!$accounts) {
        throw new Exception("Hakuna bank accounts zilizopatikana.");
    }

    $pdo->beginTransaction();

    foreach ($accounts as $acc) {
        $accountId = (int)$acc['id'];

        $openingBalance = getOpeningBalanceForDate($pdo, $accountId, $reportDate);
        [$totalIn, $totalOut] = getLedgerTotals($pdo, $accountId, $reportDate);
        $closingBalance = $openingBalance + $totalIn - $totalOut;

        // lock row if already closed
        $stmt = $pdo->prepare("
            SELECT id, status
            FROM daily_account_balances
            WHERE balance_date = ? AND account_id = ?
            LIMIT 1
            FOR UPDATE
        ");
        $stmt->execute([$reportDate, $accountId]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($existing) {
            if (strtolower((string)$existing['status']) === 'closed') {
                continue;
            }

            $stmt = $pdo->prepare("
                UPDATE daily_account_balances
                SET opening_balance = ?,
                    total_in = ?,
                    total_out = ?,
                    closing_balance = ?,
                    status = 'closed',
                    closed_by = ?,
                    closed_at = NOW(),
                    updated_at = NOW()
                WHERE id = ?
            ");
            $stmt->execute([
                $openingBalance,
                $totalIn,
                $totalOut,
                $closingBalance,
                $_SESSION['user_id'] ?? null,
                $existing['id']
            ]);
        } else {
            $stmt = $pdo->prepare("
                INSERT INTO daily_account_balances
                (
                    balance_date,
                    account_id,
                    opening_balance,
                    total_in,
                    total_out,
                    closing_balance,
                    status,
                    opened_by,
                    closed_by,
                    opened_at,
                    closed_at
                )
                VALUES
                (?, ?, ?, ?, ?, ?, 'closed', ?, ?, NOW(), NOW())
            ");
            $stmt->execute([
                $reportDate,
                $accountId,
                $openingBalance,
                $totalIn,
                $totalOut,
                $closingBalance,
                $_SESSION['user_id'] ?? null,
                $_SESSION['user_id'] ?? null
            ]);
        }
    }

    $pdo->commit();
    $_SESSION['success'] = "Close day imehifadhiwa kwa mafanikio kwa tarehe {$reportDate}.";
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $_SESSION['error'] = $e->getMessage();
}

header("Location: closeday_report.php?date=" . urlencode($reportDate));
exit;