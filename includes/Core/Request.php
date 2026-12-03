<?php

declare(strict_types=1);

namespace ManasFresh\Core;

/**
 * Request helpers: request ID, trusted client IP, headers and JSON body parsing.
 */
final class Request
{
    private static ?string $id = null;
    private static ?array $json = null;
    private static bool $jsonParsed = false;

    public static function id(): string
    {
        if (self::$id === null) {
            $b = random_bytes(16);
            $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
            $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
            $h = bin2hex($b);
            self::$id = sprintf('%s-%s-%s-%s-%s', substr($h, 0, 8), substr($h, 8, 4), substr($h, 12, 4), substr($h, 16, 4), substr($h, 20, 12));
        }
        return self::$id;
    }

    public static function method(): string
    {
        return strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    }

    public static function header(string $name): ?string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        if (isset($_SERVER[$key])) {
            return (string) $_SERVER[$key];
        }
        if ($name === 'Content-Type' && isset($_SERVER['CONTENT_TYPE'])) {
            return (string) $_SERVER['CONTENT_TYPE'];
        }
        return null;
    }

    /** Authorization header, including the forms Apache/CGI pass via rewrite environment. */
    public static function authorization(): ?string
    {
        foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION', 'REDIRECT_REDIRECT_HTTP_AUTHORIZATION'] as $k) {
            if (!empty($_SERVER[$k])) {
                return (string) $_SERVER[$k];
            }
        }
        if (function_exists('apache_request_headers')) {
            foreach (apache_request_headers() as $k => $v) {
                if (strcasecmp((string) $k, 'Authorization') === 0 && $v !== '') {
                    return (string) $v;
                }
            }
        }
        return null;
    }

    public static function bearerToken(): ?string
    {
        $auth = self::authorization();
        if ($auth === null) {
            return null;
        }
        if (preg_match('/^Bearer\s+([A-Za-z0-9_-]{20,200})$/', trim($auth), $m)) {
            return $m[1];
        }
        return '';
    }

    public static function contentType(): string
    {
        $ct = strtolower((string) (self::header('Content-Type') ?? ''));
        return trim(explode(';', $ct)[0]);
    }

    /**
     * Decoded JSON object body. Returns [] for an empty body and null when the body is not valid JSON.
     */
    public static function json(): ?array
    {
        if (self::$jsonParsed) {
            return self::$json;
        }
        self::$jsonParsed = true;
        $raw = file_get_contents('php://input', false, null, 0, 1048577);
        if ($raw === false || trim($raw) === '') {
            return self::$json = [];
        }
        if (strlen($raw) > 1048576) {
            return self::$json = null;
        }
        try {
            $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException) {
            return self::$json = null;
        }
        return self::$json = is_array($data) && !array_is_list($data) ? $data : ($data === [] ? [] : null);
    }

    /** Test hook. */
    public static function resetForTests(): void
    {
        self::$id = null;
        self::$json = null;
        self::$jsonParsed = false;
    }

    /**
     * Client IP. X-Forwarded-For is honoured only when REMOTE_ADDR is a configured trusted proxy;
     * we walk from the right and return the first untrusted address.
     */
    public static function clientIp(): string
    {
        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
        $trusted = Config::trustedProxies();
        if ($trusted === [] || !self::ipInList($remote, $trusted)) {
            return $remote;
        }
        $xff = (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
        if ($xff === '') {
            return $remote;
        }
        $chain = array_reverse(array_map('trim', explode(',', $xff)));
        foreach ($chain as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
                return $remote;
            }
            if (!self::ipInList($ip, $trusted)) {
                return $ip;
            }
        }
        return $remote;
    }

    /** True when the request reached us over HTTPS (directly or via a trusted proxy). */
    public static function isSecure(): bool
    {
        if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
            return true;
        }
        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if (self::ipInList($remote, Config::trustedProxies())) {
            return strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
        }
        return false;
    }

    /** @param string[] $list IPs or CIDR ranges */
    public static function ipInList(string $ip, array $list): bool
    {
        foreach ($list as $entry) {
            if (self::ipMatches($ip, $entry)) {
                return true;
            }
        }
        return false;
    }

    public static function ipMatches(string $ip, string $cidr): bool
    {
        if (!str_contains($cidr, '/')) {
            return $ip === $cidr;
        }
        [$subnet, $bits] = explode('/', $cidr, 2);
        $ipBin = @inet_pton($ip);
        $subBin = @inet_pton($subnet);
        if ($ipBin === false || $subBin === false || strlen($ipBin) !== strlen($subBin)) {
            return false;
        }
        $bits = (int) $bits;
        $bytes = intdiv($bits, 8);
        $rem = $bits % 8;
        if (strncmp($ipBin, $subBin, $bytes) !== 0) {
            return false;
        }
        if ($rem === 0) {
            return true;
        }
        $mask = chr((0xff << (8 - $rem)) & 0xff);
        return (($ipBin[$bytes] & $mask) === ($subBin[$bytes] & $mask));
    }
}
