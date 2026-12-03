<?php

declare(strict_types=1);

namespace ManasFresh\Core;

/**
 * Timestamp helpers. Database values are UTC "Y-m-d H:i:s".
 */
final class Time
{
    /** UTC DATETIME → ISO-8601 with Z suffix, or null. */
    public static function iso(?string $dbValue): ?string
    {
        if ($dbValue === null || $dbValue === '') {
            return null;
        }
        $dt = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $dbValue, new \DateTimeZone('UTC'));
        if ($dt === false) {
            return null;
        }
        return $dt->format('Y-m-d\TH:i:s\Z');
    }

    public static function utcNow(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    public static function utcPlusSeconds(int $seconds): string
    {
        return gmdate('Y-m-d H:i:s', time() + $seconds);
    }

    /** Converts a UTC DB timestamp to the configured store timezone for display/invoices. */
    public static function display(?string $dbValue, string $format = 'd M Y, h:i A'): string
    {
        if ($dbValue === null || $dbValue === '') {
            return '';
        }
        try {
            $tz = new \DateTimeZone(Settings::get('timezone', 'UTC') ?: 'UTC');
        } catch (\Throwable) {
            $tz = new \DateTimeZone('UTC');
        }
        $dt = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $dbValue, new \DateTimeZone('UTC'));
        return $dt ? $dt->setTimezone($tz)->format($format) : '';
    }

    public static function isValidTimezone(string $tz): bool
    {
        return in_array($tz, \DateTimeZone::listIdentifiers(), true);
    }
}
