<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Config;
use ManasFresh\Core\Database;
use ManasFresh\Core\Logger;
use ManasFresh\Core\Phone;
use ManasFresh\Core\Settings;
use ManasFresh\Core\Time;

/**
 * Server-side OTP challenges (dummy mode for development, or an SMS webhook provider in production).
 * Firebase phone auth is handled client-side and exchanged via FirebaseVerifier.
 */
final class OtpService
{
    public const PURPOSES = ['login', 'register', 'change_phone'];
    public const MODES = ['disabled', 'dummy', 'firebase', 'sms_webhook'];

    /** @var callable|null test hook: fn(string $phone, string $otp): bool */
    public static $senderOverride = null;

    public static function mode(): string
    {
        $m = (string) Settings::get('otp_mode', 'disabled');
        return in_array($m, self::MODES, true) ? $m : 'disabled';
    }

    /** Returns a human readable problem when the OTP configuration is unsafe/invalid, else null. */
    public static function configurationProblem(?string $mode = null, ?string $env = null): ?string
    {
        $mode ??= self::mode();
        $env ??= Config::env();
        if ($mode === 'disabled') {
            return 'OTP login is disabled. Choose Firebase, SMS webhook, or (development only) dummy mode.';
        }
        if ($mode === 'dummy') {
            if ($env === 'production') {
                return 'Dummy OTP mode is not allowed in production.';
            }
            if (!preg_match('/^\d{6}$/', (string) Settings::get('dummy_otp', ''))) {
                return 'Dummy OTP must be exactly 6 digits.';
            }
        }
        if ($mode === 'firebase') {
            if (trim((string) Settings::get('firebase_project_id', '')) === '') {
                return 'Firebase project ID is required.';
            }
            if (!class_exists(\Firebase\JWT\JWT::class)) {
                return 'Composer dependency firebase/php-jwt is missing. Run "composer install --no-dev" and upload vendor/.';
            }
        }
        if ($mode === 'sms_webhook') {
            $url = (string) Settings::get('sms_webhook_url', '');
            if (!preg_match('#^https://#', $url) && !($env !== 'production' && preg_match('#^http://#', $url))) {
                return 'SMS webhook URL must use https.';
            }
            if (trim((string) Settings::get('sms_webhook_token', '')) === '') {
                return 'SMS webhook token is required.';
            }
        }
        return null;
    }

    /**
     * Issues a challenge. Responses are identical whether or not the phone belongs to an account.
     * @return array{challenge_id:string,expires_at:string,resend_after_seconds:int}
     */
    public static function request(string $phoneInput, string $purpose, ?int $userId, string $ip): array
    {
        $mode = self::mode();
        if ($mode === 'firebase') {
            throw new ApiException(422, 'OTP_USE_FIREBASE', 'This store verifies phone numbers with Firebase. Use the Firebase sign-in flow.');
        }
        $problem = self::configurationProblem($mode);
        if ($problem !== null) {
            Logger::critical('otp_misconfigured', ['mode' => $mode, 'problem' => $problem]);
            throw new ApiException(503, 'OTP_UNAVAILABLE', 'OTP login is temporarily unavailable.');
        }
        if (!in_array($purpose, self::PURPOSES, true)) {
            throw ApiException::validation(['purpose' => 'Purpose must be login, register or change_phone.']);
        }
        $phone = Phone::normalize($phoneInput);
        if ($phone === null) {
            throw ApiException::validation(['phone' => 'Enter a valid mobile number.']);
        }
        if ($purpose === 'change_phone') {
            if ($userId === null) {
                throw ApiException::unauthorized('Sign in to change your phone number.');
            }
            $current = Database::value('SELECT phone FROM users WHERE id = ?', [$userId]);
            if ($current === $phone) {
                throw ApiException::validation(['phone' => 'This is already your phone number.']);
            }
        } else {
            $userId = null;
        }

        $perPhone = max(1, Settings::int('otp_max_per_phone_per_hour', 5));
        $perIp = max(1, Settings::int('otp_max_per_ip_per_hour', 20));
        $cooldown = max(0, Settings::int('otp_resend_cooldown_seconds', 60));
        $expiryMinutes = min(30, max(1, Settings::int('otp_expiry_minutes', 5)));

        $phoneCount = (int) Database::value('SELECT COUNT(*) FROM otp_attempts WHERE phone = ? AND created_at > UTC_TIMESTAMP() - INTERVAL 1 HOUR', [$phone]);
        $ipCount = (int) Database::value('SELECT COUNT(*) FROM otp_attempts WHERE ip_address = ? AND created_at > UTC_TIMESTAMP() - INTERVAL 1 HOUR', [$ip]);
        if ($phoneCount >= $perPhone || $ipCount >= $perIp) {
            throw new ApiException(429, 'RATE_LIMITED', 'Too many OTP requests. Please try again later.');
        }
        $last = Database::value('SELECT TIMESTAMPDIFF(SECOND, MAX(created_at), UTC_TIMESTAMP()) FROM otp_attempts WHERE phone = ?', [$phone]);
        if ($last !== null && (int) $last < $cooldown) {
            throw new ApiException(429, 'OTP_COOLDOWN', 'Please wait before requesting another OTP.');
        }

        $otp = $mode === 'dummy' ? (string) Settings::get('dummy_otp') : str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $challengeId = bin2hex(random_bytes(32));
        $expiresAt = Time::utcPlusSeconds($expiryMinutes * 60);

        Database::transaction(static function () use ($phone, $purpose, $userId, $ip, $challengeId, $otp, $expiresAt): void {
            Database::exec(
                'UPDATE otp_attempts SET expires_at = UTC_TIMESTAMP() WHERE phone = ? AND purpose = ? AND is_verified = 0 AND expires_at > UTC_TIMESTAMP()',
                [$phone, $purpose]
            );
            Database::insert(
                'INSERT INTO otp_attempts (user_id, challenge_id, phone, ip_address, otp_hash, purpose, send_status, expires_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [$userId, $challengeId, $phone, $ip, self::hashOtp($challengeId, $otp), $purpose, 'pending', $expiresAt]
            );
        });

        $sent = $mode === 'dummy' ? true : self::deliver($phone, $otp);
        Database::exec('UPDATE otp_attempts SET send_status = ? WHERE challenge_id = ?', [$sent ? 'sent' : 'failed', $challengeId]);
        if (!$sent) {
            throw new ApiException(503, 'OTP_SEND_FAILED', 'We could not send the OTP right now. Please try again shortly.');
        }
        return ['challenge_id' => $challengeId, 'expires_at' => $expiresAt, 'resend_after_seconds' => $cooldown];
    }

    /**
     * Verifies and consumes a challenge exactly once. Attempts are incremented atomically under a row lock
     * and persisted even when the OTP is wrong.
     * @param string[] $allowedPurposes
     * @return array the consumed otp_attempts row
     */
    public static function verify(string $challengeId, string $phoneInput, string $otp, array $allowedPurposes, ?int $userId = null): array
    {
        $phone = Phone::normalize($phoneInput);
        if ($phone === null || !preg_match('/^[a-f0-9]{64}$/', $challengeId) || !preg_match('/^\d{6}$/', $otp)) {
            throw ApiException::unprocessable('OTP_INVALID', 'The OTP is invalid or has expired.');
        }
        $maxAttempts = max(1, Settings::int('otp_max_verify_attempts', 5));
        $outcome = Database::transaction(static function () use ($challengeId, $phone, $otp, $allowedPurposes, $userId, $maxAttempts): array {
            $row = Database::one('SELECT * FROM otp_attempts WHERE challenge_id = ? FOR UPDATE', [$challengeId]);
            if ($row === null || !hash_equals($row['phone'], $phone) || !in_array($row['purpose'], $allowedPurposes, true)) {
                return ['error' => 'invalid'];
            }
            if ($row['user_id'] !== null && (int) $row['user_id'] !== $userId) {
                return ['error' => 'invalid'];
            }
            if ($row['purpose'] === 'change_phone' && $row['user_id'] === null) {
                return ['error' => 'invalid'];
            }
            if ((int) $row['is_verified'] === 1) {
                return ['error' => 'used'];
            }
            if ($row['send_status'] !== 'sent' || strtotime($row['expires_at'] . ' UTC') <= time()) {
                return ['error' => 'expired'];
            }
            if ((int) $row['verify_attempts'] >= $maxAttempts) {
                return ['error' => 'attempts'];
            }
            Database::exec('UPDATE otp_attempts SET verify_attempts = verify_attempts + 1 WHERE id = ?', [(int) $row['id']]);
            if (!password_verify(self::pepper($challengeId, $otp), $row['otp_hash'])) {
                return ['error' => ((int) $row['verify_attempts'] + 1 >= $maxAttempts) ? 'attempts' : 'invalid'];
            }
            Database::exec('UPDATE otp_attempts SET is_verified = 1, verified_at = UTC_TIMESTAMP() WHERE id = ? AND is_verified = 0', [(int) $row['id']]);
            return ['row' => $row];
        });
        return match ($outcome['error'] ?? null) {
            null => $outcome['row'],
            'used' => throw ApiException::conflict('OTP_ALREADY_USED', 'This OTP has already been used. Request a new one.'),
            'expired' => throw ApiException::unprocessable('OTP_EXPIRED', 'The OTP has expired. Request a new one.'),
            'attempts' => throw new ApiException(429, 'OTP_TOO_MANY_ATTEMPTS', 'Too many incorrect attempts. Request a new OTP.'),
            default => throw ApiException::unprocessable('OTP_INVALID', 'The OTP is invalid or has expired.'),
        };
    }

    /** Slow hash of an HMAC-peppered OTP so a database leak alone cannot brute-force challenges. */
    private static function hashOtp(string $challengeId, string $otp): string
    {
        return password_hash(self::pepper($challengeId, $otp), PASSWORD_DEFAULT);
    }

    private static function pepper(string $challengeId, string $otp): string
    {
        $secret = (string) Settings::get('app_secret_key', '');
        return base64_encode(hash_hmac('sha256', $challengeId . '|' . $otp, $secret, true));
    }

    private static function deliver(string $phone, string $otp): bool
    {
        if (self::$senderOverride !== null) {
            return (bool) (self::$senderOverride)($phone, $otp);
        }
        $url = (string) Settings::get('sms_webhook_url', '');
        $token = (string) Settings::get('sms_webhook_token', '');
        $site = (string) Settings::get('site_name', 'ManasFresh');
        $message = sprintf('%s is your %s verification code. It expires in %d minutes. Do not share it.', $otp, $site, Settings::int('otp_expiry_minutes', 5));
        if (!function_exists('curl_init')) {
            Logger::error('otp_delivery_failed', ['reason' => 'curl_missing']);
            return false;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(['to' => $phone, 'message' => $message, 'sender_id' => (string) Settings::get('sms_sender_id', '')]),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $token],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | (Config::isProduction() ? 0 : CURLPROTO_HTTP),
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        $ok = $body !== false && $status >= 200 && $status < 300;
        if (!$ok) {
            Logger::error('otp_delivery_failed', ['status' => $status, 'curl_error' => $err, 'phone' => Phone::mask($phone)]);
        }
        return $ok;
    }
}
