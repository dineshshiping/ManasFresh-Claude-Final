<?php

declare(strict_types=1);

namespace ManasFresh\Core;

/**
 * Converts PHP errors to exceptions and renders generic failures.
 * Stack traces and SQL errors are only written to the server log, never to responses.
 */
final class ErrorHandler
{
    /** @var callable|null */
    private static $renderer = null;

    public static function register(): void
    {
        ini_set('display_errors', '0');
        ini_set('log_errors', '1');
        error_reporting(E_ALL);
        set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
            if (!(error_reporting() & $severity)) {
                return false;
            }
            if (in_array($severity, [E_DEPRECATED, E_USER_DEPRECATED], true)) {
                return true; // never fail a request on a deprecation notice
            }
            throw new \ErrorException($message, 0, $severity, $file, $line);
        });
        set_exception_handler([self::class, 'handle']);
    }

    /** Lets an entry point (API, page, admin) choose how a fatal exception is rendered. */
    public static function setRenderer(callable $renderer): void
    {
        self::$renderer = $renderer;
    }

    public static function handle(\Throwable $e): void
    {
        Logger::error('unhandled_exception', [
            'type' => get_class($e),
            'message' => $e->getMessage(),
            'file' => $e->getFile() . ':' . $e->getLine(),
            'trace' => substr($e->getTraceAsString(), 0, 4000),
        ]);
        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
            exit(1);
        }
        if (self::$renderer !== null) {
            (self::$renderer)($e);
            return;
        }
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: text/html; charset=UTF-8');
        }
        echo '<!doctype html><meta charset="utf-8"><title>Error</title><p>Something went wrong. Please try again later. Reference: '
            . htmlspecialchars(Request::id(), ENT_QUOTES, 'UTF-8') . '</p>';
    }
}
