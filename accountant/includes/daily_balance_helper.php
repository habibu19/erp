<?php

function ensureDailyBalanceRow(PDO $pdo, int $accountId, string $date, ?int $userId = null): array
{
    $stmt = $pdo->prepare("
        SELECT * FROM daily_account_balances
        WHERE balance_date = ? AND account_id = ?
        LIMIT 1
    ");
    $stmt->execute([$date, $accountId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($row) {
        return $row;
    }

    $prevStmt = $pdo->prepare("
        SELECT closing_balance
        FROM daily_account_balances
        WHERE account_id = ? AND balance_date < ?
        ORDER BY balance_date DESC
        LIMIT 1
    ");
    $prevStmt->execute([$accountId, $date]);
    $prevClosing = $prevStmt->fetchColumn();

    if ($prevClosing === false) {
        $accStmt = $pdo->prepare("
            SELECT COALESCE(current_balance, opening_balance, 0)
            FROM bank_accounts
            WHERE id = ?
            LIMIT 1
        ");
        $accStmt->execute([$accountId]);
        $prevClosing = (float)($accStmt->fetchColumn() ?? 0);
    }

    $insert = $pdo->prepare("
        INSERT INTO daily_account_balances
        (balance_date, account_id, opening_balance, total_in, total_out, closing_balance, status, opened_by, opened_at)
        VALUES (?, ?, ?, 0, 0, ?, 'open', ?, NOW())
    ");
    $insert->execute([$date, $accountId, $prevClosing, $prevClosing, $userId]);

    $stmt->execute([$date, $accountId]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

function refreshDailyBalance(PDO $pdo, int $accountId, string $date): void
{
    $stmt = $pdo->prepare("
        SELECT opening_balance, total_in, total_out
        FROM daily_account_balances
        WHERE balance_date = ? AND account_id = ?
        LIMIT 1
    ");
    $stmt->execute([$date, $accountId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        return;
    }

    $closing = (float)$row['opening_balance'] + (float)$row['total_in'] - (float)$row['total_out'];

    $upd = $pdo->prepare("
        UPDATE daily_account_balances
        SET closing_balance = ?
        WHERE balance_date = ? AND account_id = ?
    ");
    $upd->execute([$closing, $date, $accountId]);
}

function closeDayBalances(PDO $pdo, string $date, int $userId): void
{
    $stmt = $pdo->prepare("
        UPDATE daily_account_balances
        SET status = 'closed',
            closed_by = ?,
            closed_at = NOW()
        WHERE balance_date = ?
          AND status = 'open'
    ");
    $stmt->execute([$userId, $date]);
}