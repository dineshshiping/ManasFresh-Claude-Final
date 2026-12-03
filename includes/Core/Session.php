<?php

declare(strict_types=1);

namespace ManasFresh\Core;

/**
 * Separate customer, admin and installer sessions with base-path-aware cookies.
 */
final class Session
{
    public const CUSTOMER = 'MFSESS';
    public const ADMIN = 'MFADMIN';
    public const INSTALLER = 'MFINSTALL';

    private static ?string $started = null;

    public static function start(string $name, ?string $pathSuffix = null): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            if (self::$started === $name) {
                return;
            }
            session_write_close();
        }
        if (PHP_SAPI === 'cli' && !defined('MF_TESTING_SESSIONS')) {
            $_SESSION = $_SESSION ?? [];
            self::$started = $name;
            return;
        }
        $path = Config::baseUrl() !== '' ? Config::basePath() : '/';
        if ($name === self::INSTALLER) {
            // The installer may run before BASE_URL exists: scope its cookie to the installer directory itself.
            $path = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/install/index.php'))), '/') . '/';
        } elseif ($pathSuffix !== null) {
            $path = rtrim($path, '/') . '/' . trim($pathSuffix, '/') . '/';
        }
        $secure = Config::isHttps() || Request::isSecure();
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        ini_set('session.cookie_httponly', '1');
        ini_set('session.sid_length', '48');
        ini_set('session.sid_bits_per_character', '6');
        ini_set('session.gc_maxlifetime', $name === self::ADMIN ? '7200' : '2592000');
        session_name($name);
        session_set_cookie_params([
            'lifetime' => $name === self::CUSTOMER ? 2592000 : 0,
            'path' => $path,
            'secure' => $secure,
            'httponly' => true,
            'samesite' => $name === self::CUSTOMER ? 'Lax' : 'Strict',
        ]);
        session_start();
        self::$started = $name;
        // Idle timeout for admin sessions.
        if ($name === self::ADMIN) {
            $last = (int) ($_SESSION['_last_seen'] ?? 0);
            if ($last > 0 && time() - $last > 3600) {
                $_SESSION = [];
                session_regenerate_id(true);
            }
            $_SESSION['_last_seen'] = time();
        }
    }

    /** Prevents session fixation: call after login and any privilege change. */
    public static function regenerate(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        unset($_SESSION['_csrf']);
    }

    public static function destroy(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $params['path'],
                'secure' => $params['secure'],
                'httponly' => true,
                'samesite' => $params['samesite'] ?: 'Lax',
            ]);
            session_destroy();
        }
        self::$started = null;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        return $_SESSION[$key] ?? $default;
    }

    public static function set(string $key, mixed $value): void
    {
        $_SESSION[$key] = $value;
    }

    public static function forget(string $key): void
    {
        unset($_SESSION[$key]);
    }

    public static function flash(string $type, string $message): void
    {
        $_SESSION['_flash'][] = ['type' => $type, 'message' => $message];
    }

    public static function takeFlash(): array
    {
        $f = $_SESSION['_flash'] ?? [];
        unset($_SESSION['_flash']);
        return $f;
    }

    /** True when the browser sent a cookie for the given session name. */
    public static function cookiePresent(string $name): bool
    {
        return isset($_COOKIE[$name]) && $_COOKIE[$name] !== '';
    }
}
