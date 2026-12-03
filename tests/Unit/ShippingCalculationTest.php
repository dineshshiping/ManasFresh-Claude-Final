<?php

declare(strict_types=1);

namespace ManasFresh\Tests\Unit;

use ManasFresh\Services\ShippingService;
use PHPUnit\Framework\TestCase;

final class ShippingCalculationTest extends TestCase
{
    private function rates(): array
    {
        // Local zone seed rates
        return [
            ['slab_kg' => '2.00', 'prepaid_rate' => '60.00', 'cod_rate' => '90.00', 'prepaid_extra_per_kg' => '25.00', 'cod_extra_per_kg' => '35.00', 'cod_handling_fee' => '30.00', 'minimum_shipping_charge' => '60.00'],
            ['slab_kg' => '5.00', 'prepaid_rate' => '120.00', 'cod_rate' => '160.00', 'prepaid_extra_per_kg' => '25.00', 'cod_extra_per_kg' => '35.00', 'cod_handling_fee' => '30.00', 'minimum_shipping_charge' => '60.00'],
            ['slab_kg' => '10.00', 'prepaid_rate' => '220.00', 'cod_rate' => '280.00', 'prepaid_extra_per_kg' => '25.00', 'cod_extra_per_kg' => '35.00', 'cod_handling_fee' => '30.00', 'minimum_shipping_charge' => '60.00'],
            ['slab_kg' => '20.00', 'prepaid_rate' => '400.00', 'cod_rate' => '500.00', 'prepaid_extra_per_kg' => '25.00', 'cod_extra_per_kg' => '35.00', 'cod_handling_fee' => '30.00', 'minimum_shipping_charge' => '60.00'],
        ];
    }

    public function testActualVsVolumetricAndRounding(): void
    {
        // 2 × 0.6 kg actual = 1.2 kg; volumetric 10×10×12/5000 = 0.24 × 2 = 0.48 kg → chargeable 1.5 kg
        $w = ShippingService::weights([['weight' => '0.600', 'length' => '10', 'width' => '10', 'height' => '12', 'quantity' => 2]], 5000, 500);
        self::assertSame(['actual_g' => 1200, 'volumetric_g' => 480, 'chargeable_g' => 1500], $w);
        // Bulky but light: 60×40×20/5000 = 9.6 kg volumetric vs 2 kg actual → 10.0 kg
        $w = ShippingService::weights([['weight' => '2', 'length' => '60', 'width' => '40', 'height' => '20', 'quantity' => 1]], 5000, 500);
        self::assertSame(9600, $w['volumetric_g']);
        self::assertSame(10000, $w['chargeable_g']);
        // Exactly on the increment stays as is
        $w = ShippingService::weights([['weight' => '2.000', 'length' => '0', 'width' => '0', 'height' => '0', 'quantity' => 1]], 5000, 500);
        self::assertSame(2000, $w['chargeable_g']);
    }

    public function testSlabSelectionPrepaidAndCod(): void
    {
        $f = ShippingService::fee($this->rates(), 1500, false);
        self::assertSame('2.00', $f['slab']['slab_kg']);
        self::assertSame(6000, $f['total']);
        $f = ShippingService::fee($this->rates(), 2500, true);
        self::assertSame('5.00', $f['slab']['slab_kg']);
        self::assertSame(16000 + 3000, $f['total']); // COD rate + handling fee once
    }

    public function testExcessAboveLargestSlab(): void
    {
        // 25.5 kg: largest slab 20 → CEIL(5.5) = 6 kg extra
        $f = ShippingService::fee($this->rates(), 25500, false);
        self::assertSame(6, $f['excess_kg']);
        self::assertSame(40000 + 6 * 2500, $f['total']);
        $f = ShippingService::fee($this->rates(), 25500, true);
        self::assertSame(50000 + 6 * 3500 + 3000, $f['total']);
    }

    public function testMinimumChargeApplies(): void
    {
        $rates = [['slab_kg' => '1.00', 'prepaid_rate' => '10.00', 'cod_rate' => '10.00', 'prepaid_extra_per_kg' => '0', 'cod_extra_per_kg' => '0', 'cod_handling_fee' => '0', 'minimum_shipping_charge' => '45.00']];
        self::assertSame(4500, ShippingService::fee($rates, 500, false)['total']);
    }

    public function testNoRatesFails(): void
    {
        $this->expectException(\ManasFresh\Core\ApiException::class);
        ShippingService::fee([], 500, false);
    }

    public function testUnitConversions(): void
    {
        self::assertSame(1234, ShippingService::kgToGrams('1.234'));
        self::assertSame(1500, ShippingService::kgToGrams('1.5'));
        self::assertSame(1250, ShippingService::cmToHundredths('12.5'));
        self::assertSame('1.500', ShippingService::gramsToKg(1500));
        self::assertTrue(ShippingService::isValidPincode('411001'));
        self::assertFalse(ShippingService::isValidPincode('011001'));
        self::assertFalse(ShippingService::isValidPincode('41100'));
    }
}
