<?php

declare(strict_types=1);

namespace ManasFresh\Core;

/**
 * E.164 phone normalization. Bare 10-digit Indian mobile numbers are assumed to be +91.
 */
final class Phone
{
    public static function normalize(?string $input, string $defaultCountryCode = '91'): ?string
    {
        if ($input === null) {
            return null;
        }
        $raw = trim($input);
        if ($raw === '' || strlen($raw) > 32) {
            return null;
        }
        if (!preg_match('/^[+0-9\s().-]+$/', $raw)) {
            return null;
        }
        $hasPlus = str_starts_with($raw, '+');
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if (!$hasPlus) {
            if (str_starts_with($digits, '00')) {
                $digits = substr($digits, 2);
            } elseif (strlen($digits) === 11 && str_starts_with($digits, '0')) {
                $digits = $defaultCountryCode . substr($digits, 1);
            } elseif (strlen($digits) === 10) {
                $digits = $defaultCountryCode . $digits;
            }
        }
        // E.164: up to 15 digits, country code does not start with 0.
        if (!preg_match('/^[1-9]\d{7,14}$/', $digits)) {
            return null;
        }
        // Indian numbers must be 10-digit mobiles starting 6-9.
        if (str_starts_with($digits, '91') && strlen($digits) === 12 && !preg_match('/^91[6-9]\d{9}$/', $digits)) {
            return null;
        }
        return '+' . $digits;
    }

    public static function isE164(string $phone): bool
    {
        return (bool) preg_match('/^\+[1-9]\d{7,14}$/', $phone);
    }

    public static function mask(string $phone): string
    {
        $len = strlen($phone);
        return $len <= 6 ? '******' : substr($phone, 0, 3) . str_repeat('*', $len - 6) . substr($phone, -3);
    }
}
