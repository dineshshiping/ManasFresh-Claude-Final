<?php

declare(strict_types=1);

namespace ManasFresh\Core;

/**
 * Settings repository with a per-request cache and an explicit public allowlist.
 */
final class Settings
{
    private static ?array $cache = null;

    /**
     * The ONLY settings exposed by /api/init/settings.php. Never add password-type settings,
     * app secrets, OTP/SMTP credentials or private payment data here.
     * Bank and UPI details are shown to customers only after they place an order (order detail endpoint).
     */
    public const PUBLIC_ALLOWLIST = [
        'site_name', 'site_tagline', 'site_email', 'site_phone', 'site_address',
        'currency', 'currency_symbol', 'customer_panel_enabled', 'maintenance_mode',
        'wallet_enabled', 'bank_enabled', 'upi_enabled', 'cod_enabled', 'gst_enabled',
        'wallet_min_addition', 'wallet_max_addition', 'otp_mode', 'otp_expiry_minutes',
        'otp_resend_cooldown_seconds', 'low_stock_threshold', 'timezone',
        // Firebase *web client* identifiers are public by design (they ship inside every web/mobile client).
        // The server-side firebase_api_key (password type) is never exposed.
        'firebase_web_api_key', 'firebase_auth_domain', 'firebase_project_id', 'firebase_app_id',
    ];

    /** Keys whose values are masked in the admin UI and never logged. */
    public const SENSITIVE_KEYS = [
        'app_secret_key', 'dummy_otp', 'firebase_api_key', 'smtp_password', 'smtp_username',
        'sms_webhook_token', 'bank_account_number',
    ];

    public static function all(): array
    {
        if (self::$cache === null) {
            self::$cache = [];
            foreach (Database::all('SELECT setting_key, setting_value, setting_type FROM settings') as $row) {
                self::$cache[$row['setting_key']] = ['value' => $row['setting_value'], 'type' => $row['setting_type']];
            }
        }
        return self::$cache;
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        try {
            $all = self::all();
        } catch (\Throwable) {
            return $default;
        }
        return array_key_exists($key, $all) ? ($all[$key]['value'] ?? $default) : $default;
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $v = self::get($key);
        return $v === null ? $default : in_array($v, ['1', 'true', 'yes', 'on'], true);
    }

    public static function int(string $key, int $default = 0): int
    {
        $v = self::get($key);
        return ($v === null || !is_numeric($v)) ? $default : (int) $v;
    }

    public static function type(string $key): ?string
    {
        return self::all()[$key]['type'] ?? null;
    }

    public static function set(string $key, ?string $value): void
    {
        $exists = Database::value('SELECT id FROM settings WHERE setting_key = ?', [$key]);
        if ($exists === null) {
            throw new \InvalidArgumentException('Unknown setting: ' . $key);
        }
        Database::exec('UPDATE settings SET setting_value = ? WHERE setting_key = ?', [$value, $key]);
        self::$cache = null;
    }

    public static function clearCache(): void
    {
        self::$cache = null;
    }

    /** Public allowlisted settings with typed values. */
    public static function publicSettings(): array
    {
        $all = self::all();
        $out = [];
        foreach (self::PUBLIC_ALLOWLIST as $key) {
            if (!isset($all[$key]) || $all[$key]['type'] === 'password') {
                continue;
            }
            $out[$key] = self::typed($all[$key]['value'], $all[$key]['type']);
        }
        return $out;
    }

    public static function typed(?string $value, string $type): mixed
    {
        return match ($type) {
            'boolean' => in_array($value, ['1', 'true'], true),
            'number' => $value === null || $value === '' ? null : (str_contains($value, '.') ? $value : (int) $value),
            'json' => $value === null ? null : json_decode($value, true),
            default => $value,
        };
    }

    public static function isSensitive(string $key): bool
    {
        return in_array($key, self::SENSITIVE_KEYS, true) || self::type($key) === 'password';
    }

    /** Payment methods currently enabled and fully configured. */
    public static function enabledPaymentMethods(): array
    {
        $methods = [];
        if (self::bool('wallet_enabled')) {
            $methods[] = 'wallet';
        }
        if (self::bool('upi_enabled') && trim((string) self::get('upi_id')) !== '') {
            $methods[] = 'upi';
        }
        if (self::bool('bank_enabled') && trim((string) self::get('bank_account_number')) !== '' && trim((string) self::get('bank_ifsc')) !== '') {
            $methods[] = 'bank_transfer';
        }
        if (self::bool('cod_enabled')) {
            $methods[] = 'cod';
        }
        return $methods;
    }
}
