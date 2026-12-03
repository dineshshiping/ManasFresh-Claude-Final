<?php

declare(strict_types=1);

namespace ManasFresh\Tests\Integration;

use ManasFresh\Core\Database;
use ManasFresh\Core\Settings;
use ManasFresh\Tests\Support\TestDb;
use PDO;
use PHPUnit\Framework\TestCase;

abstract class DbTestCase extends TestCase
{
    protected static array $env;
    protected static PDO $pdo;

    public static function setUpBeforeClass(): void
    {
        if (!TestDb::available()) {
            self::markTestSkipped('No MySQL/MariaDB test server (set MF_TEST_DB_*).');
        }
        $name = 'mf_test_' . strtolower((new \ReflectionClass(static::class))->getShortName());
        static::$env = TestDb::install($name);
        static::$pdo = static::$env['pdo'];
    }

    protected function setUp(): void
    {
        Database::setPdo(static::$pdo);
        putenv('MANASFRESH_PRIVATE_DIR=' . static::$env['private']);
        \ManasFresh\Core\Config::reset();
        Settings::clearCache();
    }

    protected function admin(): array
    {
        return static::$pdo->query('SELECT * FROM users WHERE id = ' . (int) static::$env['admin_id'])->fetch(PDO::FETCH_ASSOC);
    }

    protected function cart(int $userId, array $items): void
    {
        static::$pdo->prepare('DELETE FROM cart WHERE user_id = ?')->execute([$userId]);
        foreach ($items as $pid => $qty) {
            static::$pdo->prepare('INSERT INTO cart (user_id, product_id, quantity) VALUES (?, ?, ?)')->execute([$userId, $pid, $qty]);
        }
    }

    protected function val(string $sql, array $p = []): mixed
    {
        $st = static::$pdo->prepare($sql);
        $st->execute($p);
        return $st->fetchColumn();
    }

    protected function setSetting(string $k, string $v): void
    {
        static::$pdo->prepare('UPDATE settings SET setting_value = ? WHERE setting_key = ?')->execute([$v, $k]);
        Settings::clearCache();
    }
}
