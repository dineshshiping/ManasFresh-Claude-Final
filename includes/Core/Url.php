<?php

declare(strict_types=1);

namespace ManasFresh\Core;

/**
 * Builds every link, redirect, asset, API URL and form action from the configured BASE_URL.
 */
final class Url
{
    public static function to(string $path = '', array $query = []): string
    {
        $base = Config::baseUrl();
        $path = ltrim($path, '/');
        $url = $base . '/' . $path;
        if ($query !== []) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        return $url;
    }

    public static function api(string $path, array $query = []): string
    {
        return self::to('api/' . ltrim($path, '/'), $query);
    }

    public static function asset(string $path): string
    {
        $path = ltrim($path, '/');
        $file = MF_ROOT . '/assets/' . $path;
        $v = is_file($file) ? substr(md5((string) filemtime($file)), 0, 8) : MF_VERSION;
        return self::to('assets/' . $path, ['v' => $v]);
    }

    public static function upload(?string $relative): ?string
    {
        if ($relative === null || $relative === '') {
            return null;
        }
        if (!preg_match('#^[a-z]+/[a-f0-9]{32}\.(jpg|png|webp)$#', $relative)) {
            return null;
        }
        return self::to('uploads/images/' . $relative);
    }

    /**
     * Returns a safe same-origin redirect target. External or malformed targets fall back to $fallback.
     */
    public static function safeRedirect(?string $target, string $fallback = ''): string
    {
        $fallbackUrl = self::to($fallback);
        if ($target === null || $target === '') {
            return $fallbackUrl;
        }
        if (preg_match('/[\r\n\\\\]/', $target)) {
            return $fallbackUrl;
        }
        $base = Config::baseUrl();
        if (str_starts_with($target, $base . '/') || $target === $base) {
            return $target;
        }
        // Relative path within the app (no scheme, no protocol-relative //).
        if (preg_match('#^[A-Za-z0-9_\-./]+(\?[A-Za-z0-9_\-=&%.]*)?$#', $target) && !str_starts_with($target, '//') && !str_contains($target, '..')) {
            return self::to($target);
        }
        return $fallbackUrl;
    }

    public static function redirect(string $url, int $status = 303): never
    {
        header('Location: ' . self::safeRedirect($url), true, $status);
        exit;
    }

    /** The current request path relative to the base path (for redirect-after-login). */
    public static function currentRelative(): string
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $basePath = Config::basePath();
        if (str_starts_with($uri, $basePath)) {
            $uri = substr($uri, strlen($basePath));
        }
        return ltrim($uri, '/');
    }
}
