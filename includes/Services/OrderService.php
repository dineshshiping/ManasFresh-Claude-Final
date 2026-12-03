<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Database;
use ManasFresh\Core\Money;
use ManasFresh\Core\Request;
use ManasFresh\Core\Settings;
use ManasFresh\Core\Time;
use ManasFresh\Core\Validator;

/**
 * Quote, order placement, payment proof, payment confirmation, status transitions and cancellation.
 * Client-sent prices, totals, taxes, discounts, shipping and payment status are never trusted.
 */
final class OrderService
{
    public const PAYMENT_METHODS = ['wallet', 'upi', 'bank_transfer', 'cod'];
    public const TRANSITIONS = [
        'pending' => ['confirmed', 'cancelled'],
        'confirmed' => ['processing', 'cancelled'],
        'processing' => ['shipped', 'cancelled'],
        'shipped' => ['delivered'],
        'delivered' => [],
        'cancelled' => [],
    ];
    public const CUSTOMER_CANCELLABLE = ['pending', 'confirmed'];
    public const TERMINAL = ['delivered', 'cancelled'];
    private const FORBIDDEN_CLIENT_FIELDS = ['discount', 'discount_amount', 'coupon', 'coupon_code', 'total', 'subtotal', 'final_amount', 'price', 'prices', 'tax', 'tax_amount', 'shipping', 'shipping_cost', 'payment_status', 'order_status', 'items'];

    // ---- Quote --------------------------------------------------------------------------

    public static function validateCheckoutInput(array $input, bool $forPlacement): array
    {
        foreach (self::FORBIDDEN_CLIENT_FIELDS as $f) {
            if (array_key_exists($f, $input)) {
                throw ApiException::validation([$f => str_contains($f, 'discount') || str_contains($f, 'coupon')
                    ? 'Discounts are not supported in this version.'
                    : 'Totals, prices and statuses are calculated by the server and cannot be sent.']);
            }
        }
        $allowed = $forPlacement ? ['address_id', 'payment_method', 'notes'] : ['address_id', 'payment_method', 'pincode', 'state'];
        $v = Validator::make($input)->only($allowed)
            ->int('address_id', $forPlacement, 1, PHP_INT_MAX, 'Address')
            ->enum('payment_method', self::PAYMENT_METHODS, $forPlacement, null, 'Payment method');
        if ($forPlacement) {
            $v->string('notes', false, 500, 0, null, 'Notes');
        } else {
            $v->pincode('pincode', false)->string('state', false, 120, 2, null, 'State');
        }
        $d = $v->validated();
        if (!$forPlacement && $d['address_id'] === null && ($d['pincode'] ?? null) === null) {
            throw ApiException::validation(['address_id' => 'Choose a delivery address or enter a pincode.']);
        }
        return $d;
    }

    /** Authoritative quote for the current cart (no locks, no writes). */
    public static function quote(int $userId, array $input): array
    {
        $d = self::validateCheckoutInput($input, false);
        if ($d['address_id'] !== null) {
            $address = AddressService::owned($userId, $d['address_id']);
        } else {
            $address = ['pincode' => $d['pincode'], 'state' => $d['state'] ?? ''];
        }
        $rows = Database::all(
            'SELECT c.id AS cart_id, c.quantity, p.* FROM cart c JOIN products p ON p.id = c.product_id WHERE c.user_id = ? ORDER BY p.id ASC',
            [$userId]
        );
        if ($rows === []) {
            throw ApiException::unprocessable('CART_EMPTY', 'Your cart is empty.');
        }
        foreach ($rows as $r) {
            self::assertPurchasable($r, (int) $r['quantity']);
        }
        $user = UserService::find($userId);
        $method = $d['payment_method'] ?? self::defaultPrepaidMethod();
        $calc = self::calculate($rows, $address, $method);
        $calc['available_payment_methods'] = self::paymentAvailability($calc, $address, Money::toPaise($user['wallet_balance']));
        $calc['wallet_balance'] = Money::normalize($user['wallet_balance']);
        return self::presentCalculation($calc);
    }

    private static function defaultPrepaidMethod(): string
    {
        foreach (Settings::enabledPaymentMethods() as $m) {
            if ($m !== 'cod') {
                return $m;
            }
        }
        return 'upi';
    }

    private static function assertPurchasable(array $product, int $qty): void
    {
        if ($product['status'] !== 'active') {
            throw ApiException::conflict('PRODUCT_UNAVAILABLE', '"' . $product['name'] . '" is no longer available. Remove it from your cart.');
        }
        if ((int) $product['stock'] < $qty) {
            throw ApiException::conflict('INSUFFICIENT_STOCK', (int) $product['stock'] > 0
                ? 'Only ' . (int) $product['stock'] . ' of "' . $product['name'] . '" left in stock.'
                : '"' . $product['name'] . '" is out of stock.');
        }
    }

    /**
     * Core arithmetic shared by quote and placement. All values in paise.
     * @param array<int,array> $rows product rows with 'quantity'
     */
    public static function calculate(array $rows, array $address, string $method): array
    {
        $gstEnabled = Settings::bool('gst_enabled', true);
        $sellerState = (string) Settings::get('seller_state', '');
        $intra = GstCalculator::sameState($sellerState, $address['state'] ?? '');
        $lines = [];
        foreach ($rows as $r) {
            $qty = (int) $r['quantity'];
            $unit = Money::toPaise($r['sale_price'] ?? $r['price']);
            $bp = Money::percentToBasisPoints($r['gst_percent']);
            $l = GstCalculator::line($unit, $qty, $bp, $gstEnabled);
            $lines[] = [
                'product_id' => (int) $r['id'], 'name' => $r['name'], 'sku' => $r['sku'], 'hsn_code' => $r['hsn_code'],
                'quantity' => $qty, 'unit' => $unit, 'gst_percent' => Money::normalize($gstEnabled ? $r['gst_percent'] : '0'),
                'gross' => $l['gross'], 'taxable' => $l['taxable'], 'tax' => $l['tax'],
                'weight' => (string) $r['weight'], 'length' => (string) $r['length'], 'width' => (string) $r['width'], 'height' => (string) $r['height'],
                'cart_id' => isset($r['cart_id']) ? (int) $r['cart_id'] : null,
            ];
        }
        $split = GstCalculator::split($lines, $intra);
        foreach ($lines as $i => &$l) {
            $l += $split['lines'][$i];
        }
        unset($l);
        $subtotal = array_sum(array_column($lines, 'gross'));
        $taxable = array_sum(array_column($lines, 'taxable'));
        $tax = array_sum(array_column($lines, 'tax'));
        $shipping = ShippingService::quote($lines, (string) $address['pincode'], $method);
        $final = $subtotal + $shipping['_total_paise'];
        if ($subtotal !== $taxable + $tax || $tax !== $split['cgst'] + $split['sgst'] + $split['igst']) {
            throw new \LogicException('Tax reconciliation failed.');
        }
        return [
            'lines' => $lines, 'subtotal' => $subtotal, 'taxable' => $taxable, 'tax' => $tax,
            'cgst' => $split['cgst'], 'sgst' => $split['sgst'], 'igst' => $split['igst'], 'discount' => 0,
            'shipping' => $shipping, 'shipping_cost' => $shipping['_total_paise'], 'final' => $final,
            'payment_method' => $method, 'intra_state' => $intra, 'place_of_supply' => $address['state'] ?? null,
            'pincode' => (string) $address['pincode'],
        ];
    }

    private static function paymentAvailability(array $calc, array $address, int $walletBalance): array
    {
        $enabled = Settings::enabledPaymentMethods();
        $out = [];
        foreach (self::PAYMENT_METHODS as $m) {
            $available = in_array($m, $enabled, true);
            $reason = $available ? null : 'Not offered by the store.';
            if ($available && $m === 'cod' && !$calc['shipping']['cod_available']) {
                $available = false;
                $reason = 'Cash on delivery is not available for this pincode.';
            }
            $item = ['method' => $m, 'available' => $available, 'reason' => $reason];
            if ($m === 'cod' && $available) {
                try {
                    $codShip = ShippingService::quote($calc['lines'], $calc['pincode'], 'cod');
                    $item['shipping_cost'] = $codShip['shipping_total'];
                    $item['final_amount'] = Money::fromPaise($calc['subtotal'] + $codShip['_total_paise']);
                } catch (ApiException $e) {
                    $item['available'] = false;
                    $item['reason'] = $e->getMessage();
                }
            } elseif ($available) {
                $prepaid = $calc['payment_method'] === 'cod' ? ShippingService::quote($calc['lines'], $calc['pincode'], 'upi') : $calc['shipping'];
                $item['shipping_cost'] = $prepaid['shipping_total'];
                $item['final_amount'] = Money::fromPaise($calc['subtotal'] + $prepaid['_total_paise']);
                if ($m === 'wallet' && $walletBalance < $calc['subtotal'] + $prepaid['_total_paise']) {
                    $item['available'] = false;
                    $item['reason'] = 'Insufficient wallet balance.';
                }
            }
            $out[] = $item;
        }
        return $out;
    }

    private static function presentCalculation(array $c): array
    {
        $ship = $c['shipping'];
        unset($ship['_total_paise'], $ship['_actual_g'], $ship['_chargeable_g']);
        return [
            'items' => array_map(static fn ($l) => [
                'product_id' => $l['product_id'], 'name' => $l['name'], 'sku' => $l['sku'], 'hsn_code' => $l['hsn_code'],
                'quantity' => $l['quantity'], 'unit_price' => Money::fromPaise($l['unit']), 'gst_percent' => $l['gst_percent'],
                'line_total' => Money::fromPaise($l['gross']), 'taxable_amount' => Money::fromPaise($l['taxable']),
                'tax_amount' => Money::fromPaise($l['tax']), 'cgst_amount' => Money::fromPaise($l['cgst']),
                'sgst_amount' => Money::fromPaise($l['sgst']), 'igst_amount' => Money::fromPaise($l['igst']),
            ], $c['lines']),
            'subtotal' => Money::fromPaise($c['subtotal']),
            'discount_amount' => '0.00',
            'taxable_amount' => Money::fromPaise($c['taxable']),
            'tax_amount' => Money::fromPaise($c['tax']),
            'cgst_amount' => Money::fromPaise($c['cgst']),
            'sgst_amount' => Money::fromPaise($c['sgst']),
            'igst_amount' => Money::fromPaise($c['igst']),
            'tax_type' => $c['tax'] === 0 ? 'none' : ($c['intra_state'] ? 'cgst_sgst' : 'igst'),
            'shipping' => $ship,
            'shipping_cost' => Money::fromPaise($c['shipping_cost']),
            'final_amount' => Money::fromPaise($c['final']),
            'payment_method' => $c['payment_method'],
            'place_of_supply' => $c['place_of_supply'],
            'available_payment_methods' => $c['available_payment_methods'] ?? [],
            'wallet_balance' => $c['wallet_balance'] ?? null,
            'prices_include_gst' => true,
            'shipping_taxable' => false,
        ];
    }

    // ---- Placement ----------------------------------------------------------------------

    /**
     * Places an order atomically. Must be called with the SHA-256 idempotency key hash.
     * Lock order: user row → product rows (ascending id) → cart rows.
     */
    public static function place(int $userId, array $input, string $idempotencyKeyHash): array
    {
        $d = self::validateCheckoutInput($input, true);
        $method = $d['payment_method'];
        if (!in_array($method, Settings::enabledPaymentMethods(), true)) {
            throw ApiException::unprocessable('PAYMENT_METHOD_UNAVAILABLE', 'This payment method is not available.');
        }
        return Database::transaction(static function () use ($userId, $d, $method, $idempotencyKeyHash): array {
            $user = Database::one('SELECT * FROM users WHERE id = ? FOR UPDATE', [$userId]);
            if ($user === null) {
                throw ApiException::unauthorized();
            }
            UserService::assertActive($user);
            $address = AddressService::owned($userId, (int) $d['address_id']);

            $cart = Database::all('SELECT id, product_id, quantity FROM cart WHERE user_id = ? ORDER BY product_id ASC FOR UPDATE', [$userId]);
            if ($cart === []) {
                throw ApiException::unprocessable('CART_EMPTY', 'Your cart is empty.');
            }
            $ids = array_map(static fn ($c) => (int) $c['product_id'], $cart);
            sort($ids);
            $products = Database::all('SELECT * FROM products WHERE id IN (' . Database::placeholders(count($ids)) . ') ORDER BY id ASC FOR UPDATE', $ids);
            $byId = [];
            foreach ($products as $p) {
                $byId[(int) $p['id']] = $p;
            }
            $rows = [];
            foreach ($cart as $c) {
                $p = $byId[(int) $c['product_id']] ?? null;
                if ($p === null) {
                    throw ApiException::conflict('PRODUCT_UNAVAILABLE', 'A product in your cart is no longer available.');
                }
                self::assertPurchasable($p, (int) $c['quantity']);
                $rows[] = $p + ['quantity' => (int) $c['quantity'], 'cart_id' => (int) $c['id']];
            }

            $calc = self::calculate($rows, $address, $method);
            if ($method === 'wallet' && Money::toPaise($user['wallet_balance']) < $calc['final']) {
                throw ApiException::unprocessable('INSUFFICIENT_WALLET_BALANCE', 'Your wallet balance is not sufficient for this order.');
            }

            [$paymentStatus, $orderStatus] = match ($method) {
                'wallet' => ['paid', 'confirmed'],
                'cod' => ['pending', 'confirmed'],
                default => ['pending', 'pending'],
            };
            $snapshot = json_encode([
                'name' => $address['name'], 'phone' => $address['phone'], 'address_line1' => $address['address_line1'],
                'address_line2' => $address['address_line2'], 'landmark' => $address['landmark'], 'city' => $address['city'],
                'state' => $address['state'], 'pincode' => $address['pincode'], 'country' => $address['country'],
                'address_type' => $address['address_type'],
            ], JSON_UNESCAPED_UNICODE);

            $orderId = null;
            for ($try = 0; $try < 5 && $orderId === null; $try++) {
                $number = 'MF' . gmdate('ymd') . strtoupper(bin2hex(random_bytes(3)));
                try {
                    $orderId = Database::insert(
                        'INSERT INTO orders (order_number, user_id, idempotency_key, subtotal, shipping_cost, discount_amount, taxable_amount, tax_amount, cgst_amount, sgst_amount, igst_amount, final_amount,
                                             total_weight_kg, chargeable_weight_kg, shipping_address, shipping_pincode, shipping_zone_id, shipping_zone_name, payment_method, payment_status, order_status,
                                             paid_at, confirmed_at, courier_name, notes, place_of_supply)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                        [
                            $number, $userId, $idempotencyKeyHash, Money::fromPaise($calc['subtotal']), Money::fromPaise($calc['shipping_cost']), '0.00',
                            Money::fromPaise($calc['taxable']), Money::fromPaise($calc['tax']), Money::fromPaise($calc['cgst']), Money::fromPaise($calc['sgst']),
                            Money::fromPaise($calc['igst']), Money::fromPaise($calc['final']),
                            ShippingService::gramsToKg($calc['shipping']['_actual_g']), ShippingService::gramsToKg($calc['shipping']['_chargeable_g']),
                            $snapshot, $address['pincode'], $calc['shipping']['zone_id'], $calc['shipping']['zone_name'], $method, $paymentStatus, $orderStatus,
                            $paymentStatus === 'paid' ? Time::utcNow() : null, $orderStatus === 'confirmed' ? Time::utcNow() : null,
                            $calc['shipping']['courier_name'], $d['notes'], $address['state'],
                        ]
                    );
                } catch (\PDOException $e) {
                    if (Database::isDuplicate($e) && str_contains($e->getMessage(), 'uniq_orders_order_number')) {
                        continue;
                    }
                    if (Database::isDuplicate($e) && str_contains($e->getMessage(), 'uniq_orders_user_idempotency')) {
                        throw ApiException::conflict('DUPLICATE_ORDER', 'This order was already placed.');
                    }
                    throw $e;
                }
            }
            if ($orderId === null) {
                throw new \RuntimeException('Could not allocate an order number.');
            }

            foreach ($calc['lines'] as $l) {
                Database::insert(
                    'INSERT INTO order_items (order_id, product_id, product_name, product_sku, product_hsn_code, product_weight, product_length, product_width, product_height, quantity, unit_price, gst_percent,
                                              discount_amount, taxable_amount, tax_amount, cgst_amount, sgst_amount, igst_amount, total)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        $orderId, $l['product_id'], $l['name'], $l['sku'], $l['hsn_code'], $l['weight'], $l['length'], $l['width'], $l['height'], $l['quantity'],
                        Money::fromPaise($l['unit']), $l['gst_percent'], '0.00', Money::fromPaise($l['taxable']), Money::fromPaise($l['tax']),
                        Money::fromPaise($l['cgst']), Money::fromPaise($l['sgst']), Money::fromPaise($l['igst']), Money::fromPaise($l['gross']),
                    ]
                );
                $n = Database::exec('UPDATE products SET stock = stock - ? WHERE id = ? AND stock >= ?', [$l['quantity'], $l['product_id'], $l['quantity']]);
                if ($n !== 1) {
                    throw ApiException::conflict('INSUFFICIENT_STOCK', '"' . $l['name'] . '" just went out of stock.');
                }
            }
            self::log($orderId, 'order_status', null, $orderStatus, 'Order placed via ' . $method);
            self::log($orderId, 'payment_status', null, $paymentStatus, null);

            if ($method === 'wallet') {
                WalletService::apply($userId, 'debit', $calc['final'], WalletService::operationKey('order_payment:' . $orderId),
                    'Payment for order ' . $number, ['order_id' => $orderId, 'reference_type' => 'order', 'reference_id' => $number]);
                self::log($orderId, 'wallet', null, 'debited', 'Wallet debited ' . Money::fromPaise($calc['final']));
            }
            if ($orderStatus === 'confirmed') {
                self::finalizeDocument($orderId);
            }

            // Remove only the purchased rows/quantities captured in the snapshot above.
            foreach ($cart as $c) {
                Database::exec('DELETE FROM cart WHERE id = ? AND user_id = ? AND quantity <= ?', [(int) $c['id'], $userId, (int) $c['quantity']]);
                Database::exec('UPDATE cart SET quantity = quantity - ? WHERE id = ? AND user_id = ? AND quantity > ?', [(int) $c['quantity'], (int) $c['id'], $userId, (int) $c['quantity']]);
            }
            self::assertReconciled($orderId);
            return self::detail($orderId, $userId);
        }, 4);
    }

    /** Snapshots seller legal name, GSTIN and a unique server-generated invoice/receipt number. */
    private static function finalizeDocument(int $orderId): void
    {
        $o = Database::one('SELECT id, invoice_number, created_at FROM orders WHERE id = ?', [$orderId]);
        if ($o === null || $o['invoice_number'] !== null) {
            return;
        }
        $gstin = strtoupper(trim((string) Settings::get('seller_gstin', '')));
        $gstin = ($gstin !== '' && GstCalculator::isValidGstin($gstin)) ? $gstin : null;
        $prefix = $gstin !== null ? 'INV' : 'RCPT';
        $number = sprintf('MF/%s/%s/%07d', $prefix, gmdate('Y'), $orderId);
        Database::exec(
            'UPDATE orders SET invoice_number = ?, invoice_date = UTC_TIMESTAMP(), seller_legal_name = ?, seller_gstin = ? WHERE id = ? AND invoice_number IS NULL',
            [$number, Settings::get('seller_legal_name') ?: Settings::get('site_name', 'ManasFresh'), $gstin, $orderId]
        );
    }

    /** Verifies stored order totals equal the sum of their items (exact paise). */
    public static function assertReconciled(int $orderId): void
    {
        $o = Database::one('SELECT * FROM orders WHERE id = ?', [$orderId]);
        $s = Database::one('SELECT SUM(total) t, SUM(taxable_amount) ta, SUM(tax_amount) tx, SUM(cgst_amount) c, SUM(sgst_amount) s, SUM(igst_amount) i FROM order_items WHERE order_id = ?', [$orderId]);
        $ok = Money::toPaise($o['subtotal']) === Money::toPaise($s['t'])
            && Money::toPaise($o['taxable_amount']) === Money::toPaise($s['ta'])
            && Money::toPaise($o['tax_amount']) === Money::toPaise($s['tx'])
            && Money::toPaise($o['cgst_amount']) === Money::toPaise($s['c'])
            && Money::toPaise($o['sgst_amount']) === Money::toPaise($s['s'])
            && Money::toPaise($o['igst_amount']) === Money::toPaise($s['i'])
            && Money::toPaise($o['subtotal']) === Money::toPaise($o['taxable_amount']) + Money::toPaise($o['tax_amount'])
            && Money::toPaise($o['final_amount']) === Money::toPaise($o['subtotal']) + Money::toPaise($o['shipping_cost']) - Money::toPaise($o['discount_amount']);
        if (!$ok) {
            throw new \LogicException('Order totals do not reconcile for order ' . $orderId);
        }
    }

    public static function log(int $orderId, string $type, ?string $old, string $new, ?string $reason, ?array $admin = null, bool $manual = false): void
    {
        Database::insert(
            'INSERT INTO order_status_logs (order_id, admin_id, admin_name, status_type, old_status, new_status, reason, is_manual_override, ip_address) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$orderId, $admin['id'] ?? null, $admin['name'] ?? null, $type, $old, $new, $reason !== null ? mb_substr($reason, 0, 2000) : null, $manual ? 1 : 0, substr(Request::clientIp(), 0, 45)]
        );
    }

    // ---- Read models --------------------------------------------------------------------

    public static function ownedOrder(int $orderId, int $userId): array
    {
        $o = Database::one('SELECT * FROM orders WHERE id = ? AND user_id = ?', [$orderId, $userId]);
        if ($o === null) {
            throw ApiException::notFound('Order not found.', 'ORDER_NOT_FOUND');
        }
        return $o;
    }

    public static function detail(int $orderId, ?int $userId = null): array
    {
        $o = $userId !== null ? self::ownedOrder($orderId, $userId) : Database::one('SELECT * FROM orders WHERE id = ?', [$orderId]);
        if ($o === null) {
            throw ApiException::notFound('Order not found.', 'ORDER_NOT_FOUND');
        }
        $items = Database::all('SELECT * FROM order_items WHERE order_id = ? ORDER BY id ASC', [$orderId]);
        $logs = Database::all("SELECT status_type, old_status, new_status, reason, created_at FROM order_status_logs WHERE order_id = ? AND status_type IN ('order_status','payment_status','shipping') ORDER BY id ASC", [$orderId]);
        return self::present($o, $items, $logs);
    }

    public static function present(array $o, array $items = [], array $logs = []): array
    {
        $address = json_decode((string) $o['shipping_address'], true) ?: [];
        $canUploadProof = in_array($o['payment_method'], ['upi', 'bank_transfer'], true)
            && !in_array($o['order_status'], self::TERMINAL, true)
            && in_array($o['payment_status'], ['pending', 'failed', 'proof_uploaded'], true);
        $out = [
            'id' => (int) $o['id'],
            'order_number' => $o['order_number'],
            'order_status' => $o['order_status'],
            'payment_method' => $o['payment_method'],
            'payment_status' => $o['payment_status'],
            'subtotal' => Money::normalize($o['subtotal']),
            'shipping_cost' => Money::normalize($o['shipping_cost']),
            'discount_amount' => Money::normalize($o['discount_amount']),
            'taxable_amount' => Money::normalize($o['taxable_amount']),
            'tax_amount' => Money::normalize($o['tax_amount']),
            'cgst_amount' => Money::normalize($o['cgst_amount']),
            'sgst_amount' => Money::normalize($o['sgst_amount']),
            'igst_amount' => Money::normalize($o['igst_amount']),
            'final_amount' => Money::normalize($o['final_amount']),
            'total_weight_kg' => $o['total_weight_kg'],
            'chargeable_weight_kg' => $o['chargeable_weight_kg'],
            'shipping_address' => $address,
            'shipping_pincode' => $o['shipping_pincode'],
            'shipping_zone_name' => $o['shipping_zone_name'],
            'courier_name' => $o['courier_name'],
            'tracking_number' => $o['tracking_number'],
            'notes' => $o['notes'],
            'cancel_reason' => $o['cancel_reason'],
            'bank_reference' => $o['bank_reference'],
            'has_payment_proof' => $o['payment_proof'] !== null,
            'can_upload_proof' => $canUploadProof,
            'can_cancel' => in_array($o['order_status'], self::CUSTOMER_CANCELLABLE, true),
            'invoice_number' => $o['invoice_number'],
            'document_type' => $o['invoice_number'] === null ? null : ($o['seller_gstin'] ? 'Tax Invoice' : 'Order Receipt'),
            'created_at' => Time::iso($o['created_at']),
            'paid_at' => Time::iso($o['paid_at']),
            'confirmed_at' => Time::iso($o['confirmed_at']),
            'shipped_at' => Time::iso($o['shipped_at']),
            'delivered_at' => Time::iso($o['delivered_at']),
            'cancelled_at' => Time::iso($o['cancelled_at']),
            'item_count' => isset($o['item_count']) ? (int) $o['item_count'] : count($items),
        ];
        if ($items !== []) {
            $out['items'] = array_map(static fn ($i) => [
                'product_id' => $i['product_id'] !== null ? (int) $i['product_id'] : null,
                'name' => $i['product_name'], 'sku' => $i['product_sku'], 'hsn_code' => $i['product_hsn_code'],
                'quantity' => (int) $i['quantity'], 'unit_price' => Money::normalize($i['unit_price']),
                'gst_percent' => Money::normalize($i['gst_percent']), 'taxable_amount' => Money::normalize($i['taxable_amount']),
                'tax_amount' => Money::normalize($i['tax_amount']), 'cgst_amount' => Money::normalize($i['cgst_amount']),
                'sgst_amount' => Money::normalize($i['sgst_amount']), 'igst_amount' => Money::normalize($i['igst_amount']),
                'total' => Money::normalize($i['total']),
            ], $items);
            $out['status_history'] = array_map(static fn ($l) => [
                'type' => $l['status_type'], 'from' => $l['old_status'], 'to' => $l['new_status'],
                'note' => $l['reason'], 'at' => Time::iso($l['created_at']),
            ], $logs);
            $out['payment_instructions'] = $canUploadProof ? self::paymentInstructions($o['payment_method']) : null;
        }
        return $out;
    }

    /** Bank/UPI details shown to signed-in customers who need to pay. */
    public static function paymentInstructions(?string $method = null): array
    {
        $out = [];
        if (($method === null || $method === 'upi') && in_array('upi', Settings::enabledPaymentMethods(), true)) {
            $out['upi'] = ['upi_id' => Settings::get('upi_id'), 'upi_number' => Settings::get('upi_number') ?: null];
        }
        if (($method === null || $method === 'bank_transfer') && in_array('bank_transfer', Settings::enabledPaymentMethods(), true)) {
            $out['bank_transfer'] = [
                'bank_name' => Settings::get('bank_name'), 'account_name' => Settings::get('bank_account_name'),
                'account_number' => Settings::get('bank_account_number'), 'ifsc' => Settings::get('bank_ifsc'),
            ];
        }
        return $out;
    }

    public static function listForUser(int $userId, int $page, int $pageSize, ?string $status = null): array
    {
        $where = 'o.user_id = ?';
        $params = [$userId];
        if ($status !== null) {
            $where .= ' AND o.order_status = ?';
            $params[] = $status;
        }
        $total = (int) Database::value("SELECT COUNT(*) FROM orders o WHERE $where", $params);
        $rows = Database::all(
            "SELECT o.*, (SELECT COALESCE(SUM(quantity),0) FROM order_items i WHERE i.order_id = o.id) AS item_count FROM orders o WHERE $where ORDER BY o.created_at DESC, o.id DESC LIMIT ? OFFSET ?",
            [...$params, $pageSize, ($page - 1) * $pageSize]
        );
        return [
            'items' => array_map(static fn ($o) => self::present($o), $rows),
            'page' => $page, 'page_size' => $pageSize, 'total' => $total, 'total_pages' => (int) ceil($total / $pageSize),
        ];
    }

    // ---- Payment proof ------------------------------------------------------------------

    public static function attachProof(int $userId, int $orderId, string $proofPath, ?string $reference): array
    {
        $old = null;
        $result = Database::transaction(static function () use ($userId, $orderId, $proofPath, $reference, &$old): array {
            $o = Database::one('SELECT * FROM orders WHERE id = ? AND user_id = ? FOR UPDATE', [$orderId, $userId]);
            if ($o === null) {
                throw ApiException::notFound('Order not found.', 'ORDER_NOT_FOUND');
            }
            if (!in_array($o['payment_method'], ['upi', 'bank_transfer'], true)) {
                throw ApiException::unprocessable('PROOF_NOT_APPLICABLE', 'Payment proof is only needed for UPI or bank transfer orders.');
            }
            if (in_array($o['order_status'], self::TERMINAL, true)) {
                throw ApiException::conflict('ORDER_CLOSED', 'This order is closed.');
            }
            if (!in_array($o['payment_status'], ['pending', 'failed', 'proof_uploaded'], true)) {
                throw ApiException::conflict('PAYMENT_ALREADY_CONFIRMED', 'Payment for this order is already confirmed.');
            }
            $old = $o['payment_proof'];
            Database::exec("UPDATE orders SET payment_status = 'proof_uploaded', payment_proof = ?, proof_uploaded_at = UTC_TIMESTAMP(), bank_reference = ? WHERE id = ?",
                [$proofPath, $reference, $orderId]);
            self::log($orderId, 'payment_status', $o['payment_status'], 'proof_uploaded', $old !== null ? 'Payment proof replaced by customer' : 'Payment proof uploaded by customer');
            return self::detail($orderId, $userId);
        });
        return $result;
    }

    // ---- Admin actions ------------------------------------------------------------------

    private static function lockOrder(int $orderId): array
    {
        $o = Database::one('SELECT * FROM orders WHERE id = ? FOR UPDATE', [$orderId]);
        if ($o === null) {
            throw ApiException::notFound('Order not found.', 'ORDER_NOT_FOUND');
        }
        return $o;
    }

    /** Admin confirms a UPI/bank payment (proof or manual override). Idempotent: second call → 409. */
    public static function confirmPayment(int $orderId, array $admin, ?string $note, bool $manualOverride = false): array
    {
        return Database::transaction(static function () use ($orderId, $admin, $note, $manualOverride): array {
            $o = self::lockOrder($orderId);
            if (!in_array($o['payment_method'], ['upi', 'bank_transfer'], true)) {
                throw ApiException::unprocessable('PROOF_NOT_APPLICABLE', 'Only UPI or bank transfer payments are confirmed manually.');
            }
            if ($o['payment_status'] === 'paid' || $o['payment_status'] === 'refunded') {
                throw ApiException::conflict('STALE_STATUS', 'Payment is already ' . $o['payment_status'] . '.');
            }
            if ($o['order_status'] === 'cancelled') {
                throw ApiException::conflict('ORDER_CLOSED', 'The order is cancelled.');
            }
            if ($o['payment_status'] !== 'proof_uploaded' && !$manualOverride) {
                throw ApiException::conflict('PROOF_REQUIRED', 'No payment proof uploaded. Use manual override with a reason if payment was verified another way.');
            }
            if ($manualOverride && mb_strlen(trim((string) $note)) < 5) {
                throw ApiException::validation(['note' => 'A reason of at least 5 characters is required for a manual override.']);
            }
            Database::exec("UPDATE orders SET payment_status = 'paid', paid_at = UTC_TIMESTAMP(), manual_override_used = manual_override_used OR ? WHERE id = ?", [$manualOverride ? 1 : 0, $orderId]);
            self::log($orderId, 'payment_status', $o['payment_status'], 'paid', $note ?: 'Payment confirmed', $admin, $manualOverride);
            if ($o['order_status'] === 'pending') {
                Database::exec("UPDATE orders SET order_status = 'confirmed', confirmed_at = UTC_TIMESTAMP() WHERE id = ?", [$orderId]);
                self::log($orderId, 'order_status', 'pending', 'confirmed', 'Confirmed after payment', $admin);
                self::finalizeDocument($orderId);
            }
            return [$o, Database::one('SELECT * FROM orders WHERE id = ?', [$orderId])];
        });
    }

    public static function rejectPayment(int $orderId, array $admin, string $reason): array
    {
        if (mb_strlen(trim($reason)) < 3) {
            throw ApiException::validation(['note' => 'Give a reason so the customer can upload a correct proof.']);
        }
        return Database::transaction(static function () use ($orderId, $admin, $reason): array {
            $o = self::lockOrder($orderId);
            if ($o['payment_status'] !== 'proof_uploaded') {
                throw ApiException::conflict('STALE_STATUS', 'There is no pending proof to reject.');
            }
            Database::exec("UPDATE orders SET payment_status = 'failed', admin_notes = CONCAT(COALESCE(admin_notes, ''), ?) WHERE id = ?",
                ["\n[" . gmdate('Y-m-d H:i') . ' UTC] Proof rejected: ' . $reason, $orderId]);
            self::log($orderId, 'payment_status', 'proof_uploaded', 'failed', 'Proof rejected: ' . $reason, $admin);
            return [$o, Database::one('SELECT * FROM orders WHERE id = ?', [$orderId])];
        });
    }

    /**
     * Admin order-status transition with optimistic stale check.
     * @param array{courier_name?:?string,tracking_number?:?string,reason?:?string} $extra
     */
    public static function transition(int $orderId, string $expected, string $to, array $admin, array $extra = []): array
    {
        if ($to === 'cancelled') {
            return self::cancel($orderId, null, $admin, (string) ($extra['reason'] ?? ''), $expected);
        }
        return Database::transaction(static function () use ($orderId, $expected, $to, $admin, $extra): array {
            $o = self::lockOrder($orderId);
            if ($o['order_status'] !== $expected) {
                throw ApiException::conflict('STALE_STATUS', 'The order status changed to "' . $o['order_status'] . '". Reload and try again.');
            }
            if (!in_array($to, self::TRANSITIONS[$o['order_status']] ?? [], true)) {
                throw ApiException::conflict('INVALID_TRANSITION', 'Cannot move an order from ' . $o['order_status'] . ' to ' . $to . '.');
            }
            $prepaidUnpaid = $o['payment_method'] !== 'cod' && $o['payment_status'] !== 'paid';
            if ($to === 'confirmed' && $prepaidUnpaid) {
                throw ApiException::conflict('PAYMENT_NOT_CONFIRMED', 'Confirm the payment before confirming this order.');
            }
            if (in_array($to, ['processing', 'shipped'], true) && $prepaidUnpaid) {
                throw ApiException::conflict('PAYMENT_NOT_CONFIRMED', 'Prepaid orders must be paid before fulfilment.');
            }
            $sets = ['order_status = ?'];
            $params = [$to];
            if ($to === 'confirmed') {
                $sets[] = 'confirmed_at = UTC_TIMESTAMP()';
            }
            if ($to === 'shipped') {
                $courier = trim((string) ($extra['courier_name'] ?? '')) ?: $o['courier_name'];
                $tracking = trim((string) ($extra['tracking_number'] ?? ''));
                if ($tracking === '' || mb_strlen($tracking) > 150) {
                    throw ApiException::validation(['tracking_number' => 'Tracking number is required to mark an order shipped.']);
                }
                $sets[] = 'shipped_at = UTC_TIMESTAMP()';
                $sets[] = 'courier_name = ?';
                $sets[] = 'tracking_number = ?';
                $params[] = mb_substr((string) $courier, 0, 150);
                $params[] = $tracking;
            }
            if ($to === 'delivered') {
                $sets[] = 'delivered_at = UTC_TIMESTAMP()';
            }
            $params[] = $orderId;
            $params[] = $expected;
            $n = Database::exec('UPDATE orders SET ' . implode(', ', $sets) . ' WHERE id = ? AND order_status = ?', $params);
            if ($n !== 1) {
                throw ApiException::conflict('STALE_STATUS', 'The order changed meanwhile. Reload and try again.');
            }
            self::log($orderId, 'order_status', $expected, $to, $extra['reason'] ?? null, $admin);
            if ($to === 'shipped') {
                self::log($orderId, 'shipping', null, 'shipped', 'Courier: ' . ($params[1] ?? '') . ', tracking: ' . ($params[2] ?? ''), $admin);
            }
            if ($to === 'confirmed') {
                self::finalizeDocument($orderId);
            }
            if ($to === 'delivered' && $o['payment_method'] === 'cod' && $o['payment_status'] === 'pending') {
                Database::exec("UPDATE orders SET payment_status = 'paid', paid_at = UTC_TIMESTAMP() WHERE id = ?", [$orderId]);
                self::log($orderId, 'payment_status', 'pending', 'paid', 'Cash collected on delivery', $admin);
            }
            return [$o, Database::one('SELECT * FROM orders WHERE id = ?', [$orderId])];
        });
    }

    /**
     * Cancels an order (customer or admin). Restores stock and refunds wallet/prepaid payments exactly once.
     * Lock order: order → user → products (ascending id).
     */
    public static function cancel(int $orderId, ?int $customerId, ?array $admin, string $reason, ?string $expected = null): array
    {
        $reason = trim($reason);
        if ($admin !== null && mb_strlen($reason) < 3) {
            throw ApiException::validation(['reason' => 'Give a cancellation reason.']);
        }
        if (mb_strlen($reason) > 1000) {
            throw ApiException::validation(['reason' => 'Reason is too long.']);
        }
        return Database::transaction(static function () use ($orderId, $customerId, $admin, $reason, $expected): array {
            $o = self::lockOrder($orderId);
            if ($customerId !== null && (int) $o['user_id'] !== $customerId) {
                throw ApiException::notFound('Order not found.', 'ORDER_NOT_FOUND');
            }
            if ($o['order_status'] === 'cancelled') {
                throw ApiException::conflict('ALREADY_CANCELLED', 'This order is already cancelled.');
            }
            if ($expected !== null && $o['order_status'] !== $expected) {
                throw ApiException::conflict('STALE_STATUS', 'The order status changed to "' . $o['order_status'] . '". Reload and try again.');
            }
            $allowed = $customerId !== null ? self::CUSTOMER_CANCELLABLE : ['pending', 'confirmed', 'processing'];
            if (!in_array($o['order_status'], $allowed, true)) {
                throw ApiException::conflict('INVALID_TRANSITION', 'This order can no longer be cancelled.');
            }
            Database::one('SELECT id FROM users WHERE id = ? FOR UPDATE', [(int) $o['user_id']]);
            $items = Database::all('SELECT product_id, quantity FROM order_items WHERE order_id = ? ORDER BY product_id ASC', [$orderId]);
            if ((int) $o['stock_restored'] === 0) {
                $pids = array_values(array_unique(array_filter(array_map(static fn ($i) => $i['product_id'] !== null ? (int) $i['product_id'] : null, $items))));
                sort($pids);
                if ($pids !== []) {
                    Database::all('SELECT id FROM products WHERE id IN (' . Database::placeholders(count($pids)) . ') ORDER BY id ASC FOR UPDATE', $pids);
                }
                foreach ($items as $i) {
                    if ($i['product_id'] !== null) {
                        Database::exec('UPDATE products SET stock = stock + ? WHERE id = ?', [(int) $i['quantity'], (int) $i['product_id']]);
                    }
                }
                Database::exec('UPDATE orders SET stock_restored = 1 WHERE id = ? AND stock_restored = 0', [$orderId]);
            }
            $newPayment = $o['payment_status'];
            if ($o['payment_status'] === 'paid' && $o['payment_method'] !== 'cod') {
                WalletService::apply((int) $o['user_id'], 'credit', Money::toPaise($o['final_amount']), WalletService::operationKey('order_refund:' . $orderId),
                    'Refund for cancelled order ' . $o['order_number'], ['order_id' => $orderId, 'reference_type' => 'refund', 'reference_id' => $o['order_number'], 'admin_id' => $admin['id'] ?? null]);
                $newPayment = 'refunded';
                self::log($orderId, 'wallet', null, 'refunded', 'Refunded ' . Money::normalize($o['final_amount']) . ' to wallet', $admin);
            }
            Database::exec("UPDATE orders SET order_status = 'cancelled', cancelled_at = UTC_TIMESTAMP(), cancel_reason = ?, payment_status = ? WHERE id = ?",
                [$reason !== '' ? $reason : ($customerId !== null ? 'Cancelled by customer' : 'Cancelled by admin'), $newPayment, $orderId]);
            self::log($orderId, 'order_status', $o['order_status'], 'cancelled', $reason ?: null, $admin);
            if ($newPayment !== $o['payment_status']) {
                self::log($orderId, 'payment_status', $o['payment_status'], $newPayment, null, $admin);
            }
            $after = Database::one('SELECT * FROM orders WHERE id = ?', [$orderId]);
            return $customerId !== null ? self::detail($orderId, $customerId) : [$o, $after];
        }, 4);
    }

    /** Manual shipping override on an unpaid, non-wallet order (audited manual override). */
    public static function overrideShipping(int $orderId, string $newShipping, string $reason, array $admin): array
    {
        if (mb_strlen(trim($reason)) < 5) {
            throw ApiException::validation(['reason' => 'A reason of at least 5 characters is required.']);
        }
        if (!preg_match('/^\d{1,8}(\.\d{1,2})?$/', $newShipping)) {
            throw ApiException::validation(['shipping_cost' => 'Enter a valid amount.']);
        }
        return Database::transaction(static function () use ($orderId, $newShipping, $reason, $admin): array {
            $o = self::lockOrder($orderId);
            if ($o['payment_method'] === 'wallet' || in_array($o['payment_status'], ['paid', 'refunded'], true) || !in_array($o['order_status'], ['pending', 'confirmed'], true)) {
                throw ApiException::conflict('OVERRIDE_NOT_ALLOWED', 'Shipping can only be overridden on unpaid pending/confirmed orders.');
            }
            $ship = Money::toPaise($newShipping);
            $final = Money::toPaise($o['subtotal']) + $ship - Money::toPaise($o['discount_amount']);
            Database::exec('UPDATE orders SET shipping_cost = ?, final_amount = ?, is_shipping_overridden = 1, manual_override_used = 1 WHERE id = ?',
                [Money::fromPaise($ship), Money::fromPaise($final), $orderId]);
            self::log($orderId, 'shipping', Money::normalize($o['shipping_cost']), Money::fromPaise($ship), 'Shipping override: ' . $reason, $admin, true);
            self::assertReconciled($orderId);
            return [$o, Database::one('SELECT * FROM orders WHERE id = ?', [$orderId])];
        });
    }

    public static function adminList(array $f, int $page, int $pageSize): array
    {
        $where = ['1=1'];
        $params = [];
        if (($f['q'] ?? '') !== '') {
            $like = '%' . addcslashes((string) $f['q'], '%_\\') . '%';
            $where[] = '(o.order_number LIKE ? OR u.phone LIKE ? OR u.name LIKE ? OR o.invoice_number LIKE ?)';
            array_push($params, $like, $like, $like, $like);
        }
        if (isset(self::TRANSITIONS[$f['order_status'] ?? ''])) {
            $where[] = 'o.order_status = ?';
            $params[] = $f['order_status'];
        }
        if (in_array($f['payment_status'] ?? '', ['pending', 'proof_uploaded', 'paid', 'failed', 'refunded'], true)) {
            $where[] = 'o.payment_status = ?';
            $params[] = $f['payment_status'];
        }
        if (in_array($f['payment_method'] ?? '', self::PAYMENT_METHODS, true)) {
            $where[] = 'o.payment_method = ?';
            $params[] = $f['payment_method'];
        }
        $w = implode(' AND ', $where);
        $total = (int) Database::value("SELECT COUNT(*) FROM orders o JOIN users u ON u.id = o.user_id WHERE $w", $params);
        $rows = Database::all("SELECT o.*, u.name AS customer_name, u.phone AS customer_phone FROM orders o JOIN users u ON u.id = o.user_id WHERE $w ORDER BY o.id DESC LIMIT ? OFFSET ?",
            [...$params, $pageSize, ($page - 1) * $pageSize]);
        return [$rows, $total];
    }
}
