<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Database;
use ManasFresh\Core\Money;
use ManasFresh\Core\Settings;

final class CartService
{
    public const MAX_LINE_QUANTITY = 100;
    public const MAX_LINES = 50;

    public static function get(int $userId): array
    {
        $rows = Database::all(
            'SELECT c.id AS cart_id, c.quantity, c.updated_at AS cart_updated_at, p.*, cat.name AS category_name, cat.slug AS category_slug
               FROM cart c JOIN products p ON p.id = c.product_id LEFT JOIN categories cat ON cat.id = p.category_id
              WHERE c.user_id = ? ORDER BY c.id ASC',
            [$userId]
        );
        $items = [];
        $subtotal = 0;
        $count = 0;
        $allAvailable = true;
        foreach ($rows as $r) {
            $unit = Money::toPaise($r['sale_price'] ?? $r['price']);
            $qty = (int) $r['quantity'];
            $available = $r['status'] === 'active' && (int) $r['stock'] >= $qty;
            $allAvailable = $allAvailable && $available;
            $line = $unit * $qty;
            if ($available) {
                $subtotal += $line;
            }
            $count += $qty;
            $items[] = [
                'cart_item_id' => (int) $r['cart_id'],
                'product' => CatalogService::presentProduct($r),
                'quantity' => $qty,
                'unit_price' => Money::fromPaise($unit),
                'line_total' => Money::fromPaise($line),
                'available' => $available,
                'issue' => $available ? null : ($r['status'] !== 'active' ? 'Product is no longer available.' : 'Only ' . (int) $r['stock'] . ' left in stock.'),
            ];
        }
        return [
            'items' => $items,
            'item_count' => $count,
            'subtotal' => Money::fromPaise($subtotal),
            'currency' => Settings::get('currency', 'INR'),
            'all_available' => $allAvailable,
            'prices_include_gst' => true,
        ];
    }

    public static function add(int $userId, int $productId, int $quantity): array
    {
        if ($quantity < 1 || $quantity > self::MAX_LINE_QUANTITY) {
            throw ApiException::validation(['quantity' => 'Quantity must be between 1 and ' . self::MAX_LINE_QUANTITY . '.']);
        }
        Database::transaction(static function () use ($userId, $productId, $quantity): void {
            $p = Database::one('SELECT id, status, stock FROM products WHERE id = ?', [$productId]);
            if ($p === null || $p['status'] !== 'active') {
                throw ApiException::notFound('Product not found.', 'PRODUCT_NOT_FOUND');
            }
            $existing = Database::one('SELECT id, quantity FROM cart WHERE user_id = ? AND product_id = ? FOR UPDATE', [$userId, $productId]);
            $newQty = ($existing ? (int) $existing['quantity'] : 0) + $quantity;
            if ($newQty > self::MAX_LINE_QUANTITY) {
                throw ApiException::validation(['quantity' => 'You can add at most ' . self::MAX_LINE_QUANTITY . ' of this item.']);
            }
            if ($newQty > (int) $p['stock']) {
                throw ApiException::conflict('INSUFFICIENT_STOCK', (int) $p['stock'] > 0 ? 'Only ' . (int) $p['stock'] . ' left in stock.' : 'This product is out of stock.');
            }
            if ($existing) {
                Database::exec('UPDATE cart SET quantity = ? WHERE id = ?', [$newQty, (int) $existing['id']]);
            } else {
                $lines = (int) Database::value('SELECT COUNT(*) FROM cart WHERE user_id = ?', [$userId]);
                if ($lines >= self::MAX_LINES) {
                    throw ApiException::unprocessable('CART_FULL', 'Your cart is full.');
                }
                Database::insert('INSERT INTO cart (user_id, product_id, quantity) VALUES (?, ?, ?)', [$userId, $productId, $newQty]);
            }
        });
        return self::get($userId);
    }

    public static function update(int $userId, int $productId, int $quantity): array
    {
        if ($quantity < 1 || $quantity > self::MAX_LINE_QUANTITY) {
            throw ApiException::validation(['quantity' => 'Quantity must be between 1 and ' . self::MAX_LINE_QUANTITY . '.']);
        }
        $row = Database::one('SELECT c.id, p.stock, p.status FROM cart c JOIN products p ON p.id = c.product_id WHERE c.user_id = ? AND c.product_id = ?', [$userId, $productId]);
        if ($row === null) {
            throw ApiException::notFound('This item is not in your cart.', 'CART_ITEM_NOT_FOUND');
        }
        if ($row['status'] !== 'active') {
            throw ApiException::conflict('PRODUCT_UNAVAILABLE', 'This product is no longer available.');
        }
        if ($quantity > (int) $row['stock']) {
            throw ApiException::conflict('INSUFFICIENT_STOCK', 'Only ' . (int) $row['stock'] . ' left in stock.');
        }
        Database::exec('UPDATE cart SET quantity = ? WHERE id = ?', [$quantity, (int) $row['id']]);
        return self::get($userId);
    }

    public static function remove(int $userId, int $productId): array
    {
        $n = Database::exec('DELETE FROM cart WHERE user_id = ? AND product_id = ?', [$userId, $productId]);
        if ($n === 0) {
            throw ApiException::notFound('This item is not in your cart.', 'CART_ITEM_NOT_FOUND');
        }
        return self::get($userId);
    }
}
