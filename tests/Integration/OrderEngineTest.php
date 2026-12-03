<?php

declare(strict_types=1);

namespace ManasFresh\Tests\Integration;

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Money;
use ManasFresh\Services\IdempotencyService;
use ManasFresh\Services\InvoiceService;
use ManasFresh\Services\OrderService;
use ManasFresh\Tests\Support\TestDb;

final class OrderEngineTest extends DbTestCase
{
    private static int $n = 0;

    private function user(string $wallet = '0.00', string $pincode = '411001', string $state = 'Maharashtra'): array
    {
        self::$n++;
        $uid = TestDb::customer(static::$pdo, '+9197' . str_pad((string) (self::$n + random_int(1000, 9999) * 10), 8, '0', STR_PAD_LEFT), $wallet);
        return [$uid, TestDb::address(static::$pdo, $uid, $pincode, $state)];
    }

    private function place(int $uid, array $body, ?string $key = null): array
    {
        $key ??= 'test-' . bin2hex(random_bytes(10));
        $hash = IdempotencyService::validateKey($key);
        return IdempotencyService::run($uid, 'place_order', $hash, IdempotencyService::requestHash('place_order', $body), static function () use ($uid, $body, $hash): array {
            $o = OrderService::place($uid, $body, $hash);
            return ['status' => 201, 'message' => 'Order placed.', 'data' => $o, 'resource_type' => 'order', 'resource_id' => $o['id']];
        });
    }

    public function testExactIntraStateQuoteWithCod(): void
    {
        [$uid, $aid] = $this->user();
        $this->cart($uid, [1 => 2, 2 => 1]); // 2×449 @5%, 1×1299 @12%
        $q = OrderService::quote($uid, ['address_id' => $aid, 'payment_method' => 'cod']);
        self::assertSame('2197.00', $q['subtotal']);
        self::assertSame('2015.06', $q['taxable_amount']); // 855.24 + 1159.82
        self::assertSame('181.94', $q['tax_amount']);      // 42.76 + 139.18
        self::assertSame('90.97', $q['cgst_amount']);
        self::assertSame('90.97', $q['sgst_amount']);
        self::assertSame('0.00', $q['igst_amount']);
        self::assertSame('cgst_sgst', $q['tax_type']);
        // weights: actual 1.2 + 1.1 = 2.3 kg; volumetric 0.48 + 0.576 = 1.056 → chargeable 2.5 → 5 kg slab COD 160 + 30
        self::assertSame('2.300', $q['shipping']['actual_weight_kg']);
        self::assertSame('1.056', $q['shipping']['volumetric_weight_kg']);
        self::assertSame('2.500', $q['shipping']['chargeable_weight_kg']);
        self::assertSame('5.00', $q['shipping']['slab_kg']);
        self::assertSame('190.00', $q['shipping_cost']);
        self::assertSame('2387.00', $q['final_amount']);
        self::assertSame('0.00', $q['discount_amount']);
        $prepaid = array_values(array_filter($q['available_payment_methods'], static fn ($m) => $m['method'] === 'upi'))[0];
        self::assertSame('120.00', $prepaid['shipping_cost']);
    }

    public function testInterStateUsesIgstAndFallbackZoneBlocksCod(): void
    {
        [$uid, $aid] = $this->user('0.00', '799001', 'Tripura'); // unmapped pincode → fallback zone
        $this->cart($uid, [3 => 1]); // 25 kg rice, 0% GST
        $q = OrderService::quote($uid, ['address_id' => $aid, 'payment_method' => 'upi']);
        self::assertTrue($q['shipping']['is_fallback_zone']);
        self::assertFalse($q['shipping']['cod_available']);
        // volumetric 60×40×20/5000 = 9.6 vs 25 actual → 25 kg; fallback largest slab 20 → 5 kg × 45 + 900
        self::assertSame('25.000', $q['shipping']['chargeable_weight_kg']);
        self::assertSame(5, $q['shipping']['excess_kg']);
        self::assertSame('1125.00', $q['shipping_cost']);
        self::assertSame('none', $q['tax_type']);
        $this->cart($uid, [1 => 1]);
        $q = OrderService::quote($uid, ['address_id' => $aid, 'payment_method' => 'upi']);
        self::assertSame('igst', $q['tax_type']);
        self::assertSame('21.38', $q['igst_amount']);
        $cod = array_values(array_filter($q['available_payment_methods'], static fn ($m) => $m['method'] === 'cod'))[0];
        self::assertFalse($cod['available']);
        try {
            OrderService::quote($uid, ['address_id' => $aid, 'payment_method' => 'cod']);
            self::fail('COD allowed on fallback zone');
        } catch (ApiException $e) {
            self::assertSame('COD_NOT_AVAILABLE', $e->errorCode);
        }
    }

    public function testClientTotalsAndDiscountsAreRejected(): void
    {
        [$uid, $aid] = $this->user();
        $this->cart($uid, [1 => 1]);
        foreach (['discount_amount' => '10', 'final_amount' => '1', 'coupon' => 'X', 'payment_status' => 'paid'] as $f => $v) {
            try {
                OrderService::place($uid, ['address_id' => $aid, 'payment_method' => 'upi', $f => $v], hash('sha256', 'k' . $f));
                self::fail("Accepted $f");
            } catch (ApiException $e) {
                self::assertSame(422, $e->status);
                self::assertArrayHasKey($f, $e->fieldErrors);
            }
        }
    }

    public function testWalletOrderDebitsOnceAndIdempotencyReplays(): void
    {
        [$uid, $aid] = $this->user('5000.00');
        $this->cart($uid, [1 => 1, 2 => 2]);
        $body = ['address_id' => $aid, 'payment_method' => 'wallet'];
        $r1 = $this->place($uid, $body, 'same-key-wallet-0001');
        $o = $r1['data'];
        self::assertFalse($r1['replayed']);
        self::assertSame('paid', $o['payment_status']);
        self::assertSame('confirmed', $o['order_status']);
        self::assertSame('Tax Invoice', $o['document_type']);
        self::assertStringStartsWith('MF/INV/', $o['invoice_number']);
        $balance = Money::toPaise($this->val('SELECT wallet_balance FROM users WHERE id = ?', [$uid]));
        self::assertSame(500000 - Money::toPaise($o['final_amount']), $balance);
        // Same key + same body → replay, no second order/debit.
        $this->cart($uid, [1 => 1, 2 => 2]);
        $r2 = $this->place($uid, $body, 'same-key-wallet-0001');
        self::assertTrue($r2['replayed']);
        self::assertSame($o['id'], $r2['data']['id']);
        self::assertSame(1, (int) $this->val('SELECT COUNT(*) FROM orders WHERE user_id = ?', [$uid]));
        self::assertSame(1, (int) $this->val("SELECT COUNT(*) FROM wallet_transactions WHERE user_id = ? AND type = 'debit'", [$uid]));
        // Same key + different body → 409.
        try {
            $this->place($uid, ['address_id' => $aid, 'payment_method' => 'upi'], 'same-key-wallet-0001');
            self::fail('Key reuse accepted');
        } catch (ApiException $e) {
            self::assertSame(409, $e->status);
            self::assertSame('IDEMPOTENCY_KEY_REUSED', $e->errorCode);
        }
        // Stock decremented exactly once, cart rows for purchased items removed.
        OrderService::assertReconciled($o['id']);
        // Cancel → stock restored + refund exactly once.
        $stockBefore = (int) $this->val('SELECT stock FROM products WHERE id = 2');
        $c = OrderService::cancel($o['id'], $uid, null, 'Changed my mind');
        self::assertSame('cancelled', $c['order_status']);
        self::assertSame('refunded', $c['payment_status']);
        self::assertSame($stockBefore + 2, (int) $this->val('SELECT stock FROM products WHERE id = 2'));
        self::assertSame(500000, Money::toPaise($this->val('SELECT wallet_balance FROM users WHERE id = ?', [$uid])));
        try {
            OrderService::cancel($o['id'], $uid, null, 'again');
            self::fail('Double cancel');
        } catch (ApiException $e) {
            self::assertSame(409, $e->status);
        }
        self::assertSame(1, (int) $this->val("SELECT COUNT(*) FROM wallet_transactions WHERE user_id = ? AND reference_type = 'refund'", [$uid]));
        self::assertSame($stockBefore + 2, (int) $this->val('SELECT stock FROM products WHERE id = 2'));
    }

    public function testInsufficientWalletAndStockAndInactiveProducts(): void
    {
        [$uid, $aid] = $this->user('10.00');
        $this->cart($uid, [1 => 1]);
        try {
            $this->place($uid, ['address_id' => $aid, 'payment_method' => 'wallet']);
            self::fail('Insufficient wallet accepted');
        } catch (ApiException $e) {
            self::assertSame('INSUFFICIENT_WALLET_BALANCE', $e->errorCode);
        }
        self::assertSame(0, (int) $this->val('SELECT COUNT(*) FROM orders WHERE user_id = ?', [$uid]));
        self::assertSame(0, (int) $this->val('SELECT COUNT(*) FROM idempotency_keys WHERE actor_id = ?', [$uid]), 'failed attempt rolled back');
        $this->cart($uid, [5 => 1]);
        try {
            $this->place($uid, ['address_id' => $aid, 'payment_method' => 'upi']);
            self::fail('Draft product purchasable');
        } catch (ApiException $e) {
            self::assertSame('PRODUCT_UNAVAILABLE', $e->errorCode);
        }
        $this->cart($uid, [2 => 999]);
        try {
            $this->place($uid, ['address_id' => $aid, 'payment_method' => 'upi']);
            self::fail('Overselling');
        } catch (ApiException $e) {
            self::assertSame('INSUFFICIENT_STOCK', $e->errorCode);
        }
    }

    public function testUpiProofConfirmationLifecycle(): void
    {
        [$uid, $aid] = $this->user();
        $this->cart($uid, [1 => 1]);
        $o = $this->place($uid, ['address_id' => $aid, 'payment_method' => 'upi'])['data'];
        self::assertSame(['pending', 'pending'], [$o['order_status'], $o['payment_status']]);
        self::assertNull($o['invoice_number']);
        self::assertTrue($o['can_upload_proof']);
        self::assertArrayHasKey('upi', $o['payment_instructions']);
        $admin = $this->admin();
        // Cannot confirm order before payment, nor confirm payment without proof.
        foreach ([fn () => OrderService::transition($o['id'], 'pending', 'confirmed', $admin), fn () => OrderService::confirmPayment($o['id'], $admin, null)] as $fn) {
            try {
                $fn();
                self::fail('Allowed before proof/payment');
            } catch (ApiException $e) {
                self::assertSame(409, $e->status);
            }
        }
        $d = OrderService::attachProof($uid, $o['id'], '2026/12/' . str_repeat('a', 32) . '.png', 'UTR123');
        self::assertSame('proof_uploaded', $d['payment_status']);
        OrderService::rejectPayment($o['id'], $admin, 'Blurry screenshot');
        self::assertSame('failed', $this->val('SELECT payment_status FROM orders WHERE id = ?', [$o['id']]));
        OrderService::attachProof($uid, $o['id'], '2026/12/' . str_repeat('b', 32) . '.png', 'UTR124'); // replacement allowed
        [, $after] = OrderService::confirmPayment($o['id'], $admin, 'Verified in bank statement');
        self::assertSame(['paid', 'confirmed'], [$after['payment_status'], $after['order_status']]);
        self::assertNotNull($after['invoice_number']);
        try {
            OrderService::confirmPayment($o['id'], $admin, 'again');
            self::fail('Double confirmation');
        } catch (ApiException $e) {
            self::assertSame(409, $e->status);
        }
        // Stale transition → 409; invalid transition → 409.
        try {
            OrderService::transition($o['id'], 'pending', 'processing', $admin);
            self::fail('Stale accepted');
        } catch (ApiException $e) {
            self::assertSame('STALE_STATUS', $e->errorCode);
        }
        try {
            OrderService::transition($o['id'], 'confirmed', 'delivered', $admin);
            self::fail('Invalid transition accepted');
        } catch (ApiException $e) {
            self::assertSame('INVALID_TRANSITION', $e->errorCode);
        }
        OrderService::transition($o['id'], 'confirmed', 'processing', $admin);
        try {
            OrderService::transition($o['id'], 'processing', 'shipped', $admin, ['tracking_number' => '']);
            self::fail('Shipped without tracking');
        } catch (ApiException $e) {
            self::assertSame(422, $e->status);
        }
        OrderService::transition($o['id'], 'processing', 'shipped', $admin, ['courier_name' => 'Delhivery', 'tracking_number' => 'TRK1']);
        OrderService::transition($o['id'], 'shipped', 'delivered', $admin);
        try {
            OrderService::attachProof($uid, $o['id'], '2026/12/' . str_repeat('c', 32) . '.png', null);
            self::fail('Proof on terminal order');
        } catch (ApiException $e) {
            self::assertSame(409, $e->status);
        }
        $doc = InvoiceService::forCustomer($o['id'], $uid);
        self::assertSame('Tax Invoice', $doc['document_type']);
        self::assertSame('27ABCDE1234F1Z5', $doc['seller']['gstin']);
        // Ownership: other customer cannot read
        [$other] = $this->user();
        try {
            OrderService::detail($o['id'], $other);
            self::fail('Foreign order readable');
        } catch (ApiException $e) {
            self::assertSame(404, $e->status);
        }
    }

    public function testCodDeliveryMarksPaidAndReceiptWithoutGstin(): void
    {
        $this->setSetting('seller_gstin', '');
        [$uid, $aid] = $this->user();
        $this->cart($uid, [1 => 1]);
        $o = $this->place($uid, ['address_id' => $aid, 'payment_method' => 'cod'])['data'];
        self::assertSame(['confirmed', 'pending'], [$o['order_status'], $o['payment_status']]);
        self::assertSame('Order Receipt', $o['document_type']);
        self::assertStringStartsWith('MF/RCPT/', $o['invoice_number']);
        $admin = $this->admin();
        OrderService::transition($o['id'], 'confirmed', 'processing', $admin);
        OrderService::transition($o['id'], 'processing', 'shipped', $admin, ['tracking_number' => 'T-9']);
        [, $a] = OrderService::transition($o['id'], 'shipped', 'delivered', $admin);
        self::assertSame('paid', $a['payment_status']);
        $this->setSetting('seller_gstin', '27ABCDE1234F1Z5');
    }

    public function testAdminCancelOfPaidUpiRefundsToWallet(): void
    {
        [$uid, $aid] = $this->user();
        $this->cart($uid, [1 => 1]);
        $o = $this->place($uid, ['address_id' => $aid, 'payment_method' => 'upi'])['data'];
        $admin = $this->admin();
        OrderService::confirmPayment($o['id'], $admin, 'Verified offline payment', true);
        self::assertSame(1, (int) $this->val('SELECT manual_override_used FROM orders WHERE id = ?', [$o['id']]));
        OrderService::transition($o['id'], 'confirmed', 'processing', $admin);
        [, $a] = OrderService::transition($o['id'], 'processing', 'cancelled', $admin, ['reason' => 'Out of stock at warehouse']);
        self::assertSame('refunded', $a['payment_status']);
        self::assertSame(Money::toPaise($o['final_amount']), Money::toPaise($this->val('SELECT wallet_balance FROM users WHERE id = ?', [$uid])));
    }
}
