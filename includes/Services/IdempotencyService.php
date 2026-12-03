<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Database;
use ManasFresh\Core\Time;

/**
 * Client-supplied Idempotency-Key handling.
 *
 * The key row is inserted inside the same transaction as the operation. A concurrent duplicate blocks on
 * the unique index until the first transaction finishes, then:
 *   - same request hash  → the stored response is replayed (no second order/debit/credit/refund)
 *   - different hash     → HTTP 409 IDEMPOTENCY_KEY_REUSED
 * If the operation fails, the whole transaction (including the key row) rolls back so the client may retry.
 */
final class IdempotencyService
{
    public const TTL_SECONDS = 86400;

    public static function validateKey(?string $raw): string
    {
        if ($raw === null || !preg_match('/^[A-Za-z0-9_-]{16,128}$/', $raw)) {
            throw ApiException::validation(['idempotency_key' => 'Send an Idempotency-Key header of 16-128 characters (letters, digits, "-" or "_").'], 'A valid Idempotency-Key header is required.');
        }
        return hash('sha256', $raw);
    }

    public static function requestHash(string $operation, array $payload): string
    {
        $canon = self::canonicalize($payload);
        return hash('sha256', $operation . '|' . json_encode($canon, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private static function canonicalize(mixed $v): mixed
    {
        if (is_array($v)) {
            if (!array_is_list($v)) {
                ksort($v);
            }
            return array_map([self::class, 'canonicalize'], $v);
        }
        return is_scalar($v) || $v === null ? (string) ($v ?? '') : $v;
    }

    /**
     * @param callable():array{status:int,message:string,data:mixed,resource_type?:string,resource_id?:string|int} $operation
     * @return array{status:int,message:string,data:mixed,replayed:bool}
     */
    public static function run(int $actorId, string $operation, string $keyHash, string $requestHash, callable $operation_fn): array
    {
        $attempts = 0;
        while (true) {
            $attempts++;
            try {
                return Database::transaction(static function () use ($actorId, $operation, $keyHash, $requestHash, $operation_fn): array {
                    $rowId = Database::insert(
                        'INSERT INTO idempotency_keys (actor_id, operation, idempotency_key, request_hash, status, expires_at) VALUES (?, ?, ?, ?, ?, ?)',
                        [$actorId, $operation, $keyHash, $requestHash, 'processing', Time::utcPlusSeconds(self::TTL_SECONDS)]
                    );
                    $result = $operation_fn();
                    $body = json_encode(['message' => $result['message'], 'data' => $result['data']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    Database::exec(
                        "UPDATE idempotency_keys SET status = 'completed', response_code = ?, response_body = ?, resource_type = ?, resource_id = ? WHERE id = ?",
                        [$result['status'], $body, $result['resource_type'] ?? null, isset($result['resource_id']) ? (string) $result['resource_id'] : null, $rowId]
                    );
                    return ['status' => $result['status'], 'message' => $result['message'], 'data' => $result['data'], 'replayed' => false];
                }, 3);
            } catch (\PDOException $e) {
                if (!Database::isDuplicate($e) || !str_contains($e->getMessage(), 'uniq_idempotency_actor_operation_key')) {
                    throw $e;
                }
                $row = Database::one(
                    'SELECT * FROM idempotency_keys WHERE actor_id = ? AND operation = ? AND idempotency_key = ?',
                    [$actorId, $operation, $keyHash]
                );
                if ($row === null) {
                    if ($attempts < 3) {
                        continue; // the other transaction rolled back between our insert and read
                    }
                    throw ApiException::conflict('IDEMPOTENCY_IN_PROGRESS', 'This request is already being processed. Retry shortly.');
                }
                if (!hash_equals($row['request_hash'], $requestHash)) {
                    throw ApiException::conflict('IDEMPOTENCY_KEY_REUSED', 'This Idempotency-Key was already used for a different request.');
                }
                if ($row['status'] !== 'completed') {
                    throw ApiException::conflict('IDEMPOTENCY_IN_PROGRESS', 'This request is already being processed. Retry shortly.');
                }
                $stored = json_decode((string) $row['response_body'], true) ?: [];
                return [
                    'status' => (int) $row['response_code'],
                    'message' => (string) ($stored['message'] ?? 'OK'),
                    'data' => $stored['data'] ?? null,
                    'replayed' => true,
                ];
            }
        }
    }
}
