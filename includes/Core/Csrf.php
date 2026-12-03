<?php

declare(strict_types=1);

namespace ManasFresh\Core;

/**
 * Per-session synchronizer CSRF token, used for every cookie-session mutation.
 */
final class Csrf
{
    public static function token(): string
    {
        if (!isset($_SESSION)) {
            $_SESSION = [];
        }
        if (empty($_SESSION['_csrf']) || !is_string($_SESSION['_csrf'])) {
            $_SESSION['_csrf'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['_csrf'];
    }

    public static function validate(?string $token): bool
    {
        $expected = $_SESSION['_csrf'] ?? null;
        return is_string($expected) && is_string($token) && $token !== '' && hash_equals($expected, $token);
    }

    /** Token from X-CSRF-Token header or the _csrf form field. */
    public static function fromRequest(): ?string
    {
        $h = Request::header('X-CSRF-Token');
        if ($h !== null && $h !== '') {
            return $h;
        }
        $p = $_POST['_csrf'] ?? null;
        return is_string($p) ? $p : null;
    }

    public static function field(): string
    {
        return '<input type="hidden" name="_csrf" value="' . htmlspecialchars(self::token(), ENT_QUOTES, 'UTF-8') . '">';
    }

    /** Throws 403 when the token is missing or wrong. */
    public static function require(): void
    {
        if (!self::validate(self::fromRequest())) {
            throw new ApiException(403, 'CSRF_INVALID', 'Your session has expired. Please refresh the page and try again.');
        }
    }
}
