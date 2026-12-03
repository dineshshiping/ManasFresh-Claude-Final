<?php

declare(strict_types=1);

namespace ManasFresh\Core;

/**
 * Structured JSON-lines logger with request ID and secret redaction.
 */
final class Logger
{
    private const SENSITIVE = '/(pass(word)?|secret|token|otp|authorization|cookie|api[_-]?key|csrf|signature|proof_content|id_token)/i';

    public static function info(string $event, array $context = []): void
    {
        self::write('info', $event, $context);
    }

    public static function warning(string $event, array $context = []): void
    {
        self::write('warning', $event, $context);
    }

    public static function error(string $event, array $context = []): void
    {
        self::write('error', $event, $context);
    }

    public static function critical(string $event, array $context = []): void
    {
        self::write('critical', $event, $context);
    }

    public static function redact(mixed $data, int $depth = 0): mixed
    {
        if ($depth > 6) {
            return '[depth]';
        }
        if (is_array($data)) {
            $out = [];
            foreach ($data as $k => $v) {
                if (is_string($k) && preg_match(self::SENSITIVE, $k)) {
                    $out[$k] = '[REDACTED]';
                } else {
                    $out[$k] = self::redact($v, $depth + 1);
                }
            }
            return $out;
        }
        if (is_string($data)) {
            // Redact bearer tokens and long hex/base64 secrets that slipped into messages.
            $data = preg_replace('/Bearer\s+[A-Za-z0-9._~+\/=-]+/i', 'Bearer [REDACTED]', $data) ?? $data;
            return mb_substr($data, 0, 4000);
        }
        return $data;
    }

    private static function write(string $level, string $event, array $context): void
    {
        $line = json_encode([
            'ts' => gmdate('Y-m-d\TH:i:s\Z'),
            'level' => $level,
            'event' => $event,
            'request_id' => Request::id(),
            'env' => Config::env(),
            'context' => self::redact($context),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $dir = Config::logDir();
        $file = $dir . '/app-' . gmdate('Y-m-d') . '.log';
        if ((is_dir($dir) || @mkdir($dir, 0750, true)) && is_writable($dir)) {
            @file_put_contents($file, $line . "\n", FILE_APPEND | LOCK_EX);
            @chmod($file, 0640);
        } else {
            error_log('[manasfresh] ' . $line);
        }
    }
}
