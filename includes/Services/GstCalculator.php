<?php

declare(strict_types=1);

namespace ManasFresh\Services;

/**
 * GST-inclusive line arithmetic in integer paise.
 *
 *   gross   = ROUND(unit_price × quantity, 2)
 *   taxable = ROUND(gross × 100 / (100 + gst_percent), 2)
 *   tax     = gross − taxable
 *
 * Intra-state: cgst = ROUND(tax / 2, 2), sgst = tax − cgst (the odd paisa is alternated between
 * CGST and SGST across lines so order totals also satisfy cgst = ROUND(total_tax / 2)).
 * Inter-state: igst = tax.
 */
final class GstCalculator
{
    /** @return array{gross:int,taxable:int,tax:int} */
    public static function line(int $unitPricePaise, int $quantity, int $gstBasisPoints, bool $gstEnabled = true): array
    {
        if ($quantity <= 0 || $unitPricePaise < 0) {
            throw new \InvalidArgumentException('Quantity must be positive and price non-negative.');
        }
        if ($gstBasisPoints < 0 || $gstBasisPoints > 10000) {
            throw new \InvalidArgumentException('GST must be between 0 and 100 percent.');
        }
        $gross = $unitPricePaise * $quantity;
        if (!$gstEnabled || $gstBasisPoints === 0) {
            return ['gross' => $gross, 'taxable' => $gross, 'tax' => 0];
        }
        // taxable = gross * 100 / (100 + g); with g in basis points: gross * 10000 / (10000 + bp)
        $taxable = \ManasFresh\Core\Money::divRound($gross * 10000, 10000 + $gstBasisPoints);
        return ['gross' => $gross, 'taxable' => $taxable, 'tax' => $gross - $taxable];
    }

    /**
     * Splits each line's tax into CGST/SGST or IGST and returns order totals.
     * @param array<int,array{tax:int}> $lines
     * @return array{lines:array<int,array{cgst:int,sgst:int,igst:int}>,cgst:int,sgst:int,igst:int}
     */
    public static function split(array $lines, bool $intraState): array
    {
        $out = [];
        $cgstTotal = $sgstTotal = $igstTotal = 0;
        $oddToCgst = true;
        foreach ($lines as $i => $l) {
            $tax = (int) $l['tax'];
            if ($intraState) {
                $half = intdiv($tax, 2);
                if ($tax % 2 === 1) {
                    $cgst = $oddToCgst ? $half + 1 : $half;
                    $oddToCgst = !$oddToCgst;
                } else {
                    $cgst = $half;
                }
                $sgst = $tax - $cgst;
                $igst = 0;
            } else {
                $cgst = $sgst = 0;
                $igst = $tax;
            }
            $out[$i] = ['cgst' => $cgst, 'sgst' => $sgst, 'igst' => $igst];
            $cgstTotal += $cgst;
            $sgstTotal += $sgst;
            $igstTotal += $igst;
        }
        return ['lines' => $out, 'cgst' => $cgstTotal, 'sgst' => $sgstTotal, 'igst' => $igstTotal];
    }

    public static function sameState(?string $sellerState, ?string $placeOfSupply): bool
    {
        $a = self::normalizeState($sellerState);
        $b = self::normalizeState($placeOfSupply);
        return $a !== '' && $a === $b;
    }

    public static function normalizeState(?string $state): string
    {
        $s = mb_strtolower(trim((string) $state));
        $s = preg_replace('/[^a-z&]+/u', ' ', $s) ?? '';
        $s = trim(str_replace('&', 'and', $s));
        return preg_replace('/\s+/', ' ', $s) ?? '';
    }

    public static function isValidGstin(string $gstin): bool
    {
        return (bool) preg_match('/^[0-3][0-9][A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/', $gstin);
    }

    public const INDIAN_STATES = [
        'Andaman and Nicobar Islands', 'Andhra Pradesh', 'Arunachal Pradesh', 'Assam', 'Bihar', 'Chandigarh',
        'Chhattisgarh', 'Dadra and Nagar Haveli and Daman and Diu', 'Delhi', 'Goa', 'Gujarat', 'Haryana',
        'Himachal Pradesh', 'Jammu and Kashmir', 'Jharkhand', 'Karnataka', 'Kerala', 'Ladakh', 'Lakshadweep',
        'Madhya Pradesh', 'Maharashtra', 'Manipur', 'Meghalaya', 'Mizoram', 'Nagaland', 'Odisha', 'Puducherry',
        'Punjab', 'Rajasthan', 'Sikkim', 'Tamil Nadu', 'Telangana', 'Tripura', 'Uttar Pradesh', 'Uttarakhand',
        'West Bengal',
    ];
}
