<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Csrf;
use ManasFresh\Core\Database;
use ManasFresh\Core\Request;
use ManasFresh\Core\Session;
use ManasFresh\Core\Settings;
use ManasFresh\Core\Url;

/**
 * Admin password login with throttling (per email and per IP), session-fixation protection
 * and re-authentication for dangerous operations.
 */
final class AdminAuth
{
    public const MAX_FAILURES_PER_ACCOUNT = 5;
    public const MAX_FAILURES_PER_IP = 20;
    public const WINDOW_MINUTES = 15;

    public static function emailFingerprint(string $email): string
    {
        $secret = (string) Settings::get('app_secret_key', '');
        return substr(hash_hmac('sha256', strtolower(trim($email)), $secret), 0, 40);
    }

    public static function isThrottled(string $email, string $ip): bool
    {
        $fp = self::emailFingerprint($email);
        $byAccount = (int) Database::value(
            "SELECT COUNT(*) FROM admin_audit_logs WHERE action = 'admin.login_failed' AND resource_type = 'admin_login' AND resource_id = ? AND created_at > UTC_TIMESTAMP() - INTERVAL " . self::WINDOW_MINUTES . ' MINUTE',
            [$fp]
        );
        $byIp = (int) Database::value(
            "SELECT COUNT(*) FROM admin_audit_logs WHERE action = 'admin.login_failed' AND ip_address = ? AND created_at > UTC_TIMESTAMP() - INTERVAL " . self::WINDOW_MINUTES . ' MINUTE',
            [$ip]
        );
        return $byAccount >= self::MAX_FAILURES_PER_ACCOUNT || $byIp >= self::MAX_FAILURES_PER_IP;
    }

    /** Verifies credentials; returns the admin row or throws. Always performs a password hash check. */
    public static function attempt(string $email, string $password): array
    {
        $ip = Request::clientIp();
        $email = strtolower(trim($email));
        if (self::isThrottled($email, $ip)) {
            AuditLogger::log(null, 'admin.login_throttled', 'admin_login', self::emailFingerprint($email));
            throw new ApiException(429, 'RATE_LIMITED', 'Too many failed sign-in attempts. Try again in ' . self::WINDOW_MINUTES . ' minutes.');
        }
        $user = Database::one('SELECT * FROM users WHERE email = ? AND is_admin = 1', [$email]);
        // Constant-ish time: verify against a dummy hash when the account does not exist.
        $hash = $user['password'] ?? password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT);
        $ok = password_verify($password, (string) $hash);
        if (!$ok || $user === null || $user['status'] !== 'active') {
            AuditLogger::log(null, 'admin.login_failed', 'admin_login', self::emailFingerprint($email));
            throw ApiException::unauthorized('Invalid email or password.', 'INVALID_CREDENTIALS');
        }
        if (password_needs_rehash((string) $user['password'], PASSWORD_DEFAULT)) {
            Database::exec('UPDATE users SET password = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), (int) $user['id']]);
        }
        return $user;
    }

    public static function login(array $admin): void
    {
        Session::start(Session::ADMIN);
        Session::regenerate();
        $_SESSION['admin_id'] = (int) $admin['id'];
        $_SESSION['admin_login_at'] = time();
        UserService::recordLogin((int) $admin['id'], Request::clientIp());
        AuditLogger::log($admin, 'admin.login', 'user', (int) $admin['id']);
    }

    public static function logout(): void
    {
        Session::start(Session::ADMIN);
        $admin = self::current();
        if ($admin !== null) {
            AuditLogger::log($admin, 'admin.logout', 'user', (int) $admin['id']);
        }
        Session::destroy();
    }

    public static function current(): ?array
    {
        Session::start(Session::ADMIN);
        $id = $_SESSION['admin_id'] ?? null;
        if ($id === null) {
            return null;
        }
        $user = Database::one('SELECT * FROM users WHERE id = ?', [(int) $id]);
        if ($user === null || (int) $user['is_admin'] !== 1 || $user['status'] !== 'active') {
            Session::destroy();
            return null;
        }
        return $user;
    }

    /** Guards admin pages: redirects to login, verifies CSRF on POST. */
    public static function require(): array
    {
        $admin = self::current();
        if ($admin === null) {
            Url::redirect('admin/login.php?next=' . rawurlencode(Url::currentRelative()));
        }
        if (Request::method() === 'POST') {
            Csrf::require();
        }
        return $admin;
    }

    /** Re-authentication for destructive actions (reset, installer enable, password change). */
    public static function reauthenticate(array $admin, string $password): void
    {
        if (!password_verify($password, (string) ($admin['password'] ?? ''))) {
            AuditLogger::log($admin, 'admin.reauth_failed', 'user', (int) $admin['id']);
            throw ApiException::unauthorized('Password confirmation failed.', 'REAUTH_FAILED');
        }
    }
}
