<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Database;
use ManasFresh\Core\Money;
use ManasFresh\Core\Settings;

/**
 * Shipping calculation shared by the web storefront, the API quote and order placement.
 *
 * Weights are handled in grams and dimensions in hundredths of a centimetre (integers) so results are exact.
 */
final class ShippingService
{
    public const ROUNDING_MODES = ['next_0_5kg' => 500, 'next_1kg' => 1000, 'next_0_1kg' => 100];

    public static function isValidPincode(string $pincode): bool
    {
        return (bool) preg_match('/^[1-9][0-9]{5}$/', $pincode);
    }

    /**
     * Resolves the active zone for a pincode.
     * Unknown/unmapped pincodes use the single active fallback zone for prepaid orders only.
     * @return array{zone:array,pincode:?array,cod_available:bool,is_fallback:bool}
     */
    public static function resolveZone(string $pincode): array
    {
        if (!self::isValidPincode($pincode)) {
            throw ApiException::validation(['pincode' => 'Enter a valid 6-digit pincode.']);
        }
        $row = Database::one(
            "SELECT p.*, z.id AS z_id, z.zone_name, z.courier_name, z.estimated_delivery_days, z.is_fallback, z.status AS zone_status
               FROM pincodes p LEFT JOIN shipping_zones z ON z.id = p.zone_id
              WHERE p.pincode = ? AND p.status = 'active'",
            [$pincode]
        );
        if ($row !== null && $row['z_id'] !== null && $row['zone_status'] === 'active') {
            return [
                'zone' => [
                    'id' => (int) $row['z_id'], 'zone_name' => $row['zone_name'], 'courier_name' => $row['courier_name'],
                    'estimated_delivery_days' => $row['estimated_delivery_days'],
                ],
                'pincode' => $row,
                'cod_available' => (int) $row['is_cod_available'] === 1,
                'is_fallback' => false,
            ];
        }
        $fallbacks = Database::all("SELECT * FROM shipping_zones WHERE is_fallback = 1 AND status = 'active' ORDER BY id");
        if (count($fallbacks) !== 1) {
            throw ApiException::unprocessable('PINCODE_NOT_SERVICEABLE', 'Sorry, we do not deliver to this pincode yet.');
        }
        $z = $fallbacks[0];
        return [
            'zone' => [
                'id' => (int) $z['id'], 'zone_name' => $z['zone_name'], 'courier_name' => $z['courier_name'],
                'estimated_delivery_days' => $z['estimated_delivery_days'],
            ],
            'pincode' => null,
            'cod_available' => false, // COD never without an explicit active pincode mapping
            'is_fallback' => true,
        ];
    }

    /** @return array<int,array> active rates for a zone, ascending by slab */
    public static function zoneRates(int $zoneId): array
    {
        return Database::all("SELECT * FROM shipping_rates WHERE zone_id = ? AND status = 'active' ORDER BY slab_kg ASC, id ASC", [$zoneId]);
    }

    /**
     * Pure weight computation.
     * @param array<int,array{weight:string,length:string,width:string,height:string,quantity:int}> $items
     * @return array{actual_g:int,volumetric_g:int,chargeable_g:int}
     */
    public static function weights(array $items, int $volumetricDivisor, int $incrementGrams): array
    {
        if ($volumetricDivisor <= 0) {
            throw new \InvalidArgumentException('Volumetric divisor must be positive.');
        }
        $actual = 0;
        $volumetric = 0;
        foreach ($items as $it) {
            $qty = (int) $it['quantity'];
            $wG = self::kgToGrams((string) $it['weight']);
            $l = self::cmToHundredths((string) $it['length']);
            $w = self::cmToHundredths((string) $it['width']);
            $h = self::cmToHundredths((string) $it['height']);
            $actual += $wG * $qty;
            // (L×W×H ÷ divisor) kg per item; L,W,H in 1/100 cm → product is cm³×10^6. grams = product×1000/(divisor×10^6)
            $volumetric += Money::divRound($l * $w * $h * $qty, $volumetricDivisor * 1000);
        }
        $max = max($actual, $volumetric);
        $chargeable = $incrementGrams > 0 ? (int) (ceil($max / $incrementGrams) * $incrementGrams) : $max;
        return ['actual_g' => $actual, 'volumetric_g' => $volumetric, 'chargeable_g' => $chargeable];
    }

    /**
     * Pure fee computation for a set of active rates.
     * @return array{slab:array,base:int,excess_kg:int,excess:int,cod_handling:int,minimum:int,total:int}
     */
    public static function fee(array $rates, int $chargeableGrams, bool $cod): array
    {
        if ($rates === []) {
            throw ApiException::unprocessable('SHIPPING_UNAVAILABLE', 'Shipping is not configured for this location.');
        }
        $chosen = null;
        foreach ($rates as $r) {
            if (self::kgToGrams((string) $r['slab_kg']) >= $chargeableGrams) {
                $chosen = $r;
                break;
            }
        }
        $excessKg = 0;
        if ($chosen === null) {
            $chosen = end($rates);
            $slabG = self::kgToGrams((string) $chosen['slab_kg']);
            $excessKg = (int) ceil(($chargeableGrams - $slabG) / 1000);
        }
        $base = Money::toPaise($cod ? $chosen['cod_rate'] : $chosen['prepaid_rate']);
        $perKg = Money::toPaise($cod ? $chosen['cod_extra_per_kg'] : $chosen['prepaid_extra_per_kg']);
        $excess = $excessKg * $perKg;
        $codHandling = $cod ? Money::toPaise($chosen['cod_handling_fee']) : 0;
        $minimum = Money::toPaise($chosen['minimum_shipping_charge']);
        $total = max($base + $excess + $codHandling, $minimum);
        return [
            'slab' => $chosen, 'base' => $base, 'excess_kg' => $excessKg, 'excess' => $excess,
            'cod_handling' => $codHandling, 'minimum' => $minimum, 'total' => $total,
        ];
    }

    /**
     * Full shipping quote for cart items and a pincode.
     * @param array<int,array> $items each with weight,length,width,height,quantity
     */
    public static function quote(array $items, string $pincode, string $paymentMethod): array
    {
        $resolved = self::resolveZone($pincode);
        $cod = $paymentMethod === 'cod';
        if ($cod && !$resolved['cod_available']) {
            throw ApiException::unprocessable('COD_NOT_AVAILABLE', 'Cash on delivery is not available for this pincode.');
        }
        $divisor = max(1, Settings::int('volumetric_divisor', 5000));
        $mode = (string) Settings::get('weight_rounding_mode', 'next_0_5kg');
        $increment = self::ROUNDING_MODES[$mode] ?? 500;
        $w = self::weights($items, $divisor, $increment);
        $rates = self::zoneRates($resolved['zone']['id']);
        if ($rates === []) {
            throw ApiException::unprocessable('SHIPPING_UNAVAILABLE', 'Shipping is not configured for this location.');
        }
        $fee = self::fee($rates, $w['chargeable_g'], $cod);
        return [
            'zone_id' => $resolved['zone']['id'],
            'zone_name' => $resolved['zone']['zone_name'],
            'courier_name' => $resolved['zone']['courier_name'],
            'estimated_delivery_days' => $resolved['zone']['estimated_delivery_days'],
            'is_fallback_zone' => $resolved['is_fallback'],
            'cod_available' => $resolved['cod_available'],
            'actual_weight_kg' => self::gramsToKg($w['actual_g']),
            'volumetric_weight_kg' => self::gramsToKg($w['volumetric_g']),
            'chargeable_weight_kg' => self::gramsToKg($w['chargeable_g']),
            'slab_kg' => Money::normalize($fee['slab']['slab_kg']),
            'base_rate' => Money::fromPaise($fee['base']),
            'excess_kg' => $fee['excess_kg'],
            'excess_charge' => Money::fromPaise($fee['excess']),
            'cod_handling_fee' => Money::fromPaise($fee['cod_handling']),
            'minimum_shipping_charge' => Money::fromPaise($fee['minimum']),
            'shipping_total' => Money::fromPaise($fee['total']),
            '_total_paise' => $fee['total'],
            '_actual_g' => $w['actual_g'],
            '_chargeable_g' => $w['chargeable_g'],
        ];
    }

    public static function kgToGrams(string $kg): int
    {
        if (!preg_match('/^(\d+)(?:\.(\d{1,3}))?$/', trim($kg), $m)) {
            throw new \InvalidArgumentException('Invalid weight.');
        }
        return ((int) $m[1]) * 1000 + (int) str_pad($m[2] ?? '0', 3, '0');
    }

    public static function cmToHundredths(string $cm): int
    {
        if (!preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', trim($cm), $m)) {
            throw new \InvalidArgumentException('Invalid dimension.');
        }
        return ((int) $m[1]) * 100 + (int) str_pad($m[2] ?? '0', 2, '0');
    }

    public static function gramsToKg(int $grams): string
    {
        return intdiv($grams, 1000) . '.' . str_pad((string) ($grams % 1000), 3, '0', STR_PAD_LEFT);
    }

    // ---- Admin operations ----------------------------------------------------------------

    /** Makes $zoneId the single active fallback zone, atomically. */
    public static function setFallback(int $zoneId): void
    {
        Database::transaction(static function () use ($zoneId): void {
            $zones = Database::all('SELECT id, status FROM shipping_zones ORDER BY id FOR UPDATE');
            $target = null;
            foreach ($zones as $z) {
                if ((int) $z['id'] === $zoneId) {
                    $target = $z;
                }
            }
            if ($target === null) {
                throw ApiException::notFound('Zone not found.');
            }
            if ($target['status'] !== 'active') {
                throw ApiException::unprocessable('ZONE_INACTIVE', 'Only an active zone can be the fallback zone.');
            }
            Database::exec('UPDATE shipping_zones SET is_fallback = 0 WHERE id <> ?', [$zoneId]);
            Database::exec('UPDATE shipping_zones SET is_fallback = 1 WHERE id = ?', [$zoneId]);
        });
    }

    public static function saveZone(?int $id, array $input): array
    {
        $v = \ManasFresh\Core\Validator::make($input)
            ->string('zone_name', true, 150, 2, null, 'Zone name')
            ->string('courier_name', false, 150, 0, null, 'Courier')
            ->string('estimated_delivery_days', false, 50, 0, null, 'Delivery estimate')
            ->enum('status', ['active', 'inactive'], true, 'active', 'Status');
        $d = $v->validated();
        return Database::transaction(static function () use ($id, $d): array {
            if ($id !== null) {
                $before = Database::one('SELECT * FROM shipping_zones WHERE id = ? FOR UPDATE', [$id]);
                if ($before === null) {
                    throw ApiException::notFound('Zone not found.');
                }
                if ((int) $before['is_fallback'] === 1 && $d['status'] !== 'active') {
                    throw ApiException::unprocessable('FALLBACK_REQUIRED', 'Choose another fallback zone before deactivating this one.');
                }
                Database::exec('UPDATE shipping_zones SET zone_name = ?, courier_name = ?, estimated_delivery_days = ?, status = ? WHERE id = ?',
                    [$d['zone_name'], $d['courier_name'], $d['estimated_delivery_days'], $d['status'], $id]);
            } else {
                $before = null;
                $id = Database::insert('INSERT INTO shipping_zones (zone_name, courier_name, estimated_delivery_days, status) VALUES (?, ?, ?, ?)',
                    [$d['zone_name'], $d['courier_name'], $d['estimated_delivery_days'], $d['status']]);
            }
            return [$before, Database::one('SELECT * FROM shipping_zones WHERE id = ?', [$id])];
        });
    }

    public static function saveRate(?int $id, array $input): array
    {
        $v = \ManasFresh\Core\Validator::make($input)
            ->int('zone_id', true, 1, PHP_INT_MAX, 'Zone')
            ->decimal('slab_kg', true, '0.01', '1000', 2, 'Slab (kg)', false)
            ->decimal('prepaid_rate', true, '0', '100000', 2, 'Prepaid rate')
            ->decimal('cod_rate', true, '0', '100000', 2, 'COD rate')
            ->decimal('prepaid_extra_per_kg', true, '0', '100000', 2, 'Prepaid extra/kg')
            ->decimal('cod_extra_per_kg', true, '0', '100000', 2, 'COD extra/kg')
            ->decimal('cod_handling_fee', true, '0', '100000', 2, 'COD handling fee')
            ->decimal('minimum_shipping_charge', true, '0', '100000', 2, 'Minimum charge')
            ->enum('status', ['active', 'inactive'], true, 'active', 'Status');
        $d = $v->validated();
        if (Database::value('SELECT id FROM shipping_zones WHERE id = ?', [$d['zone_id']]) === null) {
            throw ApiException::validation(['zone_id' => 'Zone not found.']);
        }
        $cols = ['zone_id', 'slab_kg', 'prepaid_rate', 'cod_rate', 'prepaid_extra_per_kg', 'cod_extra_per_kg', 'cod_handling_fee', 'minimum_shipping_charge', 'status'];
        $vals = array_map(static fn ($c) => $d[$c], $cols);
        try {
            if ($id !== null) {
                $before = Database::one('SELECT * FROM shipping_rates WHERE id = ?', [$id]);
                if ($before === null) {
                    throw ApiException::notFound('Rate not found.');
                }
                Database::exec('UPDATE shipping_rates SET ' . implode(', ', array_map(static fn ($c) => "`$c` = ?", $cols)) . ' WHERE id = ?', [...$vals, $id]);
            } else {
                $before = null;
                $id = Database::insert('INSERT INTO shipping_rates (' . implode(', ', array_map(static fn ($c) => "`$c`", $cols)) . ') VALUES (' . Database::placeholders(count($cols)) . ')', $vals);
            }
        } catch (\PDOException $e) {
            if (Database::isDuplicate($e)) {
                throw ApiException::validation(['slab_kg' => 'This zone already has a rate for that slab.']);
            }
            throw $e;
        }
        return [$before, Database::one('SELECT * FROM shipping_rates WHERE id = ?', [$id])];
    }

    public static function savePincode(?int $id, array $input): array
    {
        $v = \ManasFresh\Core\Validator::make($input)
            ->pincode('pincode')
            ->int('zone_id', false, 1, PHP_INT_MAX, 'Zone')
            ->string('city', false, 120, 0, null, 'City')
            ->string('state', false, 120, 0, null, 'State')
            ->bool('is_cod_available')
            ->enum('status', ['active', 'inactive'], true, 'active', 'Status');
        $d = $v->validated();
        if ($d['zone_id'] !== null && Database::value('SELECT id FROM shipping_zones WHERE id = ?', [$d['zone_id']]) === null) {
            throw ApiException::validation(['zone_id' => 'Zone not found.']);
        }
        if ($d['is_cod_available'] && $d['zone_id'] === null) {
            throw ApiException::validation(['is_cod_available' => 'COD requires the pincode to be mapped to a zone.']);
        }
        try {
            if ($id !== null) {
                $before = Database::one('SELECT * FROM pincodes WHERE id = ?', [$id]);
                if ($before === null) {
                    throw ApiException::notFound('Pincode not found.');
                }
                Database::exec('UPDATE pincodes SET pincode = ?, zone_id = ?, city = ?, state = ?, is_cod_available = ?, status = ? WHERE id = ?',
                    [$d['pincode'], $d['zone_id'], $d['city'], $d['state'], (int) $d['is_cod_available'], $d['status'], $id]);
            } else {
                $before = null;
                $id = Database::insert('INSERT INTO pincodes (pincode, zone_id, city, state, is_cod_available, status) VALUES (?, ?, ?, ?, ?, ?)',
                    [$d['pincode'], $d['zone_id'], $d['city'], $d['state'], (int) $d['is_cod_available'], $d['status']]);
            }
        } catch (\PDOException $e) {
            if (Database::isDuplicate($e)) {
                throw ApiException::validation(['pincode' => 'This pincode already exists.']);
            }
            throw $e;
        }
        return [$before, Database::one('SELECT * FROM pincodes WHERE id = ?', [$id])];
    }

    public static function activeCodPincodeCount(): int
    {
        return (int) Database::value(
            "SELECT COUNT(*) FROM pincodes p JOIN shipping_zones z ON z.id = p.zone_id WHERE p.status = 'active' AND p.is_cod_available = 1 AND z.status = 'active'"
        );
    }
}
