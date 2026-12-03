<?php

declare(strict_types=1);

namespace ManasFresh\Core;

/**
 * Exact money arithmetic using integer paise. All rounding is half-up (away from zero for positives),
 * matching MySQL ROUND() on DECIMAL values.
 */
final class Money
{
    /** Parses "123.45" / "123" / 123 into paise. Throws on invalid input. */
    public static function toPaise(string|int|float|null $amount): int
    {
        if ($amount === null || $amount === '') {
            return 0;
        }
        if (is_int($amount)) {
            return $amount * 100;
        }
        if (is_float($amount)) {
            $amount = number_format($amount, 2, '.', '');
        }
        $amount = trim($amount);
        if (!preg_match('/^(-)?(\d{1,12})(?:\.(\d{1,2}))?$/', $amount, $m)) {
            throw new \InvalidArgumentException('Invalid money amount.');
        }
        $value = ((int) $m[2]) * 100 + (int) str_pad($m[3] ?? '0', 2, '0');
        return ($m[1] ?? '') === '-' ? -$value : $value;
    }

    /** Formats paise as a decimal string "1234.50". */
    public static function fromPaise(int $paise): string
    {
        $sign = $paise < 0 ? '-' : '';
        $abs = abs($paise);
        return $sign . intdiv($abs, 100) . '.' . str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
    }

    /** Normalizes a decimal string to exactly two places. */
    public static function normalize(string|int|float|null $amount): string
    {
        return self::fromPaise(self::toPaise($amount));
    }

    /** Integer division rounded half-up for non-negative numerator, positive denominator. */
    public static function divRound(int $numerator, int $denominator): int
    {
        if ($denominator <= 0) {
            throw new \InvalidArgumentException('Denominator must be positive.');
        }
        if ($numerator < 0) {
            return -intdiv(-2 * $numerator + $denominator, 2 * $denominator);
        }
        return intdiv(2 * $numerator + $denominator, 2 * $denominator);
    }

    /** GST percentage "18.00" to basis points 1800. */
    public static function percentToBasisPoints(string|int|float $percent): int
    {
        $p = self::toPaise($percent); // two decimals → same scale as basis points
        if ($p < 0 || $p > 10000) {
            throw new \InvalidArgumentException('Percentage must be between 0 and 100.');
        }
        return $p;
    }

    public static function format(string|int|float|null $amount, string $symbol = '₹'): string
    {
        $paise = is_int($amount) ? $amount : self::toPaise($amount ?? '0');
        $abs = abs($paise);
        $rupees = (string) intdiv($abs, 100);
        // Indian digit grouping: last three digits, then groups of two.
        if (strlen($rupees) > 3) {
            $last3 = substr($rupees, -3);
            $rest = substr($rupees, 0, -3);
            $rest = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest);
            $rupees = $rest . ',' . $last3;
        }
        return ($paise < 0 ? '-' : '') . $symbol . $rupees . '.' . str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
    }
}
