<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Database;

/**
 * Resolves private payment-proof paths after ownership (customer) or admin checks.
 */
final class ProofAccessService
{
    public const TYPES = ['order', 'wallet'];

    /** @return array{path:string,name:string} */
    public static function forCustomer(string $type, int $id, int $userId): array
    {
        return self::resolve($type, $id, $userId);
    }

    /** @return array{path:string,name:string} */
    public static function forAdmin(string $type, int $id): array
    {
        return self::resolve($type, $id, null);
    }

    private static function resolve(string $type, int $id, ?int $userId): array
    {
        if (!in_array($type, self::TYPES, true)) {
            throw ApiException::notFound();
        }
        $table = $type === 'wallet' ? 'wallet_requests' : 'orders';
        $sql = "SELECT id, payment_proof FROM $table WHERE id = ?" . ($userId !== null ? ' AND user_id = ?' : '');
        $row = Database::one($sql, $userId !== null ? [$id, $userId] : [$id]);
        if ($row === null || $row['payment_proof'] === null) {
            throw ApiException::notFound('Proof not found.');
        }
        return ['path' => (string) $row['payment_proof'], 'name' => ($type === 'wallet' ? 'wallet-request-' : 'payment-proof-order-') . $id];
    }
}
