<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use ManasFresh\Core\Database;
use ManasFresh\Core\Time;

/**
 * Bearer access tokens. Raw tokens are 32 random bytes (base64url), returned once on creation;
 * only their SHA-256 hash is stored.
 */
final class TokenService
{
    public const TTL_SECONDS = 2592000; // 30 days

    /** @return array{token:string,id:int,expires_at:string} */
    public static function issue(int $userId, ?string $deviceName = null): array
    {
        $raw = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $expires = Time::utcPlusSeconds(self::TTL_SECONDS);
        $device = $deviceName !== null ? mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $deviceName) ?? ''), 0, 150) : null;
        $id = Database::insert(
            'INSERT INTO access_tokens (user_id, token_hash, device_name, last_used_at, expires_at) VALUES (?, ?, ?, UTC_TIMESTAMP(), ?)',
            [$userId, hash('sha256', $raw), $device ?: null, $expires]
        );
        return ['token' => $raw, 'id' => $id, 'expires_at' => $expires];
    }

    /** Returns the token row joined with its user, or null when invalid/expired/revoked. */
    public static function validate(string $raw): ?array
    {
        if (!preg_match('/^[A-Za-z0-9_-]{40,100}$/', $raw)) {
            return null;
        }
        $row = Database::one(
            'SELECT t.id AS token_id, t.user_id, t.expires_at, t.last_used_at
               FROM access_tokens t
              WHERE t.token_hash = ? AND t.revoked_at IS NULL AND t.expires_at > UTC_TIMESTAMP()',
            [hash('sha256', $raw)]
        );
        if ($row === null) {
            return null;
        }
        if ($row['last_used_at'] === null || strtotime($row['last_used_at'] . ' UTC') < time() - 300) {
            Database::exec('UPDATE access_tokens SET last_used_at = UTC_TIMESTAMP() WHERE id = ?', [(int) $row['token_id']]);
        }
        return $row;
    }

    public static function revoke(int $tokenId): void
    {
        Database::exec('UPDATE access_tokens SET revoked_at = UTC_TIMESTAMP() WHERE id = ? AND revoked_at IS NULL', [$tokenId]);
    }

    public static function revokeAllForUser(int $userId): int
    {
        return Database::exec('UPDATE access_tokens SET revoked_at = UTC_TIMESTAMP() WHERE user_id = ? AND revoked_at IS NULL', [$userId]);
    }

    public static function activeCount(int $userId): int
    {
        return (int) Database::value('SELECT COUNT(*) FROM access_tokens WHERE user_id = ? AND revoked_at IS NULL AND expires_at > UTC_TIMESTAMP()', [$userId]);
    }
}
