<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use ManasFresh\Core\Database;
use ManasFresh\Core\Logger;
use ManasFresh\Core\Request;

/**
 * Writes admin_audit_logs entries. Before/after payloads are redacted: passwords, tokens, OTPs,
 * secrets and proof file contents are never stored.
 */
final class AuditLogger
{
    private const REDACT_KEYS = '/(pass(word)?|secret|token|otp|api[_-]?key|hash|proof_content|csrf)/i';

    public static function log(?array $admin, string $action, string $resourceType, string|int|null $resourceId = null, ?array $before = null, ?array $after = null): void
    {
        try {
            Database::insert(
                'INSERT INTO admin_audit_logs (admin_id, admin_name, action, resource_type, resource_id, before_data, after_data, ip_address, request_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $admin !== null ? (int) $admin['id'] : null,
                    $admin !== null ? mb_substr((string) ($admin['name'] ?? ''), 0, 150) : null,
                    mb_substr($action, 0, 100),
                    mb_substr($resourceType, 0, 80),
                    $resourceId !== null ? mb_substr((string) $resourceId, 0, 100) : null,
                    $before !== null ? self::encode($before) : null,
                    $after !== null ? self::encode($after) : null,
                    substr(Request::clientIp(), 0, 45),
                    Request::id(),
                ]
            );
        } catch (\Throwable $e) {
            // Auditing must not silently disappear: record the failure in the server log.
            Logger::critical('audit_log_failed', ['action' => $action, 'error' => $e->getMessage()]);
            throw $e;
        }
    }

    public static function redact(array $data): array
    {
        $out = [];
        foreach ($data as $k => $v) {
            if (is_string($k) && preg_match(self::REDACT_KEYS, $k)) {
                $out[$k] = '[REDACTED]';
            } elseif (is_array($v)) {
                $out[$k] = self::redact($v);
            } else {
                $out[$k] = $v;
            }
        }
        return $out;
    }

    private static function encode(array $data): string
    {
        return (string) json_encode(self::redact($data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
