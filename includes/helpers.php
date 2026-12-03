<?php

declare(strict_types=1);

use ManasFresh\Core\Url;

/** HTML-escape for text and attribute contexts. */
function e(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
}

/** Absolute URL under the configured BASE_URL. */
function url(string $path = '', array $query = []): string
{
    return Url::to($path, $query);
}

/** Absolute asset URL with cache-busting version. */
function asset(string $path): string
{
    return Url::asset($path);
}

/** Formats a decimal money string or paise integer as INR, e.g. ₹1,234.50 */
function inr(string|int|float|null $amount): string
{
    return \ManasFresh\Core\Money::format($amount);
}
