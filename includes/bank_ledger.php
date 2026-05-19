<?php

if (!function_exists('ledger_get_account')) {
    function ledger_get_account(PDO $pdo, int $accountId): array
    {
        $stmt = $pdo->prepare("
            SELECT id, account_name, current_balance, opening_balance, status
            FROM bank_accounts
            WHERE id = ?
            LIMIT 1
        ");
        $stmt->execute([$accountId]);
        $account = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$account) {
            throw new Exception("Bank account not found.");
        }

        if (isset($account['status']) && $account['status'] !== 'active') {
            throw new Exception("Selected bank account is inactive.");
        }

        return $account;
    }
}

if (!function_exists('ledger_adjust_account_balance')) {
    function ledger_adjust_account_balance(PDO $pdo, int $accountId, string $direction, float $amount): void
    {
        if ($accountId <= 0) {
            throw new Exception("Invalid account ID.");
        }

        if (!in_array($direction, ['in', 'out'], true)) {
            throw new Exception("Invalid balance direction.");
        }

        if ($amount <= 0) {
            throw new Exception("Amount must be greater than zero.");
        }

        $account = ledger_get_account($pdo, $accountId);
        $currentBalance = (float)($account['current_balance'] ?? 0);

        if ($direction === 'out' && $currentBalance < $amount) {
            throw new Exception("Insufficient account balance. Available balance is " . number_format($currentBalance, 2));
        }

        $newBalance = ($direction === 'in')
            ? $currentBalance + $amount
            : $currentBalance - $amount;

        $stmt = $pdo->prepare("
            UPDATE bank_accounts
            SET current_balance = ?, updated_at = NOW()
            WHERE id = ?
        ");
        $stmt->execute([$newBalance, $accountId]);
    }
}

if (!function_exists('ledger_add_entry')) {
    function ledger_add_entry(PDO $pdo, array $data): int
    {
        $accountId   = (int)($data['account_id'] ?? 0);
        $entryType   = trim((string)($data['entry_type'] ?? 'adjustment'));
        $direction   = trim((string)($data['direction'] ?? 'in'));
        $amount      = (float)($data['amount'] ?? 0);
        $referenceNo = trim((string)($data['reference_no'] ?? ''));
        $sourceTable = trim((string)($data['source_table'] ?? ''));
        $sourceId    = isset($data['source_id']) ? (int)$data['source_id'] : null;
        $description = trim((string)($data['description'] ?? ''));
        $createdBy   = isset($data['created_by']) ? (int)$data['created_by'] : null;
        $entryDate   = trim((string)($data['entry_date'] ?? date('Y-m-d H:i:s')));

        if ($accountId <= 0) {
            throw new Exception("Invalid ledger account.");
        }

        if (!in_array($direction, ['in', 'out'], true)) {
            throw new Exception("Invalid ledger direction.");
        }

        if ($amount <= 0) {
            throw new Exception("Ledger amount must be greater than zero.");
        }

        ledger_adjust_account_balance($pdo, $accountId, $direction, $amount);

        $stmt = $pdo->prepare("
            INSERT INTO bank_ledger (
                account_id,
                entry_date,
                entry_type,
                direction,
                amount,
                reference_no,
                source_table,
                source_id,
                description,
                created_by
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $accountId,
            $entryDate,
            $entryType,
            $direction,
            $amount,
            $referenceNo !== '' ? $referenceNo : null,
            $sourceTable !== '' ? $sourceTable : null,
            $sourceId,
            $description !== '' ? $description : null,
            $createdBy
        ]);

        return (int)$pdo->lastInsertId();
    }
}

if (!function_exists('ledger_has_reverse_entry')) {
    function ledger_has_reverse_entry(PDO $pdo, int $ledgerId): bool
    {
        $stmt = $pdo->prepare("
            SELECT id
            FROM bank_ledger
            WHERE reversed_entry_id = ?
            LIMIT 1
        ");
        $stmt->execute([$ledgerId]);
        return (bool)$stmt->fetch(PDO::FETCH_ASSOC);
    }
}

if (!function_exists('ledger_has_live_entries')) {
    function ledger_has_live_entries(PDO $pdo, string $sourceTable, int $sourceId): bool
    {
        $stmt = $pdo->prepare("
            SELECT bl.id
            FROM bank_ledger bl
            WHERE bl.source_table = ?
              AND bl.source_id = ?
              AND bl.reversed_entry_id IS NULL
              AND NOT EXISTS (
                  SELECT 1
                  FROM bank_ledger r
                  WHERE r.reversed_entry_id = bl.id
              )
            LIMIT 1
        ");
        $stmt->execute([$sourceTable, $sourceId]);
        return (bool)$stmt->fetch(PDO::FETCH_ASSOC);
    }
}

if (!function_exists('ledger_reverse_entries')) {
    function ledger_reverse_entries(PDO $pdo, string $sourceTable, int $sourceId, ?int $userId = null): void
    {
        $stmt = $pdo->prepare("
            SELECT *
            FROM bank_ledger
            WHERE source_table = ? AND source_id = ?
            ORDER BY id ASC
        ");
        $stmt->execute([$sourceTable, $sourceId]);
        $entries = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($entries as $entry) {
            $entryId = (int)$entry['id'];

            if (ledger_has_reverse_entry($pdo, $entryId)) {
                continue;
            }

            $reverseDirection = ($entry['direction'] === 'in') ? 'out' : 'in';
            $amount = (float)$entry['amount'];
            $accountId = (int)$entry['account_id'];

            ledger_adjust_account_balance($pdo, $accountId, $reverseDirection, $amount);

            $stmtInsert = $pdo->prepare("
                INSERT INTO bank_ledger (
                    account_id,
                    entry_date,
                    entry_type,
                    direction,
                    amount,
                    reference_no,
                    source_table,
                    source_id,
                    description,
                    created_by,
                    reversed_entry_id
                ) VALUES (?, NOW(), 'reversal', ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmtInsert->execute([
                $accountId,
                $reverseDirection,
                $amount,
                $entry['reference_no'],
                $sourceTable,
                $sourceId,
                'Reversal of ledger entry #' . $entryId,
                $userId,
                $entryId
            ]);
        }
    }
}

if (!function_exists('ledger_delete_entries_by_source')) {
    function ledger_delete_entries_by_source(PDO $pdo, string $sourceTable, int $sourceId): void
    {
        $stmt = $pdo->prepare("
            DELETE FROM bank_ledger
            WHERE source_table = ? AND source_id = ?
        ");
        $stmt->execute([$sourceTable, $sourceId]);
    }
}

if (!function_exists('ledger_get_account_balance')) {
    function ledger_get_account_balance(PDO $pdo, int $accountId): float
    {
        $account = ledger_get_account($pdo, $accountId);
        return (float)($account['current_balance'] ?? 0);
    }
}