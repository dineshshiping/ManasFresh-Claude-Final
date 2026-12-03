<?php

declare(strict_types=1);

namespace ManasFresh\Core;

/**
 * Runtime configuration.
 *
 * Source of truth, in order of precedence:
 *   1. Environment variables (MF_DB_HOST, MF_DB_PORT, MF_DB_NAME, MF_DB_USER, MF_DB_PASS,
 *      MF_BASE_URL, MF_APP_ENV, MF_TRUSTED_PROXIES)
 *   2. The private PHP config file written by the installer (outside the document root when possible)
 */
final class Config
{
    private static ?array $data = null;

    public const ENVIRONMENTS = ['production', 'staging', 'development'];

    /** First line of installer-written config files; everything after it is JSON. */
    public const CONFIG_HEADER = "<?php /* ManasFresh private configuration (generated). Do not publish. */ exit; ?>";

    public static function appRoot(): string
    {
        return MF_ROOT;
    }

    /**
     * Directory for private files (config, install lock, setup token, payment proofs).
     * Preference: MANASFRESH_PRIVATE_DIR env > sibling "manasfresh-private" directory > storage/private.
     */
    public static function privateDir(): string
    {
        $env = self::envValue('MANASFRESH_PRIVATE_DIR');
        if ($env !== null && $env !== '') {
            return rtrim($env, '/');
        }
        $outside = dirname(MF_ROOT) . '/manasfresh-private';
        if (is_dir($outside)) {
            return $outside;
        }
        return MF_ROOT . '/storage/private';
    }

    /** True when private files live inside the web-served project tree. */
    public static function privateDirInsideDocroot(): bool
    {
        $priv = realpath(self::privateDir()) ?: self::privateDir();
        $root = realpath(MF_ROOT) ?: MF_ROOT;
        return str_starts_with($priv . '/', rtrim($root, '/') . '/');
    }

    public static function configFile(): string
    {
        $env = self::envValue('MANASFRESH_CONFIG_FILE');
        return ($env !== null && $env !== '') ? $env : self::privateDir() . '/config.php';
    }

    public static function installLockFile(): string
    {
        return self::privateDir() . '/install.lock';
    }

    public static function installerEnableFile(): string
    {
        return self::privateDir() . '/installer-enabled.json';
    }

    public static function setupTokenFile(): string
    {
        return self::privateDir() . '/setup-token.txt';
    }

    public static function paymentProofDir(): string
    {
        return self::privateDir() . '/payment-proofs';
    }

    public static function logDir(): string
    {
        $env = self::envValue('MANASFRESH_LOG_DIR');
        return ($env !== null && $env !== '') ? rtrim($env, '/') : MF_ROOT . '/storage/logs';
    }

    public static function cacheDir(): string
    {
        return MF_ROOT . '/storage/cache';
    }

    public static function uploadDir(): string
    {
        return MF_ROOT . '/uploads/images';
    }

    public static function load(): array
    {
        if (self::$data !== null) {
            return self::$data;
        }
        $data = [];
        $file = self::configFile();
        if (is_file($file) && is_readable($file)) {
            $raw = (string) file_get_contents($file);
            if (str_starts_with($raw, self::CONFIG_HEADER)) {
                // Installer format: JSON after a PHP exit guard (read as data, bypassing OPcache).
                $decoded = json_decode(substr($raw, strlen(self::CONFIG_HEADER)), true);
                if (is_array($decoded)) {
                    $data = $decoded;
                }
            } else {
                // Hand-written PHP array format (see config/config.example.php).
                $loaded = (static fn (string $f) => require $f)($file);
                if (is_array($loaded)) {
                    $data = $loaded;
                }
            }
        }
        $data['db'] = $data['db'] ?? [];
        $map = [
            'MF_DB_HOST' => ['db', 'host'],
            'MF_DB_PORT' => ['db', 'port'],
            'MF_DB_NAME' => ['db', 'name'],
            'MF_DB_USER' => ['db', 'user'],
            'MF_DB_PASS' => ['db', 'pass'],
        ];
        foreach ($map as $env => [$section, $key]) {
            $v = self::envValue($env);
            if ($v !== null) {
                $data[$section][$key] = $v;
            }
        }
        foreach (['MF_BASE_URL' => 'base_url', 'MF_APP_ENV' => 'app_env'] as $env => $key) {
            $v = self::envValue($env);
            if ($v !== null && $v !== '') {
                $data[$key] = $v;
            }
        }
        $proxies = self::envValue('MF_TRUSTED_PROXIES');
        if ($proxies !== null) {
            $data['trusted_proxies'] = array_values(array_filter(array_map('trim', explode(',', $proxies))));
        }
        self::$data = $data;
        return $data;
    }

    /** Clears cached configuration (used by the installer and tests). */
    public static function reset(?array $override = null): void
    {
        self::$data = $override;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $data = self::load();
        foreach (explode('.', $key) as $part) {
            if (!is_array($data) || !array_key_exists($part, $data)) {
                return $default;
            }
            $data = $data[$part];
        }
        return $data;
    }

    public static function hasDatabase(): bool
    {
        $db = self::get('db', []);
        return is_array($db) && !empty($db['host']) && !empty($db['name']) && isset($db['user']);
    }

    public static function env(): string
    {
        $env = (string) self::get('app_env', 'production');
        return in_array($env, self::ENVIRONMENTS, true) ? $env : 'production';
    }

    public static function isProduction(): bool
    {
        return self::env() === 'production';
    }

    public static function isDevelopment(): bool
    {
        return self::env() === 'development';
    }

    /** Canonical base URL without trailing slash, e.g. https://example.com/shop */
    public static function baseUrl(): string
    {
        return rtrim((string) self::get('base_url', ''), '/');
    }

    /** Path portion of the base URL with leading and trailing slash, e.g. /shop/ */
    public static function basePath(): string
    {
        $path = parse_url(self::baseUrl(), PHP_URL_PATH) ?: '';
        $path = '/' . trim($path, '/');
        return $path === '/' ? '/' : $path . '/';
    }

    public static function isHttps(): bool
    {
        return str_starts_with(self::baseUrl(), 'https://');
    }

    /** @return string[] */
    public static function trustedProxies(): array
    {
        $p = self::get('trusted_proxies', []);
        return is_array($p) ? array_values(array_filter($p, 'is_string')) : [];
    }

    public static function isInstalled(): bool
    {
        return is_file(self::installLockFile()) && self::hasDatabase();
    }

    public static function setupToken(): ?string
    {
        $env = self::envValue('MANASFRESH_SETUP_TOKEN');
        if ($env !== null && trim($env) !== '') {
            return trim($env);
        }
        // File-based tokens are accepted only from a private directory outside the document root.
        $file = self::setupTokenFile();
        if (!self::privateDirInsideDocroot() && is_file($file) && is_readable($file)) {
            $t = trim((string) file_get_contents($file));
            return $t !== '' ? $t : null;
        }
        return null;
    }

    private static function envValue(string $name): ?string
    {
        $v = getenv($name);
        if ($v === false) {
            $v = $_SERVER[$name] ?? $_ENV[$name] ?? null;
            if ($v === null && isset($_SERVER['REDIRECT_' . $name])) {
                $v = $_SERVER['REDIRECT_' . $name];
            }
        }
        return $v === null ? null : (string) $v;
    }

    /**
     * Validates a canonical base URL. Returns the normalized URL or throws.
     */
    public static function validateBaseUrl(string $url, bool $requireHttps): string
    {
        $url = trim($url);
        $parts = parse_url($url);
        if ($parts === false || empty($parts['scheme']) || empty($parts['host'])) {
            throw new \InvalidArgumentException('Base URL must include scheme and host, e.g. https://example.com/shop');
        }
        $scheme = strtolower($parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new \InvalidArgumentException('Base URL scheme must be http or https.');
        }
        if ($requireHttps && $scheme !== 'https') {
            throw new \InvalidArgumentException('Production and staging base URLs must use https.');
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new \InvalidArgumentException('Base URL must not contain credentials, query string or fragment.');
        }
        $host = strtolower($parts['host']);
        if (!preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $host)
            && filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) === false) {
            throw new \InvalidArgumentException('Base URL host is not valid.');
        }
        $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
        $path = $parts['path'] ?? '';
        if ($path !== '' && !preg_match('#^(/[A-Za-z0-9._~-]+)*/?$#', $path)) {
            throw new \InvalidArgumentException('Base URL path may only contain letters, digits, ".", "_", "~" and "-".');
        }
        $path = rtrim($path, '/');
        return $scheme . '://' . $host . $port . $path;
    }
}
