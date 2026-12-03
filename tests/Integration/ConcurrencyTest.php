<?php

declare(strict_types=1);

namespace ManasFresh\Tests\Integration;

use ManasFresh\Tests\Support\TestDb;

final class ConcurrencyTest extends DbTestCase
{
    public function testLastStockUnitHasExactlyOneWinner(): void
    {
        $workers = 8;
        $args = [];
        $start = microtime(true) + 1.5;
        for ($i = 0; $i < $workers; $i++) {
            $uid = TestDb::customer(static::$pdo, '+91981230' . str_pad((string) $i, 4, '0', STR_PAD_LEFT));
            $aid = TestDb::address(static::$pdo, $uid);
            $this->cart($uid, [4 => 1]); // product 4 has stock 1
            $args[] = [$uid, $aid, 'upi', 'race-' . $i . '-' . bin2hex(random_bytes(8)), $start];
        }
        $res = TestDb::parallel(MF_ROOT . '/tests/tools/order-worker.php', $args, ['MANASFRESH_PRIVATE_DIR' => static::$env['private']]);
        $decoded = array_map(static fn ($r) => json_decode($r['out'], true) ?? ['raw' => $r], $res);
        $wins = array_filter($decoded, static fn ($d) => ($d['ok'] ?? false) === true);
        $losses = array_filter($decoded, static fn ($d) => ($d['code'] ?? '') === 'INSUFFICIENT_STOCK');
        self::assertCount(1, $wins, json_encode($decoded));
        self::assertCount($workers - 1, $losses, json_encode($decoded));
        self::assertSame(0, (int) $this->val('SELECT stock FROM products WHERE id = 4'));
        self::assertSame(1, (int) $this->val('SELECT COALESCE(SUM(quantity),0) FROM order_items WHERE product_id = 4'));
    }

    public function testSameIdempotencyKeyInParallelCreatesOneOrderAndOneDebit(): void
    {
        $uid = TestDb::customer(static::$pdo, '+919812399999', '10000.00');
        $aid = TestDb::address(static::$pdo, $uid);
        $this->cart($uid, [1 => 1]);
        $stockBefore = (int) $this->val('SELECT stock FROM products WHERE id = 1');
        $start = microtime(true) + 1.5;
        $key = 'parallel-same-key-' . bin2hex(random_bytes(6));
        $res = TestDb::parallel(MF_ROOT . '/tests/tools/order-worker.php', array_fill(0, 6, [$uid, $aid, 'wallet', $key, $start]), ['MANASFRESH_PRIVATE_DIR' => static::$env['private']]);
        $decoded = array_map(static fn ($r) => json_decode($r['out'], true) ?? ['raw' => $r], $res);
        $ok = array_filter($decoded, static fn ($d) => ($d['ok'] ?? false) === true);
        self::assertCount(6, $ok, 'every caller receives the (replayed) success: ' . json_encode($decoded));
        self::assertCount(1, array_unique(array_column($ok, 'order_id')));
        self::assertCount(5, array_filter($ok, static fn ($d) => $d['replayed'] === true));
        self::assertSame(1, (int) $this->val('SELECT COUNT(*) FROM orders WHERE user_id = ?', [$uid]));
        self::assertSame(1, (int) $this->val("SELECT COUNT(*) FROM wallet_transactions WHERE user_id = ? AND type = 'debit'", [$uid]));
        self::assertSame($stockBefore - 1, (int) $this->val('SELECT stock FROM products WHERE id = 1'));
    }
}
