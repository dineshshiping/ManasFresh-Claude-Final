<?php

declare(strict_types=1);

namespace ManasFresh\Tests\Support;

use ManasFresh\Core\Config;
use ManasFresh\Core\Database;
use ManasFresh\Core\Settings;
use ManasFresh\Install\Installer;
use ManasFresh\Install\Migrator;
use PDO;

/**
 * Creates isolated, fully installed databases for integration tests.
 */
final class TestDb
{
    public static function serverConfig(): array
    {
        return [
            'host' => getenv('MF_TEST_DB_HOST') ?: '127.0.0.1',
            'port' => (int) (getenv('MF_TEST_DB_PORT') ?: 3306),
            'user' => getenv('MF_TEST_DB_USER') ?: 'root',
            'pass' => getenv('MF_TEST_DB_PASS') ?: '',
        ];
    }

    public static function available(): bool
    {
        try {
            Database::connect(self::serverConfig(), false);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    public static function createEmpty(string $name): array
    {
        $server = Database::connect(self::serverConfig(), false);
        $server->exec("DROP DATABASE IF EXISTS `$name`");
        $server->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        return self::serverConfig() + ['name' => $name];
    }

    public static function privateDir(string $name): string
    {
        $dir = dirname(__DIR__) . '/.artifacts/private-' . $name;
        if (is_dir($dir)) {
            self::rrmdir($dir);
        }
        mkdir($dir . '/payment-proofs', 0700, true);
        putenv('MANASFRESH_PRIVATE_DIR=' . $dir);
        Config::reset();
        return $dir;
    }

    /**
     * Fresh install: schema + seed + migrations, admin, development settings with dummy OTP 123456,
     * UPI/bank/COD/wallet enabled, two COD pincodes and test products.
     * @return array{db:array,pdo:PDO,admin_id:int,private:string}
     */
    public static function install(string $name, array $settingsOverride = []): array
    {
        $db = self::createEmpty($name);
        $priv = self::privateDir($name);
        $pdo = Database::connect($db);
        Database::setPdo($pdo);
        Installer::writeConfig($db, 'http://localhost:8099', 'development');
        (new Migrator($pdo, MF_ROOT . '/database'))->install();
        $errors = Installer::createAdmin($pdo, ['name' => 'Test Admin', 'email' => 'admin@example.test', 'phone' => '+919000000001', 'password' => 'TestAdminPass123', 'password_confirm' => 'TestAdminPass123']);
        if ($errors !== []) {
            throw new \RuntimeException('Admin creation failed: ' . json_encode($errors));
        }
        $errors = Installer::saveStoreSettings($pdo, array_merge([
            'base_url' => 'http://localhost:8099', 'app_env' => 'development', 'timezone' => 'Asia/Kolkata', 'site_name' => 'ManasFresh Test',
            'seller_legal_name' => 'ManasFresh Test Pvt Ltd', 'seller_state' => 'Maharashtra', 'seller_gstin' => '27ABCDE1234F1Z5',
            'otp_mode' => 'dummy', 'dummy_otp' => '123456', 'wallet_enabled' => '1', 'upi_enabled' => '1', 'upi_id' => 'shop@okbank',
            'bank_enabled' => '1', 'bank_name' => 'Test Bank', 'bank_account_name' => 'ManasFresh', 'bank_account_number' => '123456789012', 'bank_ifsc' => 'HDFC0001234',
            'cod_enabled' => '1', 'starter_pincodes' => "411001,1,1,Pune,Maharashtra\n560001,2,1,Bengaluru,Karnataka\n110001,2,0,Delhi,Delhi",
        ], $settingsOverride));
        if ($errors !== []) {
            throw new \RuntimeException('Settings failed: ' . json_encode($errors));
        }
        Database::setPdo($pdo);
        Settings::clearCache();
        // Relax OTP limits for tests that request many codes.
        $pdo->exec("UPDATE settings SET setting_value = '0' WHERE setting_key = 'otp_resend_cooldown_seconds'");
        $pdo->exec("UPDATE settings SET setting_value = '100' WHERE setting_key IN ('otp_max_per_phone_per_hour','otp_max_per_ip_per_hour')");
        self::seedProducts($pdo);
        Settings::clearCache();
        $adminId = (int) $pdo->query('SELECT id FROM users WHERE is_admin = 1 LIMIT 1')->fetchColumn();
        return ['db' => $db, 'pdo' => $pdo, 'admin_id' => $adminId, 'private' => $priv];
    }

    public static function seedProducts(PDO $pdo): void
    {
        $pdo->exec("INSERT INTO products (id, category_id, sku, name, slug, short_description, price, sale_price, stock, weight, length, width, height, hsn_code, gst_percent, status, is_featured) VALUES
            (1, 1, 'HNY-500', 'Organic Honey 500g', 'organic-honey-500g', 'Raw forest honey', 499.00, 449.00, 50, 0.600, 10, 10, 12, '04090000', 5.00, 'active', 1),
            (2, 1, 'GHE-1L', 'A2 Cow Ghee 1L', 'a2-cow-ghee-1l', 'Bilona ghee', 1299.00, NULL, 20, 1.100, 12, 12, 20, '04059020', 12.00, 'active', 1),
            (3, 1, 'RICE-25', 'Organic Rice 25kg', 'organic-rice-25kg', 'Sona masoori', 2999.99, NULL, 10, 25.000, 60, 40, 20, '10063020', 0.00, 'active', 0),
            (4, 1, 'LAST-1', 'Limited Jaggery', 'limited-jaggery', 'Only one left', 333.33, NULL, 1, 1.000, 10, 10, 10, '17011310', 18.00, 'active', 0),
            (5, 1, 'DRAFT-1', 'Draft Product', 'draft-product', NULL, 100.00, NULL, 10, 0.100, 1, 1, 1, NULL, 5.00, 'draft', 0)");
    }

    /** Creates a customer and returns its id. */
    public static function customer(PDO $pdo, string $phone, string $walletBalance = '0.00'): int
    {
        $pdo->prepare('INSERT INTO users (name, phone, status) VALUES (?, ?, ?)')->execute(['Customer ' . substr($phone, -4), $phone, 'active']);
        $id = (int) $pdo->lastInsertId();
        if ($walletBalance !== '0.00') {
            Database::setPdo($pdo);
            \ManasFresh\Services\WalletService::apply($id, 'credit', \ManasFresh\Core\Money::toPaise($walletBalance), hash('sha256', 'seed-wallet-' . $id), 'Test top-up', ['reference_type' => 'manual']);
        }
        return $id;
    }

    public static function address(PDO $pdo, int $userId, string $pincode = '411001', string $state = 'Maharashtra'): int
    {
        Database::setPdo($pdo);
        return \ManasFresh\Services\AddressService::create($userId, [
            'name' => 'Test Person', 'phone' => '9876543210', 'address_line1' => '12 Main Road', 'city' => 'Pune', 'state' => $state, 'pincode' => $pincode,
        ])['id'];
    }

    public static function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }

    /** Runs a PHP worker script in parallel N times and returns [exitCode => stdout] per process. */
    public static function parallel(string $script, array $argsPerProcess, array $env = []): array
    {
        $procs = [];
        $baseEnv = array_merge(getenv(), $env);
        foreach ($argsPerProcess as $i => $args) {
            $cmd = array_merge([PHP_BINARY, $script], array_map('strval', $args));
            $pipes = [];
            $procs[$i] = [proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, MF_ROOT, $baseEnv), $pipes];
        }
        $out = [];
        foreach ($procs as $i => [$p, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $out[$i] = ['code' => proc_close($p), 'out' => trim((string) $stdout), 'err' => trim((string) $stderr)];
        }
        return $out;
    }
}
