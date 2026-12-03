<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use ManasFresh\Core\Config;
use ManasFresh\Core\Database;
use ManasFresh\Core\Logger;
use ManasFresh\Core\Settings;

/**
 * Retention cleanup (run via bin/cleanup.php from cron, or from Admin → Maintenance).
 * Defaults: expired OTP challenges 30 days, revoked/expired tokens 90 days, expired idempotency keys,
 * abandoned temporary uploads 24 hours, payment proof FILES 180 days after the order/request is terminal,
 * admin audit logs never younger than 365 days. Orders, items, ledgers and audit rows referenced by
 * financial records are never deleted.
 */
final class CleanupService
{
    public static function retention(): array
    {
        return [
            'otp_days' => max(1, Settings::int('retention_otp_days', 30)),
            'token_days' => max(1, Settings::int('retention_token_days', 90)),
            'temp_upload_hours' => max(1, Settings::int('retention_temp_upload_hours', 24)),
            'proof_days' => max(30, Settings::int('retention_proof_days', 180)),
            'audit_days' => max(365, Settings::int('retention_audit_days', 365)),
        ];
    }

    public static function run(): array
    {
        $r = self::retention();
        $out = [];
        $out['otp_attempts_deleted'] = Database::exec('DELETE FROM otp_attempts WHERE expires_at < UTC_TIMESTAMP() - INTERVAL ? DAY', [$r['otp_days']]);
        $out['access_tokens_deleted'] = Database::exec(
            'DELETE FROM access_tokens WHERE (revoked_at IS NOT NULL AND revoked_at < UTC_TIMESTAMP() - INTERVAL ? DAY) OR expires_at < UTC_TIMESTAMP() - INTERVAL ? DAY',
            [$r['token_days'], $r['token_days']]
        );
        $out['idempotency_keys_deleted'] = Database::exec('DELETE FROM idempotency_keys WHERE expires_at < UTC_TIMESTAMP()');
        $out['audit_logs_deleted'] = Database::exec('DELETE FROM admin_audit_logs WHERE created_at < UTC_TIMESTAMP() - INTERVAL ? DAY', [$r['audit_days']]);

        // Abandoned temporary files (partial .tmp writes) in upload and proof dirs.
        $out['temp_files_deleted'] = 0;
        $cutoff = time() - $r['temp_upload_hours'] * 3600;
        foreach ([Config::uploadDir(), Config::paymentProofDir(), Config::cacheDir()] as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f->isFile() && str_ends_with($f->getFilename(), '.tmp') && $f->getMTime() < $cutoff) {
                    @unlink($f->getPathname()) && $out['temp_files_deleted']++;
                }
            }
        }

        // Proof files: delete the file only; DB rows keep the reference for audit.
        $out['proof_files_deleted'] = 0;
        $orders = Database::all(
            "SELECT payment_proof FROM orders WHERE payment_proof IS NOT NULL AND order_status IN ('delivered','cancelled')
               AND COALESCE(delivered_at, cancelled_at) < UTC_TIMESTAMP() - INTERVAL ? DAY",
            [$r['proof_days']]
        );
        $requests = Database::all(
            "SELECT payment_proof FROM wallet_requests WHERE status IN ('approved','rejected') AND COALESCE(approved_at, rejected_at) < UTC_TIMESTAMP() - INTERVAL ? DAY",
            [$r['proof_days']]
        );
        foreach (array_merge($orders, $requests) as $row) {
            if (UploadService::proofPath((string) $row['payment_proof']) !== null) {
                UploadService::deleteProof((string) $row['payment_proof']);
                $out['proof_files_deleted']++;
            }
        }
        Logger::info('retention_cleanup', $out);
        return $out;
    }
}
