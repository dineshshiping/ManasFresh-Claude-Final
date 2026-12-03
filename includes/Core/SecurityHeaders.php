<?php

declare(strict_types=1);

namespace ManasFresh\Core;

/**
 * Sends CSP, frame, MIME-sniffing, referrer and HSTS headers.
 */
final class SecurityHeaders
{
    public static function send(bool $isApi = false, bool $allowFirebase = false): void
    {
        if (headers_sent()) {
            return;
        }
        header('X-Request-Id: ' . Request::id());
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()');
        header('Cross-Origin-Opener-Policy: same-origin');
        if ($isApi) {
            header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
            header('Cache-Control: no-store');
        } else {
            $script = "'self'";
            $connect = "'self'";
            $frame = "'none'";
            if ($allowFirebase) {
                // Firebase phone auth (reCAPTCHA + identity toolkit), only on the login/change-phone pages.
                $script .= ' https://www.gstatic.com https://www.google.com https://apis.google.com';
                $connect .= ' https://identitytoolkit.googleapis.com https://securetoken.googleapis.com https://www.googleapis.com';
                $frame = 'https://www.google.com https://*.firebaseapp.com';
            }
            header("Content-Security-Policy: default-src 'self'; script-src $script; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src $connect; frame-src $frame; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");
        }
        if (Config::isProduction() && (Config::isHttps() || Request::isSecure())) {
            header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
        }
    }
}
