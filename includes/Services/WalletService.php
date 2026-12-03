<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Database;
use ManasFresh\Core\Money;
use ManasFresh\Core\Settings;
use ManasFresh\Core\Time;

/**
 * Append-only wallet ledger. Every balance change locks the user row, checks the unique operation key,
 * inserts a ledger row with before/after balances and updates the cached balance in one transaction.
 */
final class WalletService
{
    /**
     * Applies a credit/debit exactly once for $operationKey (64-char hex). Must be called inside a transaction
     * (it joins the caller's transaction or opens one).
     * @return array the ledger row (existing row when the operation was already applied)
     */
    public static function apply(int $userId, string $type, int $amountPaise, string $operationKey, string $description, array $refs = []): array
    {
        if (!in_array($type, ['credit', 'debit'], true)) {
            throw new \InvalidArgumentException('Invalid wallet transaction type.');
        }
        if ($amountPaise <= 0) {
            throw ApiException::validation(['amount' => 'Amount must be greater than zero.']);
        }
        if (!preg_match('/^[a-f0-9]{64}$/', $operationKey)) {
            throw new \InvalidArgumentException('Operation key must be a SHA-256 hex digest.');
        }
        return Database::transaction(static function () use ($userId, $type, $amountPaise, $operationKey, $description, $refs): array {
            $user = Database::one('SELECT id, wallet_balance FROM users WHERE id = ? FOR UPDATE', [$userId]);
            if ($user === null) {
                throw ApiException::notFound('User not found.');
            }
            $existing = Database::one('SELECT * FROM wallet_transactions WHERE operation_key = ?', [$operationKey]);
            if ($existing !== null) {
                if ((int) $existing['user_id'] !== $userId || $existing['type'] !== $type || Money::toPaise($existing['amount']) !== $amountPaise) {
                    throw ApiException::conflict('OPERATION_KEY_CONFLICT', 'This wallet operation was already recorded with different details.');
                }
                return $existing;
            }
            $before = Money::toPaise($user['wallet_balance']);
            if ($type === 'debit' && $before < $amountPaise) {
                throw ApiException::unprocessable('INSUFFICIENT_WALLET_BALANCE', 'Your wallet balance is not sufficient for this payment.');
            }
            $after = $type === 'credit' ? $before + $amountPaise : $before - $amountPaise;
            if ($after > Money::toPaise('9999999999.99')) {
                throw ApiException::unprocessable('WALLET_LIMIT', 'Wallet balance limit exceeded.');
            }
            $id = Database::insert(
                'INSERT INTO wallet_transactions (user_id, operation_key, amount, type, description, order_id, wallet_request_id, reference_type, reference_id, balance_before, balance_after, created_by_admin_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $userId, $operationKey, Money::fromPaise($amountPaise), $type, mb_substr($description, 0, 500),
                    $refs['order_id'] ?? null, $refs['wallet_request_id'] ?? null, $refs['reference_type'] ?? 'system',
                    isset($refs['reference_id']) ? (string) $refs['reference_id'] : null,
                    Money::fromPaise($before), Money::fromPaise($after), $refs['admin_id'] ?? null,
                ]
            );
            $updated = Database::exec('UPDATE users SET wallet_balance = ? WHERE id = ? AND wallet_balance = ?', [Money::fromPaise($after), $userId, Money::fromPaise($before)]);
            if ($updated !== 1) {
                throw new \RuntimeException('Wallet balance changed concurrently.');
            }
            return Database::one('SELECT * FROM wallet_transactions WHERE id = ?', [$id]);
        });
    }

    public static function operationKey(string $purpose): string
    {
        return hash('sha256', $purpose);
    }

    public static function presentTransaction(array $t): array
    {
        return [
            'id' => (int) $t['id'],
            'type' => $t['type'],
            'amount' => Money::normalize($t['amount']),
            'description' => $t['description'],
            'reference_type' => $t['reference_type'],
            'reference_id' => $t['reference_id'],
            'order_id' => $t['order_id'] !== null ? (int) $t['order_id'] : null,
            'wallet_request_id' => $t['wallet_request_id'] !== null ? (int) $t['wallet_request_id'] : null,
            'balance_before' => Money::normalize($t['balance_before']),
            'balance_after' => Money::normalize($t['balance_after']),
            'created_at' => Time::iso($t['created_at']),
        ];
    }

    public static function presentRequest(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'amount' => Money::normalize($r['amount']),
            'reference_note' => $r['reference_note'],
            'status' => $r['status'],
            'admin_notes' => $r['status'] === 'rejected' ? $r['admin_notes'] : null,
            'approved_at' => Time::iso($r['approved_at']),
            'rejected_at' => Time::iso($r['rejected_at']),
            'created_at' => Time::iso($r['created_at']),
        ];
    }

    public static function history(int $userId, int $page, int $pageSize): array
    {
        $balance = Database::value('SELECT wallet_balance FROM users WHERE id = ?', [$userId]);
        $total = (int) Database::value('SELECT COUNT(*) FROM wallet_transactions WHERE user_id = ?', [$userId]);
        $rows = Database::all('SELECT * FROM wallet_transactions WHERE user_id = ? ORDER BY id DESC LIMIT ? OFFSET ?', [$userId, $pageSize, ($page - 1) * $pageSize]);
        $requests = Database::all('SELECT * FROM wallet_requests WHERE user_id = ? ORDER BY id DESC LIMIT 20', [$userId]);
        return [
            'balance' => Money::normalize($balance ?? '0'),
            'wallet_enabled' => Settings::bool('wallet_enabled'),
            'min_addition' => Money::normalize(Settings::get('wallet_min_addition', '100')),
            'max_addition' => Money::normalize(Settings::get('wallet_max_addition', '100000')),
            'payment_instructions' => OrderService::paymentInstructions(),
            'items' => array_map([self::class, 'presentTransaction'], $rows),
            'recent_requests' => array_map([self::class, 'presentRequest'], $requests),
            'page' => $page,
            'page_size' => $pageSize,
            'total' => $total,
            'total_pages' => (int) ceil($total / $pageSize),
        ];
    }

    /** Validates a recharge amount against configured limits. Returns paise. */
    public static function validateRechargeAmount(mixed $amount): int
    {
        if (!Settings::bool('wallet_enabled')) {
            throw ApiException::unprocessable('WALLET_DISABLED', 'Wallet is currently disabled.');
        }
        if (!is_string($amount) && !is_int($amount)) {
            throw ApiException::validation(['amount' => 'Enter an amount.']);
        }
        try {
            $paise = Money::toPaise((string) $amount);
        } catch (\InvalidArgumentException) {
            throw ApiException::validation(['amount' => 'Enter a valid amount with up to 2 decimals.']);
        }
        $min = Money::toPaise(Settings::get('wallet_min_addition', '100'));
        $max = Money::toPaise(Settings::get('wallet_max_addition', '100000'));
        if ($paise <= 0 || $paise < $min || $paise > $max) {
            throw ApiException::validation(['amount' => 'Amount must be between ' . Money::format($min) . ' and ' . Money::format($max) . '.']);
        }
        return $paise;
    }

    /** Creates a pending recharge request with a stored private proof. */
    public static function createRequest(int $userId, int $amountPaise, ?string $note, string $proofPath, string $idempotencyKeyHash): array
    {
        $id = Database::insert(
            'INSERT INTO wallet_requests (user_id, idempotency_key, amount, payment_proof, reference_note, status) VALUES (?, ?, ?, ?, ?, ?)',
            [$userId, $idempotencyKeyHash, Money::fromPaise($amountPaise), $proofPath, $note, 'pending']
        );
        return Database::one('SELECT * FROM wallet_requests WHERE id = ?', [$id]);
    }

    /** Approves a pending request and credits the wallet exactly once. */
    public static function approveRequest(int $requestId, array $admin, ?string $notes): array
    {
        return Database::transaction(static function () use ($requestId, $admin, $notes): array {
            $req = Database::one('SELECT * FROM wallet_requests WHERE id = ? FOR UPDATE', [$requestId]);
            if ($req === null) {
                throw ApiException::notFound('Wallet request not found.');
            }
            if ($req['status'] !== 'pending') {
                throw ApiException::conflict('STALE_STATUS', 'This request has already been ' . $req['status'] . '.');
            }
            $tx = self::apply((int) $req['user_id'], 'credit', Money::toPaise($req['amount']), self::operationKey('wallet_request:' . $requestId),
                'Wallet recharge #' . $requestId . ' approved', [
                    'wallet_request_id' => $requestId, 'reference_type' => 'wallet_request', 'reference_id' => $requestId, 'admin_id' => (int) $admin['id'],
                ]);
            Database::exec("UPDATE wallet_requests SET status = 'approved', approved_by_admin_id = ?, approved_at = UTC_TIMESTAMP(), admin_notes = ? WHERE id = ?",
                [(int) $admin['id'], $notes, $requestId]);
            return [$req, Database::one('SELECT * FROM wallet_requests WHERE id = ?', [$requestId]), $tx];
        });
    }

    public static function rejectRequest(int $requestId, array $admin, string $reason): array
    {
        if (trim($reason) === '') {
            throw ApiException::validation(['admin_notes' => 'Give a reason for rejection.']);
        }
        return Database::transaction(static function () use ($requestId, $admin, $reason): array {
            $req = Database::one('SELECT * FROM wallet_requests WHERE id = ? FOR UPDATE', [$requestId]);
            if ($req === null) {
                throw ApiException::notFound('Wallet request not found.');
            }
            if ($req['status'] !== 'pending') {
                throw ApiException::conflict('STALE_STATUS', 'This request has already been ' . $req['status'] . '.');
            }
            Database::exec("UPDATE wallet_requests SET status = 'rejected', rejected_at = UTC_TIMESTAMP(), admin_notes = ?, approved_by_admin_id = ? WHERE id = ?",
                [mb_substr($reason, 0, 1000), (int) $admin['id'], $requestId]);
            return [$req, Database::one('SELECT * FROM wallet_requests WHERE id = ?', [$requestId])];
        });
    }

    /** Manual admin adjustment (audited by caller as a manual override). */
    public static function manualAdjust(int $userId, string $type, int $amountPaise, string $reason, array $admin): array
    {
        if (mb_strlen(trim($reason)) < 5) {
            throw ApiException::validation(['reason' => 'Give a reason of at least 5 characters.']);
        }
        return self::apply($userId, $type, $amountPaise, self::operationKey('manual:' . bin2hex(random_bytes(16))),
            'Manual ' . $type . ': ' . mb_substr(trim($reason), 0, 400), ['reference_type' => 'manual', 'admin_id' => (int) $admin['id']]);
    }

    /** Users whose cached balance differs from the ledger (credits − debits). */
    public static function reconciliation(): array
    {
        return Database::all(
            "SELECT u.id, u.name, u.phone, u.wallet_balance,
                    COALESCE(SUM(CASE WHEN t.type = 'credit' THEN t.amount ELSE -t.amount END), 0) AS ledger_balance,
                    COUNT(t.id) AS entries,
                    (u.wallet_balance <> COALESCE(SUM(CASE WHEN t.type = 'credit' THEN t.amount ELSE -t.amount END), 0)) AS mismatch
               FROM users u LEFT JOIN wallet_transactions t ON t.user_id = u.id
              GROUP BY u.id, u.name, u.phone, u.wallet_balance
             HAVING mismatch = 1 OR entries > 0
             ORDER BY mismatch DESC, u.id ASC
             LIMIT 500"
        );
    }
}
