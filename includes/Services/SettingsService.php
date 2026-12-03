<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Config;
use ManasFresh\Core\Database;
use ManasFresh\Core\Phone;
use ManasFresh\Core\Settings;

/**
 * Validated admin updates of settings groups. Password-type values are write-only (blank = keep).
 * app_secret_key, base_url, app_env and schema_version are never editable here.
 */
final class SettingsService
{
    public const GROUPS = [
        'general' => ['site_name', 'site_tagline', 'site_email', 'site_phone', 'site_address', 'about_us_content', 'timezone', 'low_stock_threshold', 'customer_panel_enabled', 'maintenance_mode', 'gst_enabled', 'seller_legal_name', 'seller_gstin', 'seller_state'],
        'payment' => ['wallet_enabled', 'wallet_min_addition', 'wallet_max_addition', 'upi_enabled', 'upi_id', 'upi_number', 'bank_enabled', 'bank_name', 'bank_account_name', 'bank_account_number', 'bank_ifsc', 'cod_enabled'],
        'otp' => ['otp_mode', 'dummy_otp', 'otp_expiry_minutes', 'otp_resend_cooldown_seconds', 'otp_max_per_phone_per_hour', 'otp_max_per_ip_per_hour', 'otp_max_verify_attempts', 'firebase_project_id', 'firebase_auth_domain', 'firebase_web_api_key', 'firebase_app_id', 'firebase_api_key', 'sms_webhook_url', 'sms_webhook_token', 'sms_sender_id'],
        'smtp' => ['smtp_enabled', 'smtp_host', 'smtp_port', 'smtp_username', 'smtp_password', 'smtp_encryption', 'smtp_from_email', 'smtp_from_name'],
        'retention' => ['retention_otp_days', 'retention_token_days', 'retention_temp_upload_hours', 'retention_proof_days', 'retention_audit_days'],
    ];
    private const NUMBER_RANGES = [
        'low_stock_threshold' => [0, 10000], 'wallet_min_addition' => [1, 1000000], 'wallet_max_addition' => [1, 10000000],
        'otp_expiry_minutes' => [1, 30], 'otp_resend_cooldown_seconds' => [0, 3600], 'otp_max_per_phone_per_hour' => [1, 100],
        'otp_max_per_ip_per_hour' => [1, 1000], 'otp_max_verify_attempts' => [1, 10], 'smtp_port' => [1, 65535],
        'retention_otp_days' => [1, 3650], 'retention_token_days' => [1, 3650], 'retention_temp_upload_hours' => [1, 720],
        'retention_proof_days' => [30, 3650], 'retention_audit_days' => [365, 3650],
    ];

    /** @return array{0:array,1:array} redacted before/after */
    public static function update(string $group, array $input): array
    {
        if (!isset(self::GROUPS[$group])) {
            throw ApiException::validation([], 'Unknown settings group.');
        }
        $all = Settings::all();
        $errors = [];
        $new = [];
        foreach (self::GROUPS[$group] as $key) {
            if (!isset($all[$key])) {
                continue;
            }
            $type = $all[$key]['type'];
            $raw = $input[$key] ?? null;
            if ($type === 'boolean') {
                $new[$key] = !empty($raw) && $raw !== '0' ? '1' : '0';
                continue;
            }
            $val = is_string($raw) ? trim($raw) : '';
            if ($type === 'password') {
                if ($val === '') {
                    continue; // write-only: blank keeps the stored secret
                }
                $new[$key] = $val;
                continue;
            }
            if ($type === 'number') {
                [$min, $max] = self::NUMBER_RANGES[$key] ?? [0, PHP_INT_MAX];
                if (!preg_match('/^\d{1,10}$/', $val) || (int) $val < $min || (int) $val > $max) {
                    $errors[$key] = "Enter a whole number between $min and $max.";
                    continue;
                }
            }
            if (mb_strlen($val) > ($key === 'about_us_content' ? 100000 : 500)) {
                $errors[$key] = 'Too long.';
                continue;
            }
            $new[$key] = $key === 'about_us_content' ? HtmlSanitizer::clean($val) : $val;
        }
        $merged = array_merge(array_map(static fn ($r) => $r['value'], $all), $new);
        self::validateGroup($group, $merged, $errors);
        if ($errors !== []) {
            throw ApiException::validation($errors);
        }
        $before = [];
        $after = [];
        Database::transaction(static function () use ($new, $all, &$before, &$after): void {
            foreach ($new as $k => $v) {
                if (($all[$k]['value'] ?? null) === $v) {
                    continue;
                }
                $sensitive = Settings::isSensitive($k);
                $before[$k] = $sensitive ? '[REDACTED]' : ($all[$k]['value'] ?? null);
                $after[$k] = $sensitive ? '[CHANGED]' : $v;
                Database::exec('UPDATE settings SET setting_value = ? WHERE setting_key = ?', [$v, $k]);
            }
        });
        Settings::clearCache();
        return [$before, $after];
    }

    private static function validateGroup(string $group, array $s, array &$errors): void
    {
        if ($group === 'general') {
            if (trim((string) $s['site_name']) === '') {
                $errors['site_name'] = 'Store name is required.';
            }
            if ($s['site_email'] !== '' && filter_var($s['site_email'], FILTER_VALIDATE_EMAIL) === false) {
                $errors['site_email'] = 'Enter a valid email.';
            }
            if ($s['site_phone'] !== '' && Phone::normalize($s['site_phone']) === null) {
                $errors['site_phone'] = 'Enter a valid phone.';
            }
            if (!in_array($s['timezone'], \DateTimeZone::listIdentifiers(), true)) {
                $errors['timezone'] = 'Choose a valid IANA timezone.';
            }
            if (!in_array($s['seller_state'], GstCalculator::INDIAN_STATES, true)) {
                $errors['seller_state'] = 'Choose the seller state.';
            }
            if ($s['seller_gstin'] !== '' && !GstCalculator::isValidGstin(strtoupper($s['seller_gstin']))) {
                $errors['seller_gstin'] = 'GSTIN format is invalid.';
            }
        }
        if ($group === 'payment') {
            if ((int) $s['wallet_min_addition'] > (int) $s['wallet_max_addition']) {
                $errors['wallet_min_addition'] = 'Minimum cannot exceed maximum.';
            }
            if ($s['upi_enabled'] === '1' && !preg_match('/^[A-Za-z0-9._-]{2,256}@[A-Za-z]{2,64}$/', (string) $s['upi_id'])) {
                $errors['upi_id'] = 'A valid UPI ID is required to enable UPI.';
            }
            if ($s['bank_enabled'] === '1') {
                if (!preg_match('/^\d{9,18}$/', (string) $s['bank_account_number'])) {
                    $errors['bank_account_number'] = 'A valid account number is required to enable bank transfer.';
                }
                if (!preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/', strtoupper((string) $s['bank_ifsc']))) {
                    $errors['bank_ifsc'] = 'A valid IFSC is required.';
                }
                if (trim((string) $s['bank_name']) === '' || trim((string) $s['bank_account_name']) === '') {
                    $errors['bank_name'] = 'Bank name and account holder are required.';
                }
            }
            if ($s['cod_enabled'] === '1' && ShippingService::activeCodPincodeCount() === 0) {
                $errors['cod_enabled'] = 'Map at least one active pincode with COD allowed before enabling COD.';
            }
            if (!in_array('1', [$s['wallet_enabled'], $s['upi_enabled'], $s['bank_enabled'], $s['cod_enabled']], true)) {
                $errors['wallet_enabled'] = 'Keep at least one payment method enabled.';
            }
        }
        if ($group === 'otp') {
            if (!in_array($s['otp_mode'], OtpService::MODES, true)) {
                $errors['otp_mode'] = 'Choose an OTP mode.';
            } elseif ($s['otp_mode'] === 'dummy' && Config::isProduction()) {
                $errors['otp_mode'] = 'Dummy OTP is not allowed in production.';
            } elseif ($s['otp_mode'] === 'dummy' && !preg_match('/^\d{6}$/', (string) $s['dummy_otp'])) {
                $errors['dummy_otp'] = 'Set a 6-digit dummy OTP.';
            } elseif ($s['otp_mode'] === 'firebase' && !preg_match('/^[a-z0-9-]{4,40}$/', (string) $s['firebase_project_id'])) {
                $errors['firebase_project_id'] = 'Firebase project ID is required.';
            } elseif ($s['otp_mode'] === 'sms_webhook' && !preg_match('#^https://#', (string) $s['sms_webhook_url'])) {
                $errors['sms_webhook_url'] = 'An https:// webhook URL is required.';
            } elseif ($s['otp_mode'] === 'sms_webhook' && trim((string) $s['sms_webhook_token']) === '') {
                $errors['sms_webhook_token'] = 'The webhook token is required.';
            }
        }
        if ($group === 'smtp' && $s['smtp_from_email'] !== '' && filter_var($s['smtp_from_email'], FILTER_VALIDATE_EMAIL) === false) {
            $errors['smtp_from_email'] = 'Enter a valid email.';
        }
        if ($group === 'smtp' && !in_array($s['smtp_encryption'], ['tls', 'ssl', 'none'], true)) {
            $errors['smtp_encryption'] = 'Use tls, ssl or none.';
        }
    }
}
